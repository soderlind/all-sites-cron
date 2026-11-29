<?php
/**
 * Cron runner — iterates all network sites and fires wp-cron.php.
 *
 * @package All_Sites_Cron
 * @since   2.0.0
 */

namespace Soderlind\Multisite\AllSitesCron;

/**
 * Handles the actual execution of wp-cron.php across all public sites.
 */
class Cron_Runner {

	/**
	 * Sites dispatched by the current/last run_all_sites() call.
	 *
	 * @var int
	 */
	private int $dispatched = 0;

	/**
	 * Run wp-cron on every public, non-archived, non-deleted, non-spam site.
	 *
	 * Uses batched get_sites() queries to keep memory usage bounded.
	 *
	 * Each site is hit at `/wp-cron.php` WITHOUT a `doing_wp_cron` key, so
	 * core's wp-cron.php takes its own per-site lock. Passing a key would
	 * require first storing it in that site's `doing_cron` transient (as
	 * spawn_cron() does); otherwise wp-cron.php exits without running events.
	 *
	 * @param Lock|null $lock Optional held lock; refreshed after every batch and
	 *                        the run is aborted if ownership is lost.
	 * @return array{success: bool, message: string, count: int, errors?: int, error_code?: string}
	 */
	public function run_all_sites( ?Lock $lock = null ): array {
		if ( ! is_multisite() ) {
			return [
				'success' => false,
				'message' => __( 'This plugin requires WordPress Multisite', 'all-sites-cron' ),
				'count'   => 0,
			];
		}

		$errors           = [];
		$total_count      = 0;
		$this->dispatched = 0;
		$lock_lost   = false;
		$timeout     = get_filter( 'all_sites_cron_request_timeout', 'dss_cron_request_timeout', ALL_SITES_CRON_DEFAULT_TIMEOUT );
		$batch_size  = max( 1, (int) apply_filters( 'all_sites_cron_batch_size', ALL_SITES_CRON_DEFAULT_BATCH_SIZE ) );
		$max_sites   = (int) get_filter( 'all_sites_cron_number_of_sites', 'dss_cron_number_of_sites', ALL_SITES_CRON_DEFAULT_MAX_SITES );
		$ssl_verify  = (bool) apply_filters( 'https_local_ssl_verify', false );
		$user_agent  = 'All Sites Cron; ' . home_url( '/' );
		$offset      = 0;

		while ( $total_count < $max_sites ) {
			$number = min( $batch_size, $max_sites - $total_count );
			$sites  = get_sites( [
				'public'   => 1,
				'archived' => 0,
				'deleted'  => 0,
				'spam'     => 0,
				'number'   => $number,
				'offset'   => $offset,
			] );

			if ( empty( $sites ) ) {
				break;
			}

			foreach ( $sites as $site ) {
				$url      = rtrim( (string) $site->siteurl, '/' );
				$cron_url = $url . '/wp-cron.php';
				$response = wp_remote_post( $cron_url, [
					'timeout'    => $timeout,
					'blocking'   => false,
					'sslverify'  => $ssl_verify,
					'user-agent' => $user_agent,
				] );

				if ( is_wp_error( $response ) ) {
					$error_msg = sprintf(
						/* translators: 1: site URL 2: error message */
						__( 'Error for %1$s: %2$s', 'all-sites-cron' ),
						$url,
						$response->get_error_message()
					);
					$errors[]  = $error_msg;
					error_log( sprintf( '[All Sites Cron] %s', $error_msg ) );
				}

				$total_count++;
				$this->dispatched = $total_count;
			}

			$offset += $number;

			if ( count( $sites ) < $number ) {
				break;
			}

			if ( $lock && ! $lock->refresh() ) {
				$lock_lost = true;
				error_log( '[All Sites Cron] Lock lost during run — aborting to avoid overlapping runs.' );
				break;
			}
		}

		if ( $lock_lost ) {
			return [
				'success'    => false,
				'message'    => sprintf(
					/* translators: %d: number of sites processed before aborting */
					__( 'Aborted after %d sites: execution lock was lost', 'all-sites-cron' ),
					$total_count
				),
				'count'      => $total_count,
				'error_code' => 'LOCK_LOST',
			];
		}

		if ( 0 === $total_count ) {
			return [
				'success' => false,
				'message' => __( 'No public sites found in the network', 'all-sites-cron' ),
				'count'   => 0,
			];
		}

		if ( ! empty( $errors ) ) {
			return [
				'success'    => false,
				'message'    => sprintf(
					/* translators: 1: error count 2: error details */
					__( 'Completed with %1$d error(s): %2$s', 'all-sites-cron' ),
					count( $errors ),
					implode( '; ', array_slice( $errors, 0, 3 ) ) . ( count( $errors ) > 3 ? '...' : '' )
				),
				'count'      => $total_count,
				'errors'     => count( $errors ),
				'error_code' => 'PARTIAL_FAILURE',
			];
		}

		return [
			'success' => true,
			'message' => '',
			'count'   => $total_count,
		];
	}

	/**
	 * Execute cron on all sites and handle cleanup (lock release, rate-limit marker).
	 *
	 * Lifecycle: lock held → mark run started (rate limit) → dispatch →
	 * clear marker if nothing was processed → release lock. The lock is also
	 * released from a shutdown handler, so a fatal error or max_execution_time
	 * doesn't leave it stuck until it goes stale.
	 *
	 * @param int  $timestamp    GMT timestamp of the originating request (used for logging only).
	 * @param Lock $lock         Held lock instance; always released before returning.
	 * @param bool $mark_started Start the rate-limit cooldown now. Pass false for queued
	 *                           jobs, whose cooldown started when the job was accepted.
	 * @return array Execution result.
	 */
	public function execute_and_cleanup( int $timestamp, Lock $lock, bool $mark_started = true ): array {
		register_shutdown_function( [ $lock, 'release' ] );

		// Give the run as long as the lock lives, and no longer.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( (int) ALL_SITES_CRON_LOCK_TIMEOUT ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		try {
			if ( $mark_started ) {
				mark_run_started();
			}

			$result = $this->run_all_sites( $lock );

			// Nothing processed: don't penalise an immediate retry.
			if ( empty( $result[ 'count' ] ) ) {
				clear_run_marker();
			}

			if ( empty( $result[ 'success' ] ) && ! empty( $result[ 'message' ] ) ) {
				$error_code = $result[ 'error_code' ] ?? 'EXECUTION_FAILED';
				error_log( sprintf( '[All Sites Cron] Execution failed (Code: %s): %s', $error_code, $result[ 'message' ] ) );
			} else {
				$count       = $result[ 'count' ] ?? 0;
				$errors      = $result[ 'errors' ] ?? 0;
				$log_message = $errors > 0
					? sprintf( 'Execution completed: %d sites processed (%d errors)', $count, $errors )
					: sprintf( 'Execution completed: %d sites processed', $count );
				error_log( sprintf( '[All Sites Cron] %s (requested %s UTC)', $log_message, gmdate( 'Y-m-d H:i:s', $timestamp ) ) );
			}

			return $result;
		} catch ( \Throwable $e ) {
			$error_code = 'EXCEPTION_' . $e->getCode();
			error_log( sprintf( '[All Sites Cron] Exception (Code: %s): %s', $error_code, $e->getMessage() ) );

			// Failed before any site was hit: allow an immediate retry.
			if ( 0 === $this->dispatched ) {
				clear_run_marker();
			}

			return [
				'success'    => false,
				'message'    => 'Internal error: ' . $e->getMessage(),
				'count'      => $this->dispatched,
				'error_code' => $error_code,
			];
		} finally {
			$lock->release();
		}
	}
}
