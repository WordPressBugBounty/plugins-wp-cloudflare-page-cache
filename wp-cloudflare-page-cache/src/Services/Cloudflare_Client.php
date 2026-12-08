<?php

namespace SPC\Services;

use SPC\Builders\Cache_Rule;
use SPC\Constants;
use SPC\Utils\Helpers;

class Cloudflare_Client extends Cloudflare_Rule {
	private const TOKEN_PERMISSIONS = [
		// Transform Rules:
		'#waf:read',
		'#waf:edit',
		// DNS:
		'#dns_records:read',
		'#dns_records:edit',
		'#page_shield:read',
		'#ssl:read',
		'#page_shield:edit',
		'#zone:edit',
		'#zone:read',
		'#zone_settings:read',
		'#zone_settings:edit',
		'#cache_purge:edit',
		// Analytics:
		'#analytics:read',
	];

	// 5 minutes
	private const ANALYTICS_CACHE_TIME = 300;
	private const ANALYTICS_CACHE_KEY  = 'spc_cf_analytics';

	/**
	 * Account IDs list.
	 *
	 * @var array
	 */
	private $account_ids = [];

	/**
	 * Get the ruleset ID setting slug.
	 *
	 * @return string
	 */
	public function get_ruleset_id_setting_slug(): string {
		return Constants::RULESET_ID_CACHE;
	}

	/**
	 * Get the rule ID setting slug.
	 *
	 * @return string
	 */
	public function get_rule_id_setting_slug(): string {
		return Constants::RULE_ID_CACHE;
	}

	/**
	 * Get the rule arguments to be used in the API request.
	 *
	 * @return array
	 */
	protected function get_rule_args(): array {
		return [
			'action'            => 'set_cache_settings',
			'action_parameters' => $this->get_rule_action_parameters(),
			'description'       => $this->build_rule_description(),
			'enabled'           => true,
			'expression'        => $this->get_rule_expression(),
		];
	}

	/**
	 * Get the cache settings the rule applies.
	 *
	 * @return array<string, mixed>
	 */
	public function get_rule_action_parameters(): array {
		$parameters = [
			'cache'       => true,
			'browser_ttl' => array(
				'mode' => 'respect_origin',
			),
		];

		if ( $this->settings_store->get( Constants::SETTING_FALLBACK_CACHE_HTTP_RESPONSE_CODE, 1 ) > 0 ) {
			// Success responses keep respecting the origin TTL; error responses get a hard
			// ceiling so a transient 4xx/5xx can never be held at the edge for the origin's
			// static-asset lifetime.
			$parameters['edge_ttl'] = array(
				'mode'            => 'respect_origin',
				'status_code_ttl' => array(
					array(
						'status_code_range' => array(
							'from' => 400,
							'to'   => 499,
						),
						'value'             => 0, // no-cache
					),
					array(
						'status_code_range' => array(
							'from' => 500,
							'to'   => 599,
						),
						'value'             => -1, // no-store
					),
				),
			);
		}

		return $parameters;
	}

	/**
	 * Get the rule expression.
	 *
	 * @return string
	 */
	public function get_rule_expression() {
		$builder = new Cache_Rule();

		return $builder->exclude_cookies()
						->exclude_paths()
						->exclude_static_content()
						->build();
	}

	/**
	 * Get the current browser cache TTL value from Cloudflare.
	 *
	 * @param string $error The error message.
	 *
	 * @return false|mixed
	 */
	public function get_current_browser_cache_ttl( &$error = '' ) {
		$args     = $this->get_api_auth_args();
		$url      = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/settings/browser_cache_ttl', $this->settings_store->get_cloudflare_zone_id() );
		$response = wp_remote_get( $url, $args );

		if ( ! $this->is_success_api_response( $response, 'get_current_browser_cache_ttl', $error ) ) {
			return false;
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_array( $response_body ) && isset( $response_body['result']['value'] ) ) {
			return $response_body['result']['value'];
		}

		$error = __( 'Unable to find Browser Cache TTL settings.', 'wp-cloudflare-page-cache' );

		return false;
	}

	/**
	 * Change the browser cache TTL value.
	 *
	 * @param int $ttl The new TTL value.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function change_browser_cache_ttl( $ttl, &$error = '' ) {
		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/settings/browser_cache_ttl', $this->settings_store->get_cloudflare_zone_id() );
		$args           = $this->get_api_auth_args();
		$args['method'] = 'PATCH';
		$args['body']   = wp_json_encode( [ 'value' => $ttl ] );

		$this->log( 'change_browser_cache_ttl', sprintf( 'Request URL: %s', esc_url_raw( $url ) ) );
		$this->log( 'change_browser_cache_ttl', sprintf( 'Request body: %s', wp_json_encode( [ 'value' => $ttl ] ) ) );

		$response = wp_remote_post( $url, $args );

		return $this->is_success_api_response( $response, 'change_browser_cache_ttl', $error );
	}

	/**
	 * Delete a page rule.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function delete_cache_rule( &$error ) {
		$rule    = $this->get_rule_id();
		$ruleset = $this->get_ruleset_id();

		if ( empty( $rule ) || empty( $ruleset ) ) {
			$this->log( 'delete_cache_rule', 'Could NOT delete cache rule. No ruleset or rule defined.' );

			return false;
		}

		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/rulesets/%s/rules/%s', $this->settings_store->get_cloudflare_zone_id(), $ruleset, $rule );
		$args           = $this->get_api_auth_args();
		$args['method'] = 'DELETE';

		$response = wp_remote_request( $url, $args );

		$this->log( 'delete_cache_rule', sprintf( 'Request URL: %s', esc_url_raw( $url ) ) );

		$response_code = wp_remote_retrieve_response_code( $response );

		if ( ! $this->is_success_api_response( $response, 'delete_cache_rule', $error ) ) {
			if ( $response_code === 404 ) {
				$this->rule_id = '';

				return true;
			}

			return false;
		}

		$this->rule_id        = '';
		$this->cached_ruleset = [];

		return 200 === $response_code;
	}

	/**
	 * Delete the Page Rule, when it is in this zone and targets this site.
	 *
	 * A stored ID may belong to another zone or to the site this one was cloned from, so such a
	 * rule is left in place and reported as deleted, letting the caller clear the ID.
	 *
	 * @deprecated - The page rule is not used anymore.
	 *
	 * @param string $id    The page rule ID.
	 * @param string $error The error message.
	 *
	 * @return bool False when the rule could not be read or deleted.
	 */
	public function delete_page_rule( $id, &$error = '' ) {
		if ( ! $this->settings_store->is_cloudflare_connected() ) {
			$error = __( 'No zone ID is available to use.', 'wp-cloudflare-page-cache' );

			return false;
		}

		$url  = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/pagerules/%s', $this->settings_store->get_cloudflare_zone_id(), $id );
		$args = $this->get_api_auth_args();

		$response = wp_safe_remote_get( $url, $args );

		if ( 404 === wp_remote_retrieve_response_code( $response ) ) {
			return true;
		}

		if ( ! $this->is_success_api_response( $response, 'get_page_rule', $error ) ) {
			return false;
		}

		$target = $this->get_page_rule_target( $response );

		if ( '' === $target ) {
			$error = __( 'Invalid response data', 'wp-cloudflare-page-cache' );

			return false;
		}

		if ( ! in_array( $target, [ $this->normalize_site_url( Helpers::get_home_url() ), $this->normalize_site_url( admin_url() ) ], true ) ) {
			$this->log( 'delete_page_rule', sprintf( 'Page rule %s does not target this site, not deleted.', $id ) );

			return true;
		}

		$args['method'] = 'DELETE';

		$response = wp_remote_post( $url, $args );

		return $this->is_success_api_response( $response, 'delete_page_rule', $error );
	}

	/**
	 * Get the normalized URL a page rule response targets.
	 *
	 * @param array<string, mixed>|\WP_Error $response The page rule GET response.
	 *
	 * @return string Empty when the response has no readable URL target.
	 */
	private function get_page_rule_target( $response ): string {
		$page_rule = json_decode( wp_remote_retrieve_body( $response ), true );
		$value     = is_array( $page_rule ) ? ( $page_rule['result']['targets'][0]['constraint']['value'] ?? '' ) : '';

		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		if ( strpos( $value, '://' ) === false ) {
			$value = 'http://' . $value;
		}

		return $this->normalize_site_url( rtrim( $value, '*' ) );
	}

	/**
	 * Get the account IDs list.
	 *
	 * @param string $error The error message.
	 *
	 * @return array
	 */
	private function get_account_ids( &$error = '' ) {
		$this->account_ids = [];

		$args = $this->get_api_auth_args();

		$response = wp_remote_get( 'https://api.cloudflare.com/client/v4/accounts?page=1&per_page=20&direction=desc', $args );

		if ( ! $this->is_success_api_response( $response, 'get_account_ids', $error ) ) {
			return [];
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body ) || ! isset( $response_body['result'] ) || ! is_array( $response_body['result'] ) ) {
			$error = __( 'Unable to retrieve account ID', 'wp-cloudflare-page-cache' );

			return [];
		}

		foreach ( $response_body['result'] as $account_data ) {
			if ( ! isset( $account_data['id'] ) ) {
				$error = __( 'Unable to retrieve account ID', 'wp-cloudflare-page-cache' );

				continue;
			}

			$this->account_ids[] = [
				'id'   => $account_data['id'],
				'name' => $account_data['name'],
			];
		}

		return $this->account_ids;
	}

	/**
	 * Get the Cloudflare account ID.
	 *
	 * @param string $error The error message.
	 *
	 * @return string
	 */
	public function get_account_id( &$error = '' ) {
		$account_id = '';

		if ( empty( $this->account_ids ) ) {
			$this->get_account_ids( $error );
		}

		if ( empty( $this->account_ids ) ) {
			$error = __( 'Unable to retrieve account ID', 'wp-cloudflare-page-cache' );

			$this->log( 'get_current_account_id', sprintf( 'Unable to retrieve an account ID: %s', $error ) );

			return '';
		}

		if ( count( $this->account_ids ) > 1 ) {
			foreach ( $this->account_ids as $account_data ) {
				if ( strstr( strtolower( $account_data['name'] ), strtolower( $this->settings_store->get_cloudflare_api_email() ) ) !== false ) {
					$account_id = $account_data['id'];

					break;
				}
			}
		} else {
			$account_id = $this->account_ids[0]['id'];
		}

		if ( empty( $account_id ) ) {
			$error = __( 'Unable to find a valid account ID.', 'wp-cloudflare-page-cache' );

			return '';
		}

		return $account_id;
	}

	/**
	 * Get the zone ID list.
	 *
	 * @param string                  $error The error message.
	 * @param array<string, int|string> $auth_overrides Temporary auth values to use for validation requests.
	 *
	 * @return array | false
	 */
	public function get_zone_id_list( &$error = '', array $auth_overrides = [] ) {
		$list         = [];
		$per_page     = 50;
		$current_page = 1;
		$pagination   = false;
		$args         = $this->get_api_auth_args( false, $auth_overrides );

		do {
			$url = sprintf( 'https://api.cloudflare.com/client/v4/zones?page=%s&per_page=%s', $current_page, $per_page );

			$this->log( 'get_zone_id_list', sprintf( 'Request for page %s - URL: %s', $current_page, $url ) );

			$response = wp_remote_get( $url, $args );

			if ( ! $this->is_success_api_response( $response, 'get_zone_id_list', $error ) ) {
				return false;
			}

			$response_body = wp_remote_retrieve_body( $response );

			$json = json_decode( $response_body, true );

			// The body lists every zone of the account with its owner and plan, so only its size is logged.
			$this->log( 'get_zone_id_list', sprintf( 'Response for page %s: %d zones', $current_page, is_array( $json ) && is_array( $json['result'] ?? null ) ? count( $json['result'] ) : 0 ) );

			if ( ! is_array( $json ) ) {
				$error = __( 'Unable to retrieve zone id due to invalid response data', 'wp-cloudflare-page-cache' );

				return false;
			}

			if ( isset( $json['result_info'] ) && is_array( $json['result_info'] ) ) {

				if ( isset( $json['result_info']['total_pages'] ) && (int) $json['result_info']['total_pages'] > $current_page ) {
					$pagination = true;
					$current_page++;
				} else {
					$pagination = false;
				}
			} else {

				if ( $pagination ) {
					$pagination = false;
				}
			}

			if ( isset( $json['result'] ) && is_array( $json['result'] ) ) {

				foreach ( $json['result'] as $domain_data ) {

					if ( ! isset( $domain_data['name'] ) || ! isset( $domain_data['id'] ) ) {
						$error = __( 'Unable to retrieve zone id due to invalid response data', 'wp-cloudflare-page-cache' );

						return false;
					}

					$list[ $domain_data['name'] ] = $domain_data['id'];

				}
			}
		} while ( $pagination );

		if ( empty( $list ) ) {
			$error = __( 'Unable to find domains configured on Cloudflare', 'wp-cloudflare-page-cache' );

			return false;
		}

		return $list;
	}

	/**
	 * Purge the whole cache.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function purge_cache( &$error = '' ) {
		do_action( 'swcfpc_cf_purge_whole_cache_before' );

		$args           = $this->get_api_auth_args();
		$args['method'] = 'POST';
		$args['body']   = json_encode( [ 'purge_everything' => true ] );
		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache', $this->settings_store->get_cloudflare_zone_id() );
		$response       = wp_remote_post( $url, $args );

		if ( ! $this->is_success_api_response( $response, 'purge_cache', $error ) ) {
			return false;
		}

		do_action( 'swcfpc_cf_purge_whole_cache_after' );

		return true;
	}

	/**
	 * Check whether the cURL multi API is available.
	 *
	 * @return bool
	 */
	protected function has_curl_multi_support() {
		if ( ! extension_loaded( 'curl' ) ) {
			return false;
		}

		// Hosts may disable any of them individually.
		$required = array(
			'curl_init',
			'curl_setopt_array',
			'curl_close',
			'curl_multi_init',
			'curl_multi_add_handle',
			'curl_multi_exec',
			'curl_multi_select',
			'curl_multi_getcontent',
			'curl_getinfo',
			'curl_error',
			'curl_multi_remove_handle',
			'curl_multi_close',
		);

		foreach ( $required as $function ) {
			if ( ! function_exists( $function ) ) { // @phpstan-ignore-line - function_exists() is a valid function to check for function existence.
				return false;
			}
		}

		return true;
	}

	/**
	 * Purge URL chunks sequentially through the WordPress HTTP API.
	 *
	 * Fallback for hosts where the cURL multi API is unavailable.
	 *
	 * @param array<int, array<int, string>> $chunks Chunks of URLs to purge.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	private function purge_cache_url_chunks( $chunks, &$error = '' ) {
		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache', $this->settings_store->get_cloudflare_zone_id() );
		$args           = $this->get_api_auth_args();
		$args['method'] = 'POST';
		$success        = true;

		foreach ( $chunks as $index => $single_chunk ) {
			$args['body'] = json_encode( [ 'files' => array_values( $single_chunk ) ] );

			$this->log( 'purge_cache_url_chunks', sprintf( 'Request %d body: %s', $index, $args['body'] ) );

			$response = wp_remote_post( $url, $args );

			if ( ! $this->is_successful_chunk( $response, 'purge_cache_url_chunks', $error ) ) {
				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Check the response of one purge chunk.
	 *
	 * A later successful chunk must not clear the error of a failed one, so `$error` changes only
	 * when this chunk failed.
	 *
	 * @param array{body: string, response: array{code: int, message: string}}|\WP_Error $response The chunk response.
	 * @param string                                                             $origin   The calling method, for the log.
	 * @param string                                                             $error    Set to the chunk error when the chunk failed.
	 *
	 * @return bool Whether Cloudflare accepted the chunk.
	 */
	private function is_successful_chunk( $response, string $origin, &$error ): bool {
		$chunk_error = '';

		if ( $this->is_success_api_response( $response, $origin, $chunk_error ) ) {
			return true;
		}

		$error = $chunk_error;

		return false;
	}

	/**
	 * Purge URLs from Cloudflare cache asynchronously.
	 *
	 * Sends one request per chunk of 30 URLs and succeeds only when Cloudflare accepted every chunk.
	 *
	 * @param array  $urls  URLs to purge.
	 * @param string $error The error message of the last failed chunk.
	 *
	 * @return bool
	 */
	public function purge_cache_urls_async( $urls, &$error = '' ) {
		$chunks = array_chunk( $urls, 30 );

		if ( ! $this->has_curl_multi_support() ) {
			$this->log( 'purge_cache_urls_async', 'cURL multi API unavailable, purging sequentially instead' );

			return $this->purge_cache_url_chunks( $chunks, $error );
		}

		$success = true;

		foreach ( $this->send_parallel_purge_requests( $chunks ) as $index => $response ) {
			$this->log( 'purge_cache_urls_async', "Response for request {$index}: " . ( is_wp_error( $response ) ? $response->get_error_message() : $response['body'] ) );

			if ( ! $this->is_successful_chunk( $response, 'purge_cache_urls_async', $error ) ) {
				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Send one purge request per chunk in parallel through the cURL multi API.
	 *
	 * @param array<int, array<int, string>> $chunks Chunks of URLs to purge.
	 *
	 * @return array<int, array{body: string, response: array{code: int, message: string}}|\WP_Error> One response per chunk.
	 */
	protected function send_parallel_purge_requests( array $chunks ): array {
		$args = $this->get_api_auth_args( true );

		$multi_curl = curl_multi_init();
		$curl_array = [];
		$curl_index = 0;

		foreach ( $chunks as $single_chunk ) {
			$curl_array[ $curl_index ] = curl_init();

			curl_setopt_array(
				$curl_array[ $curl_index ],
				[
					CURLOPT_URL            => sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache', $this->settings_store->get_cloudflare_zone_id() ),
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_MAXREDIRS      => 10,
					CURLOPT_TIMEOUT        => $args['timeout'],
					CURLOPT_CUSTOMREQUEST  => 'POST',
					CURLOPT_POST           => true,
					CURLOPT_HTTPHEADER     => $args['headers'],
					CURLOPT_POSTFIELDS     => json_encode( [ 'files' => array_values( $single_chunk ) ] ),
				]
			);

			curl_multi_add_handle( $multi_curl, $curl_array[ $curl_index ] );

			$curl_index++;
		}

		// execute the multi handle
		$active = null;

		do {
			$status = curl_multi_exec( $multi_curl, $active );

			if ( $active ) {
				// Wait a short time for more activity
				curl_multi_select( $multi_curl );
			}
		} while ( $active && $status == CURLM_OK );

		$responses = [];

		// close the handles
		for ( $i = 0; $i < $curl_index; $i++ ) {
			$responses[ $i ] = $this->to_http_response(
				(string) curl_multi_getcontent( $curl_array[ $i ] ),
				(int) curl_getinfo( $curl_array[ $i ], CURLINFO_HTTP_CODE ),
				curl_error( $curl_array[ $i ] )
			);

			curl_multi_remove_handle( $multi_curl, $curl_array[ $i ] );
		}

		curl_multi_close( $multi_curl );

		// free up additional memory resources
		for ( $i = 0; $i < $curl_index; $i++ ) {
			curl_close( $curl_array[ $i ] );
		}

		return $responses;
	}

	/**
	 * Shape a cURL result like a WordPress HTTP API response, so it can go through
	 * `is_success_api_response()`. A request that got no HTTP response becomes a `WP_Error`.
	 *
	 * @param string $body       Response body.
	 * @param int    $http_code  HTTP status code, 0 when no response arrived.
	 * @param string $curl_error cURL error message, if any.
	 *
	 * @return array{body: string, response: array{code: int, message: string}}|\WP_Error
	 */
	protected function to_http_response( string $body, int $http_code, string $curl_error ) {
		if ( $http_code === 0 ) {
			return new \WP_Error( 'http_request_failed', $curl_error !== '' ? $curl_error : 'No response from the Cloudflare API.' );
		}

		return [
			'body'     => $body,
			'response' => [
				'code'    => $http_code,
				'message' => '',
			],
		];
	}
	/**
	 * Purge cache URLs.
	 *
	 * @param array $urls URLs to purge.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function purge_cache_urls( $urls, &$error = '' ) {
		do_action( 'swcfpc_cf_purge_cache_by_urls_before', $urls );

		if ( count( $urls ) > 30 ) {
			if ( ! $this->purge_cache_urls_async( $urls, $error ) ) {
				return false;
			}
		} else {
			$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache', $this->settings_store->get_cloudflare_zone_id() );
			$args           = $this->get_api_auth_args();
			$args['method'] = 'POST';
			$args['body']   = json_encode( [ 'files' => array_values( $urls ) ] );

			$this->log( 'purge_cache_urls', sprintf( 'Request URL: %s', $url ) );
			$this->log( 'purge_cache_urls', sprintf( 'Request Body: %s', $args['body'] ) );

			$response = wp_remote_post( $url, $args );

			if ( ! $this->is_success_api_response( $response, 'purge_cache_urls', $error ) ) {
				return false;
			}
		}

		do_action( 'swcfpc_cf_purge_cache_by_urls_after', $urls );

		return true;
	}

	/**
	 * Purge Cloudflare edge cache by tag list.
	 *
	 * @param array<int, string> $tags  Tag list to purge.
	 * @param string             $error Reference; populated with the API error message on failure.
	 *
	 * @return bool
	 */
	public function purge_cache_by_tags( $tags, &$error = '' ) {
		do_action( 'swcfpc_cf_purge_cache_by_tags_before', $tags );

		$args           = $this->get_api_auth_args();
		$args['method'] = 'POST';
		$args['body']   = json_encode( [ 'tags' => array_values( $tags ) ] );
		$url            = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache', $this->settings_store->get_cloudflare_zone_id() );

		$this->log( 'purge_cache_by_tags', sprintf( 'Request URL: %s', $url ) );
		$this->log( 'purge_cache_by_tags', sprintf( 'Request Body: %s', $args['body'] ) );

		$response = wp_remote_post( $url, $args );

		if ( ! $this->is_success_api_response( $response, 'purge_cache_by_tags', $error ) ) {
			return false;
		}

		do_action( 'swcfpc_cf_purge_cache_by_tags_after', $tags );

		return true;
	}

	/**
	 * Verify token permissions.
	 *
	 * @param string $zone_id The zone ID.
	 *
	 * @return array|\WP_Error
	 */
	public function verify_token_permissions( string $zone_id ) {
		$url  = sprintf( 'https://api.cloudflare.com/client/v4/zones/%s', $zone_id );
		$args = $this->get_api_auth_args();

		$response = wp_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'cloudflare_error', $response->get_error_message() );
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $response_body ) || ! isset( $response_body['result'], $response_body['result']['permissions'] ) || ! is_array( $response_body['result']['permissions'] ) ) {
			return new \WP_Error( 'cloudflare_error', __( 'Could not check token permissions. Invalid response from Cloudflare.', 'wp-cloudflare-page-cache' ) );
		}
		$permissions         = $response_body['result']['permissions'];
		$missing_permissions = array_values( array_diff( self::TOKEN_PERMISSIONS, $permissions ) );

		if ( empty( $missing_permissions ) ) {
			return [];
		}

		return $missing_permissions;
	}

	/**
	 * Get the analytics.
	 *
	 * @return array|\WP_Error
	 */
	public function get_analytics() {

		$cache = get_transient( self::ANALYTICS_CACHE_KEY );

		if ( $cache ) {
			return $cache;
		}

		// This dates correspond exactly to what cloudflare shows in their dashboard for the last 24 hours.
		$start_date = gmdate( 'Y-m-d\TH:00:00\Z', strtotime( '-24 hours' ) );
		$end_date   = gmdate( 'Y-m-d\TH:00:00\Z', strtotime( 'now' ) );

		$query = '
        query($zoneTag: String!, $dateStart: Time!, $dateEnd: Time!) {
					viewer {
						zones(filter: {zoneTag: $zoneTag}) {
							httpRequests1hGroups(
								filter: { 
									datetime_geq: $dateStart
									datetime_lt: $dateEnd
								}
								limit: 10000
								orderBy: [datetime_ASC]
							) {
								dimensions{
									datetime
								}
								sum {
									requests
									cachedBytes
									bytes
								}
							}
						}
					}
        }
    ';

		$variables = array(
			'zoneTag'   => $this->settings_store->get_cloudflare_zone_id(),
			'dateStart' => $start_date,
			'dateEnd'   => $end_date,
		);

		$response = wp_remote_post(
			'https://api.cloudflare.com/client/v4/graphql',
			array_merge(
				$this->get_api_auth_args(),
				[
					'body'    => json_encode(
						[
							'query'     => $query,
							'variables' => $variables,
						]
					),
					'timeout' => 30,
				]
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'api_error', 'Failed to connect to Cloudflare API: ' . $response->get_error_message(), array( 'status' => 500 ) );
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( isset( $data['errors'] ) ) {
			return new \WP_Error( 'graphql_error', 'GraphQL Error: ' . json_encode( $data['errors'] ), array( 'status' => 400 ) );
		}

		$analytics_data = $data['data']['viewer']['zones'][0]['httpRequests1hGroups'] ?? [];

		$total_requests     = 0;
		$total_bytes        = 0;
		$total_cached_bytes = 0;

		foreach ( $analytics_data as $point ) {
			$total_requests     += $point['sum']['requests'] ?? 0;
			$total_bytes        += $point['sum']['bytes'] ?? 0;
			$total_cached_bytes += $point['sum']['cachedBytes'] ?? 0;
		}

		$data = array(
			'requests'    => $total_requests,
			'bytes'       => $total_bytes,
			'cachedBytes' => $total_cached_bytes,
		);

		set_transient( self::ANALYTICS_CACHE_KEY, $data, self::ANALYTICS_CACHE_TIME );

		return $data;
	}
}
