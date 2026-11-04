<?php

namespace SPC\Services;

class HTML_Minifier {
	/**
	 * Inline tags where inter-tag whitespace may affect rendered text spacing.
	 */
	private const INLINE_TAGS = [
		'a',
		'abbr',
		'acronym',
		'audio',
		'b',
		'bdi',
		'bdo',
		'big',
		'button',
		'canvas',
		'cite',
		'code',
		'data',
		'datalist',
		'del',
		'dfn',
		'em',
		'embed',
		'i',
		'iframe',
		'img',
		'input',
		'ins',
		'kbd',
		'label',
		'map',
		'mark',
		'meter',
		'noscript',
		'object',
		'output',
		'picture',
		'progress',
		'q',
		'ruby',
		's',
		'samp',
		'script',
		'select',
		'slot',
		'small',
		'span',
		'strong',
		'sub',
		'sup',
		'svg',
		'textarea',
		'time',
		'u',
		'var',
		'video',
		'wbr',
	];

	/**
	 * Comments matching these markers should survive minification.
	 */
	private const PRESERVED_COMMENT_MARKERS = [
		'noindex',
		'/noindex',
	];

	/**
	 * Regex fragment matching a protected-block placeholder (see generate_placeholder()).
	 */
	private const PLACEHOLDER_PATTERN = '%%SPC_HTML_MINIFIER_BLOCK_[a-f0-9]+%%';

	/**
	 * Elements whose content is parsed as text, so comment syntax inside them is not a comment.
	 */
	private const RAW_TEXT_TAGS = 'style|textarea|title|xmp';

	/**
	 * Raw-text elements whose content never renders. Only their content is reserved, so the tags keep inline spacing.
	 */
	private const INERT_RAW_TEXT_TAGS = 'iframe|noembed|noframes';

	/**
	 * Tag attributes up to the closing `>`, skipping a `>` inside quoted values.
	 */
	private const TAG_ATTRIBUTES = '(?>=\s*"[^"]*"|=\s*\'[^\']*\'|[^>])*+';

	/**
	 * End of a tag name: HTML whitespace, `/` or `>`. PCRE `\s` also matches a vertical tab, which HTML does not.
	 */
	private const TAG_NAME_END = '(?=[\t\n\f\r />])';

	/**
	 * Script content up to its real closing tag. After `<!--`, a nested `<script` must be closed before
	 * `</script` ends the element, until `-->` leaves that escaped state.
	 */
	private const SCRIPT_CONTENT = '(?:[^<]++|<(?!!--|/script' . self::TAG_NAME_END . '))*+'
		. '(?:<!(?=--)'
		. '(?:[^<-]++|<script' . self::TAG_NAME_END . '(?:[^<-]++|(?!</script' . self::TAG_NAME_END . '|-->).)*+(?:</script' . self::TAG_NAME_END . ')?'
		. '|(?!-->|</script' . self::TAG_NAME_END . ').)*+'
		. '(?:-->)?(?:[^<]++|<(?!!--|/script' . self::TAG_NAME_END . '))*+)*+';

	/**
	 * Markup tokens in document order, so comments are only matched where the HTML parser sees them.
	 *
	 * A comment right after `<` or inside a character reference is kept whole: removing it would join the bytes
	 * into a tag or reference. Raw-text blocks without a closing tag run to the end of the document, as they do in the browser.
	 */
	private const TOKEN_PATTERN = '#(?<kept>(?:<|&[\#a-z0-9]*+)<!--(?:-?>|.*?(?:--!?>|\z)))'
		. '|(?<comment><!--(?:-?>|(?<body>.*?)(?<end>--!?>|\z)))'
		. '|<(?<script>script)' . self::TAG_NAME_END . self::TAG_ATTRIBUTES
		. '(?:>' . self::SCRIPT_CONTENT . '(?:</script' . self::TAG_NAME_END . self::TAG_ATTRIBUTES . '(?:>|\z)|\z)|\z)'
		. '|(?<inert_open><(?<inert>' . self::INERT_RAW_TEXT_TAGS . ')' . self::TAG_NAME_END . self::TAG_ATTRIBUTES . '(?:>|\z))'
		. '(?<inert_content>(?:[^<]++|<(?!/\k<inert>' . self::TAG_NAME_END . '))*+)'
		. '|<(?<raw>' . self::RAW_TEXT_TAGS . ')' . self::TAG_NAME_END . self::TAG_ATTRIBUTES
		. '(?:>(?:[^<]++|<(?!/\k<raw>' . self::TAG_NAME_END . '))*+(?:</\k<raw>' . self::TAG_NAME_END . self::TAG_ATTRIBUTES . '(?:>|\z))?)?'
		. '|<(?<block>pre|code)(?=[\s/>])' . self::TAG_ATTRIBUTES . '>.*?</\k<block>\s*>'
		. '|(?<tag></?[a-z][^\s/>]*' . self::TAG_ATTRIBUTES . '>?)'
		. '|(?<bogus><[!?/][^>]*>?)#is';

	/**
	 * Minify cached HTML conservatively.
	 *
	 * Removes removable comments and indentation-style whitespace between tags,
	 * while preserving raw blocks and meaningful single spaces between inline tags.
	 *
	 * @param string $html HTML content.
	 *
	 * @return string
	 */
	public function minify( string $html ): string {
		if ( $html === '' ) {
			return $html;
		}

		$original_html             = $html;
		$preserved_comment_markers = $this->get_preserved_comment_markers();

		$html = str_replace( [ "\r\n", "\r" ], "\n", $html );

		$protected_blocks = [];
		$reserve          = function ( string $content, string $kind = 'BLOCK' ) use ( &$protected_blocks, $html ): string {
			$placeholder                      = $this->generate_placeholder( $html, $protected_blocks, $kind );
			$protected_blocks[ $placeholder ] = $content;

			return $placeholder;
		};

		$html = preg_replace_callback(
			self::TOKEN_PATTERN,
			function ( array $matches ) use ( $preserved_comment_markers, $reserve ): string {
				return $this->process_token( $matches, $preserved_comment_markers, $reserve );
			},
			$html,
			-1,
			$count,
			PREG_UNMATCHED_AS_NULL
		);

		if ( $html === null ) {
			return $original_html;
		}

		// Remove formatting whitespace between markup tokens, while preserving
		// a single visible space between adjacent inline elements. Uses a lookahead
		// for the right-hand token so chains like `<a>\n<!--c-->\n<b>` collapse on
		// every gap, not just the first.
		$token_alternation = '<!--.*?-->|<\/?[a-z0-9:-]+\b[^>]*>|' . self::PLACEHOLDER_PATTERN;
		$html              = preg_replace_callback(
			'/(' . $token_alternation . ')\s+(?=(' . $token_alternation . '))/is',
			function ( array $matches ): string {
				if ( $this->should_preserve_inter_tag_space( $matches[1], $matches[2] ) ) {
					return $matches[1] . ' ';
				}

				return $matches[1];
			},
			$html
		);

		if ( $html === null ) {
			return $original_html;
		}

		// Trim before restoring so whitespace inside an unclosed block at the end survives.
		$html = trim( $html );

		if ( ! empty( $protected_blocks ) ) {
			$html = strtr( $html, $protected_blocks );
		}

		return $html;
	}

	/**
	 * Minify one markup token, reserving content that later passes must not rewrite.
	 *
	 * @param array<int|string, string|null> $matches TOKEN_PATTERN match; unmatched groups are null.
	 * @param list<string>                   $preserved_comment_markers Lowercase comment bodies to keep.
	 * @param callable(string, 'BLOCK'|'TEXT'=):string $reserve Returns the placeholder for reserved content.
	 *
	 * @return string
	 */
	private function process_token( array $matches, array $preserved_comment_markers, callable $reserve ): string {
		$token = (string) $matches[0];

		// Starts with visible text (`&am`, `<`), so surrounding whitespace must stay.
		if ( $matches['kept'] !== null ) {
			return $reserve( $token, 'TEXT' );
		}

		if ( $matches['comment'] !== null ) {
			$comment = $this->filter_comment( $token, $matches['body'], (string) $matches['end'], $preserved_comment_markers );

			return $comment === '' ? '' : $reserve( $comment );
		}

		if ( $matches['tag'] !== null ) {
			return $this->reserve_markup_in_attribute_values( $matches['tag'], $reserve );
		}

		if ( $matches['inert_open'] !== null ) {
			return $this->reserve_inert_content( $matches['inert_open'], (string) $matches['inert_content'], $reserve );
		}

		if ( $matches['bogus'] !== null ) {
			return $token;
		}

		return $reserve( $token );
	}

	/**
	 * Keep an inert raw-text start tag as markup and reserve its content when it holds markup-like text.
	 *
	 * @param string                                   $start_tag Start tag markup.
	 * @param string                                   $content Element content up to its closing tag.
	 * @param callable(string, 'BLOCK'|'TEXT'=):string $reserve Returns the placeholder for reserved content.
	 *
	 * @return string
	 */
	private function reserve_inert_content( string $start_tag, string $content, callable $reserve ): string {
		$start_tag = $this->reserve_markup_in_attribute_values( $start_tag, $reserve );

		if ( strpos( $content, '<' ) === false ) {
			return $start_tag . $content;
		}

		return $start_tag . $reserve( $content, 'TEXT' );
	}

	/**
	 * Return the comment when it must survive minification, or an empty string to remove it.
	 *
	 * @param string        $comment Full comment markup.
	 * @param string|null   $body Comment body without delimiters; null for an empty `<!-->` comment.
	 * @param string        $end Closing delimiter; empty when the comment is never closed.
	 * @param list<string>  $preserved_comment_markers Lowercase comment bodies to keep.
	 *
	 * @return string
	 */
	private function filter_comment( string $comment, ?string $body, string $end, array $preserved_comment_markers ): string {
		// Unclosed comments run to the end of the document; keep them intact.
		if ( $body !== null && $end === '' ) {
			return $comment;
		}

		$body = trim( (string) $body );

		if (
			in_array( strtolower( $body ), $preserved_comment_markers, true ) ||
			$this->is_conditional_comment( $body ) ||
			$this->is_spc_debug_comment( $body )
		) {
			return $comment;
		}

		return '';
	}

	/**
	 * Reserve quoted attribute values containing `<` so later passes do not read them as markup.
	 *
	 * @param string                                   $tag Tag markup.
	 * @param callable(string, 'BLOCK'|'TEXT'=):string $reserve Returns the placeholder for reserved content.
	 *
	 * @return string
	 */
	private function reserve_markup_in_attribute_values( string $tag, callable $reserve ): string {
		$tag_with_placeholders = preg_replace_callback(
			'#(=\s*)("[^"]*"|\'[^\']*\')#',
			function ( array $matches ) use ( $reserve ): string {
				if ( strpos( $matches[2], '<' ) === false ) {
					return $matches[0];
				}

				return $matches[1] . $reserve( $matches[2] );
			},
			$tag
		);

		return $tag_with_placeholders ?? $tag;
	}

	/**
	 * Determine whether an HTML comment is a conditional comment.
	 *
	 * @param string $body Comment body without delimiters.
	 *
	 * @return bool
	 */
	private function is_conditional_comment( string $body ): bool {
		// Downlevel-revealed openers like `<!--[if !IE]><!-->` parse with body
		// `[if !IE]><!` because the regex's `-->` close consumes the trailing `--`.
		return (bool) preg_match( '/^\[if\s[^\]]+\]>.*<!\[endif\]$/is', $body )
			|| (bool) preg_match( '/^\[if\s[^\]]+\]>(?:<!)?$/i', $body )
			|| (bool) preg_match( '/^<!\[endif\]$/i', $body );
	}

	/**
	 * Determine whether a comment is an SPC fallback-cache debug marker emitted under WP_DEBUG.
	 *
	 * @param string $body Comment body without delimiters.
	 *
	 * @return bool
	 */
	private function is_spc_debug_comment( string $body ): bool {
		return strpos( trim( $body ), 'Page retrieved from Super Page Cache' ) === 0;
	}

	/**
	 * Determine whether a visible space should remain between two markup tokens.
	 *
	 * @param string $left_token Left-side markup token.
	 * @param string $right_token Right-side markup token.
	 *
	 * @return bool
	 */
	private function should_preserve_inter_tag_space( string $left_token, string $right_token ): bool {
		// Placeholders stand in for raw blocks (script/style/pre/code/textarea) — no visible
		// inline text on either side, so adjacent whitespace is purely formatting.
		if ( $this->is_placeholder( $left_token ) || $this->is_placeholder( $right_token ) ) {
			return false;
		}

		$left_tag  = $this->extract_tag_name( $left_token );
		$right_tag = $this->extract_tag_name( $right_token );

		if ( $left_tag === null || $right_tag === null ) {
			return false;
		}

		return in_array( $left_tag, self::INLINE_TAGS, true ) && in_array( $right_tag, self::INLINE_TAGS, true );
	}

	/**
	 * Determine whether a token is a protected-block placeholder.
	 *
	 * @param string $token Markup token.
	 *
	 * @return bool
	 */
	private function is_placeholder( string $token ): bool {
		return (bool) preg_match( '/^' . self::PLACEHOLDER_PATTERN . '$/', $token );
	}

	/**
	 * Extract the lowercase HTML tag name from a tag token.
	 *
	 * @param string $token Markup token.
	 *
	 * @return string|null
	 */
	private function extract_tag_name( string $token ): ?string {
		if ( preg_match( '/^<\/?\s*([a-z0-9:-]+)/i', $token, $matches ) !== 1 ) {
			return null;
		}

		return strtolower( $matches[1] );
	}

	/**
	 * Get preserved comment markers, allowing extensions to add custom markers.
	 *
	 * @return string[]
	 */
	private function get_preserved_comment_markers(): array {
		$markers = apply_filters( 'spc_html_minifier_preserved_comment_markers', self::PRESERVED_COMMENT_MARKERS );

		if ( ! is_array( $markers ) ) {
			return self::PRESERVED_COMMENT_MARKERS;
		}

		$markers = array_filter(
			array_map(
				function ( $marker ) {
					return is_string( $marker ) ? strtolower( trim( $marker ) ) : '';
				},
				$markers
			)
		);

		return array_values( array_unique( $markers ) );
	}

	/**
	 * Generate a collision-safe placeholder for protected blocks.
	 *
	 * @param string $html Source HTML.
	 * @param array<string, string> $protected_blocks Existing placeholders.
	 * @param 'BLOCK'|'TEXT' $kind BLOCK placeholders are markup tokens for whitespace collapsing; TEXT ones read as text.
	 *
	 * @return string
	 */
	private function generate_placeholder( string $html, array $protected_blocks, string $kind ): string {
		do {
			$placeholder = '%%SPC_HTML_MINIFIER_' . $kind . '_' . md5( uniqid( '', true ) ) . '%%';
		} while ( strpos( $html, $placeholder ) !== false || isset( $protected_blocks[ $placeholder ] ) );

		return $placeholder;
	}
}
