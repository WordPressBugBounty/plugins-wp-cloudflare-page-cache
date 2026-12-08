<?php

namespace SPC\Services;

use SPC\Constants;
use SPC\Modules\Settings_Manager;
use SPC\Utils\Helpers;
use SPC\Utils\Sanitization;
use WP_Error;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Reads and changes the preloader settings as plain data.
 */
class Preloader_Settings {
	public const TYPE_BOOLEAN = 'boolean';
	public const TYPE_URLS    = 'urls';
	public const TYPE_IDS     = 'ids';

	public const MAX_SITEMAPS       = 100;
	public const MAX_SITEMAP_LENGTH = 500;
	public const MAX_MENUS          = 50;

	/**
	 * Input key => setting key and type.
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	public const FIELDS = [
		'enabled'           => [ Constants::SETTING_ENABLE_PRELOADER, self::TYPE_BOOLEAN ],
		'start_on_purge'    => [ Constants::SETTING_PRELOADER_START_ON_PURGE, self::TYPE_BOOLEAN ],
		'preload_last_urls' => [ Constants::SETTING_PRELOAD_LAST_URLS, self::TYPE_BOOLEAN ],
		'sitemap_urls'      => [ Constants::SETTING_PRELOAD_SITEMAPS_URLS, self::TYPE_URLS ],
		'nav_menus'         => [ Constants::SETTING_PRELOADER_NAV_MENUS, self::TYPE_IDS ],
	];

	/**
	 * @return array<string, mixed>
	 */
	public function current(): array {
		$settings = Settings_Store::get_instance();
		$current  = [];

		foreach ( self::FIELDS as $name => list( $key, $type ) ) {
			$current[ $name ] = $this->normalize( $type, $settings->get( $key ) );
		}

		$current['nav_menus'] = array_values( array_filter( $current['nav_menus'], 'wp_get_nav_menu_object' ) );

		return $current;
	}

	/**
	 * Like current(), but a key that is not locked is read from the option as stored now.
	 *
	 * @return array<string, mixed>
	 */
	private function stored(): array {
		$settings = Settings_Store::get_instance();

		Helpers::refresh_option_cache( Settings_Store::CONFIG_OPTION );

		$option  = maybe_unserialize( get_option( Settings_Store::CONFIG_OPTION, [] ) );
		$option  = is_array( $option ) ? $option : [];
		$current = [];

		foreach ( self::FIELDS as $name => list( $key, $type ) ) {
			$value = $settings->get( $key );

			if ( ! $settings->is_overridden( $key ) && array_key_exists( $key, $option ) ) {
				$value = $option[ $key ];
			}

			$current[ $name ] = $this->normalize( $type, $value );
		}

		$current['nav_menus'] = array_values( array_filter( $current['nav_menus'], 'wp_get_nav_menu_object' ) );

		return $current;
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 *
	 * @return array<string, mixed>|WP_Error The normalised changes, keyed by input key.
	 */
	public function validate( array $input ) {
		$changes = [];

		foreach ( self::FIELDS as $name => list( , $type ) ) {
			if ( ! array_key_exists( $name, $input ) ) {
				continue;
			}

			$value = $input[ $name ];

			if ( self::TYPE_BOOLEAN === $type ) {
				$flag = $this->check_boolean( $value );

				if ( null === $flag ) {
					return $this->invalid_boolean( $name );
				}

				$changes[ $name ] = $flag;
				continue;
			}

			$checked = self::TYPE_URLS === $type ? $this->check_sitemaps( $value ) : $this->check_menus( $value );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}

			$changes[ $name ] = $checked;
		}

		if ( empty( $changes ) ) {
			return new WP_Error( 'spc_empty_settings', __( 'Provide at least one preloader setting to change.', 'wp-cloudflare-page-cache' ), [ 'status' => 400 ] );
		}

		return $changes;
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 *
	 * @return bool|WP_Error
	 */
	public function dry_run( array $input ) {
		if ( ! array_key_exists( 'dry_run', $input ) ) {
			return false;
		}

		$flag = $this->check_boolean( $input['dry_run'] );

		return null === $flag ? $this->invalid_boolean( 'dry_run' ) : $flag;
	}

	/**
	 * Refuses a change to a field whose stored value the input schema would not accept back.
	 *
	 * @param array<string, mixed> $changes Result of validate().
	 *
	 * @return WP_Error|null
	 */
	public function check_restorable( array $changes ): ?WP_Error {
		$settings = Settings_Store::get_instance();
		$before   = $this->stored();

		foreach ( [ 'sitemap_urls', 'nav_menus' ] as $name ) {
			if ( ! array_key_exists( $name, $changes ) || $changes[ $name ] === $before[ $name ] || $settings->is_overridden( self::FIELDS[ $name ][0] ) ) {
				continue;
			}

			if ( ! $this->is_restorable( $name, $before[ $name ] ) ) {
				return new WP_Error(
					'spc_settings_not_restorable',
					/* translators: %s: input key. */
					sprintf( __( 'The stored %s value cannot be sent back through this ability, so the change could not be undone. Change it in the dashboard instead.', 'wp-cloudflare-page-cache' ), $name ),
					[ 'status' => 409 ]
				);
			}
		}

		return null;
	}

	/**
	 * @param string $name  Input key.
	 * @param mixed  $value Stored value.
	 */
	private function is_restorable( string $name, $value ): bool {
		$value = (array) $value;

		if ( 'nav_menus' === $name ) {
			return count( $value ) <= self::MAX_MENUS;
		}

		if ( count( $value ) > self::MAX_SITEMAPS ) {
			return false;
		}

		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );

		foreach ( $value as $entry ) {
			$entry = (string) $entry;

			if ( mb_strlen( $entry ) > self::MAX_SITEMAP_LENGTH || '' === $this->sitemap_path( trim( $entry ), $home_host, $home_path ) ) {
				return false;
			}
		}

		return true;
	}

	private function invalid_boolean( string $name ): WP_Error {
		return new WP_Error(
			'spc_invalid_setting',
			/* translators: %s: input key. */
			sprintf( __( 'The value of %s must be true or false.', 'wp-cloudflare-page-cache' ), $name ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * @param array<string, mixed> $changes Result of validate().
	 * @param bool                 $dry_run Whether to skip saving.
	 *
	 * @return array{dry_run: bool, updated: list<string>, rejected: list<string>, previous: array<string, mixed>, settings: array<string, mixed>}
	 */
	public function apply( array $changes, bool $dry_run ): array {
		$settings = Settings_Store::get_instance();
		$before   = $this->stored();
		$payload  = [];
		$updated  = [];
		$rejected = [];

		foreach ( self::FIELDS as $name => list( $key, $type ) ) {
			if ( ! array_key_exists( $name, $changes ) || $changes[ $name ] === $before[ $name ] ) {
				continue;
			}

			if ( $settings->is_overridden( $key ) ) {
				$rejected[] = $name;
				continue;
			}

			$updated[]       = $name;
			$payload[ $key ] = $this->to_stored( $type, $changes[ $name ] );
		}

		if ( ! $dry_run && ! empty( $payload ) ) {
			$settings->refresh();
			// @phpstan-ignore argument.type (the method takes a key => value map; its docblock shape is inaccurate)
			$result  = ( new Settings_Manager() )->update_settings( $payload, true );
			$saved   = (array) $result['updated'];
			$updated = [];

			foreach ( self::FIELDS as $name => list( $key ) ) {
				if ( isset( $payload[ $key ] ) && in_array( $key, $saved, true ) ) {
					$updated[] = $name;
				}
			}
		}

		$previous = [];
		$after    = $dry_run ? $before : $this->stored();

		foreach ( $updated as $name ) {
			$previous[ $name ] = $before[ $name ];

			if ( $dry_run ) {
				$after[ $name ] = $changes[ $name ];
			}
		}

		return [
			'dry_run'  => $dry_run,
			'updated'  => $updated,
			'rejected' => $rejected,
			'previous' => $previous,
			'settings' => $after,
		];
	}

	/**
	 * @param mixed $value Submitted value.
	 */
	private function check_boolean( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$value = strtolower( trim( $value ) );
		}

		if ( ! in_array( $value, [ 0, 1, 'true', 'false', '0', '1' ], true ) ) {
			return null;
		}

		return rest_sanitize_boolean( $value );
	}

	/**
	 * @param mixed $value Sitemap entries.
	 *
	 * @return list<string>|WP_Error
	 */
	private function check_sitemaps( $value ) {
		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$home_path = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$paths     = [];
		$invalid   = [];

		foreach ( (array) $value as $entry ) {
			$path = is_string( $entry ) && ! preg_match( '/[[:cntrl:]]/', $entry ) ? $this->sitemap_path( trim( $entry ), $home_host, $home_path ) : '';

			if ( '' === $path ) {
				$invalid[] = $entry;
				continue;
			}

			$paths[] = $path;
		}

		if ( ! empty( $invalid ) ) {
			return new WP_Error(
				'spc_invalid_sitemaps',
				__( 'Each sitemap must be a path on this site ending in .xml, for example /wp-sitemap.xml, without percent-encoded or special characters.', 'wp-cloudflare-page-cache' ),
				[
					'status'  => 400,
					'invalid' => $invalid,
				]
			);
		}

		return array_values( array_unique( $paths ) );
	}

	private function sitemap_path( string $entry, string $home_host, string $home_path ): string {
		if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}\x{2028}\x{2029}\x{E0000}-\x{E007F}\x{E0100}-\x{E01EF}]|(?! )\s/u', $entry ) ) {
			return '';
		}

		$parts = wp_parse_url( $entry );

		if ( ! is_array( $parts ) ) {
			return '';
		}

		$has_host = isset( $parts['host'] );

		if ( isset( $parts['scheme'] ) && ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return '';
		}

		if ( $has_host && strtolower( $parts['host'] ) !== $home_host ) {
			return '';
		}

		if ( ! $has_host && isset( $parts['scheme'] ) ) {
			return '';
		}

		$path = Sanitization::sanitize_preloaded_sitemap_urls( [ $entry ] );

		if ( preg_match( '#(^|/)\.\.?(/|$)#', (string) strtok( $path, '?' ) ) ) {
			return '';
		}

		if ( $has_host ) {
			$path = $this->strip_home_path( $path, $home_path );
		}

		if ( '' === $path || sanitize_text_field( $path ) !== $path ) {
			return '';
		}

		return Sanitization::sanitize_preloaded_sitemap_urls( [ $path ] ) === $path ? $path : '';
	}

	private function strip_home_path( string $path, string $home_path ): string {
		if ( '' === $home_path ) {
			return $path;
		}

		return 0 === strpos( $path, $home_path . '/' ) ? substr( $path, strlen( $home_path ) ) : '';
	}

	/**
	 * @param mixed $value Menu IDs.
	 *
	 * @return list<int>|WP_Error
	 */
	private function check_menus( $value ) {
		$ids     = [];
		$invalid = [];

		foreach ( (array) $value as $entry ) {
			$id = is_int( $entry ) || ( is_string( $entry ) && ctype_digit( $entry ) ) ? (int) $entry : 0;

			if ( $id < 1 || ! wp_get_nav_menu_object( $id ) ) {
				$invalid[] = $entry;
				continue;
			}

			$ids[] = $id;
		}

		if ( ! empty( $invalid ) ) {
			return new WP_Error(
				'spc_invalid_nav_menus',
				__( 'Unknown navigation menu IDs.', 'wp-cloudflare-page-cache' ),
				[
					'status'  => 400,
					'invalid' => $invalid,
				]
			);
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param string $type  Field type.
	 * @param mixed  $value Stored or submitted value.
	 *
	 * @return bool|list<int>|list<string>
	 */
	private function normalize( string $type, $value ) {
		if ( self::TYPE_BOOLEAN === $type ) {
			return (bool) $value;
		}

		if ( is_string( $value ) ) {
			$value = explode( "\n", $value );
		}

		if ( ! is_array( $value ) ) {
			return [];
		}

		if ( self::TYPE_IDS === $type ) {
			return array_values( array_filter( array_map( 'absint', $value ) ) );
		}

		$entries = array_map( 'strval', array_filter( $value, 'is_scalar' ) );

		return array_values(
			array_filter(
				$entries,
				static function ( string $entry ) {
					return '' !== $entry;
				}
			)
		);
	}

	/**
	 * @param string $type  Field type.
	 * @param mixed  $value Normalised value.
	 *
	 * @return int|list<string>
	 */
	private function to_stored( string $type, $value ) {
		if ( self::TYPE_BOOLEAN === $type ) {
			return $value ? 1 : 0;
		}

		return array_map( 'strval', (array) $value );
	}
}
