<?php

namespace SPC\Services;

use SPC\Constants;
use SPC\Modules\Cache_Controller;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * File-based purge queue.
 *
 * Coalesces purge requests into a single JSON file (`purge_cache_queue/cache_queue.json`)
 * inside the plugin content dir. A WP-Cron job (`swcfpc_cache_purge_cron`) drains the queue
 * on a configurable interval and forwards URLs / purge-all flag to `Cache_Controller`.
 *
 * The queue is guarded by an option-based lock (`swcfpc_purge_cache_lock`) with a configurable
 * stale-lock timeout to survive crashed workers.
 *
 * Hook registration lives in {@see \SPC\Modules\Cache_Controller::init()} — this class
 * is a stateless service and does not register anything itself.
 */
class Purge_Queue {

	private const LOCK_OPTION       = 'swcfpc_purge_cache_lock';
	private const QUEUE_FILE        = 'cache_queue.json';
	private const CRON_HOOK         = 'swcfpc_cache_purge_cron';
	private const CRON_INTERVAL_KEY = 'swcfpc_purge_cache_cron_interval';
	private const PENDING_OPTION    = 'swcfpc_purge_queue_pending';

	/**
	 * How long a worker that cannot see the queue file waits for it after the last write before it stops.
	 */
	private const PENDING_GRACE_SECONDS = 300;

	/**
	 * Pending marker value after deactivation: requests still running the plugin queue nothing.
	 */
	private const STOPPED_MARKER = -1;

	private const EDITION_FILES = [ 'wp-cloudflare-super-page-cache.php', 'wp-cloudflare-super-page-cache-pro.php' ];

	/**
	 * Start time of a deactivation request that has not ended yet.
	 */
	private const DEACTIVATING_OPTION = 'swcfpc_purge_queue_deactivating';

	/**
	 * How long a deactivation counts as running when its request was killed before its shutdown ran.
	 */
	private const DEACTIVATING_MAX_SECONDS = 600;

	/**
	 * Resolve (and create if missing) the queue directory inside the plugin content dir.
	 *
	 * @return string
	 */
	public static function init_directory() {
		$cache_path = self::get_directory();

		if ( ! file_exists( $cache_path ) && wp_mkdir_p( $cache_path ) ) {
			file_put_contents( $cache_path . 'index.php', '<?php // Silence is golden' );
		}

		return $cache_path;
	}

	/**
	 * Queue directory path, without creating it.
	 *
	 * @return string
	 */
	private static function get_directory(): string {
		return Helpers::get_plugin_content_dir() . '/purge_cache_queue/';
	}

	/**
	 * Append URLs (or set the purge-all flag) to the queue file. Coalesces concurrent writes
	 * via the option-backed lock — once the queue is marked purge_all=true, further URL
	 * additions are dropped.
	 *
	 * @param array<int, string> $urls
	 * @param bool               $purge_all
	 * @return void
	 */
	public static function write( array $urls = [], $purge_all = false ) {
		$lock = self::wait_for_lock( 'purge_queue::write' );

		if ( false === $lock ) {
			Logger::log( 'purge_queue::write', 'Queue file remained locked past the timeout. Skipping queue write to avoid request timeout.' );
			return;
		}

		Helpers::refresh_option_cache( self::PENDING_OPTION );

		if ( self::is_stopped() ) {
			self::unlock( $lock );
			return;
		}

		update_option( self::PENDING_OPTION, time() );

		$cache_queue_path   = self::init_directory() . self::QUEUE_FILE;
		$swcfpc_cache_queue = [];

		if ( file_exists( $cache_queue_path ) ) {
			$swcfpc_cache_queue = json_decode( file_get_contents( $cache_queue_path ), true );

			if ( ! is_array( $swcfpc_cache_queue ) || ! isset( $swcfpc_cache_queue['purge_all'] ) || ! isset( $swcfpc_cache_queue['urls'] ) ) {
				self::unlock( $lock );
				return;
			}

			if ( $swcfpc_cache_queue['purge_all'] ) {
				self::unlock( $lock );
				return;
			}

			if ( $swcfpc_cache_queue['purge_all'] === false && $purge_all === true ) {
				$swcfpc_cache_queue['purge_all'] = true;
			} else {
				$swcfpc_cache_queue['urls'] = array_unique( array_merge( $swcfpc_cache_queue['urls'], $urls ) );
			}
		} else {
			Logger::log( 'purge_queue::write', 'queue file not exist' );

			$swcfpc_cache_queue = [
				'purge_all' => $purge_all,
				'urls'      => $urls,
			];
		}

		Logger::log( 'purge_queue::write', sprintf( 'Purge queue: purge all %s, %s', $swcfpc_cache_queue['purge_all'] ? 'yes' : 'no', Logger::describe_urls( $swcfpc_cache_queue['urls'] ) ), true );

		file_put_contents( $cache_queue_path, wp_json_encode( $swcfpc_cache_queue ) );

		self::unlock( $lock );
	}

	/**
	 * Register the custom cron interval used by the queue draining job. WP filter callback
	 * for `cron_schedules`.
	 *
	 * @param array<string, mixed> $schedules
	 * @return array<string, mixed>
	 */
	public static function register_cron_schedule( $schedules ) {
		$schedules[ self::CRON_INTERVAL_KEY ] = [
			'interval' => ( defined( 'SWCFPC_PURGE_CACHE_CRON_INTERVAL' ) && \SWCFPC_PURGE_CACHE_CRON_INTERVAL > 0 ) ? \SWCFPC_PURGE_CACHE_CRON_INTERVAL : 10,
			'display'  => esc_html__( 'Super Page Cache - Purge Cache Cron Interval', 'wp-cloudflare-page-cache' ),
		];

		return $schedules;
	}

	/**
	 * Start the WP-Cron job on `shutdown` while a queue write is pending, unless queued purging is disabled.
	 * Only the worker stops it, so requests that disagree about the file never unschedule it.
	 *
	 * @return void
	 */
	public static function maybe_start_cron() {
		if ( Settings_Store::get_instance()->get( Constants::SETTING_DISABLE_PURGING_QUEUE, 0 ) > 0 ) {
			return;
		}

		$cache_queue_path = self::get_directory() . self::QUEUE_FILE;

		if ( ! file_exists( $cache_queue_path ) ) {
			return;
		}

		// A busy lock means a write, drain or deactivation that settles the worker itself.
		$lock = self::lock();

		if ( false === $lock ) {
			return;
		}

		try {
			$scheduled = self::schedule_if_pending();
		} finally {
			self::unlock( $lock );
		}

		if ( null === $scheduled ) {
			return;
		}

		$timestamp = time();

		if ( $scheduled ) {
			Logger::log( 'purge_queue::maybe_start_cron', "Purge queue cronjob started successfully - Timestamp {$timestamp}", true );
			return;
		}

		Logger::log( 'purge_queue::maybe_start_cron', "Unable to start the purge queue scheduled event - Timestamp {$timestamp}", true );
	}

	/**
	 * Re-read the pending marker and schedule the worker. Call while holding the queue lock.
	 *
	 * @return bool|null Null when nothing is pending or the event exists, else whether scheduling succeeded.
	 */
	private static function schedule_if_pending(): ?bool {
		Helpers::refresh_option_cache( self::PENDING_OPTION );

		// Queues written before the pending marker was introduced still need a worker.
		if ( false === get_option( self::PENDING_OPTION ) ) {
			Helpers::initialize_option( self::PENDING_OPTION, (string) time() );
		}

		if ( (int) get_option( self::PENDING_OPTION, 0 ) <= 0 ) {
			return null;
		}

		return Helpers::schedule_event_once( self::CRON_HOOK, time(), self::CRON_INTERVAL_KEY );
	}

	/**
	 * Drop the queue and its worker so no request still running the plugin can start it again.
	 *
	 * Core runs the deactivation hook once for a network deactivation, so that stops every site.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated for the whole network.
	 *
	 * @return void
	 */
	public static function stop_for_deactivation( bool $network_wide = false ): void {
		$site_ids = $network_wide && is_multisite() ? array_map(
			'intval',
			get_sites(
				[
					'fields' => 'ids',
					'number' => 0,
				]
			)
		) : [ get_current_blog_id() ];

		foreach ( $site_ids as $site_id ) {
			self::on_site( $site_id, [ self::class, 'stop_on_current_site' ] );
		}

		// Shutdown functions also run after a fatal error or a timeout.
		register_shutdown_function( [ self::class, 'end_deactivation' ], $site_ids );
	}

	/**
	 * Mark the deactivation request as ended, however it ended.
	 *
	 * @param list<int>|null $site_ids Sites the deactivation stopped; the current site when null.
	 *
	 * @return void
	 */
	public static function end_deactivation( ?array $site_ids = null ): void {
		foreach ( $site_ids ?? [ get_current_blog_id() ] as $site_id ) {
			self::on_site(
				$site_id,
				static function (): void {
					delete_option( self::DEACTIVATING_OPTION );
				}
			);
		}
	}

	private static function stop_on_current_site(): void {
		$lock = self::wait_for_lock( 'purge_queue::stop_for_deactivation' );

		try {
			$cache_queue_path = self::get_directory() . self::QUEUE_FILE;

			if ( file_exists( $cache_queue_path ) ) {
				@unlink( $cache_queue_path );
			}

			Helpers::refresh_option_cache( self::PENDING_OPTION );
			update_option( self::PENDING_OPTION, self::STOPPED_MARKER );
			update_option( self::DEACTIVATING_OPTION, time(), false );
			Helpers::clear_scheduled_hook( self::CRON_HOOK );
		} finally {
			if ( false !== $lock ) {
				self::unlock( $lock );
			}
		}
	}

	/**
	 * @param int               $site_id  Site to run on.
	 * @param callable(): void  $callback Work for that site.
	 *
	 * @return void
	 */
	private static function on_site( int $site_id, callable $callback ): void {
		$switched = is_multisite() && get_current_blog_id() !== $site_id;

		if ( $switched ) {
			switch_to_blog( $site_id );
		}

		try {
			$callback();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Whether a deactivation stopped the queue, read fresh, so nothing may schedule its worker.
	 *
	 * @return bool
	 */
	public static function is_worker_stopped(): bool {
		Helpers::refresh_option_cache( self::PENDING_OPTION );

		return self::is_stopped();
	}

	/**
	 * Whether a deactivation stopped the queue: while its request runs, and afterwards while no edition
	 * is active for this site.
	 *
	 * Free and Pro share the deactivation hook, and a deactivation can end before core saves the active
	 * plugins, so the stop is settled here from the stored lists rather than from hooks.
	 *
	 * @return bool
	 */
	private static function is_stopped(): bool {
		if ( self::STOPPED_MARKER !== (int) get_option( self::PENDING_OPTION, 0 ) ) {
			return false;
		}

		Helpers::refresh_option_cache( self::DEACTIVATING_OPTION );
		$deactivating_since = (int) get_option( self::DEACTIVATING_OPTION, 0 );

		if ( $deactivating_since > 0 && time() - $deactivating_since < self::DEACTIVATING_MAX_SECONDS ) {
			return true;
		}

		Helpers::refresh_option_cache( 'active_plugins' );
		$plugins = (array) get_option( 'active_plugins', [] );

		if ( is_multisite() ) {
			Helpers::refresh_network_option_cache( 'active_sitewide_plugins' );
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}

		foreach ( $plugins as $plugin ) {
			if ( in_array( basename( (string) $plugin ), self::EDITION_FILES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Drain the queue file, dispatch to Cache_Controller, delete the file and stop the job. WP-Cron
	 * callback for `swcfpc_cache_purge_cron`.
	 *
	 * @return void
	 */
	public static function process_queue() {
		$cache_queue_path = self::get_directory() . self::QUEUE_FILE;

		if ( ! file_exists( $cache_queue_path ) ) {
			Logger::log( 'purge_queue::process_queue', 'Queue file does not exists. Exit.' );
			self::maybe_stop_cron();
			return;
		}

		$lock = self::wait_for_lock( 'purge_queue::process_queue' );

		if ( false === $lock ) {
			Logger::log( 'purge_queue::process_queue', 'Queue file remained locked past the timeout. Skipping queue job to avoid request timeout.' );
			return;
		}

		$swcfpc_cache_queue = json_decode( file_get_contents( $cache_queue_path ), true );

		if ( isset( $swcfpc_cache_queue['purge_all'] ) && $swcfpc_cache_queue['purge_all'] ) {
			Cache_Controller::purge_all( false, false );
		} elseif ( isset( $swcfpc_cache_queue['urls'] ) && is_array( $swcfpc_cache_queue['urls'] ) && count( $swcfpc_cache_queue['urls'] ) > 0 ) {
			Cache_Controller::purge_urls( $swcfpc_cache_queue['urls'], false );
		}

		@unlink( $cache_queue_path );
		self::stop_cron();

		self::unlock( $lock );

		Logger::log( 'purge_queue::process_queue', 'Cache purging complete' );
	}

	/**
	 * Stop the job when no write happened within the grace period; until then the file may exist but
	 * not be visible yet on this server's shared filesystem.
	 *
	 * @return void
	 */
	private static function maybe_stop_cron(): void {
		$lock = self::lock();

		if ( false === $lock ) {
			return;
		}

		try {
			Helpers::refresh_option_cache( self::PENDING_OPTION );
			$pending_since = (int) get_option( self::PENDING_OPTION, 0 );

			if ( $pending_since > 0 && time() - $pending_since < self::PENDING_GRACE_SECONDS ) {
				return;
			}

			self::stop_cron();
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * @return void
	 */
	private static function stop_cron(): void {
		// Keep the stopped marker of a deactivation.
		if ( (int) get_option( self::PENDING_OPTION, 0 ) > 0 ) {
			update_option( self::PENDING_OPTION, 0 );
		}

		Helpers::clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * @param non-empty-string $context Log identifier.
	 *
	 * @return string|false Ownership token, or false when the lock stayed busy past the timeout.
	 */
	private static function wait_for_lock( string $context ) {
		$wait_deadline = time() + self::get_purge_cache_lock_seconds() + 1;
		$lock          = self::lock();

		while ( false === $lock && time() < $wait_deadline ) {
			Logger::log( $context, 'Queue file not writable. Sleep 1 second' );
			sleep( 1 );
			$lock = self::lock();
		}

		return $lock;
	}

	/**
	 * @return string|false Ownership token, or false while another request holds the lock.
	 */
	private static function lock() {
		global $wpdb;

		Helpers::initialize_option( self::LOCK_OPTION, '0' );
		$token   = time() . ':' . wp_generate_uuid4();
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND (option_value = '0' OR CAST(option_value AS UNSIGNED) < %d)",
				$token,
				self::LOCK_OPTION,
				time() - self::get_purge_cache_lock_seconds()
			)
		);

		return 1 === $claimed ? $token : false;
	}

	private static function unlock( string $token ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = '0' WHERE option_name = %s AND option_value = %s",
				self::LOCK_OPTION,
				$token
			)
		);
		Helpers::refresh_option_cache( self::LOCK_OPTION );
	}

	/**
	 * @return int
	 */
	private static function get_purge_cache_lock_seconds() {
		// @phpstan-ignore-next-line - constant can be user-defined.
		return defined( 'SWCFPC_PURGE_CACHE_LOCK_SECONDS' ) && SWCFPC_PURGE_CACHE_LOCK_SECONDS > 0 ? SWCFPC_PURGE_CACHE_LOCK_SECONDS : 10;
	}
}
