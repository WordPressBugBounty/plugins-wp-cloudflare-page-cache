<?php

namespace SPC\Modules;

use SPC\Constants;
use SPC\Services\Bypass_Resolver;
use SPC\Services\HTML_Minifier;
use SPC\Services\Settings_Store;
use SPC\Utils\Helpers;

class HTML_Modifier implements Module_Interface {
	private const DEFAULT_CONFIG = [
		'disable_native_lazyload' => false,
		'lazy_load'               => false,
	];

	private const TAGS_TO_MODIFY = [ 'IMG', 'IFRAME', 'VIDEO' ];

	private static $skipped_images_lazyload = 0;

	/**
	 * Initialize the module.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'swcfpc_normal_fallback_cache_html', [ $this, 'alter_cached_html' ], 10 );
		add_filter( 'swcfpc_curl_fallback_cache_html', [ $this, 'alter_cached_html' ], 10 );
		add_filter( 'swcfpc_normal_fallback_cache_html', [ $this, 'minify_cached_html' ], 20 );
		add_filter( 'swcfpc_curl_fallback_cache_html', [ $this, 'minify_cached_html' ], 20 );
		add_action( 'template_redirect', [ $this, 'start_live_html_buffer' ], PHP_INT_MAX );
	}

	/**
	 * Alter HTML before saving into cache.
	 *
	 * @param string $html HTML content.
	 *
	 * @return string
	 */
	public function alter_cached_html( $html ) {
		$lazy_load       = (int) Settings_Store::get_instance()->get( Constants::SETTING_LAZY_LOADING ) === 1;
		$native_lazyload = (int) Settings_Store::get_instance()->get( Constants::SETTING_NATIVE_LAZY_LOADING ) === 1;

		if ( ! \SPC\Loader::can_process_html() || ( ! $lazy_load && $native_lazyload ) ) {
			return $html;
		}

		return $this->parse_html(
			$html,
			wp_parse_args(
				[
					'lazy_load'               => $lazy_load,
					'disable_native_lazyload' => ! $native_lazyload,
				],
				self::DEFAULT_CONFIG
			)
		);
	}

	/**
	 * Minify cached HTML. Runs after other HTML modifiers (e.g. Pro's preload-link
	 * injection) so the persisted body matches the live minified output.
	 *
	 * @param string $html HTML content.
	 *
	 * @return string
	 */
	public function minify_cached_html( $html ) {
		if ( (int) Settings_Store::get_instance()->get( Constants::SETTING_MINIFY_HTML ) !== 1 ) {
			return $html;
		}

		return ( new HTML_Minifier() )->minify( $html );
	}

	/**
	 * Start output buffering for live cacheable HTML responses so Cloudflare receives
	 * the minified body on first render, not only the fallback-cache copy.
	 *
	 * @return void
	 */
	public function start_live_html_buffer() {
		$settings = Settings_Store::get_instance();

		if ( is_admin() || (int) $settings->get( Constants::SETTING_MINIFY_HTML ) !== 1 ) {
			return;
		}

		if ( ! $settings->is_cache_enabled() ) {
			return;
		}

		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || strcasecmp( $_SERVER['REQUEST_METHOD'], 'GET' ) !== 0 ) {
			return;
		}

		if ( Bypass_Resolver::is_url_to_bypass() || Bypass_Resolver::can_i_bypass_cache() ) {
			return;
		}

		if (
			is_feed() ||
			is_robots() ||
			is_trackback() ||
			( function_exists( 'is_sitemap' ) && is_sitemap() )
		) {
			return;
		}

		ob_start( [ $this, 'minify_live_html' ] );
	}

	/**
	 * Minify the live frontend response body.
	 *
	 * Non-HTML responses (PDF downloads, feeds, JSON) pass through untouched: the
	 * minifier would corrupt binary bodies and the output buffer is started before
	 * the response type is known.
	 *
	 * @param string $html HTML content.
	 *
	 * @return string
	 */
	public function minify_live_html( $html ) {
		if ( ! is_string( $html ) || trim( $html ) === '' ) {
			return $html;
		}

		if ( ! Helpers::is_cacheable_response_headers( $this->get_response_headers() ) ) {
			return $html;
		}

		return ( new HTML_Minifier() )->minify( $html );
	}

	/**
	 * Headers of the current response.
	 *
	 * @return array<int, string>
	 */
	protected function get_response_headers() {
		return headers_list();
	}

	/**
	 * Parse the HTML and add required attributes.
	 *
	 * @param string $html The HTML content.
	 * @param array  $config The config to use when parsing.
	 *
	 * @return string
	 */
	private function parse_html( $html, $config ) {
		$parser = new \WP_HTML_Tag_Processor( $html );

		while ( $parser->next_tag() ) {
			$current_tag = $parser->get_tag();

			if ( ! in_array( $current_tag, self::TAGS_TO_MODIFY, true ) ) {
				continue;
			}

			if ( $config['lazy_load'] && in_array( $current_tag, $this->get_lazyloadable_tags(), true ) ) {
				$this->handle_lazy_load( $parser );
			}

			if ( ( $config['disable_native_lazyload'] ) && in_array(
				$current_tag,
				[
					'IMG',
					'IFRAME',
				],
				true
			) ) {
				$parser->remove_attribute( 'loading' );
			}
		}

		return $parser->get_updated_html();
	}

	/**
	 * Handle JS delay.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return void
	 */
	public function handle_lazy_load( $parser ) {
		$tag = $parser->get_tag();
		if ( $tag === 'IMG' && $this->skip_initial_image() ) {
			return;
		}

		if ( $this->is_deferred_elsewhere( $parser ) ) {
			return;
		}

		$id = $parser->get_attribute( 'data-spc-id' );
		if ( $tag === 'IMG' ) {
			$id = $this->ensure_image_id( $parser );
		}

		if ( $this->is_excluded_from_lazy_load( $parser ) ) {
			return;
		}

		if ( $tag === 'IMG' ) {
			$parser = apply_filters( 'spc_html_modifier_parser_img', $parser, $id );

			if ( $this->is_kept_eager( $parser ) ) {
				return;
			}
		}

		if ( $this->would_overwrite_data_sources( $parser ) ) {
			return;
		}

		$parser->add_class( 'lazyload' );

		$attributes_to_replace = array_filter(
			[ 'src', 'srcset' ],
			function ( $attribute ) use ( $parser ) {
				return is_string( $parser->get_attribute( $attribute ) );
			}
		);

		foreach ( $attributes_to_replace as $attribute ) {
			$parser->set_attribute( 'data-' . $attribute, $parser->get_attribute( $attribute ) );
			$parser->remove_attribute( $attribute );
		}
	}

	/**
	 * Count the image against the "skip first N images" setting; true while it is one of those images.
	 *
	 * @return bool
	 */
	private function skip_initial_image(): bool {
		$to_skip   = max( (int) Settings_Store::get_instance()->get( Constants::SETTING_LAZY_LOAD_SKIP_IMAGES, 2 ), 0 );
		$behaviour = Settings_Store::get_instance()->get( Constants::SETTING_LAZY_LOAD_BEHAVIOUR, Frontend::LAZY_LOAD_BEHAVIOUR_ALL );

		if ( $behaviour !== Frontend::LAZY_LOAD_BEHAVIOUR_FIXED || $to_skip <= self::$skipped_images_lazyload ) {
			return false;
		}

		self::$skipped_images_lazyload++;

		return true;
	}

	/**
	 * Return the image's ID, writing one derived from `src` when the tag has none of ours.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return int|numeric-string
	 */
	private function ensure_image_id( \WP_HTML_Tag_Processor $parser ) {
		$id = $parser->get_attribute( 'data-spc-id' );

		// Content can hold the attribute with any value: only an ID of the kind given here is kept.
		if ( is_string( $id ) && (string) (int) $id === $id ) {
			return $id;
		}

		$id = Helpers::get_url_id( $parser->get_attribute( 'src' ) );
		$parser->set_attribute( 'data-spc-id', (string) $id );

		return $id;
	}

	/**
	 * Whether a data attribute, src, srcset or class of the tag contains a lazy load exclusion.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return bool
	 */
	private function is_excluded_from_lazy_load( \WP_HTML_Tag_Processor $parser ): bool {
		$exclusions = array_merge(
			Settings_Store::get_instance()->get( Constants::SETTING_LAZY_EXCLUDED, [] ),
			Constants::DEFAULT_LAZY_LOAD_EXCLUSIONS
		);

		$attribute_values_to_check = array_filter(
			array_map(
				function ( $attribute ) use ( $parser ) {
					return $parser->get_attribute( $attribute );
				},
				array_merge(
					$parser->get_attribute_names_with_prefix( 'data-' ),
					[
						'src',
						'srcset',
						'class',
					]
				)
			),
			'is_string'
		);

		foreach ( $attribute_values_to_check as $attribute_value ) {
			if ( array_filter(
				$exclusions,
				function ( $exclusion ) use ( $attribute_value ) {
					return strpos( $attribute_value, $exclusion ) !== false;
				}
			) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether another lazy loader already deferred the tag, leaving a placeholder for its own script to replace.
	 *
	 * The placeholder can be any URL, so the tag is recognised by the loader's own attribute or by a placeholder `src`.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return bool
	 */
	private function is_deferred_elsewhere( \WP_HTML_Tag_Processor $parser ): bool {
		if ( $this->has_loader_attribute( $parser ) ) {
			return true;
		}

		$data_srcset = $parser->get_attribute( 'data-srcset' );
		if ( $parser->get_attribute( 'srcset' ) === '' && is_string( $data_srcset ) && $data_srcset !== '' ) {
			return true;
		}

		$src = $parser->get_attribute( 'src' );
		if ( ! is_string( $src ) ) {
			return false;
		}

		$src = strtolower( trim( $src ) );

		return $src === '' || $src === 'about:blank' || strpos( $src, 'data:' ) === 0;
	}

	/**
	 * Whether the tag carries a lazy loader's data attribute: a source under its own name (`data-lazy-src`,
	 * `data-lazyload`) or a loader marker (`data-lazyloaded`, `data-lazy-type`).
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return bool
	 */
	private function has_loader_attribute( \WP_HTML_Tag_Processor $parser ): bool {
		foreach ( $parser->get_attribute_names_with_prefix( 'data-' ) ?? [] as $name ) {
			if ( $this->is_loader_attribute_name( $name ) && $parser->get_attribute( $name ) !== '' ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a data attribute name belongs to a lazy loader.
	 *
	 * Only names containing `lazy` count: other source names (`data-zoom-src`, `data-full-src`, `data-src`) also sit on
	 * real images. Opt-out markers (`data-no-lazy`, `data-skip-lazy`) sit on real images too, and SPC's own attributes are ours.
	 *
	 * @param string $name Lowercase attribute name.
	 *
	 * @return bool
	 */
	private function is_loader_attribute_name( string $name ): bool {
		return strpos( $name, 'lazy' ) !== false && strpos( $name, 'data-spc-' ) !== 0 && ! preg_match( '/(no|skip)-lazy/', $name );
	}

	/**
	 * Whether the image must load eagerly: high fetch priority, or marked by the Pro viewport profile.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return bool
	 */
	private function is_kept_eager( \WP_HTML_Tag_Processor $parser ): bool {
		return $parser->get_attribute( 'fetchpriority' ) === 'high' || (bool) $parser->get_attribute( 'data-spc-skip-lazyload' );
	}

	/**
	 * Whether moving `src`/`srcset` into data attributes would overwrite a different value stored there,
	 * such as the full-size image WooCommerce zoom reads from `data-src`.
	 *
	 * @param \WP_HTML_Tag_Processor $parser The parser.
	 *
	 * @return bool
	 */
	private function would_overwrite_data_sources( \WP_HTML_Tag_Processor $parser ): bool {
		foreach ( [ 'src', 'srcset' ] as $attribute ) {
			$value  = $parser->get_attribute( $attribute );
			$stored = $parser->get_attribute( 'data-' . $attribute );

			if ( is_string( $value ) && is_string( $stored ) && $stored !== '' && $stored !== $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return the tags that can be lazy loaded.
	 *
	 * @return string[]
	 */
	private function get_lazyloadable_tags() {
		return (int) Settings_Store::get_instance()->get( Constants::SETTING_LAZY_LOAD_VIDEO_IFRAME ) === 1 ? [
			'IMG',
			'VIDEO',
			'IFRAME',
		] : [ 'IMG' ];
	}
}
