<?php

// if uninstall.php is not called by WordPress, die

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	die;
}

global $wpdb;

delete_option( 'swcfpc_config' );
delete_option( 'swcfpc_version' );
delete_option( 'swcfpc_previous_version' );
delete_option( 'swcfpc_preloader_lock' );
delete_option( 'swcfpc_purge_cache_lock' );
delete_option( 'swcfpc_purge_queue_pending' );
delete_option( 'swcfpc_purge_queue_deactivating' );
delete_option( 'swcfpc_fc_ttl_registry' );
delete_option( 'swcfpc_fc_ttl_registry_lock' );
delete_option( 'swcfpc_config_lock' );
delete_option( 'swcfpc_advanced_cache_write_failed' );
delete_option( 'cf_rule_update_failed' );
delete_option( 'swcfpc_log_file_token' );
delete_option( 'swcfpc_edd_order_purge_time' );

$parts = parse_url( home_url() );

foreach ( glob( WP_CONTENT_DIR . "/wp-cloudflare-super-page-cache/{$parts['host']}/debug*.log" ) ?: [] as $log_file ) {
	@unlink( $log_file );
}

if ( defined( 'SWCFPC_ADVANCED_CACHE' ) ) {
	@unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
}

$config_file_path = ABSPATH . 'wp-config.php';
if ( is_file( dirname( ABSPATH ) . '/wp-config.php' ) ) {
    $config_file_path = dirname( ABSPATH ) . '/wp-config.php';
}

$plugin_storage_main_path = WP_CONTENT_DIR . '/wp-cloudflare-super-page-cache/';

if ( file_exists( $config_file_path ) && is_writable( $config_file_path ) ) {

	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	global $wp_filesystem;

	// Get content of the config file.
	$config_contents = $wp_filesystem->get_contents( $config_file_path );
	if( $config_contents === false ) {
		error_log( 'WP Cloudflare Super Page Cache Uninstall: Unable to read wp-config.php' );
	} else if( empty( $config_contents ) ) {
		error_log( 'WP Cloudflare Super Page Cache Uninstall: wp-config.php is empty' );
	} else {
		$config_file = preg_split( '/\r\n|\r|\n/', $config_contents );

		if ( false === $config_file ) {
			error_log( 'WP Cloudflare Super Page Cache Uninstall: Unable to parse wp-config.php' );
		} else {
			$config_file_count = count( $config_file );

			// Get WP_CACHE constant define to remove
			$constant = "define('WP_CACHE', false); // Added by WP Cloudflare Super Page Cache";

			// Lets find out if the constant WP_CACHE is defined by our plugin
			$is_wp_cache_exist = false;

			for ( $i = 0; $i < $config_file_count; ++$i ) {

				if ( ! preg_match( '/^define\(\s*\'([A-Z_]+)\',(.*)\)/', $config_file[ $i ], $match ) ) {
					continue;
				}

				if ( 'WP_CACHE' === $match[1] && strpos( $config_file[ $i ], 'Added by WP Cloudflare Super Page Cache' ) !== false ) {
					$is_wp_cache_exist = true;
					break;
				}
			}

			// Only modify if our WP_CACHE define exists
			if ( $is_wp_cache_exist ) {
				$new_config_contents = preg_replace( '/(*ANYCRLF)^\s*define\(\s*\'WP_CACHE\'\s*,\s*([^\s\)]*)\s*\).+Added by WP Cloudflare Super Page Cache.*/m', '', $config_contents );

				// Check if preg_replace succeeded
				if ( $new_config_contents === null ) {
					error_log( 'WP Cloudflare Super Page Cache Uninstall: preg_replace failed with error: ' . preg_last_error() );
				} else {
					$wp_filesystem->put_contents( $config_file_path, $new_config_contents, FS_CHMOD_FILE );
				}
			}
		}
	}

}

if ( ! class_exists( \SPC\Utils\Helpers::class ) ) {
	require_once __DIR__ . '/src/Utils/Helpers.php';
}
\SPC\Utils\Helpers::clear_scheduled_hook( 'swcfpc_cache_purge_cron' );

foreach ( swcfpc_uninstall_get_all_site_directories() as $plugin_storage_path ) {
	if ( file_exists( $plugin_storage_path ) ) {
		delete_directory_recursive( $plugin_storage_path );
	}
}

$multisite_paths_manifest = $plugin_storage_main_path . 'multisite-paths.json';

if ( file_exists( $multisite_paths_manifest ) ) {
	@unlink( $multisite_paths_manifest );
}

if ( file_exists( $plugin_storage_main_path ) && is_directory_empty( $plugin_storage_main_path ) ) {
	rmdir( $plugin_storage_main_path );
}

/**
 * Resolve a single site's on-disk content directories from its home URL: the
 * current one and, for a path-based subsite, the one its path was folded into
 * before paths were escaped, which another subsite may share.
 *
 * The current name is built here as SPC\Utils\Helpers::get_subsite_directory_suffix()
 * builds it, since the active edition may have loaded an older Helpers class.
 *
 * @param string $home_url
 *
 * @return list<string>
 */
function swcfpc_uninstall_get_site_directories( string $home_url ): array {
	$parts = parse_url( $home_url );
	$host  = ! empty( $parts['host'] ) ? $parts['host'] : '';
	$root  = WP_CONTENT_DIR . '/wp-cloudflare-super-page-cache/';
	$path  = ( is_multisite() && ! is_subdomain_install() && isset( $parts['path'] ) ) ? trim( $parts['path'], '/' ) : '';

	if ( '' === $path ) {
		return [ $root . $host ];
	}

	$escaped = preg_replace_callback(
		'/[^A-Za-z0-9_-]/',
		static function ( array $matches ): string {
			return '.' . bin2hex( $matches[0] );
		},
		$path
	);

	return [
		$root . $host . '_' . $escaped,
		$root . $host . '_' . preg_replace( '/[^A-Za-z0-9_-]+/', '-', $path ),
	];
}

/**
 * Resolve every site's content directories on the network (just the current
 * site's on non-multisite installs), so uninstall doesn't orphan subsites'
 * directories on multisite subdirectory installs.
 *
 * @return list<string>
 */
function swcfpc_uninstall_get_all_site_directories(): array {
	$directories = swcfpc_uninstall_get_site_directories( home_url() );

	if ( ! is_multisite() ) {
		return $directories;
	}

	$site_ids = get_sites(
		[
			'fields' => 'ids',
			'number' => 0,
		]
	);

	foreach ( $site_ids as $site_id ) {
		switch_to_blog( $site_id );
		$directories = array_merge( $directories, swcfpc_uninstall_get_site_directories( home_url() ) );
		restore_current_blog();
	}

	return array_values( array_unique( $directories ) );
}

function delete_directory_recursive( $dir ) {
	if ( ! class_exists( 'RecursiveDirectoryIterator' ) || ! class_exists( 'RecursiveIteratorIterator' ) ) {
		return false;
	}

	try {
		$it    = new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS );
		$files = new RecursiveIteratorIterator( $it, RecursiveIteratorIterator::CHILD_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD );

		foreach ( $files as $file ) {

			if ( $file->isDir() ) {
				@rmdir( $file->getRealPath() );
			} else {
				@unlink( $file->getRealPath() );
			}
		}

		@rmdir( $dir );
	} catch ( UnexpectedValueException $e ) {
		// Unreadable or already removed; the result below reports what is left.
	}

	return ! file_exists( $dir );

}


function is_directory_empty( $dir ) { 
	$handle = @opendir( $dir );

	if ( false === $handle ) {
		return false;
	}

	while ( false !== ( $entry = readdir( $handle ) ) ) {
		if ( $entry != '.' && $entry != '..' ) {
			closedir( $handle );
			return false;
		}
	}

	closedir( $handle );

	return true;

}
global $wpdb;
$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'spc_assets_rules`' );