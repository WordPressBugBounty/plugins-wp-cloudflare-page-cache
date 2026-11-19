<?php

namespace SPC\Services;

use SPC\Builders\Cache_Rule;
use SPC\Constants;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

/**
 * Cloudflare rule manager abstract class.
 */
abstract class Cloudflare_Rule {
	/**
	 * The rule types.
	 */
	public const RULE_TYPE_CACHE     = 'cache';
	public const RULE_TYPE_TRANSFORM = 'transform';

	/**
	 * The Cloudflare phases according to the rule type.
	 */
	private const PHASES = [
		self::RULE_TYPE_CACHE     => 'http_request_cache_settings',
		self::RULE_TYPE_TRANSFORM => 'http_request_transform',
	];

	protected const RULE_DESCRIPTION         = '[DO NOT EDIT] WP Super Page Cache Plugin rules for';
	protected const LEGACY_RULE_DESCRIPTIONS = [
		'WP Super Page Cache Plugin rules for ',
	];

	/**
	 * @var string $rule_type The type of rule to manage.
	 */
	private $rule_type = self::RULE_TYPE_CACHE;

	/**
	 * The cached ruleset. Used when the ruleset is already retrieved.
	 *
	 * @var array
	 */
	protected $cached_ruleset = [];

	/**
	 * Whether the last ruleset request found no ruleset for this phase in the zone.
	 *
	 * @var bool
	 */
	protected $ruleset_missing = false;

	/**
	 * The ruleset ID.
	 *
	 * @var string
	 */
	protected $ruleset_id;

	/**
	 * The rule ID.
	 *
	 * @var string
	 */
	protected $rule_id;

	/**
	 * @var Settings_Store $settings_store Settings store.
	 */
	protected $settings_store;

	public function __construct() {
		$this->settings_store = Settings_Store::get_instance();
		$this->ruleset_id     = $this->settings_store->get( $this->get_ruleset_id_setting_slug(), '' );
		$this->rule_id        = $this->settings_store->get( $this->get_rule_id_setting_slug(), '' );
	}

	/**
	 * Get the ruleset ID setting slug.
	 *
	 * @return string
	 */
	abstract public function get_ruleset_id_setting_slug(): string;

	/**
	 * Get the rule ID setting slug.
	 *
	 * @return string
	 */
	abstract public function get_rule_id_setting_slug(): string;

	/**
	 * Get the rule args that will be passed onto the rule creation or update.
	 *
	 * @return array
	 */
	abstract protected function get_rule_args(): array;

	/**
	 * Create a new ruleset ID for the current zone.
	 *
	 * @return string
	 *
	 * @see https://developers.cloudflare.com/api/operations/createZoneRuleset
	 */
	public function create_ruleset( &$error = '' ) {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return '';
		}

		$zone_id = Settings_Store::get_instance()->get_cloudflare_zone_id();

		if ( empty( $zone_id ) ) {
			return '';
		}

		$url          = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets', $zone_id );
		$args         = $this->get_api_auth_args();
		$args['body'] = wp_json_encode( $this->get_ruleset_args() );

		$response = wp_remote_post( $url, $args );

		if ( ! $this->is_success_api_response( $response, 'create_ruleset', $error ) ) {
			$this->log( 'create_ruleset', sprintf( 'Could NOT create ruleset ID for zone %s - URL: %s', $zone_id, $url ) );

			return '';
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body ) || ! isset( $response_body['result']['id'] ) ) {
			return '';
		}

		$this->log( 'create_ruleset', sprintf( 'Ruleset ID created for zone %s: %s', $zone_id, $response_body['result']['id'] ) );

		$this->cached_ruleset = $response_body['result'];
		$this->ruleset_id     = $response_body['result']['id'];

		return $this->ruleset_id;
	}

	/**
	 * Set the rule type to manage by this class instance.
	 *
	 * The rule type can be either 'cache' or 'transform'
	 *
	 * @see self::RULE_TYPE_CACHE, self::RULE_TYPE_TRANSFORM
	 *
	 * @param string $type The type of rule to manage.
	 *
	 * @return void
	 */
	public function set_rule_type( $type ) {
		if ( ! in_array( $type, [ 'cache', 'transform' ], true ) ) {
			return;
		}

		$this->rule_type = $type;
	}

	/**
	 * Get the existing ruleset ID for the current zone.
	 *
	 * @return array
	 *
	 * @see https://developers.cloudflare.com/api/operations/getZoneEntrypointRuleset
	 */
	public function get_ruleset( &$error = '' ) {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			$error = __( 'No zone ID is available to use.', 'wp-cloudflare-page-cache' );

			return [];
		}

		if ( ! empty( $this->cached_ruleset ) ) {
			return $this->cached_ruleset;
		}

		$url      = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets/phases/%s/entrypoint', Settings_Store::get_instance()->get_cloudflare_zone_id(), $this->rule_type === self::RULE_TYPE_CACHE ? 'http_request_cache_settings' : 'http_request_transform' );
		$args     = $this->get_api_auth_args();
		$response = wp_safe_remote_get( $url, $args );

		$this->ruleset_missing = 404 === wp_remote_retrieve_response_code( $response );

		if ( ! $this->is_success_api_response( $response, 'get_ruleset', $error ) ) {
			return [];
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body ) ) {
			return [];
		}

		$this->cached_ruleset = $response_body['result'];

		return isset( $response_body['result'] ) ? $response_body['result'] : [];
	}

	/**
	 * Whether the last ruleset request found no ruleset, as opposed to failing to read it.
	 *
	 * @return bool
	 */
	public function is_ruleset_missing(): bool {
		return $this->ruleset_missing;
	}

	/**
	 * Get the ID of the current zone's live ruleset.
	 *
	 * The stored ID alone is not trusted: it may belong to a previously selected zone.
	 *
	 * @return string
	 */
	public function get_ruleset_id( &$error = '' ) {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			$error = __( 'No zone ID is available to use.', 'wp-cloudflare-page-cache' );

			return '';
		}

		$ruleset = $this->get_ruleset( $error );

		if ( ! isset( $ruleset['id'] ) ) {
			return '';
		}

		$this->ruleset_id = $ruleset['id'];

		return $ruleset['id'];
	}

	/**
	 * Get this site's rule from the live ruleset, preferring the one with the stored rule ID.
	 *
	 * @return array<string, mixed>
	 */
	public function get_rule() {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return [];
		}

		$ruleset = $this->get_ruleset();

		if ( empty( $ruleset['rules'] ) ) {
			return [];
		}

		$site_rule = [];

		foreach ( $ruleset['rules'] as $rule ) {
			if ( ! $this->is_spc_rule( $rule ) ) {
				continue;
			}

			if ( isset( $rule['id'] ) && $rule['id'] === $this->rule_id ) {
				return $rule;
			}

			if ( empty( $site_rule ) ) {
				$site_rule = $rule;
			}
		}

		return $site_rule;
	}

	/**
	 * Get the ID of this site's rule in the live ruleset.
	 *
	 * The stored ID alone is not trusted: a cloned database or a changed home URL leaves it
	 * pointing at another site's rule in the same zone.
	 *
	 * @return string
	 */
	public function get_rule_id() {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return '';
		}

		$rule = $this->get_rule();

		if ( ! isset( $rule['id'] ) ) {
			return '';
		}

		$this->rule_id = $rule['id'];

		return $rule['id'];
	}

	/**
	 * Update the existing cache rule in the Cloudflare API.
	 *
	 * @param string $error The error message.
	 *
	 * @return string The updated rule ID. Empty string if the rule was not updated.
	 */
	public function update_rule( &$error = '' ) {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return '';
		}

		$rule_id = $this->get_rule_id();

		if ( empty( $rule_id ) ) {
			$this->log( 'update_rule', 'Could NOT update rule. No rule for this site.' );

			return '';
		}

		$url                    = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets/%s/rules/%s', Settings_Store::get_instance()->get_cloudflare_zone_id(), $this->get_ruleset_id(), $rule_id );
		$request_args           = $this->get_api_auth_args();
		$request_args['method'] = 'PATCH';
		$request_args['body']   = wp_json_encode( $this->get_rule_args() );
		$response               = wp_remote_request( $url, $request_args );

		if ( ! $this->is_success_api_response( $response, 'update_rule', $error ) ) {
			return '';
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body ) ) {
			return '';
		}

		$this->cached_ruleset = [];

		return isset( $response_body['result'], $response_body['result']['id'] ) ? $response_body['result']['id'] : '';
	}

	/**
	 * Create a cache rule in the Cloudflare API.
	 *
	 * @param string $error The error message.
	 *
	 * @return string The created rule ID. Empty string if the rule was not created.
	 *
	 * @see https://developers.cloudflare.com/api/operations/createZoneRulesetRule
	 */
	public function create_rule( &$error = '' ) {
		// Without the live ruleset there is no telling whether this site already has a rule.
		if ( ! isset( $this->get_ruleset( $error )['id'] ) ) {
			return '';
		}

		$existing_rule_id = $this->get_rule_id();

		if ( ! empty( $existing_rule_id ) ) {
			return $existing_rule_id;
		}

		$zone_id       = Settings_Store::get_instance()->get_cloudflare_zone_id();
		$this->rule_id = '';

		$url                  = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets/%s/rules', $zone_id, $this->get_ruleset_id() );
		$request_args         = $this->get_api_auth_args();
		$request_args['body'] = wp_json_encode( $this->get_rule_args() );
		$response             = wp_remote_post( $url, $request_args );

		if ( ! $this->is_success_api_response( $response, 'create_rule', $error ) ) {
			return '';
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body )
			|| ! isset( $response_body['result']['rules'] )
			|| ! is_array( $response_body['result']['rules'] )
		) {
			return '';
		}

		foreach ( $response_body['result']['rules'] as $rule ) {
			if ( $this->is_spc_rule( $rule ) ) {
				$this->rule_id = $rule['id'];
				break;
			}
		}

		if ( empty( $this->rule_id ) ) {
			$this->log( 'create_rule', 'Could NOT create rule.' );
		}

		$this->cached_ruleset = [];
		$this->log( 'create_rule', sprintf( 'Rule ID created for zone %s: %s', $zone_id, $this->rule_id ) );

		return $this->rule_id;
	}

	/**
	 * Delete the rule.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 *
	 * @see https://developers.cloudflare.com/api/operations/deleteZoneRulesetRule
	 */
	public function delete_rule( &$error = '' ) {
		if ( ! Settings_Store::get_instance()->is_cloudflare_connected() ) {
			return false;
		}

		$ruleset = $this->get_ruleset_id( $error );

		if ( empty( $ruleset ) || ! isset( $this->get_ruleset( $error )['id'] ) ) {
			$this->log( 'delete_cache_rule', 'Could NOT delete rule. No ruleset defined.' );

			return false;
		}

		$rule = $this->get_rule_id();

		// Never delete by the stored ID alone, it may belong to another site in the zone.
		if ( empty( $rule ) ) {
			$this->log( 'delete_cache_rule', 'No rule for this site to delete.' );
			$this->rule_id = '';

			return true;
		}

		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets/%s/rules/%s', Settings_Store::get_instance()->get_cloudflare_zone_id(), $ruleset, $rule );
		$args           = $this->get_api_auth_args();
		$args['method'] = 'DELETE';

		$response = wp_remote_request( $url, $args );

		$this->log( 'delete_rule', sprintf( 'Request URL: %s', esc_url_raw( $url ) ) );

		if ( ! $this->is_success_api_response( $response, 'delete_rule', $error ) ) {
			if ( wp_remote_retrieve_response_code( $response ) === 404 ) {
				$this->rule_id = '';

				return true;
			}

			return false;
		}

		$status = wp_remote_retrieve_response_code( $response ) == 200;

		$this->rule_id        = '';
		$this->cached_ruleset = [];

		return $status;
	}

	/**
	 * Get the ruleset args. Used when creating the ruleset.
	 *
	 * @return array
	 */
	private function get_ruleset_args() {
		return [
			'name'        => 'WP Cloudflare Super Page Cache Plugin',
			'description' => 'Ruleset made with WP Cloudflare Super Page Cache Plugin',
			'kind'        => 'zone',
			'phase'       => self::PHASES[ $this->rule_type ],
			'rules'       => [],
		];
	}

	/**
	 * Get the authentication arguments for the Cloudflare API.
	 *
	 * @param bool                     $use_curl Whether to return headers as a string or an array.
	 * @param array<string, int|string> $auth_overrides Temporary auth values to use instead of persisted settings.
	 *
	 * @return array{timeout: int, headers: array<int|string, string>}
	 */
	protected function get_api_auth_args( $use_curl = false, array $auth_overrides = [] ) {
		$settings  = Settings_Store::get_instance();
		$auth_mode = $auth_overrides[ Constants::SETTING_AUTH_MODE ] ?? $settings->get_cloudflare_auth_mode();

		$req_args = [
			'timeout' => defined( 'SWCFPC_CURL_TIMEOUT' ) ? SWCFPC_CURL_TIMEOUT : 10,
			'headers' => [],
		];

		$headers = [
			'Content-Type' => 'application/json',
		];

		if ( (int) $auth_mode === SWCFPC_AUTH_MODE_API_TOKEN ) {
			$token                    = $auth_overrides[ Constants::SETTING_CF_API_TOKEN ] ?? $settings->get_cloudflare_api_token();
			$headers['Authorization'] = "Bearer {$token}";
		} else {
			$headers['X-Auth-Email'] = $auth_overrides[ Constants::SETTING_CF_EMAIL ] ?? $settings->get_cloudflare_api_email();
			$headers['X-Auth-Key']   = $auth_overrides[ Constants::SETTING_CF_API_KEY ] ?? $settings->get_cloudflare_api_key();
		}

		if ( $use_curl ) {
			foreach ( $headers as $key => $value ) {
				$req_args['headers'][] = "{$key}: {$value}";
			}
		} else {
			$req_args['headers'] = $headers;
		}

		return $req_args;
	}

	/**
	 * Check if the API response is successful
	 *
	 * @param array| \WP_Error $response The incoming response from the API.
	 * @param string $origin The origin of the request (function name).
	 *
	 * @return bool
	 */
	protected function is_success_api_response( $response, $origin = 'request_success_check', &$error = '' ) {
		if ( is_wp_error( $response ) ) {
			$this->log( $origin, sprintf( 'Error <code>wp_remote_get</code>: %s', $response->get_error_message() ) );

			$error = __( 'Connection error: ', 'wp-cloudflare-page-cache' ) . $response->get_error_message();

			return false;
		}

		try {
			$response_body = wp_remote_retrieve_body( $response );

			$this->log( $origin, sprintf( 'Response: %s', var_export( $response_body, true ) ), true );

			$json = json_decode( $response_body, true );

			if ( ! is_array( $json ) ) {
				$error = __( 'Invalid response data', 'wp-cloudflare-page-cache' );

				return false;
			}

			if ( isset( $json['errors'] ) && is_array( $json['errors'] ) ) {
				$errors = [];

				foreach ( $json['errors'] as $single_error ) {
					$single_err = "{$single_error['message']}";

					if ( isset( $single_error['code'] ) ) {
						$single_err .= " (err code: {$single_error['code']})";
					}

					$errors[] = $single_err;
				}

				$error = implode( ' - ', $errors );
			}

			$response_code = (int) wp_remote_retrieve_response_code( $response );

			// An error status fails even when the body claims success.
			return isset( $json['success'] ) && $json['success'] === true && $response_code >= 200 && $response_code < 300;
		} catch ( \Exception $e ) {
			$this->log( $origin, sprintf( 'Error: %s', $e->getMessage() ) );

			return false;
		}
	}

	/**
	 * Log a message.
	 *
	 * @param string $identifier The identifier for the log.
	 * @param string $message The message to log.
	 * @param bool $only_log_if_verbose Whether to log the message only if the verbose mode is enabled.
	 *
	 * @return void
	 */
	protected function log( $identifier, $message, $only_log_if_verbose = false ) {
		Logger::log( sprintf( 'cloudflare::%s_%s', $identifier, $this->rule_type ), $message, $only_log_if_verbose );
	}

	/**
	 * Check if the authentication mode is API Token.
	 *
	 * @return bool
	 */
	protected function is_token_auth() {
		return SWCFPC_AUTH_MODE_API_TOKEN === Settings_Store::get_instance()->get_cloudflare_auth_mode();
	}

	/**
	 * Check if the rule is a rule created by the plugin.
	 *
	 * We do this check by looking at the description of the rule: the URL after the description
	 * prefix must be this site's home URL, so sibling paths, hosts and ports never match. The
	 * hostnames the rule expression targets must also be ones this site's rule would target.
	 *
	 * @param array<string, mixed> $rule The rule to check.
	 *
	 * @return bool
	 */
	protected function is_spc_rule( $rule ) {
		if ( ! isset( $rule['description'] ) || ! is_string( $rule['description'] ) ) {
			return false;
		}

		$home_url = $this->normalize_site_url( Helpers::get_home_url() );

		foreach ( array_merge( [ self::RULE_DESCRIPTION . ' ' ], self::LEGACY_RULE_DESCRIPTIONS ) as $prefix ) {
			if ( strpos( $rule['description'], $prefix ) === 0 ) {
				return '' !== $home_url
					&& $this->normalize_site_url( substr( $rule['description'], strlen( $prefix ) ) ) === $home_url
					&& $this->targets_own_hosts( $rule );
			}
		}

		return false;
	}

	/**
	 * Whether every hostname the rule expression targets is this site's rule host.
	 *
	 * A rule without hostname conditions targets no other host. A hostname condition that cannot
	 * be read as a plain positive comparison may target any host, so it is never ours.
	 *
	 * @param array<string, mixed> $rule The rule to check.
	 *
	 * @return bool
	 */
	private function targets_own_hosts( array $rule ): bool {
		$expression = isset( $rule['expression'] ) && is_string( $rule['expression'] ) ? $rule['expression'] : '';

		if ( ! preg_match( '#\bhttp\.host\b#i', $expression ) ) {
			return true;
		}

		$rule_hosts = $this->get_expression_hosts( $expression );

		return ! empty( $rule_hosts ) && empty( array_diff( $rule_hosts, $this->get_expression_hosts( Cache_Rule::get_host_wildcard() ) ?? [] ) );
	}

	/**
	 * Get the lowercase hosts compared against `http.host` in a rule expression with an exact
	 * operator (`wildcard`, `strict wildcard`, `eq`, `==`, `in {…}`), since a hand-edited rule
	 * may use any of them.
	 *
	 * String literals are swapped for numbered placeholders first, so text inside quoted values
	 * (excluded URLs, cookies) is never read as a condition.
	 *
	 * @param string $expression The rule expression.
	 *
	 * @return list<string>|null Null when a `http.host` condition is negated, uses another operator
	 *                           or a non-literal value, or the expression negates a group.
	 */
	private function get_expression_hosts( string $expression ): ?array {
		$literals = [];
		$code     = (string) preg_replace_callback(
			'~\br(#*)".*?"\1|"(?:[^"\\\\]|\\\\.)*"~s',
			static function ( array $literal ) use ( &$literals ): string {
				$literals[] = $literal[0];

				return '"' . ( count( $literals ) - 1 ) . '"';
			},
			$expression
		);

		// The plugin never negates a group or a hostname condition, so either means a hand-edited rule.
		if ( preg_match( '~(?:\bnot\b|!)\s*(?:\(|http\.host\b)~i', $code ) ) {
			return null;
		}

		$mentions = preg_match_all( '~\bhttp\.host\b~i', $code );
		$matched  = preg_match_all( '~\bhttp\.host\s+(?:strict\s+)?(?:wildcard|eq|==|in)\s+(\{[^}]*\}|"\d+")~i', $code, $conditions );

		if ( $matched !== $mentions ) {
			return null;
		}

		preg_match_all( '~"(\d+)"~', implode( ' ', $conditions[1] ), $indexes );

		return array_map(
			function ( string $index ) use ( $literals ): string {
				return $this->get_literal_host( $literals[ (int) $index ] );
			},
			$indexes[1]
		);
	}

	/**
	 * Get the lowercase host of a hostname string literal.
	 *
	 * Rules built before 5.3.2 put the port and path in the wildcard (`example.com:8080/blog*`),
	 * so a value of that shape is cut to its host, keeping a bracketed IPv6 literal whole. Any
	 * other `*` (`*.example.com`, `example.com*.other.com`) can match other hosts, so that value
	 * is kept whole and never equals a host.
	 *
	 * @param string $literal A quoted (`"…"`) or raw (`r#"…"#`) string literal.
	 *
	 * @return string
	 */
	private function get_literal_host( string $literal ): string {
		$value = preg_match( '~^r#*"(.*)"#*$~s', $literal, $raw ) ? $raw[1] : str_replace( [ '\\"', '\\\\' ], [ '"', '\\' ], substr( $literal, 1, -1 ) );

		return strtolower( preg_match( '~^(\[[^\]]*\]|[^/:*]+)(?::\d+)?(?:/[^*]*)?\*?$~', $value, $parts ) ? $parts[1] : $value );
	}

	/**
	 * Reduce a site URL to its lowercase host, port and path without a trailing slash.
	 *
	 * The scheme is dropped because the home URL scheme follows the request (`is_ssl()`) that built
	 * the description.
	 *
	 * @param string $url The URL to normalize.
	 *
	 * @return string Empty when the URL has no host.
	 */
	protected function normalize_site_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );

		if ( empty( $parts['host'] ) ) {
			return '';
		}

		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';

		return strtolower( $parts['host'] ) . $port . $path;
	}

	/**
	 * Build the rule description.
	 *
	 * @return string
	 */
	protected function build_rule_description() {
		return self::RULE_DESCRIPTION . ' ' . Helpers::get_home_url();
	}
}
