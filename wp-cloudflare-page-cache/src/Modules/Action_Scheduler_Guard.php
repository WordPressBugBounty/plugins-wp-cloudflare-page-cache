<?php

namespace SPC\Modules;

use ActionScheduler;
use ActionScheduler_QueueRunner;
use RuntimeException;
use SPC\Utils\Helpers;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Protects the bundled Action Scheduler's cron writes and failed action claims.
 */
class Action_Scheduler_Guard implements Module_Interface {
	private static bool $guarding_cron_write = false;

	/**
	 * Initialize the module.
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'take_over_queue_runner' ], PHP_INT_MAX );
	}

	/**
	 * Guard both deferred and immediate initialization of the bundled runner.
	 */
	public static function guard_cron_initialization(): void {
		if ( ! self::uses_bundled_scheduler() ) {
			return;
		}

		add_filter( 'pre_schedule_event', [ self::class, 'guard_cron_schedule' ], PHP_INT_MAX, 2 );
		add_filter( 'pre_unschedule_event', [ self::class, 'guard_legacy_cron_removal' ], PHP_INT_MAX, 4 );
		add_action( 'action_scheduler_init', [ self::class, 'stop_guarding_cron_initialization' ], 0 );
	}

	/**
	 * Remove initialization-only handling after the runner has initialized.
	 */
	public static function stop_guarding_cron_initialization(): void {
		remove_filter( 'pre_schedule_event', [ self::class, 'guard_cron_schedule' ], PHP_INT_MAX );
		remove_filter( 'pre_unschedule_event', [ self::class, 'guard_legacy_cron_removal' ], PHP_INT_MAX );
		remove_action( 'action_scheduler_init', [ self::class, 'stop_guarding_cron_initialization' ], 0 );
	}

	/**
	 * @param bool|null|\WP_Error $pre   Preempted scheduling result.
	 * @param object{hook: string, timestamp: int, schedule: string|false, args: array<array-key, mixed>} $event Event supplied by core.
	 *
	 * @return bool|null|\WP_Error
	 */
	public static function guard_cron_schedule( $pre, $event ) {
		if ( null !== $pre || self::$guarding_cron_write || ActionScheduler_QueueRunner::WP_CRON_HOOK !== $event->hook || [ 'WP Cron' ] !== $event->args ) {
			return $pre;
		}

		return self::run_guarded_cron_write(
			static function () use ( $event ): bool {
				return false !== Helpers::schedule_event_once( $event->hook, $event->timestamp, (string) $event->schedule, $event->args );
			}
		);
	}

	/**
	 * @param bool|null|\WP_Error     $pre       Preempted unscheduling result.
	 * @param int                     $timestamp Event timestamp.
	 * @param string                  $hook      Event hook.
	 * @param array<array-key, mixed>  $args      Event arguments.
	 *
	 * @return bool|null|\WP_Error
	 */
	public static function guard_legacy_cron_removal( $pre, $timestamp, $hook, $args ) {
		if ( null !== $pre || self::$guarding_cron_write || ActionScheduler_QueueRunner::WP_CRON_HOOK !== $hook || [] !== $args ) {
			return $pre;
		}

		return self::run_guarded_cron_write(
			static function () use ( $hook ): bool {
				return Helpers::clear_scheduled_hook( $hook );
			}
		);
	}

	/**
	 * @param callable(): bool $callback Cron write protected by the conditional update helper.
	 *
	 * @return bool
	 */
	private static function run_guarded_cron_write( callable $callback ): bool {
		self::$guarding_cron_write = true;
		try {
			return $callback();
		} finally {
			self::$guarding_cron_write = false;
		}
	}

	/**
	 * Replace the bundled Action Scheduler runner callback with the guarded run.
	 *
	 * Runs after every other init callback, so a runner removed by a host or plugin stays removed and
	 * the queue hook keeps reporting no callback, which also keeps async queue requests from dispatching.
	 * It must finish before wp_loaded, where WordPress may run due cron events in the same request.
	 */
	public function take_over_queue_runner(): void {
		if ( ! self::uses_bundled_scheduler() ) {
			return;
		}

		$callback = [ ActionScheduler::runner(), 'run' ];

		if ( 10 !== has_action( 'action_scheduler_run_queue', $callback ) ) {
			return;
		}

		remove_action( 'action_scheduler_run_queue', $callback );
		add_action( 'action_scheduler_run_queue', [ $this, 'guard_queue_run' ] );
	}

	public static function uses_bundled_scheduler(): bool {
		$bundled_path = wp_normalize_path( SWCFPC_PLUGIN_PATH . 'vendor/woocommerce/action-scheduler' );

		return wp_normalize_path( ActionScheduler::plugin_path( '' ) ) === $bundled_path;
	}

	/**
	 * Run the queue in place of the Action Scheduler callback, ending the run when the claim fails.
	 *
	 * @param string $context The context the queue is processed in, e.g. 'WP Cron' or 'Async Request'.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the queue run fails for any reason other than claiming actions.
	 */
	public function guard_queue_run( $context = 'WP Cron' ): void {
		try {
			ActionScheduler::runner()->run( $context );
		} catch ( RuntimeException $e ) {
			if ( ! in_array( 'stake_claim', array_column( $e->getTrace(), 'function' ), true ) ) {
				throw $e;
			}

			// Leave the retry to the next WP Cron run instead of chaining async requests that fail the same claim.
			add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

			$message = sprintf( 'Action Scheduler queue run (%s) ended: %s', $context, $e->getMessage() );

			error_log( 'Super Page Cache: ' . $message );
			Logger::log( 'action_scheduler_guard::guard_queue_run', $message );
		}
	}
}
