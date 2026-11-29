<?php
/**
 * Atomic, owner-aware execution lock for All Sites Cron.
 *
 * State machine:
 *
 *   FREE --acquire()--> HELD(token, ts) --release()--> FREE
 *                        |  ^
 *                        |  +--refresh() (heartbeat, owner only)
 *                        v
 *                  STALE (ts older than timeout) --acquire() by other--> HELD(other)
 *
 * The lock is a single row in the main site's options table. `option_name`
 * has a UNIQUE index there, so `INSERT IGNORE` is atomic; stale steals and
 * releases are compare-and-swap on the stored "token|timestamp" value, so a
 * process can never release or overwrite a lock it doesn't own.
 *
 * The main site's options table is used (not wp_sitemeta, which has no
 * unique key on meta_key) so every subsite endpoint shares the same lock.
 *
 * @package All_Sites_Cron
 * @since   2.0.0
 */

namespace Soderlind\Multisite\AllSitesCron;

/**
 * Manages an exclusive execution lock to prevent overlapping cron runs.
 */
class Lock {

	/**
	 * Option name used for the lock row.
	 *
	 * @var string
	 */
	public const KEY = 'all_sites_cron_lock';

	/**
	 * Maximum lock lifetime in seconds before it is considered stale.
	 *
	 * @var int
	 */
	private int $timeout;

	/**
	 * Database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $db;

	/**
	 * Value stored while this instance holds the lock ("token|timestamp"), or null.
	 *
	 * @var string|null
	 */
	private ?string $held_value = null;

	/**
	 * Unique owner token for this instance.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Constructor.
	 *
	 * @param int        $timeout Lock timeout in seconds. Defaults to ALL_SITES_CRON_LOCK_TIMEOUT.
	 * @param \wpdb|null $db      Database handle. Defaults to the global $wpdb.
	 */
	public function __construct( int $timeout = 0, ?\wpdb $db = null ) {
		global $wpdb;

		$this->timeout = $timeout > 0 ? $timeout : (int) ALL_SITES_CRON_LOCK_TIMEOUT;
		$this->db      = $db ?? $wpdb;
		$this->token   = bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Try to acquire the lock atomically.
	 *
	 * @return true|\WP_Error True on success, WP_Error when already locked.
	 */
	public function acquire() {
		if ( null !== $this->held_value ) {
			return true;
		}

		$now   = time();
		$value = $this->make_value( $now );
		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $this->db->query(
			$this->db->prepare(
				"INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::KEY,
				$value
			)
		);

		if ( 1 === (int) $inserted ) {
			$this->held_value = $value;
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $this->db->get_var(
			$this->db->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", self::KEY )
		);

		if ( null === $existing ) {
			// Row vanished between INSERT and SELECT (released meanwhile). Caller may retry.
			return $this->locked_error();
		}

		$age = $now - self::parse_timestamp( (string) $existing );
		if ( $age < $this->timeout ) {
			return $this->locked_error();
		}

		// Stale: steal with compare-and-swap so only one contender wins.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$stolen = $this->db->query(
			$this->db->prepare(
				"UPDATE {$table} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$value,
				self::KEY,
				(string) $existing
			)
		);

		if ( 1 === (int) $stolen ) {
			error_log( sprintf( '[All Sites Cron] Stale lock taken over (age: %d seconds)', $age ) );
			$this->held_value = $value;
			return true;
		}

		return $this->locked_error();
	}

	/**
	 * Extend the lock lifetime (heartbeat). Only succeeds for the owner.
	 *
	 * @return bool False when the lock is not (or no longer) held by this instance.
	 */
	public function refresh(): bool {
		if ( null === $this->held_value ) {
			return false;
		}

		$value = $this->make_value( time() );
		$table = $this->table();

		if ( $value === $this->held_value ) {
			// Same second: an UPDATE would report 0 affected rows, so verify ownership instead.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$current = $this->db->get_var(
				$this->db->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", self::KEY )
			);
			$owned   = ( $current === $this->held_value );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$owned = 1 === (int) $this->db->query(
				$this->db->prepare(
					"UPDATE {$table} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$value,
					self::KEY,
					$this->held_value
				)
			);
		}

		$this->held_value = $owned ? $value : null;
		return $owned;
	}

	/**
	 * Release the lock if, and only if, this instance owns it. Idempotent.
	 *
	 * @return void
	 */
	public function release(): void {
		if ( null === $this->held_value ) {
			return;
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->db->query(
			$this->db->prepare(
				"DELETE FROM {$table} WHERE option_name = %s AND option_value = %s",
				self::KEY,
				$this->held_value
			)
		);

		$this->held_value = null;
	}

	/**
	 * Whether this instance currently believes it holds the lock.
	 *
	 * @return bool
	 */
	public function is_held(): bool {
		return null !== $this->held_value;
	}

	/**
	 * Remove the lock regardless of owner (activation/deactivation/uninstall).
	 *
	 * @return void
	 */
	public function force_release(): void {
		$table = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->db->query(
			$this->db->prepare( "DELETE FROM {$table} WHERE option_name = %s", self::KEY )
		);

		$this->held_value = null;
	}

	// ------------------------------------------------------------------
	// Private helpers
	// ------------------------------------------------------------------

	/**
	 * Network-wide lock table: the main site's options table.
	 *
	 * @return string
	 */
	private function table(): string {
		$main_site_id = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		return $this->db->get_blog_prefix( $main_site_id ) . 'options';
	}

	/**
	 * Build the stored lock value.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private function make_value( int $timestamp ): string {
		return $this->token . '|' . $timestamp;
	}

	/**
	 * Extract the timestamp from a stored lock value.
	 *
	 * @param string $value Stored value ("token|timestamp").
	 * @return int 0 when unparseable (treated as stale).
	 */
	private static function parse_timestamp( string $value ): int {
		$pos = strrpos( $value, '|' );
		return (int) ( false === $pos ? $value : substr( $value, $pos + 1 ) );
	}

	/**
	 * Return a standardised WP_Error for a locked state.
	 *
	 * @return \WP_Error
	 */
	private function locked_error(): \WP_Error {
		return new \WP_Error(
			'all_sites_cron_locked',
			__( 'Another cron process is currently running. Please try again later.', 'all-sites-cron' ),
			[ 'status' => 409 ]
		);
	}
}
