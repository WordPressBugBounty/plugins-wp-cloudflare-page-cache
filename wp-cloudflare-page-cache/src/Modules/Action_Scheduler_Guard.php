<?php

namespace SPC\Modules;

use ActionScheduler;
use RuntimeException;
use SPC\Utils\Logger;

defined( 'ABSPATH' ) || die( 'Cheatin&#8217; uh?' );

/**
 * Keeps a failed action claim in the bundled Action Scheduler from ending the cron request.
 */
class Action_Scheduler_Guard implements Module_Interface {
	/**
	 * Initialize the module.
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'take_over_queue_runner' ], PHP_INT_MAX );
	}

	/**
	 * Replace the bundled Action Scheduler runner callback with the guarded run.
	 *
	 * Runs after every other init callback, so a runner removed by a host or plugin stays removed and
	 * the queue hook keeps reporting no callback, which also keeps async queue requests from dispatching.
	 * It must finish before wp_loaded, where WordPress may run due cron events in the same request.
	 */
	public function take_over_queue_runner(): void {
		$bundled_path = wp_normalize_path( SWCFPC_PLUGIN_PATH . 'vendor/woocommerce/action-scheduler' );

		if ( wp_normalize_path( ActionScheduler::plugin_path( '' ) ) !== $bundled_path ) {
			return;
		}

		$callback = [ ActionScheduler::runner(), 'run' ];

		if ( 10 !== has_action( 'action_scheduler_run_queue', $callback ) ) {
			return;
		}

		remove_action( 'action_scheduler_run_queue', $callback );
		add_action( 'action_scheduler_run_queue', [ $this, 'guard_queue_run' ] );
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
