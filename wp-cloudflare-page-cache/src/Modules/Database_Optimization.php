<?php

namespace SPC\Modules;

use SPC\Constants;
use SPC\Services\Settings_Store;

class Database_Optimization implements Module_Interface {

	/**
	 * Event intervals
	 * @var array<string, array<string, callable>> $intervals
	 */
	private $intervals = array();

	const NEVER            = 'never';
	const DAILY            = 'daily';
	const WEEKLY           = 'weekly';
	const MONTHLY          = 'monthly';
	const COUNTS_CACHE_KEY = 'spc_database_optimization_counts';
	const COUNTS_CACHE_TTL = MINUTE_IN_SECONDS;
	const ERROR_CODE       = 'spc_database_optimization_failed';

	/**
	 * Per-site tables every WordPress version creates; later core tables may be missing from a never-upgraded copy.
	 */
	private const CORE_SITE_TABLES = array( 'options', 'posts', 'comments', 'links' );

	/**
	 * Database_Optimization constructor.
	 *
	 * Initializes the intervals array with database optimization callbacks.
	 */
	public function __construct() {
		$this->intervals = array(
			Constants::SETTING_ALL_TRANSIENT_INTERVAL   => array(
				'callback' => array( $this, 'remove_transients' ),
			),
			Constants::SETTING_POST_REVISION_INTERVAL   => array(
				'callback' => array( $this, 'remove_revision_posts' ),
			),
			Constants::SETTING_AUTO_DRAFT_POST_INTERVAL => array(
				'callback' => array( $this, 'remove_draft_posts' ),
			),
			Constants::SETTING_TRASHED_POST_INTERVAL    => array(
				'callback' => array( $this, 'remove_trashed_posts' ),
			),
			Constants::SETTING_SPAM_COMMENT_INTERVAL    => array(
				'callback' => array( $this, 'remove_spam_comments' ),
			),
			Constants::SETTING_TRASHED_COMMENT_INTERVAL => array(
				'callback' => array( $this, 'remove_trashed_comments' ),
			),
			Constants::SETTING_OPTIMIZE_TABLE_INTERVAL  => array(
				'callback' => array( $this, 'optimize_database_table' ),
			),
		);
	}

	/**
	 * Get the schedule options.
	 *
	 * @return array<string, string>
	 */
	public static function get_schedule_options() {
		return array(
			self::NEVER   => __( 'Never', 'wp-cloudflare-page-cache' ),
			self::DAILY   => __( 'Daily', 'wp-cloudflare-page-cache' ),
			self::WEEKLY  => __( 'Weekly', 'wp-cloudflare-page-cache' ),
			self::MONTHLY => __( 'Monthly', 'wp-cloudflare-page-cache' ),
		);
	}

	/**
	 * Initialize the module.
	 *
	 * Sets up action hooks for all database optimization intervals.
	 *
	 * @return void
	 */
	public function init() {

		foreach ( $this->intervals as $interval => $args ) {
			$hook = $this->event_hook( $interval );
			add_action( $hook, $args['callback'] );

			// For backward compatibility.
			$_hook = str_replace( 'swcfpc_', '', $hook );
			add_action( $_hook, array( $this, 'legacy_action_scheduler' ) );
		}
	}

	/**
	 * Setup cron for database optimization actions.
	 *
	 * Schedules or unschedules recurring actions based on settings.
	 *
	 * @return void
	 */
	public function setup_cron() {
		$settings = Settings_Store::get_instance();

		foreach ( $this->intervals as $interval => $args ) {
			$recurrence = $settings->get( $interval );
			if ( $recurrence === 'never' ) {
				as_unschedule_action( $this->event_hook( $interval ), [], Constants::ACTION_SCHEDULER_GROUP );
			} else {
				$hook = $this->event_hook( $interval );
				$this->schedule_event( $hook, $recurrence );
			}
		}
	}


	/**
	 * Schedule the event.
	 *
	 * @param string $hook hook for event schedule.
	 * @param string $recurrence recurrence for the event.
	 * @return void
	 */
	private function schedule_event( $hook, $recurrence ) {
		if ( $recurrence === self::NEVER ) {
			as_unschedule_action( $hook, [], Constants::ACTION_SCHEDULER_GROUP );
			return;
		}
		$recurrence_time = $this->recurrence_time( $recurrence );
		if ( as_has_scheduled_action( $hook, [], Constants::ACTION_SCHEDULER_GROUP ) ) {
			$action = as_get_scheduled_actions(
				[
					'hook'   => $hook,
					'group'  => Constants::ACTION_SCHEDULER_GROUP,
					'status' => 'pending',
				]
			);
			//Here we check if the action is already scheduled and if the recurrence is different, we unschedule it
			if ( ! empty( $action ) ) {
				$action = reset( $action );
				if ( $action->get_schedule()->get_recurrence() !== $recurrence_time ) {
					as_unschedule_action( $hook, [], Constants::ACTION_SCHEDULER_GROUP );
				}
			}
		}
		as_schedule_recurring_action( time(), $recurrence_time, $hook, [], Constants::ACTION_SCHEDULER_GROUP, true );
	}

	/**
	 * Get the time for the recurrence.
	 *
	 * @param string $recurrence The recurrence interval (monthly, weekly, daily).
	 * @return int The time in seconds for the recurrence interval.
	 */
	public function recurrence_time( string $recurrence ): int {
		switch ( $recurrence ) {
			case self::MONTHLY:
				return MONTH_IN_SECONDS;
			case self::WEEKLY:
				return WEEK_IN_SECONDS;
			case self::DAILY:
				return DAY_IN_SECONDS;
			case self::NEVER:
				return 0;
			default:
				return DAY_IN_SECONDS;
		}
	}


	/**
	 * Create event hook.
	 *
	 * Transforms the interval setting name into a hook name.
	 *
	 * @param string $hook The original hook name.
	 * @return string The transformed hook name.
	 */
	private function event_hook( $hook ) {
		return 'swcfpc_' . str_replace( '_interval', '', $hook );
	}

	/**
	 * Execute paginated database query with callback processing.
	 *
	 * Pages by the last selected key instead of OFFSET, because the callback deletes the rows it receives.
	 *
	 * @param string                      $query_template SQL query template with placeholders for the key cursor, then LIMIT.
	 * @param int|string                  $cursor         Key value preceding the first row to select.
	 * @param callable(list<string>): int $callback       Function to process each batch of keys, returning the number processed.
	 * @param int                         $batch_size     Number of records to process per batch.
	 * @return int Total number of items processed.
	 * @throws \Exception When a batch query fails.
	 */
	private function paginated_query( string $query_template, $cursor, callable $callback, int $batch_size = 100 ): int {
		global $wpdb;
		$total = 0;
		do {
			$query = $wpdb->get_col(
				$wpdb->prepare(
					$query_template, //phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					$cursor,
					$batch_size
				)
			);

			if ( '' !== $wpdb->last_error ) {
				throw new \Exception( $wpdb->last_error );
			}

			if ( $query ) {
				$total += call_user_func( $callback, $query );
				$cursor = end( $query );
			}
		} while ( count( $query ) === $batch_size );

		return $total;
	}

	/**
	 * Count one deletion attempt.
	 *
	 * A falsy result without a database error is a skip (e.g. refused via `pre_delete_post`), not a failure.
	 *
	 * @param bool $deleted Whether the item was deleted.
	 * @return int 1 when deleted, 0 when skipped.
	 * @throws \Exception When the database rejected the deletion.
	 */
	private function count_deletion( bool $deleted ): int {
		global $wpdb;

		if ( $deleted ) {
			return 1;
		}

		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( $wpdb->last_error );
		}

		return 0;
	}

	/**
	 * Get cleanup counts for each optimization action.
	 *
	 * @return array<string, int>
	 */
	public function get_cleanup_counts() {
		$cached_counts = get_transient( self::COUNTS_CACHE_KEY );

		if ( is_array( $cached_counts ) ) {
			return $cached_counts;
		}

		$counts = array(
			Constants::SETTING_POST_REVISION_INTERVAL   => $this->count_revision_posts(),
			Constants::SETTING_AUTO_DRAFT_POST_INTERVAL => $this->count_draft_posts(),
			Constants::SETTING_TRASHED_POST_INTERVAL    => $this->count_trashed_posts(),
			Constants::SETTING_SPAM_COMMENT_INTERVAL    => $this->count_spam_comments(),
			Constants::SETTING_TRASHED_COMMENT_INTERVAL => $this->count_trashed_comments(),
			Constants::SETTING_ALL_TRANSIENT_INTERVAL   => $this->count_transients(),
		);

		set_transient( self::COUNTS_CACHE_KEY, $counts, self::COUNTS_CACHE_TTL );

		return $counts;
	}

	/**
	 * Clear cached cleanup counts.
	 *
	 * @return void
	 */
	public function clear_cleanup_counts_cache() {
		delete_transient( self::COUNTS_CACHE_KEY );
	}

	/**
	 * Count post revisions available for cleanup.
	 *
	 * @return int
	 */
	private function count_revision_posts() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'revision'" );
	}

	/**
	 * Count auto-draft posts available for cleanup.
	 *
	 * @return int
	 */
	private function count_draft_posts() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = 'auto-draft'" );
	}

	/**
	 * Count trashed posts available for cleanup.
	 *
	 * @return int
	 */
	private function count_trashed_posts() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_status = 'trash'" );
	}

	/**
	 * Count spam comments available for cleanup.
	 *
	 * @return int
	 */
	private function count_spam_comments() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_approved = 'spam'" );
	}

	/**
	 * Count trashed comments available for cleanup.
	 *
	 * @return int
	 */
	private function count_trashed_comments() {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_approved IN ('trash', 'post-trashed')" );
	}

	/**
	 * Count transients available for cleanup.
	 *
	 * @return int
	 */
	private function count_transients() {
		global $wpdb;

		$transient_like         = $wpdb->esc_like( '_transient_' ) . '%';
		$transient_timeout_like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		$site_transient_like    = $wpdb->esc_like( '_site_transient_' ) . '%';
		$site_timeout_like      = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $wpdb->options
				WHERE (option_name LIKE %s AND option_name NOT LIKE %s)
					OR (option_name LIKE %s AND option_name NOT LIKE %s)",
				$transient_like,
				$transient_timeout_like,
				$site_transient_like,
				$site_timeout_like
			)
		);
	}

	/**
	 * Optimize entire database.
	 *
	 * Executes all database optimization methods.
	 *
	 * @return string|\WP_Error Success message, or the errors of every failed step.
	 */
	public function remove_all() {
		$errors = new \WP_Error();

		foreach ( $this->intervals as $interval ) {
			$result = call_user_func( $interval['callback'] );

			if ( is_wp_error( $result ) ) {
				$errors->merge_from( $result );
			}
		}

		if ( $errors->has_errors() ) {
			return $errors;
		}

		return __( 'Database optimized successfully', 'wp-cloudflare-page-cache' );
	}

	/**
	 * Remove post's revisions.
	 *
	 * Removes all post revisions from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed revisions, or the error.
	 */
	public function remove_revision_posts() {
		try {
			global $wpdb;

			$posts = $this->paginated_query(
				"SELECT ID FROM $wpdb->posts WHERE post_type = 'revision' AND ID > %d ORDER BY ID LIMIT %d",
				0,
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $id ) {
						$count += $this->count_deletion( wp_delete_post_revision( intval( $id ) ) instanceof \WP_Post );
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed post revisions.
				_n( '%d post revision removed.', '%d post revisions removed.', $posts, 'wp-cloudflare-page-cache' ),
				$posts
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing post revisions. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Remove draft posts.
	 *
	 * Removes all auto-draft posts from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed drafts, or the error.
	 */
	public function remove_draft_posts() {
		try {
			global $wpdb;

			$posts = $this->paginated_query(
				"SELECT ID FROM $wpdb->posts WHERE post_status = 'auto-draft' AND ID > %d ORDER BY ID LIMIT %d",
				0,
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $id ) {
						$count += $this->count_deletion( wp_delete_post( intval( $id ), true ) instanceof \WP_Post );
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed auto draft posts.
				__( '%d auto-draft posts removed.', 'wp-cloudflare-page-cache' ),
				$posts
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing auto-draft posts. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Remove trashed posts.
	 *
	 * Removes all trashed posts from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed posts, or the error.
	 */
	public function remove_trashed_posts() {
		try {
			global $wpdb;

			$posts = $this->paginated_query(
				"SELECT ID FROM $wpdb->posts WHERE post_status = 'trash' AND ID > %d ORDER BY ID LIMIT %d",
				0,
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $id ) {
						$count += $this->count_deletion( wp_delete_post( intval( $id ), true ) instanceof \WP_Post );
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed trashed posts.
				__( '%d trashed posts removed.', 'wp-cloudflare-page-cache' ),
				$posts,
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing trashed posts. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Remove spam comments.
	 *
	 * Removes all spam comments from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed comments, or the error.
	 */
	public function remove_spam_comments() {
		try {
			global $wpdb;

			$comments = $this->paginated_query(
				"SELECT comment_ID FROM $wpdb->comments WHERE comment_approved = 'spam' AND comment_ID > %d ORDER BY comment_ID LIMIT %d",
				0,
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $id ) {
						$count += $this->count_deletion( wp_delete_comment( intval( $id ), true ) );
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed spam comments.
				__( '%d spam comments removed.', 'wp-cloudflare-page-cache' ),
				$comments
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing spam comments. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Remove trashed comments.
	 *
	 * Removes all trashed and post-trashed comments from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed comments, or the error.
	 */
	public function remove_trashed_comments() {
		try {
			global $wpdb;

			$comments = $this->paginated_query(
				"SELECT comment_ID FROM $wpdb->comments WHERE (comment_approved = 'trash' OR comment_approved = 'post-trashed') AND comment_ID > %d ORDER BY comment_ID LIMIT %d",
				0,
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $id ) {
						$count += $this->count_deletion( wp_delete_comment( intval( $id ), true ) );
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed trashed comments.
				__( '%d trashed comments removed.', 'wp-cloudflare-page-cache' ),
				$comments
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing trashed comments. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Remove transients.
	 *
	 * Removes all transients and site transients from the database in batches.
	 *
	 * @return string|\WP_Error Success message with count of removed transients, or the error.
	 */
	public function remove_transients() {
		try {
			global $wpdb;

			$transient_like         = $wpdb->esc_like( '_transient_' ) . '%';
			$transient_timeout_like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
			$site_transient_like    = $wpdb->esc_like( '_site_transient_' ) . '%';
			$site_timeout_like      = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';

			$transients = $this->paginated_query(
				"SELECT option_name FROM $wpdb->options
				WHERE ((option_name LIKE '$transient_like' AND option_name NOT LIKE '$transient_timeout_like')
					OR (option_name LIKE '$site_transient_like' AND option_name NOT LIKE '$site_timeout_like'))
					AND option_name > %s
				ORDER BY option_name
				LIMIT %d",
				'',
				function ( $batch ) {
					$count = 0;
					foreach ( $batch as $option_name ) {
						// Only the start of the option name is the prefix: a transient's own name can hold the same text.
						if ( 0 === strpos( $option_name, '_site_transient_' ) ) {
							$count += $this->count_deletion( delete_site_transient( substr( $option_name, strlen( '_site_transient_' ) ) ) );
						} else {
							$count += $this->count_deletion( delete_transient( substr( $option_name, strlen( '_transient_' ) ) ) );
						}
					}
					return $count;
				}
			);

			return sprintf(
				// translators: %d is number of removed transients.
				__( '%d transients removed.', 'wp-cloudflare-page-cache' ),
				$transients,
			);
		} catch ( \Exception $e ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while removing transients. Error: %s', 'wp-cloudflare-page-cache' ),
					$e->getMessage()
				)
			);
		}
	}

	/**
	 * Optimize database tables.
	 *
	 * Optimizes the current site's non-InnoDB database tables that have free space.
	 *
	 * @return string|\WP_Error Success message with count of optimized tables, or the error.
	 */
	public function optimize_database_table() {
		$tables = 0;
		$errors = array();

		try {
			foreach ( $this->get_optimizable_tables() as $table_name ) {
				try {
					$tables += (int) $this->optimize_table( $table_name );
				} catch ( \Exception $e ) {
					$errors[] = $table_name . ': ' . $e->getMessage();
				}
			}
		} catch ( \Exception $e ) {
			$errors[] = $e->getMessage();
		}

		if ( ! empty( $errors ) ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					// translators: %s is error.
					__( 'An error occurred while optimizing the table. Error: %s', 'wp-cloudflare-page-cache' ),
					implode( '; ', $errors )
				)
			);
		}

		if ( $tables > 0 ) {
			return sprintf(
			// translators: %d is the number of optimized database tables.
				_n( '%d database table optimized.', '%d database tables optimized.', $tables, 'wp-cloudflare-page-cache' ),
				$tables
			);
		}

		return __( 'No database tables are eligible for optimization.', 'wp-cloudflare-page-cache' );
	}

	/**
	 * Get the current site's non-InnoDB tables that have free space.
	 *
	 * @return list<string> Table names.
	 * @throws \Exception When the table list cannot be read.
	 */
	private function get_optimizable_tables(): array {
		global $wpdb;

		if ( ! defined( 'DB_NAME' ) ) {
			return array();
		}

		/** @var list<string> $tables */
		$tables = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT table_name FROM information_schema.tables WHERE table_schema = %s AND table_name LIKE %s AND Engine <> 'InnoDB' AND data_free > 0",
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);

		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( $wpdb->last_error );
		}

		$tables = $this->exclude_other_installations( $tables, DB_NAME );

		return is_multisite() ? $this->exclude_network_tables( $tables ) : $tables;
	}

	/**
	 * Drop the tables of other WordPress installations whose prefix extends the current one (e.g. `wp_qa2_` under `wp_`).
	 *
	 * @param list<string> $tables Table names matching the current site's prefix.
	 * @param string       $schema Database holding the tables.
	 * @return list<string>
	 * @throws \Exception When the table list cannot be read.
	 */
	private function exclude_other_installations( array $tables, string $schema ): array {
		global $wpdb;

		/** @var list<string> $schema_tables */
		$schema_tables = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT table_name FROM information_schema.tables WHERE table_schema = %s AND table_name LIKE %s',
				$schema,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			)
		);

		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( $wpdb->last_error );
		}

		$other_prefixes = $this->find_other_installation_prefixes( $schema_tables );

		return array_values(
			array_filter(
				$tables,
				function ( string $table ) use ( $other_prefixes ): bool {
					foreach ( $other_prefixes as $other_prefix ) {
						if ( 0 === strpos( strtolower( $table ), $other_prefix ) ) {
							return false;
						}
					}

					return true;
				}
			)
		);
	}

	/**
	 * Find the prefixes, longer than the current one, under which every `CORE_SITE_TABLES` table exists.
	 *
	 * Names are compared in lowercase: with `lower_case_table_names` the schema reports them lowercased.
	 *
	 * @param list<string> $schema_tables Table names matching the current site's prefix.
	 * @return list<string> Lowercase prefixes.
	 */
	private function find_other_installation_prefixes( array $schema_tables ): array {
		global $wpdb;

		$existing   = array_flip( array_map( 'strtolower', $schema_tables ) );
		$own_prefix = strtolower( $wpdb->prefix );

		$other_prefixes = array();
		foreach ( $schema_tables as $table ) {
			$table = strtolower( $table );
			$stem  = substr( $table, 0, -strlen( 'options' ) );

			if ( $stem . 'options' !== $table || $stem === $own_prefix ) {
				continue;
			}

			foreach ( self::CORE_SITE_TABLES as $core_table ) {
				if ( ! isset( $existing[ $stem . $core_table ] ) ) {
					continue 2;
				}
			}

			$other_prefixes[] = $stem;
		}

		return $other_prefixes;
	}

	/**
	 * Drop the network-wide tables and, on the main site, the other sites' tables its prefix also matches.
	 *
	 * @param list<string> $tables Table names matching the current site's prefix.
	 * @return list<string>
	 */
	private function exclude_network_tables( array $tables ): array {
		global $wpdb;

		$global_tables     = array_map( 'strtolower', $wpdb->tables( 'global' ) );
		$site_table_prefix = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(\d+)_/i';
		$is_main_prefix    = $wpdb->prefix === $wpdb->base_prefix;

		return array_values(
			array_filter(
				$tables,
				function ( string $table ) use ( $global_tables, $site_table_prefix, $is_main_prefix ): bool {
					if ( in_array( strtolower( $table ), $global_tables, true ) ) {
						return false;
					}

					if ( ! $is_main_prefix || ! preg_match( $site_table_prefix, $table, $match ) ) {
						return true;
					}

					// Digit-led plugin tables (e.g. `404_to_301`) belong to the main site unless a site has that ID.
					$site = get_site( (int) $match[1] );

					return null === $site || get_current_blog_id() === (int) $site->blog_id;
				}
			)
		);
	}

	/**
	 * Optimize a single table.
	 *
	 * MySQL reports a failed OPTIMIZE as an `Error` result row, not as a query error.
	 *
	 * @param string $table_name Table to optimize.
	 * @return bool Whether MySQL reported the table as optimized.
	 * @throws \Exception When the table could not be optimized.
	 */
	private function optimize_table( string $table_name ): bool {
		global $wpdb;

		/** @var list<array{Table: string, Op: string, Msg_type: string, Msg_text: string}> $results */
		$results = (array) $wpdb->get_results( $wpdb->prepare( 'OPTIMIZE TABLE %i', $table_name ), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( $wpdb->last_error );
		}

		$optimized = false;
		foreach ( $results as $result ) {
			if ( 0 === strcasecmp( $result['Msg_type'], 'error' ) ) {
				throw new \Exception( $result['Msg_text'] );
			}

			$optimized = $optimized || 'OK' === $result['Msg_text'];
		}

		return $optimized;
	}

	/**
	 * Remove cron events.
	 *
	 * Unschedules all database optimization cron events.
	 *
	 * @return void
	 */
	public function delete_events() {
		foreach ( $this->intervals as $interval => $args ) {
			$hook = $this->event_hook( $interval );
			as_unschedule_action( $hook, [], Constants::ACTION_SCHEDULER_GROUP );
		}
	}

	/**
	 * Legacy Action Scheduler compatibility.
	 *
	 * Maps Action Scheduler hooks to legacy hooks for backward compatibility.
	 *
	 * WordPress fires some of these hook names itself (`trashed_post`, `spam_comment`, `trashed_comment`),
	 * always with an ID, also while Action Scheduler runs its queue. The actions scheduled by earlier
	 * versions have no arguments.
	 *
	 * @param mixed ...$arguments Arguments the hook was fired with.
	 *
	 * @return void
	 */
	public function legacy_action_scheduler( ...$arguments ) {
		if ( ! $this->is_action_scheduler() || [] !== $arguments ) {
			return;
		}

		$current_hook = current_action();
		do_action( 'swcfpc_' . $current_hook );
	}

	/**
	 * Check if current action is from Action Scheduler.
	 *
	 * @return bool True if current action is from Action Scheduler, false otherwise.
	 */
	private function is_action_scheduler() {
		return function_exists( 'as_has_scheduled_action' ) && doing_action( 'action_scheduler_run_queue' );
	}
}
