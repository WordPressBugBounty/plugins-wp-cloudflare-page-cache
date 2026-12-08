<?php

use SPC\Loader;
use SPC\Modules\Cache_Controller;

/**
 * Purge every cache once.
 *
 * Disk cache files are named differently from this version on, so the ones stored before can no
 * longer be found, purged with their URL or replaced, and they never expire by default. The other
 * caches may hold pages that would no longer be stored.
 */
return new class extends \ThemeisleSDK\Modules\Abstract_Migration {
	public function up(): void {
		// Directly, since the purge below skips the disk cache when its automatic purge is off.
		Loader::get()->fallback_cache()->fallback_cache_purge_all();
		Cache_Controller::purge_all();
	}
};
