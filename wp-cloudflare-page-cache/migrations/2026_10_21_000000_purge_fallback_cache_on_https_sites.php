<?php

use SPC\Loader;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

/**
 * Purge the disk cache of HTTPS sites once, since it may hold pages rendered without SSL.
 *
 * The upgrade purge in `run_post_upgrade_tasks()` only runs when the drop-in is loaded, so it
 * misses cURL mode and drop-in sites whose drop-in is missing, and entries never expire by default.
 */
return new class extends \ThemeisleSDK\Modules\Abstract_Migration {
	public function up(): void {
		if ( ! Helpers::is_https_site() ) {
			return;
		}

		Loader::get()->fallback_cache()->fallback_cache_purge_all();

		Logger::log( 'migration::purge_fallback_cache_on_https_sites', 'Purged the disk cache.' );
	}
};
