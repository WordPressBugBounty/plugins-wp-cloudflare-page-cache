<?php

use SPC\Loader;
use SPC\Modules\Cache_Controller;

/**
 * Purge every cache once.
 *
 * The URL cache tag of a page names its disk cache entry from this version on. The pages cached
 * before carry the earlier tag, at Cloudflare and on disk, so a purge of their URL tag would miss them.
 */
return new class extends \ThemeisleSDK\Modules\Abstract_Migration {
	public function up(): void {
		// Directly, since the purge below skips the disk cache when its automatic purge is off.
		Loader::get()->fallback_cache()->fallback_cache_purge_all();
		Cache_Controller::purge_all();
	}
};
