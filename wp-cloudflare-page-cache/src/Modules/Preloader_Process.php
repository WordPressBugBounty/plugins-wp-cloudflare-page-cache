<?php

namespace SPC\Modules;

use SPC\Constants;
use SPC\Services\Settings_Store;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

class Preloader_Process implements Module_Interface {
	private const LOCK_OPTION          = 'swcfpc_preloader_lock';
	private const LOCK_TIMEOUT_MINUTES = 15;

	/**
	 * Non-web schemes that end up inside same-site paths, e.g. `https://example.com/tel:123` when a
	 * theme or menu prefixes the home URL to a `tel:` link. URLs containing them are never preloaded.
	 */
	private const NON_WEB_SCHEMES = [ 'mailto', 'tel', 'sms', 'fax', 'callto', 'skype', 'whatsapp', 'viber', 'javascript', 'vbscript', 'data', 'blob', 'file' ];

	public function init(): void {
		add_action( 'spc_preloader_job', array( $this, 'preloader_jobs' ) );
		add_action( 'spc_preloader_completed', array( $this, 'preloader_completed' ) );
	}

	public static function can_start(): bool {
		$lock = (int) get_option( self::LOCK_OPTION, 0 );

		return $lock === 0 || ( ( time() - $lock ) / 60 ) > self::LOCK_TIMEOUT_MINUTES;
	}

	public static function lock(): void {
		update_option( self::LOCK_OPTION, time() );
	}

	public static function unlock(): void {
		update_option( self::LOCK_OPTION, 0 );
	}

	/**
	 * @param array<int, string> $urls
	 */
	public static function enqueue_urls( array $urls ): void {
		if ( ! self::can_start() ) {
			Logger::log( 'preloader::enqueue_urls', 'Unable to start the preloader. Another preloading process is currently running.' );

			return;
		}

		self::lock();

		$count = count( $urls );
		Logger::log( 'preloader::enqueue_urls', "Adding {$count} URLs to preloader queue" );
		Logger::log( 'preloader::enqueue_urls', 'Adding these URLs to preloader queue: ' . print_r( $urls, true ), true );

		foreach ( $urls as $url ) {
			as_enqueue_async_action( 'spc_preloader_job', array( 'url' => $url ), Constants::ACTION_SCHEDULER_GROUP );
		}

		as_schedule_single_action( time() + 60, 'spc_preloader_completed', array(), Constants::ACTION_SCHEDULER_GROUP );
	}

	/**
	 * @param string $item
	 */
	public function preloader_jobs( $item ): void {
		if ( ! self::is_preloadable_url( $item ) ) {
			Logger::log( 'preloader::preloader_jobs', 'Unable to find a valid URL to preload. Exit.' );

			return;
		}

		Logger::log( 'preloader::preloader_jobs', 'Preloading URL ' . esc_url_raw( $item ) );

		$args = [
			'timeout'    => defined( 'SWCFPC_CURL_TIMEOUT' ) ? SWCFPC_CURL_TIMEOUT : 10,
			'blocking'   => true,
			'user-agent' => 'Mozilla/5.0 (Windows NT 6.1; Win64; x64; rv:59.0) Gecko/20100101 Firefox/59.0',
			'sslverify'  => false,
			'headers'    => [
				'Accept' => 'text/html',
			],
		];

		$response = wp_remote_get( esc_url_raw( $item ), $args );

		$status = wp_remote_retrieve_response_code( $response );

		if ( $status !== 200 ) {
			Logger::log( 'preloader::preloader_jobs', 'Error preloading URL ' . esc_url_raw( $item ) . '. Status: ' . $status );
		} else {
			Logger::log( 'preloader::preloader_jobs', 'URL ' . esc_url_raw( $item ) . ' preloaded successfully.' );
		}

		sleep( 2 );
	}

	public function preloader_completed(): void {
		self::unlock();

		Logger::log( 'preloader::preloader_completed', 'Preloading complete' );
	}

	/**
	 * Enqueue a pre-filtered list of URLs for preloading.
	 *
	 * @param array<int, string> $urls
	 */
	public static function start_for_urls( array $urls ): void {
		$max_urls = defined( 'SWCFPC_PRELOADER_MAX_POST_NUMBER' ) ? SWCFPC_PRELOADER_MAX_POST_NUMBER : 50;

		$excluded_patterns = self::get_excluded_url_patterns();

		$urls = array_unique( array_filter( $urls ) );
		$urls = array_values(
			array_filter(
				$urls,
				static function ( $url ) use ( $excluded_patterns ): bool {
					return self::is_preloadable_url( $url ) && ! self::matches_url_pattern( $url, $excluded_patterns );
				}
			)
		);
		$urls = array_slice( $urls, 0, $max_urls );

		self::enqueue_urls( $urls );
	}

	/**
	 * Check whether a URL can be preloaded: an http(s) URL of this site, on the port of the home URL,
	 * whose path does not contain a non-web scheme such as `/tel:` or `/mailto:`.
	 *
	 * @param mixed $url Candidate URL.
	 *
	 * @return bool
	 */
	private static function is_preloadable_url( $url ): bool {
		if ( ! is_string( $url ) || Helpers::is_external_link( $url ) ) {
			return false;
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), [ 'http', 'https' ], true ) ) {
			return false;
		}

		if ( self::get_non_default_port( $url ) !== self::get_non_default_port( home_url() ) ) {
			return false;
		}

		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		return preg_match( '#/(?:' . implode( '|', self::NON_WEB_SCHEMES ) . '):#i', $path ) !== 1;
	}

	/**
	 * Get the explicit port of a URL, ignoring the default port of its scheme.
	 *
	 * @param string $url URL.
	 *
	 * @return int|null The port, or null when it is missing or the default port of the scheme.
	 */
	private static function get_non_default_port( string $url ): ?int {
		$port = wp_parse_url( $url, PHP_URL_PORT );

		if ( ! is_int( $port ) ) {
			return null;
		}

		$default_port = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) === 'https' ? 443 : 80;

		return $port === $default_port ? null : $port;
	}

	/**
	 * Get the URL patterns the preloader skips: the cache's excluded URLs, which are never cached so
	 * preloading them is wasted, plus the patterns added through `spc_preloader_excluded_urls`.
	 *
	 * @return array<int, string>
	 */
	private static function get_excluded_url_patterns(): array {
		$excluded_urls = Settings_Store::get_instance()->get( Constants::SETTING_EXCLUDED_URLS, [] );

		/**
		 * Filters the URL patterns the preloader skips.
		 *
		 * A pattern matches the path and query string of a URL, and `*` matches any text, as in the
		 * excluded URLs setting. For example `/author/*` or `/shop/page/*`.
		 *
		 * @param array<int, string> $patterns URL patterns. Defaults to the cache's excluded URLs.
		 */
		$patterns = apply_filters( 'spc_preloader_excluded_urls', is_array( $excluded_urls ) ? $excluded_urls : [] );

		return is_array( $patterns ) ? array_values( array_filter( $patterns, 'is_string' ) ) : [];
	}

	/**
	 * Check whether the path and query string of a URL match one of the patterns.
	 *
	 * @param string             $url      URL.
	 * @param array<int, string> $patterns URL patterns with `*` wildcards.
	 *
	 * @return bool
	 */
	private static function matches_url_pattern( string $url, array $patterns ): bool {
		$query  = wp_parse_url( $url, PHP_URL_QUERY );
		$target = (string) wp_parse_url( $url, PHP_URL_PATH ) . ( is_string( $query ) && $query !== '' ? '?' . $query : '' );

		foreach ( $patterns as $pattern ) {
			if ( $pattern !== '' && Helpers::wildcard_match( $pattern, $target ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build the site-wide preloader list (nav menus + sitemaps + last-published posts)
	 * and enqueue it.
	 */
	public static function start_for_all_urls(): void {
		$settings = Settings_Store::get_instance();
		$home_url = home_url( '/' );
		$urls     = [];

		// Preload all registered navigation menu locations URLs.
		$wordpress_menus = $settings->get( Constants::SETTING_PRELOADER_NAV_MENUS, [] );
		if ( is_array( $wordpress_menus ) && count( $wordpress_menus ) > 0 ) {
			foreach ( $wordpress_menus as $nav_menu_id ) {
				$single_menu_items = wp_get_nav_menu_items( $nav_menu_id );

				if ( ! $single_menu_items ) {
					continue;
				}

				foreach ( $single_menu_items as $menu_item ) {
					if ( in_array( $menu_item->url, $urls, true ) ) {
						continue;
					}

					if ( $menu_item->url && Helpers::is_external_link( $menu_item->url ) ) {
						continue;
					}

					if ( $menu_item->type === 'post_type' && $menu_item->url && strlen( $menu_item->url ) > 0 ) {
						$scheme = substr( strtolower( $menu_item->url ), 0, 6 );
						if ( $scheme === 'https:' || substr( strtolower( $menu_item->url ), 0, 5 ) === 'http:' ) {
							$urls[] = $menu_item->url;
							continue;
						}
					}

					if ( $menu_item->url && strcasecmp( substr( $menu_item->url, 0, strlen( $home_url ) - 1 ), $home_url ) === 0 ) {
						$urls[] = $menu_item->url;
					}
				}
			}
		}

		// Preload URLs in sitemaps.
		$sitemap_urls = $settings->get( Constants::SETTING_PRELOAD_SITEMAPS_URLS, [] );
		if ( is_array( $sitemap_urls ) && count( $sitemap_urls ) > 0 ) {
			foreach ( $sitemap_urls as $single_sitemap_url ) {
				$single_sitemap_url = home_url( $single_sitemap_url );

				Logger::log( 'preloader::start_for_all_urls', "Preload sitemap {$single_sitemap_url}" );

				$response = wp_remote_post(
					esc_url_raw( $single_sitemap_url ),
					[
						'timeout'    => defined( 'SWCFPC_CURL_TIMEOUT' ) ? SWCFPC_CURL_TIMEOUT : 10,
						'sslverify'  => false,
						'blocking'   => true,
						'user-agent' => 'Mozilla/5.0 (Windows NT 6.1; Win64; x64; rv:59.0) Gecko/20100101 Firefox/59.0',
					]
				);

				if ( is_wp_error( $response ) ) {
					// translators: %1$s is the name of the sitemap, %2$s is the error message
					$error = sprintf( __( 'Connection error while retrieving the sitemap %1$s: %2$s', 'wp-cloudflare-page-cache' ), $single_sitemap_url, $response->get_error_message() );
					Logger::log( 'preloader::start_for_all_urls', "Error wp_remote_post: {$error}" );
					continue;
				}

				if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
					if ( (bool) get_option( 'blog_public' ) === false ) {
						Logger::log( 'preloader::start_for_all_urls', "The sitemap at {$single_sitemap_url} is not available, as WordPress only generates sitemaps for public blogs. Sitemap preloading has been skipped." );
						continue;
					}
					Logger::log( 'preloader::start_for_all_urls', "Response code for {$single_sitemap_url} is not 200. Response code: " . wp_remote_retrieve_response_code( $response ) );
					continue;
				}

				$response_body = wp_remote_retrieve_body( $response );

				if ( strlen( $response_body ) === 0 ) {
					Logger::log( 'preloader::start_for_all_urls', "Empty response body for sitemap {$single_sitemap_url}" );
					continue;
				}

				libxml_use_internal_errors( true );

				$xml = simplexml_load_string( $response_body );

				if ( $xml === false ) {
					foreach ( libxml_get_errors() as $single_xml_error ) {
						Logger::log( 'preloader::start_for_all_urls', "Invalid XML for sitemap {$single_sitemap_url}: {$single_xml_error->message}" );
					}

					libxml_clear_errors();
					continue;
				}

				if ( isset( $xml->url ) && ! empty( $xml->url ) ) {
					foreach ( $xml->url as $url_list ) {
						if ( ! isset( $url_list->loc ) || empty( $url_list->loc ) || in_array( $url_list->loc, $urls, true ) || Helpers::is_external_link( (string) $url_list->loc ) ) {
							continue;
						}

						$urls[] = $url_list->loc->__toString();
					}
				}
			}
		}

		// Preload last published posts.
		if ( $settings->get( Constants::SETTING_PRELOAD_LAST_URLS, 0 ) > 0 ) {
			$post_types       = [ 'post', 'page' ];
			$other_post_types = get_post_types(
				[
					'public'             => true,
					'_builtin'           => false,
					'publicly_queryable' => true,
				]
			);

			foreach ( $other_post_types as $single_post_type ) {
				$post_types[] = $single_post_type;
			}

			$post_types = array_diff( $post_types, Constants::PRELOAD_EXCLUDED_POST_TYPES );

			Logger::log( 'preloader::start_for_all_urls', 'Getting last published posts for post types: ' . print_r( $post_types, true ) );

			$all_posts = get_posts(
				[
					'fields'      => 'ids',
					'numberposts' => 20,
					'post_type'   => $post_types,
					'orderby'     => 'date',
					'order'       => 'DESC',
				]
			);

			foreach ( $all_posts as $post ) {
				$permalink = get_permalink( $post );

				if ( $permalink !== false && ! in_array( $permalink, $urls, true ) && strlen( $permalink ) > 0 ) {
					$urls[] = $permalink;
				}
			}
		}

		if ( count( $urls ) === 0 ) {
			Logger::log( 'preloader::start_for_all_urls', 'Nothing to preload' );
			return;
		}

		if ( ! in_array( $home_url, $urls, true ) ) {
			$urls[] = $home_url;
		}

		self::start_for_urls( $urls );
	}
}
