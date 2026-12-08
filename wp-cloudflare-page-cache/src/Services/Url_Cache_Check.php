<?php

namespace SPC\Services;

use SPC\Constants;
use SPC\Utils\Helpers;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Requests one URL of this site and works out whether it was served from cache and, if not, why.
 */
class Url_Cache_Check {
	private const CLOUDFLARE_STATUSES = [ 'hit', 'miss', 'expired', 'stale', 'bypass', 'revalidated', 'updating', 'dynamic' ];
	private const DISK_STATUSES       = [ 'hit', 'stale', 'bypass', 'disabled' ];
	private const CACHED_CLOUDFLARE   = [ 'hit', 'stale', 'revalidated', 'updating' ];
	private const REDIRECT_STATUSES   = [ 301, 302, 303, 307, 308 ];

	/**
	 * @param string $url Validated URL of this site.
	 *
	 * @return array<string, mixed> Raw, uncleaned data.
	 */
	public function check( string $url ): array {
		$result = [
			'url'                  => $url,
			'http_status'          => 0,
			'verdict'              => 'error',
			'explanation'          => '',
			'cloudflare'           => [ 'status' => 'none' ],
			'disk_cache'           => [ 'status' => 'none' ],
			'cacheable'            => false,
			'bypass_reason'        => '',
			'matched_exclusion'    => '',
			'cache_control'        => '',
			'plugin_cache_control' => '',
			'age'                  => 0,
			'redirect_location'    => '',
			'error'                => '',
		];

		$url           = (string) strtok( $url, '#' );
		$result['url'] = $url;

		$response = wp_remote_get(
			$url,
			[
				'timeout'             => defined( 'SWCFPC_CURL_TIMEOUT' ) ? SWCFPC_CURL_TIMEOUT : 10,
				'redirection'         => 0,
				'sslverify'           => false,
				'user-agent'          => 'Mozilla/5.0 (Windows NT 6.1; Win64; x64; rv:59.0) Gecko/20100101 Firefox/59.0',
				'headers'             => [ 'Accept' => 'text/html' ],
				'cookies'             => [],
				'limit_response_size' => 1024,
			]
		);

		if ( is_wp_error( $response ) ) {
			$result['error']       = $response->get_error_message();
			$result['explanation'] = __( 'The page could not be requested from this server.', 'wp-cloudflare-page-cache' );

			return $result;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		$result['http_status']          = $status;
		$result['cloudflare']['status'] = $this->normalize_status( $this->read_header( $response, 'cf-cache-status' ), self::CLOUDFLARE_STATUSES );
		$result['disk_cache']['status'] = $this->normalize_status( $this->read_header( $response, 'X-WP-SPC-Disk-Cache' ), self::DISK_STATUSES );
		$generated                      = '' !== $this->read_header( $response, 'X-WP-CF-Super-Cache' );
		$result['cacheable']            = '1' === $this->read_header( $response, 'X-WP-CF-Super-Cache-Active' );
		$result['bypass_reason']        = $this->read_header( $response, 'X-WP-CF-Super-Cache-Disabled-Reason' );
		$result['matched_exclusion']    = $this->match_exclusion( $url );
		$result['cache_control']        = $this->read_header( $response, 'Cache-Control' );
		$result['plugin_cache_control'] = $this->read_header( $response, 'X-WP-CF-Super-Cache-Cache-Control' );
		$result['age']                  = (int) $this->read_header( $response, 'Age' );

		if ( in_array( $status, self::REDIRECT_STATUSES, true ) ) {
			$result['redirect_location'] = $this->read_header( $response, 'Location' );
		}

		[ $result['verdict'], $result['explanation'] ] = $this->explain( $result, $generated );

		return $result;
	}

	/**
	 * @param array<string, mixed> $result    Collected response data.
	 * @param bool                 $generated Whether WordPress generated the response on this request.
	 *
	 * @return array{0: string, 1: string} Verdict and explanation.
	 */
	private function explain( array $result, bool $generated ): array {
		$status     = $result['http_status'];
		$cloudflare = $result['cloudflare']['status'];
		$disk       = $result['disk_cache']['status'];
		$cacheable  = $result['cacheable'];
		$reason     = $result['bypass_reason'];

		if ( in_array( $status, self::REDIRECT_STATUSES, true ) ) {
			return [ 'redirect', __( 'The URL redirects, so it is not cached itself. Check the redirect target instead.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( in_array( $cloudflare, self::CACHED_CLOUDFLARE, true ) || ( in_array( $disk, [ 'hit', 'stale' ], true ) && ! $generated ) ) {
			return [ 'cached', __( 'The page was served from cache.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return [ 'not_cached', __( 'The page cache is disabled.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( 0 === stripos( trim( $reason ), 'Excluded URL' ) || ( '' !== $result['matched_exclusion'] && ! $cacheable ) ) {
			return [ 'excluded', __( 'The URL matches an excluded URL pattern, so it is never cached.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( '' !== $reason ) {
			if ( $cacheable ) {
				return [ 'not_cached', __( 'The disk cache skipped this page (see bypass_reason), but the page is still cacheable by Cloudflare.', 'wp-cloudflare-page-cache' ) ];
			}

			return [ 'not_cached', __( 'The plugin did not cache this page. See bypass_reason for the rule that applied.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( $status >= 400 ) {
			return [ 'not_cached', __( 'The page answered with an HTTP error status.', 'wp-cloudflare-page-cache' ) ];
		}

		if ( $cacheable ) {
			if ( in_array( $cloudflare, [ 'miss', 'expired' ], true ) ) {
				return [ 'not_cached', __( 'The page is cacheable and Cloudflare had no fresh copy. This request should have stored it; check again.', 'wp-cloudflare-page-cache' ) ];
			}

			if ( in_array( $disk, [ 'hit', 'stale' ], true ) ) {
				return [ 'not_cached', __( 'The page is cacheable and has the plugin headers, but this response was either generated on this request or replayed by a server cache in front of WordPress. Check age, then check this URL a second time.', 'wp-cloudflare-page-cache' ) ];
			}

			if ( 'bypass' === $cloudflare ) {
				return [ 'not_cached', __( 'The page is cacheable, but Cloudflare found the response not cacheable. Check cache_control for a header, such as no-store, that replaces the one the plugin sent, and check whether the response sets a cookie.', 'wp-cloudflare-page-cache' ) ];
			}

			if ( 'dynamic' === $cloudflare ) {
				return [ 'not_cached', __( 'The page is cacheable, but Cloudflare did not cache it. The Cloudflare cache rule is probably missing or does not match this URL: see provider.cache_rule_configured in spc/get-status.', 'wp-cloudflare-page-cache' ) ];
			}

			return [ 'not_cached', __( 'The page is cacheable, but nothing stored it: the disk cache is off and the response did not come through Cloudflare.', 'wp-cloudflare-page-cache' ) ];
		}

		return [ 'not_cached', __( 'The plugin did not mark this page as cacheable and gave no reason. Another plugin, the theme or the server may be sending its own cache headers.', 'wp-cloudflare-page-cache' ) ];
	}

	/**
	 * @param array<string, mixed> $response Response of wp_remote_get().
	 * @param string               $name     Header name.
	 *
	 * @return string
	 */
	private function read_header( $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );

		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * @param string            $value   Raw header value.
	 * @param array<int,string> $allowed Values kept as they are.
	 *
	 * @return string
	 */
	private function normalize_status( string $value, array $allowed ): string {
		$value = strtolower( trim( $value ) );

		if ( '' === $value ) {
			return 'none';
		}

		return in_array( $value, $allowed, true ) ? $value : 'other';
	}

	/**
	 * @param string $url URL to match.
	 *
	 * @return string First matching excluded URL pattern, or an empty string.
	 */
	private function match_exclusion( string $url ): string {
		$patterns = Settings_Store::get_instance()->get( Constants::SETTING_EXCLUDED_URLS, [] );
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path     = '' === $path ? '/' : $path;
		$query    = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$target   = '' === $query ? $path : $path . '?' . $query . '?' . $query;

		foreach ( is_array( $patterns ) ? $patterns : [] as $pattern ) {
			if ( ! is_string( $pattern ) || '' === $pattern ) {
				continue;
			}

			if ( Helpers::wildcard_match( $pattern, $target ) ) {
				return $pattern;
			}
		}

		return '';
	}
}
