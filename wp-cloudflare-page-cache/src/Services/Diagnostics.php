<?php

namespace SPC\Services;

use SPC\Constants;
use SPC\Utils\Cache_Tester;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Runs the plugin health checks and gives each one a status and a reason.
 */
class Diagnostics {
	/**
	 * @return array{summary: string, checks: list<array{check: string, status: string, details: string}>} Raw, uncleaned data.
	 */
	public function run(): array {
		$settings = Settings_Store::get_instance();

		$checks = array_merge(
			$this->cloudflare_rows( $settings ),
			$this->cache_rule_rows( $settings ),
			$this->cache_rows( $settings ),
			$this->advanced_cache_rows( $settings ),
			$this->runtime_rows( $settings )
		);

		$statuses = array_column( $checks, 'status' );
		$summary  = 'pass';

		if ( in_array( 'fail', $statuses, true ) ) {
			$summary = 'fail';
		} elseif ( in_array( 'warn', $statuses, true ) ) {
			$summary = 'warn';
		}

		return [
			'summary' => $summary,
			'checks'  => $checks,
		];
	}

	protected function advanced_cache_drop_in_exists(): bool {
		return is_file( WP_CONTENT_DIR . '/advanced-cache.php' );
	}

	protected function get_active_advanced_cache_version(): ?string {
		return defined( 'SWCFPC_ADVANCED_CACHE_VERSION' ) ? (string) SWCFPC_ADVANCED_CACHE_VERSION : null;
	}

	protected function is_wp_cache_enabled(): bool {
		return defined( 'WP_CACHE' ) && (bool) WP_CACHE;
	}

	/**
	 * @return array{status: string, message: string}
	 */
	protected function get_cache_rule_status(): array {
		return Cache_Tester::get_cache_rule_status();
	}

	/**
	 * @return list<array{check: string, status: string, details: string}>
	 */
	private function cloudflare_rows( Settings_Store $settings ): array {
		$auth_mode       = $settings->get_cloudflare_auth_mode();
		$has_credentials = (
			( SWCFPC_AUTH_MODE_API_KEY === $auth_mode && '' !== (string) $settings->get_cloudflare_api_email() && '' !== (string) $settings->get_cloudflare_api_key() ) ||
			( SWCFPC_AUTH_MODE_API_TOKEN === $auth_mode && '' !== (string) $settings->get_cloudflare_api_token() )
		);
		$has_zone        = '' !== (string) $settings->get_cloudflare_zone_id();

		$unreadable = (bool) $settings->has_unreadable_active_cloudflare_credentials();

		if ( $unreadable ) {
			$readable = $this->row( 'cloudflare_credentials_readable', 'fail', __( 'The saved Cloudflare credential can no longer be read. Enter it again in the plugin settings.', 'wp-cloudflare-page-cache' ) );
			$present  = $this->row( 'cloudflare_credentials', 'warn', __( 'A Cloudflare credential is saved but cannot be read.', 'wp-cloudflare-page-cache' ) );
		} else {
			$readable = $has_credentials
				? $this->row( 'cloudflare_credentials_readable', 'pass', __( 'The saved Cloudflare credential is readable.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'cloudflare_credentials_readable', 'info', __( 'No Cloudflare credential is saved.', 'wp-cloudflare-page-cache' ) );
			$present  = $has_credentials
				? $this->row( 'cloudflare_credentials', 'pass', __( 'Cloudflare credentials are configured.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'cloudflare_credentials', 'warn', __( 'Cloudflare credentials are not configured, so the plugin does not manage Cloudflare caching.', 'wp-cloudflare-page-cache' ) );
		}

		return [
			$readable,
			$present,
			$has_zone
				? $this->row( 'cloudflare_zone', 'pass', __( 'A Cloudflare zone is selected.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'cloudflare_zone', 'warn', __( 'No Cloudflare zone is selected.', 'wp-cloudflare-page-cache' ) ),
		];
	}

	/**
	 * @return list<array{check: string, status: string, details: string}>
	 */
	private function cache_rule_rows( Settings_Store $settings ): array {
		$check = 'cache_rule';

		if ( ! $settings->is_cloudflare_connected() ) {
			return [ $this->row( $check, 'warn', __( 'Cloudflare is not connected, so the plugin does not check or manage a Cloudflare cache rule.', 'wp-cloudflare-page-cache' ) ) ];
		}

		if ( ! $settings->get( Constants::ENABLE_CACHE_RULE ) ) {
			return [ $this->row( $check, 'warn', __( 'Cloudflare is connected but the cache rule is turned off in the plugin settings, so Cloudflare does not cache your pages. Turn on the cache rule to use Cloudflare caching.', 'wp-cloudflare-page-cache' ) ) ];
		}

		if ( ! ( new Cloudflare_Integration() )->has_cache_rule() ) {
			return [ $this->row( $check, 'warn', __( 'No Cloudflare cache rule is stored for the selected zone.', 'wp-cloudflare-page-cache' ) ) ];
		}

		$status  = $this->get_cache_rule_status();
		$message = (string) ( $status['message'] ?? '' );
		$blank   = '' === trim( wp_strip_all_tags( $message ) );

		switch ( $status['status'] ?? '' ) {
			case 'ok':
				return [ $this->row( $check, 'pass', __( 'The Cloudflare cache rule is active and matches the plugin settings.', 'wp-cloudflare-page-cache' ) ) ];
			case 'unverified':
				return [ $this->row( $check, 'warn', $blank ? __( 'The Cloudflare cache rule could not be verified.', 'wp-cloudflare-page-cache' ) : $message ) ];
			default:
				return [ $this->row( $check, 'fail', ! $blank ? $message : __( 'The Cloudflare cache rule has a problem.', 'wp-cloudflare-page-cache' ) ) ];
		}
	}

	/**
	 * @return list<array{check: string, status: string, details: string}>
	 */
	private function cache_rows( Settings_Store $settings ): array {
		return [
			$settings->is_cache_enabled()
				? $this->row( 'page_cache', 'pass', __( 'Page cache is enabled.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'page_cache', 'warn', __( 'Page cache is disabled.', 'wp-cloudflare-page-cache' ) ),
			$this->disk_cache_row( $settings ),
		];
	}

	/**
	 * @return array{check: string, status: string, details: string}
	 */
	private function disk_cache_row( Settings_Store $settings ): array {
		if ( ! $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE ) ) {
			return $this->row( 'disk_cache', 'info', __( 'Disk cache is disabled.', 'wp-cloudflare-page-cache' ) );
		}

		if ( ! $settings->is_cache_enabled() ) {
			return $this->row( 'disk_cache', 'info', __( 'Disk cache is enabled in the settings but does not run while the page cache is disabled.', 'wp-cloudflare-page-cache' ) );
		}

		return $this->row( 'disk_cache', 'pass', __( 'Disk cache is enabled.', 'wp-cloudflare-page-cache' ) );
	}

	/**
	 * @return list<array{check: string, status: string, details: string}>
	 */
	private function advanced_cache_rows( Settings_Store $settings ): array {
		$required = $settings->is_cache_enabled()
			&& (bool) $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE )
			&& ! (bool) $settings->get( Constants::SETTING_FALLBACK_CACHE_CURL );

		if ( ! $required ) {
			if ( ! $settings->is_cache_enabled() ) {
				$details = __( 'The advanced-cache.php drop-in is not used while the page cache is disabled.', 'wp-cloudflare-page-cache' );
			} elseif ( ! $settings->get( Constants::SETTING_ENABLE_FALLBACK_CACHE ) ) {
				$details = __( 'The advanced-cache.php drop-in is not used while the disk cache is disabled.', 'wp-cloudflare-page-cache' );
			} else {
				$details = __( 'The advanced-cache.php drop-in is not used in cURL mode.', 'wp-cloudflare-page-cache' );
			}

			return [
				$this->row( 'advanced_cache_drop_in', 'info', $details ),
				$this->row( 'advanced_cache_version', 'info', $details ),
				$this->row( 'wp_cache', 'info', $details ),
			];
		}

		$drop_in_exists = $this->advanced_cache_drop_in_exists();
		$active_version = $this->get_active_advanced_cache_version();
		$version_status = 'fail';
		$write_failed   = false !== get_option( Constants::KEY_ADVANCED_CACHE_WRITE_FAILED, false );
		$wp_cache       = $this->is_wp_cache_enabled();
		$repaired       = $settings->is_advanced_cache_drop_in_healthy( $drop_in_exists, $write_failed );
		$repaired_text  = __( 'The plugin rewrote advanced-cache.php or enabled WP_CACHE during this request. It should be active from the next request. If this message appears on every check, another plugin or the server is undoing the change.', 'wp-cloudflare-page-cache' );

		if ( ! $drop_in_exists ) {
			$version_details = __( 'The advanced-cache.php version cannot be verified because the drop-in is missing.', 'wp-cloudflare-page-cache' );
		} elseif ( null === $active_version && ! $wp_cache && ! $repaired ) {
			$version_status  = 'info';
			$version_details = __( 'advanced-cache.php is not loaded because WP_CACHE is off, so its version cannot be checked.', 'wp-cloudflare-page-cache' );
		} elseif ( null === $active_version ) {
			$version_details = __( 'The active advanced-cache.php does not report a Super Page Cache version.', 'wp-cloudflare-page-cache' );
		} elseif ( SWCFPC_VERSION !== $active_version ) {
			// translators: 1: version reported by advanced-cache.php, 2: plugin version.
			$version_details = sprintf( __( 'The active advanced-cache.php version (%1$s) does not match the plugin version (%2$s).', 'wp-cloudflare-page-cache' ), $active_version, SWCFPC_VERSION );
		} else {
			$version_status = 'pass';
			// translators: %s is the plugin version.
			$version_details = sprintf( __( 'The active advanced-cache.php matches plugin version %s.', 'wp-cloudflare-page-cache' ), SWCFPC_VERSION );
		}

		if ( $repaired && 'pass' !== $version_status ) {
			$version_status  = 'info';
			$version_details = $repaired_text;
		}

		return [
			$drop_in_exists
				? $this->row( 'advanced_cache_drop_in', 'pass', __( 'The advanced-cache.php drop-in exists.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'advanced_cache_drop_in', 'fail', __( 'The advanced-cache.php drop-in is missing from wp-content.', 'wp-cloudflare-page-cache' ) ),
			$this->row( 'advanced_cache_version', $version_status, $version_details ),
			$wp_cache
				? $this->row( 'wp_cache', 'pass', __( 'WP_CACHE is enabled.', 'wp-cloudflare-page-cache' ) )
				: ( $repaired
					? $this->row( 'wp_cache', 'info', $repaired_text )
					: $this->row( 'wp_cache', 'fail', __( 'WP_CACHE is not defined as enabled in wp-config.php.', 'wp-cloudflare-page-cache' ) ) ),
		];
	}

	/**
	 * @return list<array{check: string, status: string, details: string}>
	 */
	private function runtime_rows( Settings_Store $settings ): array {
		return [
			false !== get_option( Constants::KEY_ADVANCED_CACHE_WRITE_FAILED, false )
				? $this->row( 'advanced_cache_write', 'fail', __( 'The plugin could not set up the disk cache on its last attempt: writing wp-content/advanced-cache.php or adding WP_CACHE to wp-config.php failed. Check that both are writable; the plugin log has the exact reason.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'advanced_cache_write', 'pass', __( 'No failed disk cache setup is recorded.', 'wp-cloudflare-page-cache' ) ),
			$settings->get( Constants::SETTING_ENABLE_PRELOADER )
				? $this->row( 'preloader', 'pass', __( 'Preloader is enabled.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'preloader', 'info', __( 'Preloader is disabled.', 'wp-cloudflare-page-cache' ) ),
			$settings->get( Constants::SETTING_LOG_ENABLED )
				? $this->row( 'logging', 'pass', __( 'Logging is enabled.', 'wp-cloudflare-page-cache' ) )
				: $this->row( 'logging', 'info', __( 'Logging is disabled.', 'wp-cloudflare-page-cache' ) ),
		];
	}

	/**
	 * @return array{check: string, status: string, details: string}
	 */
	private function row( string $check, string $status, string $details ): array {
		return [
			'check'   => $check,
			'status'  => $status,
			'details' => $details,
		];
	}
}
