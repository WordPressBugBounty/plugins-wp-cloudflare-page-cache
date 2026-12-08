<?php

use SPC\Loader;
use SPC\Services\Settings_Store;
use SPC\Utils\Helpers;
use SPC\Utils\Htaccess_Writer;
use SPC\Utils\Logger;

/**
 * Give each path-based subsite the content directory named after its escaped path.
 *
 * Paths that differ only in characters other than letters, digits, `_` and `-`, like `a/b` and `a-b`,
 * shared one directory: the drop-in applied the settings of whichever subsite wrote them last to both, and a
 * full purge emptied the disk cache of both. A subsite whose directory name changes takes the logs, metrics
 * and purge queue of its old directory along, unless another subsite's path spells the old name. The rest is
 * rebuilt in the new directory: the update purges the caches, requests that use the drop-in write its
 * configuration, and fonts are downloaded again. A subsite the drop-in must not serve loses the
 * configuration another subsite may have written to its directory.
 */
return new class extends \ThemeisleSDK\Modules\Abstract_Migration {
	/**
	 * Entries of the old directory that are kept.
	 */
	private const KEPT_ENTRIES = [ 'metrics', 'purge_cache_queue' ];

	public function up(): void {
		if ( ! is_multisite() || is_subdomain_install() ) {
			return;
		}

		$parts = (array) parse_url( home_url() );
		$host  = ! empty( $parts['host'] ) ? $parts['host'] : '';
		$path  = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';

		if ( '' === $host || '' === $path ) {
			return;
		}

		if ( ! Settings_Store::get_instance()->is_advanced_cache_drop_in_required() ) {
			Loader::get()->fallback_cache()->fallback_cache_delete_config();
		}

		$directory     = Helpers::get_plugin_content_dir();
		// The name before paths were escaped: each run of other characters folded into `-`.
		$legacy_suffix = (string) preg_replace( '/[^A-Za-z0-9_-]+/', '-', $path );
		$legacy_dir    = WP_CONTENT_DIR . "/wp-cloudflare-super-page-cache/{$host}_{$legacy_suffix}";

		if ( $legacy_dir === $directory ) {
			return;
		}

		if ( is_dir( $legacy_dir ) && ! $this->is_directory_of_another_site( $host, $legacy_suffix ) ) {
			// A directory that could not be emptied stays, rather than losing what is left in it.
			if ( $this->move_kept_entries( $legacy_dir, $directory ) ) {
				Helpers::delete_directory_recursive( $legacy_dir );
				$message = "Moved the logs, metrics and purge queue of {$legacy_dir} to {$directory}.";
			} else {
				$message = "Could not move all the logs, metrics and purge queue of {$legacy_dir} to {$directory}, so it stays.";
			}

			// Logged after the move, since the line creates the log file in the new directory.
			Logger::log( 'migration::escape_multisite_subdirectory_content_dir_names', $message );
		}

		// The rules name the directory, and the one created for the new name is empty.
		file_put_contents( "{$directory}/nginx.conf", implode( "\n", Htaccess_Writer::get_nginx_rules() ) );
	}

	/**
	 * Whether another subsite is at the path the old directory name spells, so the directory is that subsite's.
	 *
	 * The manifest lists the subsites the plugin has run on, and the sites table the ones it has not run on yet.
	 * Directory names come from the host of the home URL, so a site on any port of the host counts, and so does a
	 * site whose mapped domain is the host.
	 *
	 * @param string $host Host of the current site, without its port.
	 * @param string $path Path the old directory name spells.
	 *
	 * @return bool
	 */
	private function is_directory_of_another_site( string $host, string $path ): bool {
		$manifest_file = Helpers::get_multisite_paths_manifest_file();
		$manifest      = file_exists( $manifest_file ) ? json_decode( (string) file_get_contents( $manifest_file ), true ) : [];

		if ( is_array( $manifest ) && ! empty( $manifest[ $host ] ) && is_array( $manifest[ $host ] ) && in_array( $path, $manifest[ $host ], true ) ) {
			return true;
		}

		$sites = get_sites(
			[
				'path'         => "/{$path}/",
				'site__not_in' => [ get_current_blog_id() ],
				'number'       => 0,
			]
		);

		foreach ( $sites as $site ) {
			if ( wp_parse_url( get_home_url( (int) $site->blog_id ), PHP_URL_HOST ) === $host ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Move the log files and the kept directories of the old directory into the new one.
	 *
	 * @param string $from Old directory.
	 * @param string $to   New directory.
	 *
	 * @return bool Whether every log file and kept directory moved, apart from files the new directory already has.
	 */
	private function move_kept_entries( string $from, string $to ): bool {
		$moved = true;

		foreach ( iterator_to_array( Helpers::read_directory( $from ), false ) as $name ) {
			if ( in_array( $name, self::KEPT_ENTRIES, true ) || 1 === preg_match( '/^debug.*\.log$/', $name ) ) {
				$moved = $this->move_entry( "{$from}/{$name}", "{$to}/{$name}" ) && $moved;
			}
		}

		return $moved;
	}

	/**
	 * Move a file or directory, merging a directory into one the new directory already has.
	 *
	 * The request that runs the migration may have created some of them. A file both have stays as the new
	 * one, written by a newer request. A link in the new directory, or a directory that cannot be merged into
	 * the entry of that name, counts as not moved.
	 *
	 * @param string $source Entry to move.
	 * @param string $target Where it goes.
	 *
	 * @return bool Whether the entry was moved, or is a file the new directory already has.
	 */
	private function move_entry( string $source, string $target ): bool {
		if ( ! file_exists( $target ) && ! is_link( $target ) ) {
			// A failed move is reported through the return value, and the old directory then stays.
			return @rename( $source, $target );
		}

		if ( is_link( $target ) ) {
			return false;
		}

		if ( is_link( $source ) || ! is_dir( $source ) ) {
			return true;
		}

		if ( ! is_dir( $target ) ) {
			return false;
		}

		$moved = true;

		// Listed in full first, since entries are moved while going through them.
		foreach ( iterator_to_array( Helpers::read_directory( $source ), false ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$moved = $this->move_entry( "{$source}/{$name}", "{$target}/{$name}" ) && $moved;
			}
		}

		return $moved;
	}
};
