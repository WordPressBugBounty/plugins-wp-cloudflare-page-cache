<?php

namespace SPC\Services;

use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Reads the most recent entries of the plugin log as plain data.
 */
class Log_Reader {
	public const MAX_LIMIT     = 50;
	public const DEFAULT_LIMIT = 20;

	protected const LINES_TO_READ = 500;
	protected const TAIL_BYTES    = 262144;

	/**
	 * @param int    $limit  How many entries to return, 1 to MAX_LIMIT.
	 * @param string $search Plain, case-insensitive text to find in the identifier or the message.
	 *
	 * @return array{entries: list<array{seconds_ago: int, identifier: string, message: string}>, truncated: bool}
	 */
	public function read( int $limit = self::DEFAULT_LIMIT, string $search = '' ): array {
		$limit   = max( 1, min( self::MAX_LIMIT, $limit ) );
		$now     = time();
		$entries = [];
		$lines   = preg_split( '/\r\n|\n|\r/', $this->read_lines() );

		foreach ( array_reverse( false === $lines ? [] : $lines ) as $line ) {
			if ( ! preg_match( '/^\[([^\]]*)\]\s+\[([^\]]*)\]\s+(.*)$/', $line, $matches ) ) {
				continue;
			}

			$written_at = strtotime( $matches[1] . ' UTC' );

			if ( false === $written_at ) {
				continue;
			}

			$identifier = $this->redact( $matches[2] );
			$message    = $this->redact( $this->mask_visitor_text( $matches[2], trim( $matches[3] ) ) );

			if ( '' !== $search && false === stripos( $this->searchable( $identifier ), $search ) && false === stripos( $this->searchable( $message ), $search ) ) {
				continue;
			}

			$entries[] = [
				'seconds_ago' => max( 0, $now - $written_at ),
				'identifier'  => $identifier,
				'message'     => $message,
			];
		}

		return [
			'entries'   => array_slice( $entries, 0, $limit ),
			'truncated' => count( $entries ) > $limit,
		];
	}

	protected function log_path(): string {
		return Logger::file_path();
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	protected function server_paths(): array {
		return [
			'[wp-content]' => [ WP_CONTENT_DIR, wp_normalize_path( WP_CONTENT_DIR ) ],
			'[site]'       => [ ABSPATH, wp_normalize_path( ABSPATH ) ],
		];
	}

	protected function read_lines(): string {
		$path = $this->log_path();

		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}

		$size = filesize( $path );

		if ( false === $size ) {
			return '';
		}

		$offset = max( 0, $size - self::TAIL_BYTES );
		$start  = max( 0, $offset - 1 );
		$tail   = file_get_contents( $path, false, null, $start, self::TAIL_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( ! is_string( $tail ) ) {
			return '';
		}

		$lines = preg_split( '/\r\n|\n|\r/', $tail );
		$lines = false === $lines ? [] : $lines;

		if ( $offset > 0 ) {
			array_shift( $lines );
		}

		return implode( "\n", array_slice( $lines, -self::LINES_TO_READ ) );
	}

	/**
	 * Replaces the visitor-written URL in html_cache entries with a placeholder.
	 */
	private function mask_visitor_text( string $identifier, string $message ): string {
		if ( 0 !== strpos( $identifier, 'html_cache::' ) ) {
			return $message;
		}

		$host_tail  = ' cannot be cached because the host does not match with the one of home_url() function (';
		$query_tail = ' cannot be cached because the URL has no query param but has the question mark at the end of the URL without actually having any query params. It makes no sense to cache this page as the proper version of the URL will be considered for caching.';
		$rules      = [];

		foreach ( [ ' cannot be cached because it returns 404.', ' cannot be cached due to caching rules.' ] as $tail ) {
			$rules[] = [
				'/^The URL .*' . preg_quote( $tail, '/' ) . '$/',
				static function () use ( $tail ): string {
					return 'The URL [url]' . $tail;
				},
			];
		}

		$rules[] = [
			'/^The URL .*' . preg_quote( $host_tail, '/' ) . '([^()\s]*)\)\.$/',
			static function ( array $found ) use ( $host_tail ): string {
				return 'The URL [url]' . $host_tail . $found[1] . ').';
			},
		];
		$rules[] = [
			'/^This URL .*' . preg_quote( $query_tail, '/' ) . '$/',
			static function () use ( $query_tail ): string {
				return 'This URL [url]' . $query_tail;
			},
		];
		$rules[] = [
			'/^Created the file (.*?) for the URL .*$/',
			static function ( array $found ): string {
				return 'Created the file ' . $found[1] . ' for the URL [url]';
			},
		];

		// A regex error must never fall through to a later rule or return the text.
		foreach ( $rules as [ $pattern, $build ] ) {
			$result = $this->match_pattern( $pattern, $message, $found );

			if ( false === $result ) {
				return '';
			}

			if ( 1 === $result ) {
				return $build( $found );
			}
		}

		$result = $this->match_pattern( '~https?://~i', $message, $found, PREG_OFFSET_CAPTURE );

		if ( false === $result ) {
			return '';
		}

		return 1 === $result ? substr( $message, 0, $found[0][1] ) . '[url]' : $message;
	}

	/**
	 * @param array<int|string, mixed>|null $found Receives the matches.
	 * @param 0|256|512|768                 $flags PREG_* flags.
	 *
	 * @return int|false
	 */
	protected function match_pattern( string $pattern, string $subject, ?array &$found = null, int $flags = 0 ) {
		return preg_match( $pattern, $subject, $found, $flags );
	}

	/**
	 * One or more characters of a query run. The run ends at whitespace, a JSON string end, or a comma before whitespace.
	 */
	private static function query_run( string $also_excluded = '' ): string {
		return '(?:[^\s"\\\\,' . $also_excluded . ']++|\\\\\S|"(?![,\]}\s]|\z)|,(?!\s|\z))++';
	}

	/**
	 * Hides query strings, server paths and token-like path segments, in that order.
	 */
	private function redact( string $text ): string {
		// On a PCRE limit error, fall back to the simpler rule that hides up to the next whitespace.
		$text = (string) ( preg_replace( '/\?' . self::query_run() . '/', '?[redacted]', $text ) ?? preg_replace( '/\?\S+/', '?[redacted]', $text ) );
		$text = (string) ( preg_replace( '/(&' . self::query_run( '=&#' ) . '=)' . self::query_run( '&#' ) . '/', '$1[redacted]', $text ) ?? preg_replace( '/(&[^=&#\s]+=)[^&#\s]+/', '$1[redacted]', $text ) );

		foreach ( $this->server_paths() as $label => $paths ) {
			foreach ( array_unique( array_filter( array_map( 'untrailingslashit', $paths ) ) ) as $path ) {
				$text = str_replace( $path, $label, $text );
			}
		}

		$text = (string) preg_replace_callback(
			'~(?<=/)[A-Za-z0-9_-]{32,}(?=[/?#"\')\],;:><|}&%\\\\\s]|\.(?![A-Za-z0-9_-])|\z)~',
			function ( array $found ): string {
				return $this->looks_like_token( $found[0] ) ? '[redacted]' : $found[0];
			},
			$text
		);

		return $text;
	}

	private function looks_like_token( string $segment ): bool {
		if ( 1 === preg_match( '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $segment ) ) {
			return true;
		}

		preg_match_all( '/[A-Za-z0-9]{20,}/', $segment, $runs );

		foreach ( $runs[0] as $run ) {
			if ( strlen( $run ) >= 32 || ( 1 === preg_match( '/[A-Za-z]/', $run ) && 1 === preg_match( '/[0-9]/', $run ) ) ) {
				return true;
			}
		}

		return 1 === preg_match( '/[A-Z]/', $segment ) && 1 === preg_match( '/[a-z]/', $segment ) && 1 === preg_match( '/[0-9]/', $segment );
	}

	private function searchable( string $text ): string {
		return (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) );
	}
}
