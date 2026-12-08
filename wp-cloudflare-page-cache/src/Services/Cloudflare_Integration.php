<?php

namespace SPC\Services;

use SPC\Constants;
use SPC\Modules\Preloader_Process;
use SPC\Utils\Cache_Tester;
use SPC\Utils\Htaccess_Writer;
use SPC\Utils\Logger;

class Cloudflare_Integration {

	/**
	 * @var Settings_Store
	 */
	private $settings;

	private string $api_key               = '';
	private string $email                 = '';
	private string $api_token             = '';
	private string $cache_ruleset_id      = ''; // Ruleset related to `http_request_cache_settings` phase.
	private string $cache_ruleset_rule_id = '';

	/**
	 * @var Cloudflare_Client
	 */
	private $client;

	public function __construct() {
		$this->settings              = Settings_Store::get_instance();
		$this->api_key               = $this->settings->get_cloudflare_api_key();
		$this->email                 = $this->settings->get_cloudflare_api_email();
		$this->api_token             = $this->settings->get_cloudflare_api_token();
		$this->cache_ruleset_id      = $this->settings->get( Constants::RULESET_ID_CACHE, '' );
		$this->cache_ruleset_rule_id = $this->settings->get( Constants::RULE_ID_CACHE, '' );
		$this->client                = new Cloudflare_Client();
	}

	/**
	 * Check if the Cloudflare API is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return (
			$this->settings->is_cloudflare_connected() &&
			(
				! empty( $this->email ) && ! empty( $this->api_key ) ||
				! empty( $this->api_token )
			)
		);
	}

	/**
	 * Check if the cache rule is set.
	 *
	 * @return bool
	 */
	public function has_cache_rule() {
		$rule_zone_id = (string) $this->settings->get( Constants::RULE_ZONE_ID_CACHE, '' );

		// Only IDs checked against the current zone count; the zone constant can change under them.
		if ( '' === $rule_zone_id || (string) $this->settings->get_cloudflare_zone_id() !== $rule_zone_id ) {
			return false;
		}

		return $this->has_stored_cache_rule_ids();
	}

	/**
	 * Whether this site's Cache Rule is stored for the current zone and Cloudflare confirms it is active.
	 *
	 * @return bool
	 */
	public function has_active_cache_rule(): bool {
		return $this->has_cache_rule() && 'ok' === Cache_Tester::get_cache_rule_status()['status'];
	}

	/**
	 * Whether cache rule IDs are stored, whichever zone they were checked against.
	 *
	 * @return bool
	 */
	private function has_stored_cache_rule_ids(): bool {
		return ! empty( $this->cache_ruleset_id ) && ! empty( $this->cache_ruleset_rule_id );
	}

	/**
	 * Get the zone ID list.
	 *
	 * @param string $error The error message.
	 *
	 * @return array<string, string>|false
	 */
	public function get_zone_id_list( &$error ) {
		return $this->client->get_zone_id_list( $error );
	}

	/**
	 * Change the browser TTL.
	 *
	 * @param number $ttl The new TTL value.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function change_browser_cache_ttl( $ttl, &$error ) {
		return $this->client->change_browser_cache_ttl( $ttl, $error );
	}

	/**
	 * Delete the Page Rule
	 *
	 * @param string $page_rule_id The page rule id to delete.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function delete_page_rule( $page_rule_id, &$error ) {
		return $this->client->delete_page_rule( $page_rule_id, $error );
	}

	/**
	 * Purge the Cloudflare cache
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function purge_cache( &$error ) {
		$purge = $this->client->purge_cache( $error );

		if ( $purge ) {
			Logger::log( 'cloudflare::purge_cache', 'Cache purged successfully.' );

			if ( $this->settings->get( Constants::SETTING_ENABLE_PRELOADER, 1 ) > 0 ) {
				Preloader_Process::start_for_all_urls();
			}
		}

		return $purge;
	}

	/**
	 * Purge specific URLs from Cloudflare Cache
	 *
	 * @param string[] $urls The URLs to purge.
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function purge_cache_urls( $urls, &$error ) {
		return $this->client->purge_cache_urls( $urls, $error );
	}

	/**
	 * Get the current account ID.
	 *
	 * @param string $error The error message.
	 *
	 * @return string
	 */
	public function get_current_account_id( &$error ) {
		return $this->client->get_account_id( $error );
	}

	/**
	 * Disable page cache.
	 *
	 * @param string $error The error message.
	 * @param bool $disable_cache If true, it will disable the cache.
	 *
	 * @return bool
	 */
	public function disable_page_cache( &$error = '', $disable_cache = true ) {
		// Reset old browser cache TTL
		if ( (int) $this->settings->get( Constants::SETTING_OLD_BC_TTL, 0 ) !== 0 ) {
			$this->change_browser_cache_ttl( $this->settings->get( Constants::SETTING_OLD_BC_TTL, 0 ), $error );
		}

		// Delete page rules
		if ( $this->settings->get( Constants::RULE_ID_PAGE, '' ) !== '' && ! $this->delete_page_rule( $this->settings->get( Constants::RULE_ID_PAGE, '' ), $error ) ) {
			return false;
		} else {
			$this->settings->set( Constants::RULE_ID_PAGE, '' );
		}

		if ( $this->settings->get( Constants::RULE_ID_BYPASS_BACKEND, '' ) !== '' && ! $this->delete_page_rule( $this->settings->get( Constants::RULE_ID_BYPASS_BACKEND, '' ), $error ) ) {
			return false;
		} else {
			$this->settings->set( Constants::RULE_ID_BYPASS_BACKEND, '' );
		}

		$this->delete_cache_rule( $error );
		$this->settings->set( Constants::RULE_ID_CACHE, '' );
		$this->settings->set( Constants::RULESET_ID_CACHE, '' );
		$this->purge_cache( $error );

		Htaccess_Writer::reset();

		if ( $disable_cache ) {
			$this->settings->set( Constants::SETTING_CF_CACHE_ENABLED, 0 );
		}
		$this->settings->save();

		return true;
	}

	/**
	 * Delete the legacy page rules.
	 *
	 * @param string $error The error message.
	 *
	 * @return void
	 */
	public function delete_legacy_page_rules( &$error ) {
		// Delete page rule.
		$page_rule_id = $this->settings->get( Constants::RULE_ID_PAGE, '' );
		if ( ! empty( $page_rule_id ) && $this->delete_page_rule( $page_rule_id, $error ) ) {
			$this->settings->set( Constants::RULE_ID_PAGE, '' );
		}

		// Delete the legacy backend bypass page rule.
		$legacy_page_rule_id = $this->settings->get( Constants::RULE_ID_BYPASS_BACKEND, '' );
		if ( ! empty( $legacy_page_rule_id ) && $this->delete_page_rule( $legacy_page_rule_id, $error ) ) {
			$this->settings->set( Constants::RULE_ID_BYPASS_BACKEND, '' );
		}
	}

	/**
	 * Enable page cache.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function enable_page_cache( &$error ) {
		$current_cf_browser_ttl = $this->client->get_current_browser_cache_ttl( $error );

		if ( $current_cf_browser_ttl !== false ) {
			$this->settings->set( Constants::SETTING_OLD_BC_TTL, $current_cf_browser_ttl );
		}

		// Step 1 - set browser cache ttl to zero (Respect Existing Headers); skip if already zero, tokens may lack Zone Settings: Edit.
		if ( 0 !== $current_cf_browser_ttl && ! $this->change_browser_cache_ttl( 0, $error ) ) {
			$this->settings->set( Constants::SETTING_CF_CACHE_ENABLED, 0 );
			$this->settings->save();

			return false;
		}

		// Step 2 - Delete the current cache configuration and page rule.
		$this->delete_legacy_page_rules( $error );

		// Get existing cache ruleset id.
		$this->cache_ruleset_id = $this->client->get_ruleset_id( $error );
		$this->settings->set( Constants::RULESET_ID_CACHE, $this->cache_ruleset_id );

		// Step 3a - create a new cache ruleset if it does not exist; an unreadable one may still exist.
		if ( empty( $this->cache_ruleset_id ) && $this->client->is_ruleset_missing() ) {
			$this->cache_ruleset_id = $this->client->create_ruleset( $error );
			$this->settings->set( Constants::RULESET_ID_CACHE, $this->cache_ruleset_id );
		}

		// If we still haven't got the cache ruleset id, then we can't proceed.
		if ( empty( $this->cache_ruleset_id ) ) {
			return false;
		}

		// Setp 3b - create a standard rule for the cache ruleset.
		$this->cache_ruleset_rule_id = $this->create_cache_rule( $error );
		$this->settings->set( Constants::RULE_ID_CACHE, $this->cache_ruleset_rule_id );

		// If we still haven't got the cache ruleset rule id, then we can't proceed.
		if ( empty( $this->cache_ruleset_rule_id ) ) {
			return false;
		}

		// Update config data
		$this->settings->save();

		// Step 4 - purge cache
		$this->purge_cache( $error );

		$this->settings->set( Constants::SETTING_CF_CACHE_ENABLED, 1 );
		$this->settings->save();
		Htaccess_Writer::write( $error );
		$this->clear_cache_rule_failure();

		return true;
	}

	/**
	 * Create a cache rule in the Cloudflare API.
	 *
	 * @param string $error The error message.
	 *
	 * @return string The created rule ID. Empty string if the rule was not created.
	 */
	public function create_cache_rule( &$error ) {
		// The POST drops the cached ruleset, so its ID is read first; without it the rule would be stored with no ruleset.
		$ruleset_id                  = $this->client->get_ruleset_id( $error );
		$this->cache_ruleset_rule_id = '' === $ruleset_id ? '' : $this->client->create_rule( $error );

		if ( ! empty( $this->cache_ruleset_rule_id ) ) {
			$this->cache_ruleset_id = $ruleset_id;
			$this->settings
				->set( Constants::RULESET_ID_CACHE, $this->cache_ruleset_id )
				->set( Constants::RULE_ID_CACHE, $this->cache_ruleset_rule_id );
			$this->record_cache_rule_zone();
			$this->settings->save();
		}

		do_action( 'swcfpc_after_create_cache_rule' );

		return $this->cache_ruleset_rule_id;
	}

	/**
	 * Delete the cache rule.
	 *
	 * Clears the repair flag. `reset_cf_rule()` and `ensure_cache_rule()` set it again when recreating the rule fails.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function delete_cache_rule( &$error = '' ) {
		$was_deleted = $this->client->delete_rule( $error );

		// Update the settings to reflect this deletion.
		if ( $was_deleted === true ) {
			$this->cache_ruleset_rule_id = '';
			$this->settings->set( Constants::RULE_ID_CACHE, '' );
			$this->settings->save();
		}

		do_action( 'swcfpc_after_delete_cache_rule' );
		delete_option( Constants::KEY_RULE_UPDATE_FAILED );

		return $was_deleted;
	}

	/**
	 * Update cache rule with the default values.
	 *
	 * @param string $error The error message.
	 *
	 * @return string
	 */
	public function sync_cache_rule( &$error ) {
		$rule_id = $this->client->update_rule( $error );

		if ( ! empty( $rule_id ) ) {
			Logger::log( 'cloudflare::sync_cache_rule', sprintf( 'Cache %s rule updated successfully.', $rule_id ) );

			$this->clear_cache_rule_failure();
			$this->purge_cache( $error );

			return $rule_id;
		}

		Logger::log( 'cloudflare::sync_cache_rule', 'Failed to update cache rule.' );

		$this->flag_cache_rule_failure();

		return '';
	}

	/**
	 * Pull this site's cache rule from the live ruleset, clearing a stored rule ID that is not in it.
	 *
	 * @param bool $auto_save If true, it will save the cache rule ID. But not commit the changes.
	 *
	 * @return void
	 */
	public function pull_existing_cache_rule( $auto_save = true ) {
		if ( ! $this->settings->is_cloudflare_connected() ) {
			return;
		}

		$this->cache_ruleset_id = $this->client->get_ruleset_id();

		if ( empty( $this->cache_ruleset_id ) ) {
			if ( ! $auto_save ) {
				return;
			}

			if ( $this->client->is_ruleset_missing() ) {
				$this->settings
					->set( Constants::RULESET_ID_CACHE, '' )
					->set( Constants::RULE_ID_CACHE, '' )
					->save();

				return;
			}

			// A failed read keeps the stored IDs, as provisioning on an outage would turn page caching off.
			if ( ! get_option( Constants::KEY_RULE_UPDATE_FAILED, false ) ) {
				update_option( Constants::KEY_RULE_UPDATE_FAILED, Constants::RULE_UPDATE_FAILED_READ );
			}

			return;
		}

		if ( $auto_save ) {
			$this->settings->set( Constants::RULESET_ID_CACHE, $this->cache_ruleset_id );
		}

		$this->cache_ruleset_rule_id = $this->client->get_rule_id();

		if ( ! empty( $this->cache_ruleset_rule_id ) ) {
			$this->clear_ruleset_read_failure();
		}

		// The ruleset was read, so an empty ID means the stored rule is not in this zone.
		if ( $auto_save ) {
			$this->settings->set( Constants::RULE_ID_CACHE, $this->cache_ruleset_rule_id );
			$this->record_cache_rule_zone();

			$this->settings->save();
		}
	}

	/**
	 * Make sure this site's cache rule is in the selected zone, creating it when the live ruleset lacks it.
	 *
	 * A failure sets the repair flag, so the admin is warned.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool False when the live ruleset could not be read or the rule could not be created.
	 */
	public function ensure_cache_rule( string &$error = '' ): bool {
		$had_cache_rule = $this->has_cache_rule();

		$this->pull_existing_cache_rule();

		// The failed read is already flagged; provisioning on an outage would turn page caching off.
		if ( $this->settings->is_cloudflare_connected() && empty( $this->cache_ruleset_id ) && ! $this->client->is_ruleset_missing() ) {
			return false;
		}

		if ( ! empty( $this->settings->get( Constants::RULE_ID_CACHE ) ) ) {
			// An adopted rule was never synced from this zone, so the sync settles a repair flag left from before.
			if ( ! $had_cache_rule ) {
				$this->update_cache_rule_if_diff( $error );
			}

			return true;
		}

		if ( $this->enable_page_cache( $error ) ) {
			return true;
		}

		$this->flag_cache_rule_failure();

		return false;
	}

	/**
	 * Run ensure_cache_rule() when a zone is selected and Edge Caching is on.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool False when the rule is needed but could not be ensured.
	 */
	public function ensure_enabled_cache_rule( string &$error = '' ): bool {
		if ( '' === (string) $this->settings->get_cloudflare_zone_id() || ! $this->settings->get( Constants::ENABLE_CACHE_RULE ) ) {
			return true;
		}

		return $this->ensure_cache_rule( $error );
	}

	/**
	 * Reset the Cloudflare cache rule.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	public function reset_cf_rule( &$error = '' ) {
		$disable = $this->disable_page_cache( $error );
		$enable  = $this->enable_page_cache( $error );

		// Disabling cleared the flag, so a failed re-enable must set it again.
		if ( ! $enable ) {
			$this->flag_cache_rule_failure();
		}

		return $disable && $enable;
	}

	/**
	 * Update the cache rule if it's different from the one we build.
	 *
	 * @param string $error The error message.
	 *
	 * @return void
	 */
	public function update_cache_rule_if_diff( &$error = '' ) {
		// Stale rule IDs survive a failed delete, so the setting decides whether a rule may exist.
		// The live read below decides whether stored IDs still belong to this zone.
		if ( ! $this->is_enabled() || ! $this->has_stored_cache_rule_ids() || ! $this->settings->get( Constants::ENABLE_CACHE_RULE ) ) {
			Logger::log( 'cloudflare::update_cache_rule_if_diff', 'Cloudflare API is not enabled or cache rule is not set. Enabled: ' . $this->is_enabled() . ' Rule set: ' . $this->has_stored_cache_rule_ids() . ' Rule enabled: ' . $this->settings->get( Constants::ENABLE_CACHE_RULE ) );

			return;
		}

		Logger::log( 'cloudflare::update_cache_rule_if_diff', 'Start cache rule upgrade.' );

		$existing_rule = $this->client->get_rule();

		Logger::log( 'cloudflare::update_cache_rule_if_diff', 'Existing rule: ' . print_r( $existing_rule, true ) );

		// Recorded before the hook, so the transform sync sees this zone's cache rule.
		if ( isset( $existing_rule['expression'] ) ) {
			$this->clear_ruleset_read_failure();
			$this->record_cache_rule_zone();
			$this->settings->save();
		}

		do_action( 'swcfpc_before_cache_rule_sync_start' );

		// A stored rule that names another host is left alone, so this site gets a rule of its own.
		if ( ! isset( $existing_rule['expression'] ) ) {
			if ( ! $this->provision_cache_rule( $error ) ) {
				Logger::log( 'cloudflare::update_cache_rule_if_diff', 'Failed to create cache rule.' );

				$this->flag_cache_rule_failure();
			}

			return;
		}

		$new_rule_expression = $this->client->get_rule_expression();

		$expression_matches = $existing_rule['expression'] === $new_rule_expression;
		$settings_match     = $this->rule_has_expected_action_parameters( $existing_rule );
		// A rule without `enabled` runs: the API defaults it to true.
		$rule_enabled = false !== ( $existing_rule['enabled'] ?? true );

		if ( $expression_matches && $settings_match && $rule_enabled ) {
			Logger::log( 'cloudflare::update_cache_rule_if_diff', 'Cache rule is up to date.' );

			$this->clear_cache_rule_failure();

			return;
		}

		$this->sync_cache_rule( $error );

		do_action( 'swcfpc_after_cache_rule_sync' );
	}

	/**
	 * Record the zone the stored cache rule IDs were last checked against.
	 *
	 * @return void
	 */
	private function record_cache_rule_zone(): void {
		$this->settings->set( Constants::RULE_ZONE_ID_CACHE, (string) $this->settings->get_cloudflare_zone_id() );
	}

	/**
	 * Clear the repair flag set by a failed ruleset read, leaving flags from other failures.
	 *
	 * @return void
	 */
	private function clear_ruleset_read_failure(): void {
		if ( Constants::RULE_UPDATE_FAILED_READ === get_option( Constants::KEY_RULE_UPDATE_FAILED ) ) {
			delete_option( Constants::KEY_RULE_UPDATE_FAILED );
		}
	}

	/**
	 * Flag a failed cache rule write for the repair notice, keeping a flag set by another rule.
	 *
	 * @return void
	 */
	private function flag_cache_rule_failure(): void {
		$flag = get_option( Constants::KEY_RULE_UPDATE_FAILED, false );

		if ( ! $flag || Constants::RULE_UPDATE_FAILED_READ === $flag ) {
			update_option( Constants::KEY_RULE_UPDATE_FAILED, Constants::RULE_UPDATE_FAILED_CACHE );
		}
	}

	/**
	 * Clear the repair flag after a cache rule write succeeds, leaving a transform rule failure.
	 *
	 * Older releases flagged cache rule failures with `true`, so that value is cleared too.
	 *
	 * @return void
	 */
	private function clear_cache_rule_failure(): void {
		$flag = get_option( Constants::KEY_RULE_UPDATE_FAILED, false );

		if ( $flag && Constants::RULE_UPDATE_FAILED_TRANSFORM !== $flag ) {
			delete_option( Constants::KEY_RULE_UPDATE_FAILED );
		}
	}

	/**
	 * Create this site's missing cache rule, and the zone's cache ruleset when it has none.
	 *
	 * @param string $error The error message.
	 *
	 * @return bool
	 */
	private function provision_cache_rule( string &$error ): bool {
		if ( $this->client->is_ruleset_missing() ) {
			return $this->enable_page_cache( $error );
		}

		if ( empty( $this->create_cache_rule( $error ) ) ) {
			return false;
		}

		$this->clear_cache_rule_failure();
		$this->purge_cache( $error );

		return true;
	}

	/**
	 * Whether the live rule already applies every cache setting we build.
	 *
	 * Only the settings we own are compared, so extra keys Cloudflare adds on its side never
	 * force a pointless rule update.
	 *
	 * @param array<string, mixed> $existing_rule The rule as returned by the Cloudflare API.
	 *
	 * @return bool
	 */
	private function rule_has_expected_action_parameters( $existing_rule ): bool {
		$existing          = isset( $existing_rule['action_parameters'] ) ? $existing_rule['action_parameters'] : [];
		$expected          = $this->client->get_rule_action_parameters();
		$action_parameters = [ 'cache', 'browser_ttl', 'edge_ttl' ];

		// Turning a setting off has to remove the parameter it added, not just stop sending it.
		foreach ( $action_parameters as $key ) {
			if ( ! isset( $expected[ $key ] ) && isset( $existing[ $key ] ) ) {
				return false;
			}
		}

		return $this->contains_expected_values( $existing, $expected );
	}

	/**
	 * Recursively check that every expected key/value is present in the given value.
	 *
	 * @param mixed $actual The value returned by Cloudflare.
	 * @param array<string, mixed> $expected The value we build.
	 *
	 * @return bool
	 */
	private function contains_expected_values( $actual, array $expected ): bool {
		if ( ! is_array( $actual ) ) {
			return false;
		}

		foreach ( $expected as $key => $value ) {
			if ( ! array_key_exists( $key, $actual ) ) {
				return false;
			}

			if ( is_array( $value ) ) {
				if ( ! $this->contains_expected_values( $actual[ $key ], $value ) ) {
					return false;
				}

				continue;
			}

			if ( $actual[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Disconnect from Cloudflare.
	 *
	 * @param string $error The error message.
	 *
	 * @return void
	 */
	public function disconnect( &$error = '' ) {
		Logger::log( 'cloudflare::disconnect', 'Disconnecting from Cloudflare.' );
		$this->disable_page_cache( $error, false );

		$this->settings->save();
		Logger::log( 'cloudflare::disconnect', 'Disconnected from Cloudflare.' );
	}
}
