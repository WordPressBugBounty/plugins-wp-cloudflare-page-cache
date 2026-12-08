<?php

namespace SPC\Services;

use SPC\Utils\Helpers;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Reads the disk cache metrics and the Cloudflare analytics totals as plain numbers.
 */
class Cache_Stats {
	private const WALK_CACHE_KEY = 'spc_ability_cache_walk';
	private const WALK_CACHE_TTL = 60;

	/**
	 * @return array{disk_cache: array<string, mixed>, cloudflare: array<string, mixed>}
	 */
	public function get(): array {
		return [
			'disk_cache' => $this->disk_cache(),
			'cloudflare' => $this->cloudflare(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function disk_cache(): array {
		$config = $this->metrics_config();
		$stats  = [
			'available'    => (bool) $config['enabled'],
			'hits'         => null,
			'misses'       => null,
			'hit_ratio'    => null,
			'files'        => null,
			'size_bytes'   => null,
			'window_hours' => max( 1, (int) $config['window'] ),
			'sampled'      => (int) $config['sampling'] < 100,
		];

		$hit_miss = $stats['available'] ? Metrics::get( Metrics::HITMISS ) : null;
		$walk     = $this->walk_totals();

		$stats['hits']       = $this->to_int( is_array( $hit_miss ) ? ( $hit_miss['hits'] ?? null ) : null );
		$stats['misses']     = $this->to_int( is_array( $hit_miss ) ? ( $hit_miss['misses'] ?? null ) : null );
		$stats['files']      = $walk['files'];
		$stats['size_bytes'] = $walk['size_bytes'];

		if ( null !== $stats['hits'] && null !== $stats['misses'] && $stats['hits'] + $stats['misses'] > 0 ) {
			$stats['hit_ratio'] = round( $stats['hits'] / ( $stats['hits'] + $stats['misses'] ) * 100, 1 );
		}

		return $stats;
	}

	/**
	 * @return array{files: int|null, size_bytes: int|null}
	 */
	private function walk_totals(): array {
		$directory = $this->cache_directory();
		$source    = md5( home_url() . '|' . $directory );
		$cached    = get_transient( self::WALK_CACHE_KEY );

		if (
			is_array( $cached )
			&& array_key_exists( 'files', $cached )
			&& array_key_exists( 'size_bytes', $cached )
			&& isset( $cached['source'] )
			&& $source === $cached['source']
		) {
			return [
				'files'      => $this->to_int( $cached['files'] ),
				'size_bytes' => $this->to_int( $cached['size_bytes'] ),
			];
		}

		$readable = $this->is_tree_readable( $directory );

		if ( ! $readable && is_dir( $directory ) ) {
			$walk = [
				'files'      => null,
				'size_bytes' => null,
			];

			set_transient( self::WALK_CACHE_KEY, $walk + [ 'source' => $source ], self::WALK_CACHE_TTL );

			return $walk;
		}

		$files = Metrics::get( Metrics::FILES );
		$size  = Metrics::get( Metrics::SIZE );
		$raw   = [
			'files'      => is_array( $files ) ? ( $files['html_files'] ?? null ) : null,
			'size_bytes' => is_array( $size ) ? ( $size['size'] ?? null ) : null,
		];
		$walk  = [];

		foreach ( $raw as $key => $value ) {
			if ( 'n/a' === $value ) {
				$walk[ $key ] = $readable ? 0 : null;
				continue;
			}

			$walk[ $key ] = $this->to_int( $value );
		}

		set_transient( self::WALK_CACHE_KEY, $walk + [ 'source' => $source ], self::WALK_CACHE_TTL );

		return $walk;
	}

	private function is_tree_readable( string $root ): bool {
		$check_exec = '\\' !== DIRECTORY_SEPARATOR;

		if ( ! is_dir( $root ) || ! is_readable( $root ) || ( $check_exec && ! is_executable( $root ) ) ) {
			return false;
		}

		try {
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS ),
				\RecursiveIteratorIterator::SELF_FIRST,
				\RecursiveIteratorIterator::CATCH_GET_CHILD
			);

			foreach ( $entries as $entry ) {
				if ( $entry->isDir() && ( ! $entry->isReadable() || ( $check_exec && ! $entry->isExecutable() ) ) ) {
					return false;
				}
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return true;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function cloudflare(): array {
		$stats = [
			'available'    => false,
			'requests'     => null,
			'bytes'        => null,
			'cached_bytes' => null,
			'cached_ratio' => null,
			'window_hours' => 24,
		];

		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return $stats;
		}

		$analytics = $this->fetch_cloudflare_analytics();

		if ( ! is_array( $analytics ) ) {
			return $stats;
		}

		$stats['available']    = true;
		$stats['requests']     = $this->to_int( $analytics['requests'] ?? null );
		$stats['bytes']        = $this->to_int( $analytics['bytes'] ?? null );
		$stats['cached_bytes'] = $this->to_int( $analytics['cachedBytes'] ?? null );

		if ( $stats['bytes'] && null !== $stats['cached_bytes'] ) {
			$stats['cached_ratio'] = round( $stats['cached_bytes'] / $stats['bytes'] * 100, 1 );
		}

		return $stats;
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	protected function fetch_cloudflare_analytics() {
		return ( new Cloudflare_Client() )->get_analytics();
	}

	protected function cache_directory(): string {
		return Helpers::get_plugin_content_dir();
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function metrics_config(): array {
		return Metrics::get_config();
	}

	/**
	 * @param mixed $value Raw metric value, possibly the string 'n/a'.
	 */
	private function to_int( $value ): ?int {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		$float = (float) $value;

		return is_finite( $float ) && $float >= 0 && $float < PHP_INT_MAX ? (int) $value : null;
	}
}
