<?php

namespace SPC\Modules;

use SPC\Constants;
use SPC\Services\Settings_Store;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Registers WP hooks that invalidate the cache when content changes.
 *
 * Owns: comment moderation, post create/edit/trash/delete, theme & menu changes,
 * Elementor save and generated-files clear events, and the programmatic `swcfpc_purge_cache` action.
 *
 * Each callback delegates to {@see Cache_Controller::purge_all()} or
 * {@see Cache_Controller::purge_urls()} (static facades) so the per-request
 * `$purge_all_already_done` dedup is preserved without taking a Cache_Controller
 * dependency on this class.
 */
class Cache_Invalidation_Hooks implements Module_Interface {
	/**
	 * Posts purged in this request, by {@see self::purged_post_key()}. One change fires several post
	 * hooks; the post is purged once.
	 *
	 * @var array<string, true>
	 */
	private static $purged_posts = [];

	/**
	 * Post whose comment count WordPress is updating, by {@see self::purged_post_key()}. The update
	 * fires `clean_post_cache` and `edit_post` for it, which are not post edits.
	 *
	 * @var string
	 */
	private static $comment_count_post = '';

	/**
	 * Permalink and comment feeds each published post had before it was updated in this request, by
	 * {@see self::purged_post_key()}. The URLs to purge are read after the update, when the post can
	 * have other URLs or none.
	 *
	 * @var array<string, non-empty-list<string>>
	 */
	private static $urls_before_update = [];

	/**
	 * Whether each published post was listed to visitors before it was updated in this request, by
	 * {@see self::purged_post_key()}, see {@see self::is_listed_publicly()}.
	 *
	 * @var array<string, bool>
	 */
	private static $listed_before_update = [];

	/**
	 * Other content, comment and archive pages and the embed view each published post had before it was
	 * updated or deleted in this request, and every URL each trashed post being deleted had while
	 * published, by {@see self::purged_post_key()}. An update or the deletion can remove some of them.
	 *
	 * @var array<string, list<string>>
	 */
	private static $page_links_before_update = [];

	/**
	 * Status before trashing of each post being deleted, by {@see self::purged_post_key()}. Core
	 * deletes it right after `before_delete_post`, before the post's comments and the post itself.
	 *
	 * @var array<string, string>
	 */
	private static $deleted_posts_trash_status = [];

	/**
	 * Post of each revision being deleted, both by {@see self::purged_post_key()}.
	 *
	 * @var array<string, string>
	 */
	private static $deleted_revisions_posts = [];

	public function init() {
		// Programmatic purge entry point used by 3rd-party code.
		add_action( 'swcfpc_purge_cache', [ $this, 'purge_cache_programmatically' ], PHP_INT_MAX, 1 );

		// Comments.
		add_action( 'transition_comment_status', [ $this, 'purge_cache_when_comment_is_approved' ], PHP_INT_MAX, 3 );
		add_action( 'comment_post', [ $this, 'purge_cache_when_new_comment_is_added' ], PHP_INT_MAX, 3 );
		add_action( 'delete_comment', [ $this, 'purge_cache_when_comment_is_deleted' ], PHP_INT_MAX );
		add_filter( 'pre_wp_update_comment_count_now', [ $this, 'note_comment_count_update' ], PHP_INT_MAX, 3 );
		add_action( 'wp_update_comment_count', [ $this, 'purge_cache_on_comment_count_update' ], PHP_INT_MAX, 3 );

		// Theme / menu / customizer / permalinks / comment paging / page-builder generated CSS.
		$theme_actions = [
			'wp_update_nav_menu',
			'update_option_theme_mods_' . get_option( 'stylesheet' ),
			'avada_clear_dynamic_css_cache',
			// Fires without a post ID after Elementor deletes the generated CSS of every page.
			'elementor/core/files/clear_cache',
			'switch_theme',
			'customize_save_after',
			'permalink_structure_changed',
			// Each moves every post's comment pages to other URLs.
			'update_option_page_comments',
			'update_option_comments_per_page',
			'update_option_default_comments_page',
			'update_option_thread_comments',
		];

		foreach ( $theme_actions as $action ) {
			add_action( $action, [ $this, 'purge_cache_on_theme_edit' ], PHP_INT_MAX );
		}

		// Post lifecycle.
		$post_actions = [
			'deleted_post',
			'wp_trash_post',
			'clean_post_cache',
			'edit_post',
			'delete_attachment',
			'elementor/editor/after_save',
		];

		foreach ( $post_actions as $action ) {
			add_action( $action, [ $this, 'purge_cache_on_post_edit' ], PHP_INT_MAX, 1 );
		}

		// Core clears the posts-page setting at priority 10.
		add_action( 'before_delete_post', [ $this, 'note_posts_page_before_delete' ], 1, 1 );

		// Dispatch the tag-purge before the post row is gone so listeners can
		// still read post data (`deleted_post` fires after deletion and has no
		// way to look up the author / terms / type).
		add_action( 'before_delete_post', [ $this, 'purge_tags_before_delete_post' ], PHP_INT_MAX, 1 );
		add_action( 'before_delete_post', [ $this, 'note_deleted_revision' ], PHP_INT_MAX, 1 );
		add_filter( 'delete_post_metadata', [ $this, 'keep_trash_meta_of_revision_post' ], PHP_INT_MAX, 3 );
		add_action( 'after_delete_post', [ $this, 'forget_deleted_post' ], PHP_INT_MAX, 1 );

		add_action( 'transition_post_status', [ $this, 'purge_cache_when_post_is_published' ], PHP_INT_MAX, 3 );
		add_action( 'pre_post_update', [ $this, 'note_url_before_update' ], PHP_INT_MAX, 1 );
		// Before the purge that the same action starts, see the post actions above.
		add_action( 'wp_trash_post', [ $this, 'note_url_before_trash' ], 1, 1 );
	}

	/**
	 * Public API — `do_action( 'swcfpc_purge_cache', $urls )`. Empty/non-array `$urls`
	 * triggers a full purge, otherwise the listed URLs are purged. Bypasses the queue.
	 *
	 * @param array<int, string>|mixed $urls
	 * @return void
	 */
	public function purge_cache_programmatically( $urls ) {
		if ( ! is_array( $urls ) || count( $urls ) == 0 ) {
			Cache_Controller::purge_all( true, false );
		} else {
			Cache_Controller::purge_urls( $urls, false );
		}
	}

	/**
	 * @param string      $new_status
	 * @param string      $old_status
	 * @param \WP_Comment $comment
	 * @return void
	 */
	public function purge_cache_when_comment_is_approved( $new_status, $old_status, $comment ) {
		if ( Settings_Store::get_instance()->get( Constants::SETTING_PURGE_ON_COMMENT, 0 ) == 0 || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		if ( $old_status == $new_status || $new_status !== 'approved' ) {
			return;
		}

		$current_action = function_exists( 'current_action' ) ? current_action() : '';
		$post_id        = (int) $comment->comment_post_ID;

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		Cache_Controller::purge_urls( self::get_post_page_links( $post_id ) );
		self::dispatch_post_tag_purge( $post_id, [ 'scope' => 'comment' ] );

		Logger::log( 'cache_invalidation_hooks::purge_cache_when_comment_is_approved', "Purge Cloudflare cache for only post {$post_id} - Fired action: {$current_action}" );
	}

	/**
	 * @param int                  $comment_id
	 * @param int|string           $comment_approved
	 * @param array<string, mixed> $commentdata
	 * @return void
	 */
	public function purge_cache_when_new_comment_is_added( $comment_id, $comment_approved, $commentdata ) {
		if ( Settings_Store::get_instance()->get( Constants::SETTING_PURGE_ON_COMMENT, 0 ) == 0 || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		if ( ! isset( $commentdata['comment_post_ID'] ) ) {
			return;
		}

		$current_action = function_exists( 'current_action' ) ? current_action() : '';
		$post_id        = (int) $commentdata['comment_post_ID'];

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		Cache_Controller::purge_urls( self::get_post_page_links( $post_id ) );
		self::dispatch_post_tag_purge( $post_id, [ 'scope' => 'comment' ] );

		Logger::log( 'cache_invalidation_hooks::purge_cache_when_new_comment_is_added', "Purge Cloudflare cache for only post {$post_id} - Fired action: {$current_action}" );
	}

	/**
	 * @return void
	 */
	public function purge_cache_when_comment_is_deleted( int $comment_id ) {
		if ( Settings_Store::get_instance()->get( Constants::SETTING_PURGE_ON_COMMENT, 0 ) == 0 || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		$current_action = function_exists( 'current_action' ) ? current_action() : '';

		$comment = get_comment( $comment_id );
		$post_id = (int) $comment->comment_post_ID;

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		Cache_Controller::purge_urls( self::get_post_page_links( $post_id ) );
		self::dispatch_post_tag_purge( $post_id, [ 'scope' => 'comment' ] );

		Logger::log( 'cache_invalidation_hooks::purge_cache_when_comment_is_deleted', "Purge Cloudflare cache for only post {$post_id} - Fired action: {$current_action}" );
	}

	/**
	 * Purge descendants at their old paths and note a published post's URLs before an update, see {@see self::$urls_before_update}.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function note_url_before_update( int $post_id ) {
		self::purge_descendant_pages( $post_id );

		if ( 'publish' === get_post_status( $post_id ) ) {
			self::$listed_before_update[ self::purged_post_key( $post_id ) ]     = self::is_listed_publicly( $post_id );
			self::$urls_before_update[ self::purged_post_key( $post_id ) ]       = array_merge( [ (string) get_permalink( $post_id ) ], self::get_comment_feed_links( $post_id, (string) get_permalink( $post_id ) ) );
			self::$page_links_before_update[ self::purged_post_key( $post_id ) ] = self::get_other_page_links( $post_id );
		}
	}

	/**
	 * Snapshot the posts page before core clears its reading setting.
	 *
	 * @param int $post_id The post being deleted.
	 * @return void
	 */
	public function note_posts_page_before_delete( int $post_id ): void {
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $post_id ) {
			self::$page_links_before_update[ self::purged_post_key( $post_id ) ] = self::get_other_page_links( $post_id );
		}
	}

	/**
	 * Note the URLs of a published post that is about to be trashed. The purge for a trashed post runs
	 * on this action, while the post is still published, and is the only one of the request.
	 *
	 * @param int|\WP_Post $post The post or its ID, as `wp_trash_post()` was given it.
	 * @return void
	 */
	public function note_url_before_trash( $post ) {
		$post = get_post( $post );

		if ( $post instanceof \WP_Post ) {
			$this->note_url_before_update( $post->ID );
		}
	}

	/**
	 * @param string   $new_status
	 * @param string   $old_status
	 * @param \WP_Post $post
	 * @return void
	 */
	public function purge_cache_when_post_is_published( $new_status, $old_status, $post ) {
		$auto_purge       = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE );
		$auto_purge_whole = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE_WHOLE );

		if ( ( ! $auto_purge && ! $auto_purge_whole ) || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		$going_live   = in_array( $old_status, [ 'future', 'draft', 'pending' ], true ) && in_array( $new_status, [ 'publish', 'private' ], true );
		$being_hidden = 'publish' === $old_status && in_array( $new_status, [ 'future', 'draft', 'pending' ], true );

		if ( ( ! $going_live && ! $being_hidden ) || ! self::is_shown_with_its_product( $post->ID ) ) {
			return;
		}

		self::purge_post_visibility_change( $post->ID, $going_live, $auto_purge_whole );
	}

	/**
	 * Purge a post that went live or was hidden.
	 *
	 * @param int  $post_id          The post ID.
	 * @param bool $going_live       Whether the post went live, rather than being hidden.
	 * @param bool $auto_purge_whole Whether the "purge whole cache" auto-purge mode is on.
	 * @return void
	 */
	private static function purge_post_visibility_change( int $post_id, bool $going_live, bool $auto_purge_whole ): void {
		// Going live first fires clean_post_cache, which already purged the post. Hiding a post always purges.
		if ( $going_live && isset( self::$purged_posts[ self::purged_post_key( $post_id ) ] ) ) {
			// A whole-cache purge from clean_post_cache sends no tag purge; going live always did.
			if ( $auto_purge_whole ) {
				self::dispatch_post_tag_purge( $post_id );
			}

			return;
		}

		$current_action = function_exists( 'current_action' ) ? current_action() : '';

		// Every page that listed a hidden post (archives, feeds, widgets, search) shows it until purged.
		if ( $auto_purge_whole || ! $going_live ) {
			Cache_Controller::purge_all();
			self::dispatch_post_tag_purge( $post_id );
			Logger::log( 'cache_invalidation_hooks::purge_cache_when_post_is_published', "Purge whole cache (fired action: {$current_action}" );
			return;
		}

		Cache_Controller::purge_urls( self::get_post_related_links( $post_id ) );
		self::dispatch_post_tag_purge( $post_id );
		Logger::log( 'cache_invalidation_hooks::purge_cache_when_post_is_published', "Purge cache for only post id {$post_id} and related contents - Fired action: {$current_action}" );
	}

	/**
	 * @param mixed $post_id
	 * @return void
	 */
	public function purge_cache_on_post_edit( $post_id ) {
		$post_id        = (int) $post_id;
		$current_action = function_exists( 'current_action' ) ? current_action() : '';

		// A comment count update: purge_cache_on_comment_count_update() purges the post page. Checked
		// first, so the marker is cleared at the update's last hook also for a post purged already.
		if ( self::$comment_count_post === self::purged_post_key( $post_id ) && in_array( $current_action, [ 'clean_post_cache', 'edit_post' ], true ) ) {
			if ( 'edit_post' === $current_action ) {
				self::$comment_count_post = '';
			}

			return;
		}

		if ( isset( self::$purged_posts[ self::purged_post_key( $post_id ) ] ) ) {
			return;
		}

		// The pings cron (pingbacks, trackbacks, enclosures) records what was pinged, not content.
		if ( doing_action( 'do_pings' ) ) {
			return;
		}

		global $pagenow;
		if ( $pagenow === 'nav-menus.php' ) {
			return;
		}

		$auto_purge       = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE );
		$auto_purge_whole = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE_WHOLE );

		if ( ( ! $auto_purge && ! $auto_purge_whole ) || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		self::$purged_posts[ self::purged_post_key( $post_id ) ] = true;

		if ( self::needs_whole_purge( $post_id, $auto_purge_whole ) ) {
			Cache_Controller::purge_all();
			return;
		}

		if ( ! ( get_post( $post_id ) instanceof \WP_Post ) ) {
			return;
		}

		Cache_Controller::purge_urls( self::get_post_related_links( $post_id ) );
		self::dispatch_post_tag_purge( $post_id );
		Logger::log( 'cache_invalidation_hooks::purge_cache_on_post_edit', "Purge Cloudflare cache for only post id {$post_id} and related contents - Fired action: {$current_action}" );
	}

	/**
	 * Whether a post change purges the whole cache: in that auto-purge mode, or when a public post
	 * is withdrawn (made private, trashed, deleted, password-protected or moved to a type visitors
	 * cannot view), since any page can list it. Media are left out.
	 *
	 * @param int  $post_id          The post ID.
	 * @param bool $auto_purge_whole Whether the "purge whole cache" auto-purge mode is on.
	 * @return bool
	 */
	private static function needs_whole_purge( int $post_id, bool $auto_purge_whole ): bool {
		if ( $auto_purge_whole ) {
			return true;
		}

		if ( 'attachment' === get_post_type( $post_id ) ) {
			return false;
		}

		if ( doing_action( 'wp_trash_post' ) || doing_action( 'deleted_post' ) ) {
			return self::is_viewable_type( $post_id ) && self::is_public_before_removal( $post_id );
		}

		// Read before the save: the update can change the status, the password or the post type.
		return ! empty( self::$listed_before_update[ self::purged_post_key( $post_id ) ] ) && ! self::is_listed_publicly( $post_id );
	}

	/**
	 * Whether visitors can see a post on listing pages: published, without a password, of a viewable type.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private static function is_listed_publicly( int $post_id ): bool {
		return 'publish' === get_post_status( $post_id ) && '' === get_post_field( 'post_password', $post_id ) && self::is_viewable_type( $post_id );
	}

	/**
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private static function is_viewable_type( int $post_id ): bool {
		$post_type = get_post_type( $post_id );

		return is_string( $post_type ) && is_post_type_viewable( $post_type );
	}

	/**
	 * Whether a post being trashed or deleted was public: published, or published before it was
	 * trashed. A private post was never on a cached page.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private static function is_public_before_removal( int $post_id ): bool {
		$status = get_post_status( $post_id );

		if ( 'trash' === $status ) {
			$status = self::$deleted_posts_trash_status[ self::purged_post_key( $post_id ) ] ?? get_post_meta( $post_id, '_wp_trash_meta_status', true );
		}

		return 'publish' === $status;
	}

	/**
	 * Note the post whose comment count is about to be updated, see {@see self::$comment_count_post}.
	 *
	 * @param mixed $new_count The new count, or null to let WordPress count. Returned unchanged.
	 * @param mixed $old_count
	 * @param mixed $post_id
	 * @return mixed
	 */
	public function note_comment_count_update( $new_count, $old_count, $post_id ) {
		self::$comment_count_post = self::purged_post_key( (int) $post_id );

		return $new_count;
	}

	/**
	 * WordPress updates a post's comment count whenever one of its comments is added, edited,
	 * approved, unapproved, spammed, trashed or deleted, by any means (comment form, REST API,
	 * import), also when counting was deferred. Purge the post's own pages, as "Purge on comment"
	 * asks, instead of the related pages or the whole cache.
	 *
	 * @param mixed $post_id
	 * @param mixed $new_count The approved comment count after the change.
	 * @param mixed $old_count The approved comment count before the change, or before every deferred change.
	 * @return void
	 */
	public function purge_cache_on_comment_count_update( $post_id, $new_count = 0, $old_count = 0 ) {
		$post_id = (int) $post_id;

		if ( Settings_Store::get_instance()->get( Constants::SETTING_PURGE_ON_COMMENT, 0 ) == 0 || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		// Removed comments can empty several pages at once, e.g. a bulk moderation with counting deferred.
		Cache_Controller::purge_urls( self::get_post_page_links( $post_id, (int) $old_count ) );
		self::dispatch_post_tag_purge( $post_id, [ 'scope' => 'comment' ] );

		Logger::log( 'cache_invalidation_hooks::purge_cache_on_comment_count_update', "Purge Cloudflare cache for only post {$post_id} - comments changed" );
	}

	/**
	 * Key of a post in {@see self::$purged_posts}: post IDs repeat across the sites of a network.
	 *
	 * @param int $post_id The post ID.
	 * @return string
	 */
	private static function purged_post_key( int $post_id ): string {
		return get_current_blog_id() . ':' . $post_id;
	}

	/**
	 * @param mixed $post_id
	 * @return void
	 */
	public function purge_tags_before_delete_post( $post_id ) {
		$post_id = (int) $post_id;

		self::$deleted_posts_trash_status[ self::purged_post_key( $post_id ) ] = (string) get_post_meta( $post_id, '_wp_trash_meta_status', true );

		$auto_purge       = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE );
		$auto_purge_whole = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE_WHOLE );

		if ( ( ! $auto_purge && ! $auto_purge_whole ) || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		self::purge_descendant_pages( $post_id );

		if ( ! self::is_purgeable_post( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );

		// Core deletes the post's comments and meta before its URL purge on `deleted_post`.
		if ( $post instanceof \WP_Post ) {
			$own_links = 'trash' === $post->post_status ? self::get_trashed_post_published_links( $post ) : self::get_post_cache_links( $post_id );

			self::$page_links_before_update[ self::purged_post_key( $post_id ) ] = array_merge( self::$page_links_before_update[ self::purged_post_key( $post_id ) ] ?? [], $own_links );
		}

		self::dispatch_post_tag_purge( $post_id );
	}

	/**
	 * @param mixed $post_id
	 * @return void
	 */
	public function forget_deleted_post( $post_id ) {
		$key = self::purged_post_key( (int) $post_id );

		unset( self::$deleted_posts_trash_status[ $key ], self::$deleted_revisions_posts[ $key ], self::$page_links_before_update[ $key ] );
	}

	/**
	 * @param mixed $post_id
	 * @return void
	 */
	public function note_deleted_revision( $post_id ) {
		$revision_post_id = wp_is_post_revision( (int) $post_id );

		if ( is_int( $revision_post_id ) ) {
			self::$deleted_revisions_posts[ self::purged_post_key( (int) $post_id ) ] = self::purged_post_key( $revision_post_id );
		}
	}

	/**
	 * Keep a post's trash meta while one of its revisions is deleted: delete_post_meta() maps a
	 * revision to its post, so core would delete the status the post had before trashing.
	 *
	 * @param bool|null $delete   Whether to delete the meta; null lets core delete it.
	 * @param mixed     $post_id  The post ID.
	 * @param mixed     $meta_key The meta key.
	 * @return bool|null
	 */
	public function keep_trash_meta_of_revision_post( $delete, $post_id, $meta_key ) {
		if ( ! in_array( $meta_key, [ '_wp_trash_meta_status', '_wp_trash_meta_time' ], true ) ) {
			return $delete;
		}

		return in_array( self::purged_post_key( (int) $post_id ), self::$deleted_revisions_posts, true ) ? false : $delete;
	}

	/**
	 * Whether a change to the post can affect cached pages: it is published or private, or was
	 * before it was trashed, is not a revision, autosave or oEmbed cache entry, and, for a product
	 * variation, its product can affect cached pages too.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	public static function is_purgeable_post( int $post_id ): bool {
		$status = get_post_status( $post_id );

		if ( ! get_permalink( $post_id ) || ! in_array( $status, [ 'publish', 'trash', 'private' ], true ) ) {
			return false;
		}

		if ( 'trash' === $status && ! self::was_public_before_trash( $post_id ) ) {
			return false;
		}

		if ( is_int( wp_is_post_autosave( $post_id ) ) || is_int( wp_is_post_revision( $post_id ) ) ) {
			return false;
		}

		// WordPress refreshes an expired oEmbed cache while a page is viewed: not a content change.
		if ( 'oembed_cache' === get_post_type( $post_id ) ) {
			return false;
		}

		return self::is_shown_with_its_product( $post_id );
	}

	/**
	 * Whether the post is no product variation, or its product can affect cached pages. WooCommerce
	 * publishes an enabled variation whatever its product's status.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private static function is_shown_with_its_product( int $post_id ): bool {
		if ( 'product_variation' !== get_post_type( $post_id ) ) {
			return true;
		}

		$product_id = (int) wp_get_post_parent_id( $post_id );

		return $product_id > 0 && $product_id !== $post_id && self::is_purgeable_post( $product_id );
	}

	/**
	 * Whether a trashed post was public (published or private) before it was trashed. An attachment
	 * that inherits its status uses its parent's status.
	 *
	 * @param int $post_id The trashed post ID.
	 * @return bool
	 */
	private static function was_public_before_trash( int $post_id ): bool {
		$status = self::$deleted_posts_trash_status[ self::purged_post_key( $post_id ) ] ?? get_post_meta( $post_id, '_wp_trash_meta_status', true );

		// wp_delete_attachment() removes the meta before it fires `delete_attachment`.
		if ( in_array( $status, [ '', 'inherit' ], true ) && 'attachment' === get_post_type( $post_id ) ) {
			return self::is_attachment_parent_public( $post_id );
		}

		// Missing only when the post was trashed some other way: assume it was public.
		return in_array( $status, [ '', 'publish', 'private', 'inherit' ], true );
	}

	/**
	 * Whether an attachment that inherits its status was public, as get_post_status() decides it:
	 * unattached, or attached to a post that can affect cached pages.
	 *
	 * @param int $attachment_id The attachment ID.
	 * @return bool
	 */
	private static function is_attachment_parent_public( int $attachment_id ): bool {
		$parent_id = (int) wp_get_post_parent_id( $attachment_id );

		if ( $parent_id <= 0 || $parent_id === $attachment_id || ! get_post( $parent_id ) instanceof \WP_Post ) {
			return true;
		}

		return self::is_purgeable_post( $parent_id );
	}

	/**
	 * Signal that any tag-based caches associated with `$post_id` should be
	 * invalidated. Listeners (e.g. the pro Cache_Tags module) translate the
	 * post id into a tag set and dispatch the actual purge — when the listener
	 * is absent (free plugin or feature disabled), the call is a no-op.
	 *
	 * @param int                 $post_id
	 * @param array<string,mixed> $args Optional. `scope=comment` narrows the
	 *                                  invalidation to just the post tag.
	 *
	 * @return void
	 */
	private static function dispatch_post_tag_purge( $post_id, array $args = [] ) {
		do_action( 'spc_purge_post_tags', (int) $post_id, $args );
	}

	/**
	 * Purge the whole cache after a site-wide (theme-level) change: menu save, theme mods /
	 * customizer save, theme switch, permalink structure change, Avada dynamic CSS flush,
	 * Elementor generated-files clear.
	 *
	 * These changes affect every page, so a whole-cache purge is the default even when the
	 * "related pages only" auto-purge mode is enabled. Sites where that is too expensive
	 * (e.g. very large catalogues) can opt out per action through the
	 * `swcfpc_purge_cache_on_theme_edit` filter.
	 *
	 * @return void
	 */
	public function purge_cache_on_theme_edit() {
		$auto_purge       = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE );
		$auto_purge_whole = Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE_WHOLE );

		if ( ( ! $auto_purge && ! $auto_purge_whole ) || ! Settings_Store::get_instance()->is_cache_enabled() ) {
			return;
		}

		$current_action = function_exists( 'current_action' ) ? current_action() : '';

		/**
		 * Filters whether a theme-level change should purge the whole cache.
		 *
		 * @param bool   $should_purge     Whether to purge the whole cache. Default true.
		 * @param string $current_action   The WordPress action that triggered the purge
		 *                                 (e.g. `wp_update_nav_menu`, `customize_save_after`,
		 *                                 `switch_theme`, `permalink_structure_changed`,
		 *                                 `elementor/core/files/clear_cache`).
		 * @param bool   $auto_purge_whole Whether the "purge whole cache" auto-purge mode is
		 *                                 enabled. Return this value to only purge everything
		 *                                 when that mode is on.
		 */
		$should_purge = apply_filters( 'swcfpc_purge_cache_on_theme_edit', true, $current_action, $auto_purge_whole );

		if ( ! $should_purge ) {
			Logger::log( 'cache_invalidation_hooks::purge_cache_on_theme_edit', "Whole cache purge skipped by filter - Fired action: {$current_action}" );
			return;
		}

		Cache_Controller::purge_all();
		Logger::log( 'cache_invalidation_hooks::purge_cache_on_theme_edit', "Purge whole cache - Fired action: {$current_action}" );
	}

	/**
	 * Build the list of paginated archive URLs for a given base URL and item count.
	 *
	 * Up to 10 pages: a withdrawn post purges the whole cache, so an edit only needs the pages it most likely shows on.
	 *
	 * @param string $base_url   Un-paginated archive URL.
	 * @param int    $item_count Total number of items shown on the archive.
	 * @param bool   $all_pages  Whether to include every page when the archive's base URL can change.
	 *
	 * @return array<int, string>
	 */
	private static function get_paginated_urls( $base_url, $item_count, bool $all_pages = false ) {
		global $wp_rewrite;

		// The smaller of the plugin's page size (theme overrides) and WordPress's; -1 means unpaged.
		$page_sizes = array_filter(
			[ (int) Settings_Store::get_instance()->get( Constants::SETTING_POSTS_PER_PAGE ), (int) get_option( 'posts_per_page' ) ],
			static function ( int $size ): bool {
				return $size > 0;
			}
		);
		$per_page   = $page_sizes ? min( $page_sizes ) : 0;

		if ( $per_page <= 0 || $item_count <= 0 ) {
			return [];
		}

		// Purge an extra page to catch an archive page emptied by a removed post.
		$pages_number = ceil( $item_count / $per_page ) + 1;
		$max_pages    = $all_pages ? $pages_number : min( $pages_number, 10 );
		$urls         = [];

		for ( $i = 2; $i <= $max_pages; $i++ ) {
			// A query-string archive URL (plain permalinks, or a taxonomy without rewrites) pages with `paged`.
			if ( ! $wp_rewrite->using_permalinks() || false !== strpos( $base_url, '?' ) ) {
				$urls[] = add_query_arg( 'paged', $i, $base_url );
				continue;
			}
			$urls[] = trailingslashit( $base_url ) . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $i, 'paged' );
		}

		return $urls;
	}

	/**
	 * Build the list of URLs that should be purged when a given post changes.
	 *
	 * @param int $post_id
	 *
	 * @return array<int, string>
	 */
	public static function get_post_related_links( $post_id ) {
		$listofurls = apply_filters( 'swcfpc_post_related_url_init', [], $post_id );
		$post_type  = get_post_type( $post_id );

		$permalink          = get_permalink( $post_id );
		$urls_before_update = self::$urls_before_update[ self::purged_post_key( (int) $post_id ) ] ?? [];
		$listofurls         = array_merge( $listofurls, self::get_post_cache_links( (int) $post_id ) );

		// The update gave the post another URL (new slug or date) or takes it out of view: its cached pages are at the URLs it had.
		if ( $urls_before_update && ( $urls_before_update[0] !== $permalink || 'publish' !== get_post_status( $post_id ) || doing_action( 'wp_trash_post' ) ) ) {
			$listofurls = array_merge( $listofurls, array_diff( $urls_before_update, [ $permalink ] ) );
		}

		$listofurls = array_merge( $listofurls, array_diff( self::$page_links_before_update[ self::purged_post_key( (int) $post_id ) ] ?? [], $listofurls ) );

		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
			// Only a taxonomy with public archives has term pages to purge.
			if ( ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}

			$terms = get_the_terms( $post_id, $taxonomy->name );

			if ( empty( $terms ) || is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$term_link = get_term_link( $term );

				if ( is_wp_error( $term_link ) ) {
					continue;
				}

				$listofurls[] = $term_link;
				$listofurls   = array_merge(
					$listofurls,
					self::get_paginated_urls( $term_link, (int) $term->count ),
					self::get_archive_feed_links(
						$term_link,
						static function ( string $feed ) use ( $term ) {
							return get_term_feed_link( $term, $term->taxonomy, $feed );
						}
					)
				);
			}
		}

		$listofurls[] = get_author_posts_url( get_post_field( 'post_author', $post_id ) );
		$listofurls[] = get_author_feed_link( get_post_field( 'post_author', $post_id ) );

		$post          = get_post( $post_id );
		$trashed_links = $post instanceof \WP_Post && 'trash' === $post->post_status ? self::get_trashed_post_published_links( $post ) : [];
		$listofurls    = array_merge( $listofurls, $trashed_links, self::get_listing_archive_links( (int) $post_id, [] !== $trashed_links ) );

		if ( get_post_type_archive_link( $post_type ) == true ) {
			$listofurls[] = get_post_type_archive_link( $post_type );
			$listofurls[] = get_post_type_archive_feed_link( $post_type );
		}

		$published_posts_count = (int) wp_count_posts( 'post' )->publish;

		if ( defined( 'SWCFPC_HOME_PAGE_SHOWS_POSTS' ) && \SWCFPC_HOME_PAGE_SHOWS_POSTS ) {
			$home_url     = home_url( '/' );
			$listofurls[] = $home_url;

			// A static front page isn't paginated - only the "posts page" mode below is.
			if ( get_option( 'show_on_front' ) !== 'page' ) {
				$listofurls = array_merge( $listofurls, self::get_paginated_urls( $home_url, $published_posts_count ) );
			}
		}

		$posts_page_id = (int) get_option( 'page_for_posts', 0 );
		if ( $posts_page_id > 0 && get_option( 'show_on_front' ) === 'page' ) {
			$page_link = get_permalink( $posts_page_id );
			if ( is_string( $page_link ) && ! empty( $page_link ) ) {
				$listofurls[] = $page_link;
				$listofurls   = array_merge( $listofurls, self::get_paginated_urls( $page_link, $published_posts_count ) );
			}
		}

		return $listofurls;
	}

	/**
	 * Get every page and feed format of the author, date, site and post type archives that list or listed a
	 * public post. A post that was never public was never listed.
	 *
	 * @param int  $post_id        The post ID.
	 * @param bool $had_public_url Whether the trashed post had a public URL before it was trashed.
	 *
	 * @return list<string>
	 */
	private static function get_listing_archive_links( int $post_id, bool $had_public_url ): array {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || ( ! $had_public_url && 'publish' !== get_post_status( $post ) && ! isset( self::$urls_before_update[ self::purged_post_key( $post_id ) ] ) ) ) {
			return [];
		}

		$author      = (int) $post->post_author;
		$author_link = get_author_posts_url( $author );
		$links       = array_merge(
			self::get_paginated_urls( $author_link, (int) count_user_posts( $author, $post->post_type, true ) ),
			self::get_archive_feed_links(
				$author_link,
				static function ( string $feed ) use ( $author ) {
					return get_author_feed_link( $author, $feed );
				}
			)
		);

		// Posts are listed in the site feed and the date archives.
		if ( 'post' === $post->post_type ) {
			$site_feeds = self::get_archive_feed_links(
				home_url( '/' ),
				static function ( string $feed ): string {
					return get_feed_link( $feed );
				}
			);

			return array_merge( $links, $site_feeds, self::get_date_archive_links( $post ) );
		}

		$archive_link = get_post_type_archive_link( $post->post_type );

		if ( ! is_string( $archive_link ) ) {
			return $links;
		}

		$post_type = $post->post_type;

		return array_merge(
			$links,
			self::get_archive_feed_links(
				$archive_link,
				static function ( string $feed ) use ( $post_type ) {
					return get_post_type_archive_feed_link( $post_type, $feed );
				}
			)
		);
	}

	/**
	 * Get the year, month and day archives of a post's date, with every page.
	 *
	 * @param \WP_Post $post The post.
	 *
	 * @return list<string>
	 */
	private static function get_date_archive_links( \WP_Post $post ): array {
		[ $year, $month, $day ] = array_map( 'intval', explode( '-', substr( $post->post_date, 0, 10 ) ) ) + [ 0, 0, 0 ];

		// Drafts that were never dated have a zero date.
		if ( $year <= 0 || $month <= 0 || $day <= 0 ) {
			return [];
		}

		$archives = [
			get_year_link( $year )              => [ 'year' => $year ],
			get_month_link( $year, $month )     => [
				'year'     => $year,
				'monthnum' => $month,
			],
			get_day_link( $year, $month, $day ) => [
				'year'     => $year,
				'monthnum' => $month,
				'day'      => $day,
			],
		];
		$links    = [];

		foreach ( $archives as $archive_link => $date ) {
			$query = new \WP_Query(
				array_merge(
					$date,
					[
						'post_type'      => 'post',
						'post_status'    => 'publish',
						'posts_per_page' => 1,
						'fields'         => 'ids',
					]
				)
			);

			$links = array_merge( $links, [ (string) $archive_link ], self::get_paginated_urls( (string) $archive_link, (int) $query->found_posts ) );
		}

		return $links;
	}

	/**
	 * Get every feed format of an archive, and the aliases WordPress's rewrite rules accept.
	 *
	 * @param string                          $archive_link The archive URL.
	 * @param callable(string): (string|false) $feed_link    Core builder of the archive's feed URL for a feed type, '' for the default.
	 *
	 * @return list<string>
	 */
	private static function get_archive_feed_links( string $archive_link, callable $feed_link ): array {
		global $wp_rewrite;

		$pretty = get_option( 'permalink_structure' ) && false === strpos( $archive_link, '?' );
		$links  = [ $feed_link( '' ) ];

		foreach ( $wp_rewrite->feeds as $feed ) {
			$links[] = $feed_link( $feed );

			if ( $pretty ) {
				$links[] = trailingslashit( $archive_link ) . user_trailingslashit( $feed, 'feed' );
			}
		}

		return array_values( array_unique( array_filter( $links, 'is_string' ) ) );
	}

	/**
	 * Get the URLs a trashed post had while it was published: its permalink, its comments feed, its
	 * other content and comment pages and its embed view.
	 *
	 * Core gives a trashed post a plain `?p=<id>` permalink and a `__trashed` slug, so every URL
	 * is built from a published copy of the post that has the slug it had before it was trashed.
	 * A post that was neither published nor an attachment (`inherit`) before it was trashed, e.g. a draft,
	 * had no public URL, so it gets none.
	 *
	 * @param \WP_Post $post Trashed post.
	 *
	 * @return list<string>
	 */
	private static function get_trashed_post_published_links( \WP_Post $post ): array {
		// Core stores the status a post had before it was trashed; it is missing only when the post was trashed some other way.
		$status_before_trash = get_post_meta( $post->ID, '_wp_trash_meta_status', true );

		if ( is_string( $status_before_trash ) && ! in_array( $status_before_trash, [ '', 'publish', 'inherit' ], true ) ) {
			return [];
		}

		$desired_slug = get_post_meta( $post->ID, '_wp_desired_post_slug', true );
		$slug         = is_string( $desired_slug ) && $desired_slug !== ''
			? $desired_slug
			: (string) preg_replace( '/__trashed(?:-\d+)?$/', '', $post->post_name );

		// Without a slug, the permalink would point to an archive (e.g. `/feed/` or `/2026/10/`).
		if ( $slug === '' ) {
			return [];
		}

		$published_post              = clone $post;
		$published_post->post_status = 'publish';
		$published_post->post_name   = $slug;

		$permalink = get_permalink( $published_post );

		if ( ! is_string( $permalink ) || $permalink === '' ) {
			return [];
		}

		return array_merge( [ $permalink ], self::get_comment_feed_links( $post->ID, $permalink ), self::get_page_links_at( $published_post, $permalink ), [ self::get_embed_link( $permalink ) ] );
	}

	/**
	 * Get the pages a change to the post or its comments can make stale: its permalink and, while
	 * it is published, its other content and comment pages, embed view and posts-page archives.
	 *
	 * @param int $post_id         The post ID.
	 * @param int $comments_before Approved comments the post had before this change, when known.
	 *
	 * @return list<string>
	 */
	public static function get_post_page_links( int $post_id, int $comments_before = 0 ): array {
		$permalink = get_permalink( $post_id );

		return is_string( $permalink ) ? array_merge( [ $permalink ], self::get_other_page_links( $post_id, $comments_before ) ) : [];
	}

	/**
	 * Include feeds alongside every post page affected by lifecycle changes.
	 *
	 * @param int $post_id The post ID.
	 * @return list<string>
	 */
	private static function get_post_cache_links( int $post_id ): array {
		$links = self::get_post_page_links( $post_id );

		return $links ? array_merge( $links, self::get_comment_feed_links( $post_id, $links[0] ) ) : [];
	}

	/**
	 * Include canonical feeds and the format aliases accepted by WordPress's rewrite rules.
	 * The supplied permalink can be the path a trashed post had while published.
	 *
	 * @param int    $post_id   The post ID.
	 * @param string $permalink The current or former permalink.
	 * @return list<string>
	 */
	private static function get_comment_feed_links( int $post_id, string $permalink ): array {
		global $wp_rewrite;

		$pretty  = get_option( 'permalink_structure' ) && false === strpos( $permalink, '?' );
		$current = ! $pretty || $permalink === get_permalink( $post_id );
		$links   = $current
			? [ get_post_comments_feed_link( $post_id ) ]
			: [ trailingslashit( $permalink ) . user_trailingslashit( $wp_rewrite->feed_base, 'single_feed' ) ];

		foreach ( $wp_rewrite->feeds as $feed ) {
			if ( $current ) {
				$links[] = get_post_comments_feed_link( $post_id, $feed );
			}

			if ( $pretty ) {
				$links[] = trailingslashit( $permalink ) . user_trailingslashit( $wp_rewrite->feed_base . '/' . $feed, 'single_feed' );
				$links[] = trailingslashit( $permalink ) . user_trailingslashit( $feed, 'single_feed' );
			}
		}

		return array_values( array_unique( $links ) );
	}

	/**
	 * Core can move descendants without firing their post-update hooks.
	 *
	 * @param int $post_id The ancestor before its path changes.
	 * @return void
	 */
	private static function purge_descendant_pages( int $post_id ): void {
		if ( ! Settings_Store::get_instance()->is_cache_enabled() || ( ! Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE ) && ! Settings_Manager::is_on( Constants::SETTING_AUTO_PURGE_WHOLE ) ) ) {
			return;
		}

		$post  = get_post( $post_id );
		$links = $post instanceof \WP_Post ? self::get_descendant_page_links( $post ) : [];

		if ( $links ) {
			Cache_Controller::purge_urls( $links );
		}
	}

	/**
	 * Get public descendants' pages and comment feeds before an ancestor changes their paths.
	 *
	 * @param \WP_Post $post The post.
	 *
	 * @return list<string>
	 */
	private static function get_descendant_page_links( \WP_Post $post ): array {
		$parents = [ $post->ID ];
		$seen    = [ $post->ID => true ];
		$links   = [];

		while ( $parents ) {
			$descendants = get_posts(
				[
					'post_parent__in' => $parents,
					'post_type'       => [ $post->post_type, 'attachment' ],
					'post_status'     => array_keys( get_post_stati() ),
					'numberposts'     => -1,
				]
			);
			$parents     = [];

			foreach ( $descendants as $descendant ) {
				if ( isset( $seen[ $descendant->ID ] ) ) {
					continue;
				}

				$seen[ $descendant->ID ] = true;
				$parents[]               = $descendant->ID;

				if ( 'publish' !== get_post_status( $descendant ) ) {
					continue;
				}

				$links = array_merge( $links, self::get_post_cache_links( $descendant->ID ) );
			}
		}

		return $links;
	}

	/**
	 * Get the other pages of a published post: its content pages after the first, its comment
	 * pages, its embed view and its archive pages when it is the posts page.
	 *
	 * @param int $post_id         The post ID.
	 * @param int $comments_before Approved comments the post had before this change, when known.
	 *
	 * @return list<string>
	 */
	private static function get_other_page_links( int $post_id, int $comments_before = 0 ): array {
		$post      = get_post( $post_id );
		$permalink = get_permalink( $post_id );

		if ( ! $post instanceof \WP_Post || ! is_string( $permalink ) || 'publish' !== get_post_status( $post ) ) {
			return [];
		}

		$links = array_merge( self::get_page_links_at( $post, $permalink, $comments_before ), [ self::get_embed_link( $permalink ) ] );

		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $post_id ) {
			$links = array_merge( $links, self::get_paginated_urls( $permalink, (int) wp_count_posts( 'post' )->publish, true ) );
		}

		return $links;
	}

	/**
	 * Get the content pages after the first and the comment pages of a published post at a
	 * permalink it has or had, as `_wp_link_page()` and `get_comments_pagenum_link()` build them.
	 *
	 * @param \WP_Post $post            The post, as published.
	 * @param string   $permalink       The post's permalink.
	 * @param int      $comments_before Approved comments the post had before this change, when known.
	 *
	 * @return list<string>
	 */
	private static function get_page_links_at( \WP_Post $post, string $permalink, int $comments_before = 0 ): array {
		global $wp_rewrite;

		$using_permalinks = $wp_rewrite->using_permalinks();
		$postdata         = ( new \WP_Query() )->generate_postdata( $post );
		$content_pages    = is_array( $postdata ) ? (int) $postdata['numpages'] : 1;
		$is_front_page    = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $post->ID;
		$page_base        = $is_front_page ? $wp_rewrite->pagination_base . '/' : '';
		$links            = [];

		for ( $i = 2; $i <= $content_pages; $i++ ) {
			$links[] = get_option( 'permalink_structure' )
				? trailingslashit( $permalink ) . user_trailingslashit( $page_base . $i, 'single_paged' )
				: add_query_arg( 'page', $i, $permalink );
		}

		foreach ( self::get_comment_page_numbers( $post->ID, $comments_before ) as $i ) {
			$links[] = $using_permalinks
				? user_trailingslashit( trailingslashit( $permalink ) . $wp_rewrite->comments_pagination_base . '-' . $i, 'commentpaged' )
				: add_query_arg( 'cpage', $i, $permalink );
		}

		return $links;
	}

	/**
	 * Get the numbers of a post's comment pages that have their own URL. The count is read after
	 * this change, so one more page is added to catch the page a removed comment emptied.
	 *
	 * @param int $post_id         The post ID.
	 * @param int $comments_before Approved comments the post had before this change, when known.
	 *
	 * @return list<int>
	 */
	private static function get_comment_page_numbers( int $post_id, int $comments_before ): array {
		$per_page = (int) get_option( 'comments_per_page' );

		if ( ! get_option( 'page_comments' ) || $per_page <= 0 ) {
			return [];
		}

		// Threaded comments are paged by their top-level comments.
		$query = [
			'post_id' => $post_id,
			'count'   => true,
			'parent'  => get_option( 'thread_comments' ) ? 0 : '',
		];

		$last_page = (int) ceil( max( self::count_public_comments( $query ), $comments_before ) / $per_page ) + 1;

		// With the newest page first, the post URL shows the last page and every other page has a URL.
		$first_page = 'newest' === get_option( 'default_comments_page' ) ? 1 : 2;

		return $first_page <= $last_page ? range( $first_page, $last_page ) : [];
	}

	/**
	 * Count a post's approved comments, and those that were approved before the post was trashed:
	 * core moves them to `post-trashed`.
	 *
	 * @param array{post_id: int, count: true, parent: 0|''} $query Comment query arguments.
	 *
	 * @return int
	 */
	private static function count_public_comments( array $query ): int {
		$count = (int) get_comments( array_merge( $query, [ 'status' => 'approve' ] ) );

		$statuses_before_trash = get_post_meta( $query['post_id'], '_wp_trash_meta_comments_status', true );
		$approved_before_trash = is_array( $statuses_before_trash ) ? array_keys( array_map( 'strval', $statuses_before_trash ), '1', true ) : [];

		if ( [] === $approved_before_trash ) {
			return $count;
		}

		return $count + (int) get_comments(
			array_merge(
				$query,
				[
					'status'      => 'post-trashed',
					'comment__in' => $approved_before_trash,
				]
			)
		);
	}

	/**
	 * Get the embed view URL of a post at its permalink, as `get_post_embed_url()` builds it.
	 *
	 * @param string $permalink The post's permalink.
	 *
	 * @return string
	 */
	private static function get_embed_link( string $permalink ): string {
		return get_option( 'permalink_structure' )
			? trailingslashit( $permalink ) . user_trailingslashit( 'embed' )
			: add_query_arg( 'embed', 'true', $permalink );
	}
}
