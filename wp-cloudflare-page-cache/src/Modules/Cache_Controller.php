<?php

namespace SPC\Modules;

use SPC\Constants;
use SPC\Loader;
use SPC\Services\Bypass_Resolver;
use SPC\Services\Cloudflare_Integration;
use SPC\Services\Purge_Queue;
use SPC\Services\Settings_Store;
use SPC\Services\Varnish;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Central cache orchestrator. Handles response headers, purge queue, scheduled purging,
 * content-change triggers, AJAX purge endpoints, and the cache-buster redirect.
 *
 * Third-party plugin integrations live in {@see Third_Party_Integrations}.
 * .htaccess / nginx rules live in {@see \SPC\Utils\Htaccess_Writer}.
 * Preloader kickoff lives in {@see Preloader_Process}.
 */
class Cache_Controller implements Module_Interface {
	private bool $skip_cache             = false;
	private bool $purge_all_already_done = false;

	/**
	 * Whether the pre-send header guard was registered with `header_register_callback()`.
	 */
	private bool $header_guard_registered = false;

	/**
	 * Whether `apply_cache()` promoted this response to cacheable (sent the configured
	 * Cache-Control). Distinguishes the plugin's own headers from a third party's.
	 */
	private bool $cache_applied = false;

	public function init() {
		// Purge cache cronjob
		add_action( 'swcfpc_cache_purge_cron', [ Purge_Queue::class, 'process_queue' ] );
		add_filter( 'cron_schedules', [ Purge_Queue::class, 'register_cron_schedule' ] );
		add_action( 'shutdown', [ Purge_Queue::class, 'maybe_start_cron' ], PHP_INT_MAX );

		// AJAX purges
		add_action( 'wp_ajax_swcfpc_purge_whole_cache', [ $this, 'ajax_purge_whole_cache' ] );
		add_action( 'wp_ajax_swcfpc_purge_everything', [ $this, 'ajax_purge_everything' ] );
		add_action( 'wp_ajax_swcfpc_purge_single_post_cache', [ $this, 'ajax_purge_single_post_cache' ] );

		// Response headers
		add_action( 'init', [ $this, 'setup_response_headers_backend' ], 0 );
		add_action( 'send_headers', [ $this, 'bypass_cache_on_init' ], PHP_INT_MAX );
		add_action( 'template_redirect', [ $this, 'apply_cache' ], PHP_INT_MAX );

		// Scheduled purge / preloader over HTTP
		add_action( 'init', [ $this, 'cronjob_purge_cache' ] );
		add_action( 'init', [ $this, 'cronjob_preloader' ] );

		// Bypass REST
		if ( Settings_Store::get_instance()->get( Constants::SETTING_BYPASS_WP_JSON_REST, 0 ) > 0 ) {
			add_filter( 'rest_send_nocache_headers', '__return_true' );
		}
	}

	/**
	 * Compatibility bridge for advanced-cache.php drop-ins shipped before the
	 * cache-controller refactor.
	 *
	 * @return bool
	 */
	public function is_cache_enabled() {
		return Settings_Store::get_instance()->is_cache_enabled();
	}

	/**
	 * Compatibility bridge for advanced-cache.php drop-ins shipped before the
	 * cache-controller refactor.
	 *
	 * @return bool
	 */
	public function is_url_to_bypass() {
		return Bypass_Resolver::is_url_to_bypass();
	}

	/**
	 * Compatibility bridge for advanced-cache.php drop-ins shipped before the
	 * cache-controller refactor.
	 *
	 * @return bool
	 */
	public function can_i_bypass_cache() {
		return Bypass_Resolver::can_i_bypass_cache();
	}

	/**
	 * @return void
	 */
	public function setup_response_headers_backend() {
		if ( is_admin() ) {
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();

			if ( ! Settings_Store::get_instance()->is_cache_enabled() ) {
				add_filter(
					'nocache_headers',
					static function ( $headers ) {
						return array_merge( (array) $headers, [ 'X-WP-CF-Super-Cache' => 'disabled' ] );
					},
					PHP_INT_MAX
				);
			} else {
				add_filter(
					'nocache_headers',
					static function () {
						return [
							'Cache-Control'       => 'private, no-cache, must-revalidate, max-age=0',
							'X-WP-CF-Super-Cache-Cache-Control' => 'private, no-cache, must-revalidate, max-age=0',
							'X-WP-CF-Super-Cache' => 'no-cache',
							'Pragma'              => 'no-cache',
							'Expires'             => gmdate( 'D, d M Y H:i:s \G\M\T', time() ),
						];
					},
					PHP_INT_MAX
				);
			}

			return;
		}

		if ( ! Settings_Store::get_instance()->is_cache_enabled() ) {
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();

			add_filter(
				'nocache_headers',
				static function ( $headers ) {
					return array_merge( (array) $headers, [ 'X-WP-CF-Super-Cache' => 'disabled' ] );
				},
				PHP_INT_MAX
			);

			return;
		}

		if ( Bypass_Resolver::is_url_to_bypass() || Bypass_Resolver::can_i_bypass_cache() ) {
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();

			add_filter(
				'nocache_headers',
				static function () {
					return [
						'Cache-Control'       => 'no-store, no-cache, must-revalidate, max-age=0',
						'X-WP-CF-Super-Cache-Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
						'X-WP-CF-Super-Cache' => 'no-cache',
						'Pragma'              => 'no-cache',
						'Expires'             => gmdate( 'D, d M Y H:i:s \G\M\T', time() ),
					];
				},
				PHP_INT_MAX
			);

			return;
		}

		Loader::get()->fallback_cache()->fallback_cache_enable();
		Loader::get()->html_cache()->cache_current_page();

		// Deliberately no `nocache_headers` override for cacheable requests: `apply_cache()` asserts
		// the cacheable headers for rendered templates, so any `nocache_headers()` call before that
		// point comes from a third party that genuinely wants to stay uncached (PDF invoices, file
		// downloads hooked on `init`). Overriding it is how #678 happened.
		$this->register_response_header_guard();
	}

	/**
	 * @return void
	 */
	public function bypass_cache_on_init() {
		if ( is_admin() ) {
			return;
		}

		if ( ! Settings_Store::get_instance()->is_cache_enabled() ) {
			header( 'X-WP-SPC-Disk-Cache: DISABLED' );
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();
			return;
		}

		if ( $this->skip_cache ) {
			return;
		}

		header_remove( 'Pragma' );
		header_remove( 'Expires' );
		header_remove( 'Cache-Control' );

		if ( Bypass_Resolver::is_url_to_bypass() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: ' . gmdate( 'D, d M Y H:i:s \G\M\T', time() ) );
			header( 'X-WP-SPC-Disk-Cache: BYPASS' );
			header( 'X-WP-CF-Super-Cache: no-cache' );
			header( 'X-WP-CF-Super-Cache-Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			$this->skip_cache = true;
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();
			return;
		}

		Loader::get()->fallback_cache()->fallback_cache_enable();
		Loader::get()->html_cache()->cache_current_page();
	}

	/**
	 * Run the non-HTML guard immediately before PHP flushes the response headers.
	 *
	 * Registered at `init` for every request that is not bypassed, so it also sees
	 * responses produced before `template_redirect` (a PDF invoice streamed on `init`)
	 * and after `apply_cache()` has promoted the response (a PDF produced from inside a
	 * template, when no output buffer is active — by `shutdown` its headers are long
	 * gone). The header callback is the last moment at which they can still be changed.
	 *
	 * The guard only ever demotes. On a response the plugin promoted itself it requires an
	 * HTML (or WordPress public document) body; on a response that ended before
	 * `template_redirect` it only steps in for file downloads, so sitemaps, feeds,
	 * redirects and custom endpoints keep the behaviour of previous versions.
	 * See {@see self::guard_response_headers_before_send()}.
	 *
	 * PHP keeps a single callback and offers no way to chain: registering replaces any
	 * other plugin's callback, and a plugin registering later replaces this guard. If that
	 * happens, early downloads simply keep the headers they had before this guard
	 * existed — never more cacheable than that.
	 *
	 * Never registered under the CLI SAPI (WP-CLI, cron run via `php wp-cron.php`): there
	 * are no headers to guard, and PHP frees an unconsumed callback during SAPI teardown
	 * after the executor is gone, which segfaults commands that produce no output.
	 *
	 * @return void
	 */
	private function register_response_header_guard() {
		if (
			$this->header_guard_registered
			|| headers_sent()
			|| in_array( PHP_SAPI, [ 'cli', 'phpdbg' ], true )
			|| ! function_exists( 'header_register_callback' )
		) {
			return;
		}

		$this->header_guard_registered = header_register_callback( [ $this, 'guard_response_headers_before_send' ] );
	}

	/**
	 * `header_register_callback()` entry point.
	 *
	 * @return void
	 */
	public function guard_response_headers_before_send() {
		if ( $this->cache_applied ) {
			// The plugin put its own cacheable headers on this response: make sure the body
			// that is actually going out is HTML (or a public document WordPress serves).
			$this->bypass_cache_for_non_html_response();
			return;
		}

		// The response ended before `apply_cache()`: the plugin never touched its headers and,
		// apart from file downloads, it must not start now — sitemaps, feeds, redirects, JSON or
		// JS endpoints keep whatever headers they had in previous versions. A download that
		// declares its own lifetime (`Cache-Control: public, max-age=300`) is also left alone.
		if (
			is_admin()
			|| headers_sent()
			|| ! Settings_Store::get_instance()->is_cache_enabled()
			|| Helpers::response_declares_cache_lifetime()
			|| ! Helpers::is_download_response()
		) {
			return;
		}

		$this->demote_response_to_bypass( 'File download' );
	}

	/**
	 * @return void
	 */
	public function apply_cache() {
		if ( is_admin() ) {
			return;
		}

		$settings = Settings_Store::get_instance();

		if ( ! $settings->is_cache_enabled() ) {
			header( 'X-WP-SPC-Disk-Cache: DISABLED' );
			header( 'X-WP-CF-Super-Cache-Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();
			return;
		}

		if ( $this->skip_cache ) {
			return;
		}

		if ( Bypass_Resolver::can_i_bypass_cache() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: ' . gmdate( 'D, d M Y H:i:s \G\M\T', time() ) );
			header( 'X-WP-SPC-Disk-Cache: BYPASS' );
			header( 'X-WP-CF-Super-Cache: no-cache' );
			header( 'X-WP-CF-Super-Cache-Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			Loader::get()->fallback_cache()->fallback_cache_disable();
			Loader::get()->html_cache()->do_not_cache_current_page();
			return;
		}

		// The early fallback-cache path records its own rejection reason before
		// WordPress reaches template_redirect. Do not turn a response rejected for
		// cookies, query variants or another shared-cache risk back into a cacheable
		// Cloudflare response with a long s-maxage.
		$fallback_bypass_reason = Helpers::get_cache_bypass_reason_header();
		if ( Helpers::should_demote_fallback_cache_bypass( $fallback_bypass_reason ) ) {
			$this->demote_response_to_bypass( 'Fallback cache bypass' );
			return;
		}

		if ( $this->bypass_cache_for_non_html_response() ) {
			return;
		}

		// Normally already registered at `init`; a no-op then.
		$this->register_response_header_guard();

		if ( $settings->get( Constants::SETTING_STRIP_RESPONSE_COOKIES, 0 ) > 0 ) {
			header_remove( 'Set-Cookie' );
		}

		header_remove( 'Pragma' );
		header_remove( 'Expires' );
		header_remove( 'Cache-Control' );
		header( 'Cache-Control: ' . $settings->get_cache_control_value() );

		$status = $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE, 0 ) > 0 ? 'HIT' : 'DISABLED';
		if ( null !== $fallback_bypass_reason ) {
			$status = 'BYPASS';
		}

		header( 'X-WP-SPC-Disk-Cache: ' . $status );
		header( 'X-WP-CF-Super-Cache-Active: 1' );
		header( 'X-WP-CF-Super-Cache: cache' );
		header( 'X-WP-CF-Super-Cache-Cache-Control: ' . $settings->get_cache_control_value() );

		$this->cache_applied = true;

		Loader::get()->fallback_cache()->fallback_cache_enable();
		Loader::get()->html_cache()->cache_current_page();
	}

	/**
	 * Prevent non-HTML and attachment responses from entering page caches.
	 *
	 * Runs when `apply_cache()` would promote the response (headers set before
	 * `template_redirect`) and again from the `header_register_callback()` guard
	 * immediately before the headers are flushed (headers set while rendering).
	 * Feeds, sitemaps and robots.txt keep their Cloudflare headers only when WordPress
	 * itself is serving them; the same media types on any other URL are bypassed.
	 *
	 * @return bool Whether the response was changed to a cache bypass.
	 */
	private function bypass_cache_for_non_html_response() {
		if (
			is_admin()
			|| headers_sent()
			|| ! Settings_Store::get_instance()->is_cache_enabled()
			|| Helpers::is_cacheable_response_headers( null, Helpers::is_public_document_request() )
		) {
			return false;
		}

		$this->demote_response_to_bypass( 'Non-HTML response' );

		return true;
	}

	/**
	 * Replace the response's cache headers with a bypass and keep it out of the page caches.
	 *
	 * @param string $reason Bypass reason, used when none was recorded yet.
	 *
	 * @return void
	 */
	private function demote_response_to_bypass( string $reason ) {
		header_remove( 'X-WP-CF-Super-Cache-Active' );
		header( 'X-WP-CF-Super-Cache: no-cache' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		header( 'X-WP-SPC-Disk-Cache: BYPASS' );
		header( 'X-WP-CF-Super-Cache-Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );

		if ( ! Helpers::has_cache_bypass_reason_header() ) {
			Helpers::bypass_reason_header( $reason );
		}

		Loader::get()->fallback_cache()->fallback_cache_disable();
		Loader::get()->html_cache()->do_not_cache_current_page();
	}

	/**
	 * Static facade — preserves the per-request `$purge_all_already_done` dedup by routing
	 * through the singleton instance. Prefer calling this from outside Cache_Controller
	 * instead of chaining through `Loader::get()->cache_controller()`.
	 *
	 * @param bool   $disable_preloader      Do not start the preloader after the purge.
	 * @param bool   $queue_mode             Queue the purge instead of running it now, unless the queue is disabled.
	 * @param bool   $force_purge_everything Purge everything, even when only HTML pages are set to be purged.
	 * @param string $error                  Set to the reason the purge failed, when it returns false.
	 *
	 * @return bool
	 */
	public static function purge_all( bool $disable_preloader = false, bool $queue_mode = true, bool $force_purge_everything = false, string &$error = '' ) {
		return Loader::get()->cache_controller()->purge_all_internal( $disable_preloader, $queue_mode, $force_purge_everything, $error );
	}

	/**
	 * @internal Use {@see self::purge_all()} from outside this class.
	 *
	 * @param bool   $disable_preloader      Do not start the preloader after the purge.
	 * @param bool   $queue_mode             Queue the purge instead of running it now, unless the queue is disabled.
	 * @param bool   $force_purge_everything Purge everything, even when only HTML pages are set to be purged.
	 * @param string $error                  Set to the reason the purge failed, when it returns false.
	 *
	 * @return bool
	 */
	public function purge_all_internal( bool $disable_preloader = false, bool $queue_mode = true, bool $force_purge_everything = false, string &$error = '' ) {
		$error    = '';
		$settings = Settings_Store::get_instance();

		if ( $queue_mode && $settings->get( Constants::SETTING_DISABLE_PURGING_QUEUE, 0 ) == 0 ) {
			Purge_Queue::write( [], true );

			return true;
		}

		if ( $this->purge_all_already_done ) {
			return true;
		}

		$cached_html_pages       = null;
		$cached_html_pages_count = 0;
		$cloudflare_purged       = true;
		$cloudflare_error        = '';

		if ( $force_purge_everything == false && $settings->get( Constants::SETTING_PURGE_ONLY_HTML, 0 ) > 0 ) {
			$timestamp         = time();
			$cached_html_pages = Loader::get()->html_cache()->get_cached_urls_by_timestamp( $timestamp );

			if ( is_array( $cached_html_pages ) ) {
				$cached_html_pages_count = count( $cached_html_pages );

				if ( $cached_html_pages_count > 0 ) {
					$cloudflare = new Cloudflare_Integration();

					if ( ! $cloudflare->is_enabled() || $cloudflare->purge_cache_urls( $cached_html_pages, $cloudflare_error ) ) {
						Loader::get()->html_cache()->delete_cached_urls_by_timestamp( $timestamp );
					} else {
						// Keep the page list so the next purge retries these URLs, and purge the other caches anyway.
						Logger::log( 'cache_controller::purge_all', "Unable to purge some URLs from Cloudflare due to error: {$cloudflare_error}" );
						$cloudflare_purged = false;
					}
				} else {
					Logger::log( 'cache_controller::purge_all', 'There are no HTML pages to purge' );
				}
			}
		} else {
			$cloudflare = new Cloudflare_Integration();
			if ( $cloudflare->is_enabled() && ! $cloudflare->purge_cache( $cloudflare_error ) ) {
				// Keep the page list so the next purge retries these URLs, and purge the other caches anyway.
				Logger::log( 'cache_controller::purge_all', "Unable to purge the whole Cloudflare cache due to error: {$cloudflare_error}" );
				$cloudflare_purged = false;
			} elseif ( $settings->get( Constants::SETTING_PURGE_ONLY_HTML, 0 ) > 0 ) {
				Loader::get()->html_cache()->delete_all_cached_urls();
			}
		}

		if ( $settings->get( Constants::SETTING_VARNISH_SUPPORT, 0 ) > 0 && $settings->get( Constants::SETTING_VARNISH_AUTO_PURGE, 0 ) > 0 ) {
			( new Varnish() )->purge_whole_cache( $error );
		}

		if ( $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE, 0 ) > 0 && $settings->get( Constants::SETTING_FALLBACK_CACHE_AUTO_PURGE, 0 ) > 0 ) {
			Loader::get()->fallback_cache()->fallback_cache_purge_all();
		}

		if ( $settings->get( Constants::SETTING_OPCACHE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			self::purge_opcache();
		}

		if ( $settings->get( Constants::SETTING_OBJECT_CACHE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			self::purge_object_cache();
		}

		if ( $settings->get( Third_Party::SETTING_WPENGINE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_wpengine_cache();
		}

		if ( $settings->get( Third_Party::SETTING_SPINUPWP_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_spinupwp_cache();
		}

		if ( $settings->get( Third_Party::SETTING_KINSTA_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_kinsta_cache();
		}

		if ( $settings->get( Third_Party::SETTING_SITEGROUND_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_siteground_cache();
		}

		if ( $settings->get( Constants::SETTING_PURGE_ONLY_HTML, 0 ) == 0 || $force_purge_everything == true ) {
			Logger::log( 'cache_controller::purge_all', 'Purged whole cache' );
		} else {
			if ( ! is_array( $cached_html_pages ) || ! $cached_html_pages_count ) {
				Logger::log( 'cache_controller::purge_all', 'There are no HTML pages to purge' );
			} elseif ( $cloudflare_purged ) {
				if ( $settings->is_cloudflare_connected() ) {
					Logger::log( 'cache_controller::purge_all', "Purged only {$cached_html_pages_count} HTML pages from Cloudflare" );
				} else {
					Logger::log( 'cache_controller::purge_all', "Purged only {$cached_html_pages_count} HTML pages" );
				}
				Logger::log( 'cache_controller::purge_all', 'Pages purged: ' . Logger::describe_urls( $cached_html_pages ), true );
			}
		}

		if ( $disable_preloader === false && $settings->get( Constants::SETTING_ENABLE_PRELOADER, 1 ) > 0 && $settings->get( Constants::SETTING_PRELOADER_START_ON_PURGE, 0 ) > 0 ) {
			Preloader_Process::start_for_all_urls();
		}

		do_action( 'swcfpc_purge_all' );

		if ( Speculative_Loading::is_legacy_engine() ) {
			Speculative_Loading::bump_prefetch_timestamp();
		}

		if ( ! $cloudflare_purged ) {
			// The other purges above can overwrite $error, so report the Cloudflare one.
			$error = $cloudflare_error;

			return false;
		}

		$this->purge_all_already_done = true;

		return true;
	}

	/**
	 * Static facade — see {@see self::purge_all()}.
	 *
	 * @param array<int, string> $urls
	 * @return bool
	 */
	public static function purge_urls( $urls, bool $queue_mode = true ) {
		return Loader::get()->cache_controller()->purge_urls_internal( $urls, $queue_mode );
	}

	/**
	 * @internal Use {@see self::purge_urls()} from outside this class.
	 *
	 * @param array<int, string> $urls
	 * @return bool
	 */
	public function purge_urls_internal( $urls, bool $queue_mode = true ) {
		if ( ! is_array( $urls ) ) {
			return false;
		}

		$error    = '';
		$settings = Settings_Store::get_instance();

		foreach ( $urls as $array_index => $single_url ) {
			if ( Helpers::is_external_link( $single_url ) || substr( strtolower( $single_url ), 0, 4 ) !== 'http' ) {
				unset( $urls[ $array_index ] );
			}
		}

		if ( $queue_mode && (int) $settings->get( Constants::SETTING_DISABLE_PURGING_QUEUE, 0 ) === 0 ) {
			Purge_Queue::write( $urls );

			return true;
		}

		$count_urls = count( $urls );

		$cloudflare        = new Cloudflare_Integration();
		$cloudflare_purged = true;

		// A failed Cloudflare purge must not leave the other caches stale: purge them anyway and report the failure.
		if ( $cloudflare->is_enabled() && ! $cloudflare->purge_cache_urls( $urls, $error ) ) {
			Logger::log( 'cache_controller::purge_urls', "Unable to purge some URLs from Cloudflare due to error: {$error}" );
			$cloudflare_purged = false;
		}

		if ( $settings->get( Constants::SETTING_VARNISH_SUPPORT, 0 ) > 0 && $settings->get( Constants::SETTING_VARNISH_AUTO_PURGE, 0 ) > 0 ) {
			( new Varnish() )->purge_urls( $urls );
		}

		if ( $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE, 0 ) > 0 && $settings->get( Constants::SETTING_FALLBACK_CACHE_AUTO_PURGE, 0 ) > 0 ) {
			Loader::get()->fallback_cache()->fallback_cache_purge_urls( $urls );
		}

		// Keep the page list entries of a failed Cloudflare purge, so the next purge retries them.
		if ( $cloudflare_purged && $settings->get( Constants::SETTING_PURGE_ONLY_HTML, 0 ) > 0 ) {
			Loader::get()->html_cache()->delete_cached_urls_by_urls_list( $urls );
		}

		if ( $settings->get( Constants::SETTING_OPCACHE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			self::purge_opcache();
		}

		if ( $settings->get( Constants::SETTING_OBJECT_CACHE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			self::purge_object_cache();
		}

		if ( $settings->get( Third_Party::SETTING_WPENGINE_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_wpengine_cache();
		}

		// A post's own pages are several URLs: purge them at the host, not its whole cache.
		if ( $settings->get( Third_Party::SETTING_SPINUPWP_PURGE_ON_FLUSH, 0 ) > 0 ) {
			foreach ( $urls as $single_url ) {
				Third_Party_Integrations::purge_spinupwp_cache_single_url( $single_url );
			}
		}

		if ( $settings->get( Third_Party::SETTING_KINSTA_PURGE_ON_FLUSH, 0 ) > 0 ) {
			foreach ( $urls as $single_url ) {
				Third_Party_Integrations::purge_kinsta_cache_single_url( $single_url );
			}
		}

		if ( $settings->get( Third_Party::SETTING_SITEGROUND_PURGE_ON_FLUSH, 0 ) > 0 ) {
			Third_Party_Integrations::purge_siteground_cache();
		}

		if ( $settings->get( Constants::SETTING_ENABLE_PRELOADER, 1 ) > 0 && $settings->get( Constants::SETTING_PRELOADER_START_ON_PURGE, 0 ) > 0 ) {
			Preloader_Process::start_for_urls( $urls );
		}

		$log_message  = 'Purged cache for ';
		$log_message .= implode( ', ', array_slice( $urls, 0, 3 ) );

		if ( $count_urls > 3 ) {
			$remaining    = $count_urls - 3;
			$log_message .= sprintf( ' + %d other%s', $remaining, $remaining > 1 ? 's' : '' );
		}

		Logger::log( 'cache_controller::purge_urls', $log_message );

		do_action( 'swcfpc_purge_urls', $urls );

		if ( Speculative_Loading::is_legacy_engine() ) {
			Speculative_Loading::bump_prefetch_timestamp();
		}

		return $cloudflare_purged;
	}

	/**
	 * @return bool
	 */
	public static function purge_object_cache() {
		if ( ! function_exists( 'wp_cache_flush' ) ) {
			return false;
		}

		wp_cache_flush();

		Logger::log( 'cache_controller::purge_object_cache', 'Purge object cache' );

		return true;
	}

	/**
	 * @return bool
	 */
	public static function purge_opcache() {
		if ( ! extension_loaded( 'opcache' ) || ! function_exists( 'opcache_get_status' ) ) {
			return false;
		}

		$opcache_status = opcache_get_status();

		if ( ! $opcache_status || ! isset( $opcache_status['opcache_enabled'] ) || $opcache_status['opcache_enabled'] === false ) {
			return false;
		}

		if ( ! opcache_reset() ) {
			return false;
		}

		foreach ( $opcache_status['scripts'] as $key => $data ) {
			opcache_invalidate( $data['full_path'], true );
		}

		Logger::log( 'cache_controller::purge_opcache', 'Purge OPcache cache' );

		return true;
	}

	/**
	 * @return void
	 */
	public function cronjob_purge_cache() {
		$settings = Settings_Store::get_instance();

		if ( ! $settings->is_cache_enabled() || ! isset( $_GET['swcfpc-purge-all'] ) ) {
			return;
		}

		if ( ! isset( $_GET['swcfpc-sec-key'] ) || $_GET['swcfpc-sec-key'] !== $settings->get( Constants::SETTING_PURGE_URL_SECRET_KEY ) ) {
			return;
		}

		$this->purge_all_internal( false, false );
		Logger::log( 'cache_controller::cronjob_purge_cache', 'Cache purging complete' );

		if ( ! headers_sent() ) {
			nocache_headers();
		}

		die( 'Cache purged' );
	}

	/**
	 * @return void
	 */
	public function cronjob_preloader() {
		$settings = Settings_Store::get_instance();

		if ( ! isset( $_GET['swcfpc-preloader'] ) || ! isset( $_GET['swcfpc-sec-key'] ) ) {
			return;
		}

		if ( $_GET['swcfpc-sec-key'] !== $settings->get( Constants::SETTING_PRELOAD_CRONJOB_SECRET ) ) {
			return;
		}

		if ( $settings->get( Constants::SETTING_ENABLE_PRELOADER, 1 ) == 0 ) {
			return;
		}

		Preloader_Process::start_for_all_urls();
		Logger::log( 'cache_controller::cronjob_preloader', 'Preloader started' );

		if ( ! headers_sent() ) {
			nocache_headers();
		}

		die( 'Preloader started' );
	}

	/**
	 * @return void
	 */
	public function ajax_purge_everything() {
		check_ajax_referer( 'spc-ajax-nonce', 'security' );

		$return_array = [ 'status' => 'ok' ];

		if ( ! Helpers::can_current_user_purge_cache() ) {
			$return_array['status'] = 'error';
			$return_array['error']  = __( 'Permission denied', 'wp-cloudflare-page-cache' );
			die( wp_json_encode( $return_array ) );
		}

		Logger::log( 'cache_controller::ajax_purge_whole_cache', 'Purge whole cache' );
		$this->purge_all_internal( false, false, true );

		$return_array['success_msg'] = __( 'Cache purged. The change may take up to 30 seconds to fully propagate.', 'wp-cloudflare-page-cache' );

		die( wp_json_encode( $return_array ) );
	}

	/**
	 * @return void
	 */
	public function ajax_purge_whole_cache() {
		check_ajax_referer( 'spc-ajax-nonce', 'security' );

		$return_array = [ 'status' => 'ok' ];

		if ( ! Helpers::can_current_user_purge_cache() ) {
			$return_array['status'] = 'error';
			$return_array['error']  = __( 'Permission denied', 'wp-cloudflare-page-cache' );
			die( wp_json_encode( $return_array ) );
		}

		Logger::log( 'cache_controller::ajax_purge_whole_cache', 'Purge whole cache' );
		$this->purge_all_internal( false, false );

		$return_array['success_msg'] = __( 'Cache purged. The change may take up to 30 seconds to fully propagate.', 'wp-cloudflare-page-cache' );

		die( wp_json_encode( $return_array ) );
	}

	/**
	 * @return void
	 */
	public function ajax_purge_single_post_cache() {
		check_ajax_referer( 'spc-ajax-nonce', 'security' );

		$return_array = [ 'status' => 'ok' ];

		$data = self::decode_single_purge_request( $_POST['data'] ?? null );

		if ( ! Helpers::can_current_user_purge_cache() ) {
			$return_array['status'] = 'error';
			$return_array['error']  = __( 'Permission denied', 'wp-cloudflare-page-cache' );
			die( wp_json_encode( $return_array ) );
		}

		die( wp_json_encode( $this->purge_single( $data ) ) );
	}

	/**
	 * Decode the slashed JSON `data` field of a single-page purge request.
	 *
	 * @param mixed $raw_data The raw request field, null when it is missing.
	 *
	 * @return array<string, mixed> Empty unless the field is a string that decodes to an array.
	 */
	private static function decode_single_purge_request( $raw_data ): array {
		if ( ! is_string( $raw_data ) ) {
			return [];
		}

		$data = json_decode( wp_unslash( $raw_data ), true );

		return is_array( $data ) ? $data : [];
	}

	/**
	 * Purge the target of a single-page purge request.
	 *
	 * @param array<string, mixed> $data Decoded request data, with `url`, `post_id` or both.
	 *
	 * @return array{status: 'ok', success_msg: string}|array{status: 'error', error: string}
	 */
	private function purge_single( array $data ): array {
		$urls = self::get_single_purge_urls( $data );

		if ( $urls === [] ) {
			return [
				'status' => 'error',
				'error'  => __( 'None of the provided targets could be resolved to a URL of this site.', 'wp-cloudflare-page-cache' ),
			];
		}

		if ( ! $this->purge_urls_internal( $urls, false ) ) {
			return [
				'status' => 'error',
				'error'  => __( 'An error occurred while cleaning the cache. Please check log file for further details.', 'wp-cloudflare-page-cache' ),
			];
		}

		Logger::log( 'cache_controller::ajax_purge_single_post_cache', 'Purge Cloudflare cache for only ' . Logger::describe_urls( $urls ) );

		return [
			'status'      => 'ok',
			'success_msg' => __( 'Cache purged. The change may take up to 30 seconds to fully propagate.', 'wp-cloudflare-page-cache' ),
		];
	}

	/**
	 * Get the URLs to purge for a single-page purge request: the given same-site URL, a post and its related pages, or both.
	 *
	 * @param array<string, mixed> $data Decoded request data, with `url`, `post_id` or both.
	 *
	 * @return array<int, string> Empty when the URL is rejected or no target is given.
	 */
	private static function get_single_purge_urls( array $data ): array {
		$urls = isset( $data['post_id'] ) ? Cache_Invalidation_Hooks::get_post_related_links( (int) $data['post_id'] ) : [];

		if ( isset( $data['url'] ) && is_string( $data['url'] ) ) {
			$url = esc_url_raw( Helpers::remove_cache_buster( $data['url'] ), [ 'http', 'https' ] );

			if ( ! self::has_home_origin( $url ) ) {
				return [];
			}

			$urls[] = $url;
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Whether a URL is on the home host and port, so a purge cannot make the preloader fetch another service on the same host.
	 *
	 * Without an explicit home port, either scheme's default port is the site: the AJAX request can run over HTTPS while the page was HTTP.
	 */
	private static function has_home_origin( string $url ): bool {
		$target = wp_parse_url( $url );
		$home   = wp_parse_url( home_url() );

		if ( ! is_array( $target ) || ! is_array( $home ) || ! isset( $target['host'], $target['scheme'], $home['host'] ) ) {
			return false;
		}

		$default_port = strtolower( $target['scheme'] ) === 'https' ? 443 : 80;

		return strcasecmp( $target['host'], $home['host'] ) === 0 && ( $target['port'] ?? $default_port ) === ( $home['port'] ?? $default_port );
	}
}
