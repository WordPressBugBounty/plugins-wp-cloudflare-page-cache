<?php

namespace SPC\Utils;

use SPC\Constants;
use SPC\Services\Settings_Store;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Writes the plugin's block in the site's `.htaccess` (and a parallel `nginx.conf` snippet).
 *
 * Stateless: each call re-resolves the htaccess path via `get_home_path()` and reads the latest
 * settings. Called on demand from Cloudflare connect/disconnect, settings save, and full resets.
 */
class Htaccess_Writer {

	public static function write( string &$error_msg = '' ): bool {
		$settings       = Settings_Store::get_instance();
		$cache_enabled  = $settings->is_cache_enabled();
		$htaccess_path  = self::htaccess_path();
		$htaccess_lines = [];

		if ( $settings->get( Constants::SETTING_OVERWRITE_WITH_HTACCESS, 0 ) > 0 && $cache_enabled ) {
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines   = array_merge(
				$htaccess_lines,
				self::get_conditional_header_rules(
					[
						'Header unset Pragma "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header always unset Pragma "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header unset Expires "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header always unset Expires "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header unset Cache-Control "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header always unset Cache-Control "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
						'Header always set Cache-Control "expr=%{resp:x-wp-cf-super-cache-cache-control}" "expr=resp(\'x-wp-cf-super-cache-cache-control\') != \'\'"',
					]
				)
			);
			$htaccess_lines[] = '</IfModule>';
		}

		if ( $settings->get( Constants::SETTING_STRIP_RESPONSE_COOKIES, 0 ) > 0 && $cache_enabled ) {
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines   = array_merge(
				$htaccess_lines,
				self::get_conditional_header_rules(
					[
						'Header unset Set-Cookie "expr=resp(\'x-wp-cf-super-cache-active\') == \'1\'"',
						'Header always unset Set-Cookie "expr=resp(\'x-wp-cf-super-cache-active\') == \'1\'"',
					]
				)
			);
			$htaccess_lines[] = '</IfModule>';
		}

		if ( $settings->get( Constants::SETTING_BYPASS_SITEMAP, 0 ) > 0 && $cache_enabled ) {
			$sitemap_header   = 'Header set Cache-Control "no-cache, no-store, must-revalidate, max-age=0"';
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines   = array_merge(
				$htaccess_lines,
				self::get_conditional_header_rules(
					[ $sitemap_header . ' "expr=%{CONTENT_TYPE} =~ m#(?:application/xml|text/xsl)#"' ],
					// PHP excludes query-based sitemaps; per-directory rewrites require symlink options some hosts forbid.
					[
						'<IfModule mod_setenvif.c>',
						'SetEnvIfNoCase Request_URI "\.(xml|xsl)$" spc_bypass_sitemap',
						// Internal redirects prefix the environment; normalize it before the next rewrite.
						'SetEnvIf REDIRECT_spc_bypass_sitemap "^1$" spc_bypass_sitemap',
						'</IfModule>',
						$sitemap_header . ' env=spc_bypass_sitemap',
						'<IfModule !mod_setenvif.c>',
						'<FilesMatch "\.(xml|xsl)$">',
						$sitemap_header,
						'</FilesMatch>',
						'</IfModule>',
					]
				)
			);
			$htaccess_lines[] = '</IfModule>';
		}

		if ( $settings->get( Constants::SETTING_BYPASS_ROBOTS_TXT, 0 ) > 0 && $cache_enabled ) {
			$htaccess_lines[] = '<FilesMatch "robots\.txt">';
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines[] = 'Header set Cache-Control "no-cache, no-store, must-revalidate, max-age=0"';
			$htaccess_lines[] = '</IfModule>';
			$htaccess_lines[] = '</FilesMatch>';
		}

		if ( $settings->get( Constants::SETTING_BROWSER_CACHE_STATIC_ASSETS, 1 ) > 0 && $cache_enabled ) {
			// Apache keeps the long-lived directives below off error responses, LiteSpeed does not.
			// Without this an origin 429 ships the one-year lifetime and sticks in browser caches.
			$skip_error_responses = $settings->get( Constants::SETTING_FALLBACK_CACHE_HTTP_RESPONSE_CODE, 1 ) > 0;
			$error_response_rule  = 'Header always set Cache-Control "no-store, max-age=0" "expr=%{REQUEST_STATUS} >= 400"';

			$htaccess_lines[] = '<FilesMatch "\.(css|js|pdf)$">';
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines[] = 'Header set Cache-Control "public, must-revalidate, proxy-revalidate, immutable, max-age=2592000, stale-while-revalidate=86400, stale-if-error=604800"';

			if ( $skip_error_responses ) {
				$htaccess_lines = array_merge( $htaccess_lines, self::get_conditional_header_rules( [ $error_response_rule ] ) );
			}

			$htaccess_lines[] = '</IfModule>';
			$htaccess_lines[] = '</FilesMatch>';

			$htaccess_lines[] = '<FilesMatch "\.(jpg|jpeg|png|gif|ico|eot|swf|svg|webp|avif|ttf|otf|woff|woff2|ogg|mp4|mpeg|avi|mkv|webm|mp3)$">';
			$htaccess_lines[] = '<IfModule mod_headers.c>';
			$htaccess_lines[] = 'Header set Cache-Control "public, must-revalidate, proxy-revalidate, immutable, max-age=31536000, stale-while-revalidate=86400, stale-if-error=604800"';

			if ( $skip_error_responses ) {
				$htaccess_lines = array_merge( $htaccess_lines, self::get_conditional_header_rules( [ $error_response_rule ] ) );
			}

			$htaccess_lines[] = '</IfModule>';
			$htaccess_lines[] = '</FilesMatch>';
		}

		if ( $cache_enabled ) {
			$htaccess_lines[] = '<IfModule mod_filter.c>';
			$htaccess_lines[] = '<IfModule mod_deflate.c>';
			$htaccess_lines[] = 'AddOutputFilterByType DEFLATE text/html text/plain text/xml text/css text/javascript application/javascript application/x-javascript application/json application/xml application/rss+xml application/atom+xml image/svg+xml';
			$htaccess_lines[] = '</IfModule>';

			$htaccess_lines[] = '<IfModule mod_brotli.c>';
			$htaccess_lines[] = 'AddOutputFilterByType BROTLI_COMPRESS text/html text/plain text/xml text/css text/javascript application/javascript application/x-javascript application/json application/xml application/rss+xml application/atom+xml image/svg+xml';
			$htaccess_lines[] = '</IfModule>';
			$htaccess_lines[] = '</IfModule>';
		}

		// Start of every name the log file can have: debug-<token>.log, and debug.log before that. In the folder of
		// every site, since the sites of a network share this block and the last one to write it would leave out
		// the logs of the others.
		$htaccess_lines[] = '<IfModule mod_rewrite.c>';
		$htaccess_lines[] = 'RewriteCond %{REQUEST_URI} /wp-cloudflare-super-page-cache/[^/]+/debug';
		$htaccess_lines[] = 'RewriteRule ^(.*)$ - [F]';
		$htaccess_lines[] = '</IfModule>';

		$htaccess_lines[] = '<FilesMatch "wp-cron.php">';
		$htaccess_lines[] = '<IfModule mod_headers.c>';
		$htaccess_lines[] = 'Header set Cache-Control "no-cache, no-store, must-revalidate, max-age=0"';
		$htaccess_lines[] = '</IfModule>';
		$htaccess_lines[] = '</FilesMatch>';

		file_put_contents( Helpers::get_plugin_content_dir() . '/nginx.conf', implode( "\n", self::get_nginx_rules() ) );

		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		if ( function_exists( 'insert_with_markers' ) && ! insert_with_markers( $htaccess_path, 'WP Cloudflare Super Page Cache', $htaccess_lines ) ) {
			// translators: %s is the path to the .htaccess file
			$error_msg = sprintf( __( 'The .htaccess file (%s) could not be edited. Check if the file has write permissions.', 'wp-cloudflare-page-cache' ), $htaccess_path );
			return false;
		}

		return true;
	}

	public static function reset(): void {
		if ( function_exists( 'insert_with_markers' ) ) {
			insert_with_markers( self::htaccess_path(), 'WP Cloudflare Super Page Cache', [] );
		}
	}

	/**
	 * @return array<int, string>
	 */
	public static function get_nginx_rules(): array {
		$settings    = Settings_Store::get_instance();
		$nginx_lines = [];

		if ( $settings->get( Constants::SETTING_BYPASS_SITEMAP, 0 ) > 0 ) {
			$nginx_lines[] = 'location ~* \.(xml|xsl)$ { add_header Cache-Control "no-cache, no-store, must-revalidate, max-age=0"; expires -1; }';
		}

		if ( $settings->get( Constants::SETTING_BYPASS_ROBOTS_TXT, 0 ) > 0 ) {
			$nginx_lines[] = 'location /robots.txt { add_header Cache-Control "no-cache, no-store, must-revalidate, max-age=0"; expires -1; }';
		}

		if ( $settings->get( Constants::SETTING_BROWSER_CACHE_STATIC_ASSETS, 1 ) > 0 ) {
			$nginx_lines[] = 'location ~* \.(css|js|pdf)$ { add_header Cache-Control "public, must-revalidate, proxy-revalidate, immutable, max-age=2592000, stale-while-revalidate=86400, stale-if-error=604800"; expires 30d; }';
			$nginx_lines[] = 'location ~* \.(jpg|jpeg|png|gif|ico|eot|swf|svg|webp|avif|ttf|otf|woff|woff2|ogg|mp4|mpeg|avi|mkv|webm|mp3)$ { add_header Cache-Control "public, must-revalidate, proxy-revalidate, immutable, max-age=31536000, stale-while-revalidate=86400, stale-if-error=604800"; expires 365d; }';

			if ( $settings->get( Constants::SETTING_BYPASS_SITEMAP, 0 ) == 0 ) {
				$nginx_lines[] = 'location ~* \.(xml|xsl)$ { add_header Cache-Control "no-cache, no-store, must-revalidate, max-age=0"; expires -1; }';
			}
		}

		$nginx_lines[] = 'location /wp-cron.php { add_header Cache-Control "no-cache, no-store, must-revalidate, max-age=0"; expires -1; }';
		// Every name the log file can have: debug-<token>.log, and debug.log before that.
		$nginx_lines[] = sprintf( 'location ~ ^%s/debug[^/]*\.log$ { access_log off; deny all; }', preg_quote( Helpers::get_plugin_content_dir_url() ) );

		return $nginx_lines;
	}

	/**
	 * Apache 2.2 lacks authz_core and Header expressions; LiteSpeed supports its own module guard.
	 *
	 * @param list<string> $rules        Expression-based rules for Apache 2.4 and LiteSpeed.
	 * @param list<string> $legacy_rules Rules for Apache 2.2, including installations without mod_version.
	 * @return list<string>
	 */
	private static function get_conditional_header_rules( array $rules, array $legacy_rules = [] ): array {
		return array_merge(
			[ '<IfModule mod_authz_core.c>' ],
			$rules,
			[ '</IfModule>', '<IfModule !mod_authz_core.c>', '<IfModule LiteSpeed>' ],
			$rules,
			[ '</IfModule>', '<IfModule !LiteSpeed>' ],
			$legacy_rules,
			[ '</IfModule>', '</IfModule>' ]
		);
	}

	private static function htaccess_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		return get_home_path() . '.htaccess';
	}
}
