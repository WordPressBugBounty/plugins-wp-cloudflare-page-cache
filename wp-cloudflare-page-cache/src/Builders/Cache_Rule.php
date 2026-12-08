<?php

namespace SPC\Builders;

use SPC\Constants;
use SPC\Services\Settings_Store;
use SPC\Utils\Helpers;
use SW_CLOUDFLARE_PAGECACHE;

/**
 * Cache Rule Builder.
 *
 * @see https://gist.github.com/isaumya/af10e4855ac83156cc210b7148135fa2
 */
class Cache_Rule {
	/**
	 * A cookie name pattern made only of tokens the reduction reads as PCRE does: literals, escaped
	 * punctuation, `\d`, `\s`, `\w` and their negations, plain groups, and classes that neither open
	 * with `]` nor hold `[`.
	 */
	private const REDUCIBLE_COOKIE_PATTERN = '/^(?:\\\\[^a-zA-Z0-9]|\\\\[dDsSwW]|\[(?!\^?\])(?:\\\\[^a-zA-Z0-9]|\\\\[dDsSwW]|[^\\\\\[\]])*\]|\((?![?*])|[^\\\\\[(])*$/';

	/**
	 * @var array $rule_parts Rule parts.
	 */
	private $rule_parts = [];

	/**
	 * @var Settings_Store $settings_store Settings store instance.
	 */
	private $settings_store;

	public function __construct() {
		$this->settings_store = Settings_Store::get_instance();
	}

	public function exclude_cookies() {
		$excluded = $this->settings_store->get( Constants::SETTING_EXCLUDED_COOKIES, [] );

		if ( ! is_array( $excluded ) ) {
			return $this;
		}

		foreach ( $excluded as $cookie ) {
			$this->rule_parts = array_merge( $this->rule_parts, self::cookie_name_conditions( (string) $cookie ) );
		}

		return $this;
	}

	/**
	 * Conditions excluding every request with a cookie whose name matches the pattern, as the disk
	 * cache does with `preg_grep()` on cookie names. They may exclude more requests, never fewer.
	 *
	 * In the Cookie header a name starts the header or follows `;`, which no value may contain, so a
	 * `^` literal is matched as a name start. Each top-level alternative is reduced to the literal
	 * start every match holds; with none, or with any token outside `REDUCIBLE_COOKIE_PATTERN`, any
	 * request with a cookie is excluded. Unanchored text can also match inside a value. Groups are
	 * never negated, because rule ownership reads `not (` as a hand-edited rule.
	 *
	 * @param string $pattern Cookie name pattern.
	 *
	 * @return list<string>
	 */
	private static function cookie_name_conditions( string $pattern ): array {
		$conditions   = [];
		$alternatives = ! preg_match( self::REDUCIBLE_COOKIE_PATTERN, $pattern ) ? [ '' ] : self::split_regex_alternatives( $pattern );

		foreach ( $alternatives as $alternative ) {
			$alternative_conditions = self::cookie_alternative_conditions( $alternative );

			if ( null === $alternative_conditions ) {
				return [ 'http.cookie eq ""' ];
			}

			$conditions = array_merge( $conditions, $alternative_conditions );
		}

		return $conditions;
	}

	/**
	 * Conditions for one alternative of a cookie name pattern.
	 *
	 * @param string $alternative Alternative without `|`.
	 *
	 * @return list<string>|null Null when no literal is common to every match.
	 */
	private static function cookie_alternative_conditions( string $alternative ): ?array {
		$starts = 0 === strpos( $alternative, '^' );

		$name = self::required_regex_prefix( $starts ? substr( $alternative, 1 ) : $alternative );

		if ( '' === $name ) {
			return null;
		}

		if ( ! $starts ) {
			return [ sprintf( 'not http.cookie contains %s', self::quote( $name ) ) ];
		}

		return [
			sprintf( 'not starts_with(http.cookie, %s)', self::quote( $name ) ),
			sprintf( 'not http.cookie contains %s', self::quote( '; ' . $name ) ),
			sprintf( 'not http.cookie contains %s', self::quote( ';' . $name ) ),
		];
	}

	/**
	 * Split a regex at its top-level `|`, outside groups and character classes.
	 *
	 * @param string $regex Regex without delimiters.
	 *
	 * @return list<string>
	 */
	private static function split_regex_alternatives( string $regex ): array {
		$alternatives = [];
		$start        = 0;
		$depth        = 0;
		$in_class     = false;

		for ( $i = 0, $length = strlen( $regex ); $i < $length; $i++ ) {
			$char = $regex[ $i ];

			if ( '\\' === $char ) {
				++$i;
				continue;
			}

			if ( $in_class ) {
				$in_class = ']' !== $char;
				continue;
			}

			$in_class = '[' === $char;
			$depth   += (int) ( '(' === $char ) - (int) ( ')' === $char && $depth > 0 );

			if ( '|' === $char && 0 === $depth ) {
				$alternatives[] = substr( $regex, $start, $i - $start );
				$start          = $i + 1;
			}
		}

		$alternatives[] = substr( $regex, $start );

		return $alternatives;
	}

	/**
	 * Read the literal every match of a regex starts with. A character a quantifier makes optional
	 * (`?`, `*`, `{0,`) is left out.
	 *
	 * @param string $regex Regex alternative without `^` and `|`.
	 *
	 * @return string
	 */
	private static function required_regex_prefix( string $regex ): string {
		$literal = '';
		$i       = 0;
		$length  = strlen( $regex );

		while ( $i < $length ) {
			$atom = self::regex_literal_atom( substr( $regex, $i, 2 ) );

			if ( null === $atom ) {
				break;
			}

			$quantifier = substr( $regex, $i + strlen( $atom[1] ), 3 );

			if ( (bool) preg_match( '/^(?:[?*]|\{(?![1-9]))/', $quantifier ) ) {
				break;
			}

			$literal .= $atom[0];
			$i       += strlen( $atom[1] );

			if ( '' !== $quantifier && false !== strpos( '+{', $quantifier[0] ) ) {
				break;
			}
		}

		return $literal;
	}

	/**
	 * Read the literal character at the start of a regex fragment.
	 *
	 * @param string $fragment Next one or two characters of the regex.
	 *
	 * @return array{0: string, 1: string}|null The character and the text it is written as, or null
	 *                                          when the fragment starts with anything else.
	 */
	private static function regex_literal_atom( string $fragment ): ?array {
		$char = $fragment[0];

		if ( '\\' === $char ) {
			$escaped = (string) substr( $fragment, 1 );

			return '' !== $escaped && ! ctype_alnum( $escaped ) ? [ $escaped, $fragment ] : null;
		}

		return false === strpos( '.[]()*+?{}|^$', $char ) ? [ $char, $char ] : null;
	}

	/**
	 * Exclude paths from cache.
	 *
	 * Excluded URIs match the whole request URI, as `Helpers::wildcard_match()` does for the disk cache,
	 * below the home path when the site has one.
	 *
	 * @return $this
	 */
	public function exclude_paths() {
		$excluded_paths = $this->settings_store->get( Constants::SETTING_EXCLUDED_URLS, [] );

		if ( ! is_array( $excluded_paths ) ) {
			return $this;
		}

		$home_path = self::get_home_path();

		foreach ( $excluded_paths as $path ) {
			$this->rule_parts[] = sprintf( 'not http.request.uri wildcard %s', self::quote( self::to_wildcard( self::below_home_path( (string) $path, $home_path ) ) ) );
		}

		foreach ( [ '/wp-admin', '/wp-login' ] as $path ) {
			$this->rule_parts[] = sprintf( 'not http.request.uri contains %s', self::quote( $path ) );
		}

		return $this;
	}

	/**
	 * Put an excluded URI below the home path, since the rule only covers requests below it. Patterns
	 * that start with `*`, or with the home path already, are kept.
	 *
	 * @param string $path      Excluded URI.
	 * @param string $home_path Home URL path without a trailing slash, or ''.
	 *
	 * @return string
	 */
	private static function below_home_path( string $path, string $home_path ): string {
		if ( '' === $home_path || 0 !== strpos( $path, '/' ) ) {
			return $path;
		}

		if ( 0 === stripos( $path, $home_path ) && in_array( substr( $path, strlen( $home_path ), 1 ), [ '', '/', '*', '?' ], true ) ) {
			return $path;
		}

		return $home_path . $path;
	}

	/**
	 * Write an excluded URI as a Cloudflare wildcard pattern, where `**` is invalid and `\` escapes.
	 *
	 * @param string $path Excluded URI, with `*` as wildcard.
	 *
	 * @return string
	 */
	private static function to_wildcard( string $path ): string {
		return (string) preg_replace( '/\*{2,}/', '*', str_replace( '\\', '\\\\', $path ) );
	}

	public function exclude_static_content() {
		if ( (bool) $this->settings_store->get( Constants::SETTING_BYPASS_SITEMAP, 1 ) ) {
			$this->rule_parts[] = 'not http.request.uri.path contains ".xml"';
			$this->rule_parts[] = 'not http.request.uri.path contains ".xsl"';
		}

		if ( (bool) $this->settings_store->get( Constants::SETTING_BYPASS_ROBOTS_TXT, 1 ) ) {
			$this->rule_parts[] = 'not http.request.uri.path contains "robots.txt"';
		}

		return $this;
	}

	/**
	 * Build cache rule expression.
	 *
	 * @return string Cache rule expression.
	 */
	public function build() {
		array_unshift( $this->rule_parts, self::get_host_wildcard() );

		$expression = implode( ' and ', $this->rule_parts );

		$expression = str_replace( [ "\n", "\r", "\t" ], '', $expression ); // Remove new lines, tabs
		$expression = preg_replace( '/\s+/', ' ', $expression ); // Remove multiple spaces

		return '(' . trim( $expression ) . ')';
	}

	/**
	 * Get the host wildcard prefix, plus a subdirectory path condition when the
	 * site's home URL includes a path (e.g. multisite subdirectory installs).
	 *
	 * @return string
	 */
	public static function get_host_wildcard(): string {
		$home_url = Helpers::home_url();
		$parts    = parse_url( $home_url );
		$host     = ! empty( $parts['host'] ) ? $parts['host'] : preg_replace( '#^(https?://)?#', '', $home_url );

		$condition = sprintf( 'http.host wildcard "%s*"', $host );

		$path = self::get_home_path();

		if ( '' !== $path ) {
			$condition .= sprintf(
				' and (http.request.uri.path eq "%1$s" or starts_with(http.request.uri.path, "%1$s/"))',
				$path
			);
		}

		return $condition;
	}

	/**
	 * Get the path of the home URL without a trailing slash, or '' when it has none.
	 *
	 * @return string
	 */
	private static function get_home_path(): string {
		$parts = parse_url( Helpers::home_url() );

		return ! empty( $parts['host'] ) && isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
	}

	/**
	 * Write a value as a quoted string of the Cloudflare Rules language, which needs `"` and `\` escaped.
	 * Without that, a value could end its string and add conditions to the expression.
	 *
	 * @param string $value Value to compare a field with.
	 *
	 * @return string
	 */
	private static function quote( string $value ): string {
		return '"' . addcslashes( $value, '"\\' ) . '"';
	}
}
