<?php

namespace SPC\Services;

use SPC\Modules\Action_Scheduler_Guard;
use SPC\Modules\Html_Cache;
use SPC\Utils\Helpers;

/**
 * Protects cron writes made by core and libraries for this plugin's jobs.
 */
class Cron_Guard {
	private static bool $writing = false;

	public static function register(): void {
		add_filter( 'pre_schedule_event', [ self::class, 'schedule' ], PHP_INT_MAX, 3 );
		add_filter( 'pre_unschedule_event', [ self::class, 'unschedule' ], PHP_INT_MAX, 5 );
	}

	/**
	 * @param bool|null|\WP_Error $pre Preempted result.
	 * @param object{hook: string, timestamp: int, schedule: string|false, args: array<array-key, mixed>} $event Event supplied by core.
	 * @param bool $wp_error Whether core should return errors.
	 * @return bool|null|\WP_Error
	 */
	public static function schedule( $pre, $event, $wp_error ) {
		if ( null !== $pre || self::$writing || ! self::owns_hook( $event->hook ) ) {
			return $pre;
		}

		return self::write(
			static function () use ( $event, $wp_error ) {
				// Core reschedules the worker before running it, also while a deactivation stops it.
				if ( 'swcfpc_cache_purge_cron' === $event->hook && Purge_Queue::is_worker_stopped() ) {
					return $wp_error ? new \WP_Error( 'swcfpc_purge_queue_stopped', 'The purge queue is stopped.' ) : false;
				}

				return $event->schedule ? wp_schedule_event( $event->timestamp, $event->schedule, $event->hook, $event->args, $wp_error ) : wp_schedule_single_event( $event->timestamp, $event->hook, $event->args, $wp_error );
			}
		);
	}

	/**
	 * @param bool|null|\WP_Error $pre Preempted result.
	 * @param int $timestamp Event timestamp.
	 * @param string $hook Event hook.
	 * @param array<array-key, mixed> $args Event arguments.
	 * @param bool $wp_error Whether core should return errors.
	 * @return bool|null|\WP_Error
	 */
	public static function unschedule( $pre, $timestamp, $hook, $args, $wp_error ) {
		if ( null !== $pre || self::$writing || ! self::owns_hook( $hook ) ) {
			return $pre;
		}

		return self::write(
			static function () use ( $timestamp, $hook, $args, $wp_error ) {
				return wp_unschedule_event( $timestamp, $hook, $args, $wp_error );
			}
		);
	}

	private static function owns_hook( string $hook ): bool {
		$key = ( new SDK_Integrations() )->get_product_key();

		return in_array( $hook, [ 'swcfpc_cache_purge_cron', Html_Cache::CLEANUP_HOOK, 'swcfpc_edd_deferred_purge', 'delete_fonts_folder', $key . '_log_activity', $key . '_crash_flush' ], true )
			|| ( 'action_scheduler_run_queue' === $hook && class_exists( '\\ActionScheduler' ) && Action_Scheduler_Guard::uses_bundled_scheduler() );
	}

	/**
	 * @param callable(): (bool|\WP_Error) $callback Cron operation.
	 * @return bool|\WP_Error
	 */
	private static function write( callable $callback ) {
		self::$writing = true;
		try {
			$result = false;
			Helpers::with_cron_retry(
				static function () use ( $callback, &$result ): bool {
					$result = $callback();
					return true === $result;
				}
			);
			return $result;
		} finally {
			self::$writing = false;
		}
	}
}
