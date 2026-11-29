<?php
/**
 * In-memory wpdb fake emulating the single lock row in an options table
 * (option_name is UNIQUE, so INSERT IGNORE is atomic).
 *
 * @package All_Sites_Cron
 */

namespace Soderlind\Multisite\AllSitesCron\Tests;

/**
 * Supports exactly the statements Lock issues.
 */
class FakeLockDb extends \wpdb {

	/** @var string|null Current lock row value, null when absent. */
	public ?string $row = null;

	/** @var string[] Executed SQL, for assertions. */
	public array $log = [];

	/**
	 * @return int Affected rows.
	 */
	public function query( string $sql ) {
		$this->log[] = $sql;
		$q           = $this->quoted( $sql );

		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( null !== $this->row ) {
				return 0;
			}
			$this->row = $q[1];
			return 1;
		}

		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			if ( $this->row !== $q[2] || $this->row === $q[0] ) {
				return 0; // CAS miss, or MySQL "unchanged row" semantics.
			}
			$this->row = $q[0];
			return 1;
		}

		if ( str_starts_with( $sql, 'DELETE' ) ) {
			if ( null === $this->row || ( isset( $q[1] ) && $this->row !== $q[1] ) ) {
				return 0;
			}
			$this->row = null;
			return 1;
		}

		return 0;
	}

	/**
	 * @return string|null
	 */
	public function get_var( ?string $sql = null, int $x = 0, int $y = 0 ) {
		$this->log[] = (string) $sql;
		return $this->row;
	}

	/**
	 * @return string[] Single-quoted literals in order.
	 */
	private function quoted( string $sql ): array {
		preg_match_all( "/'([^']*)'/", $sql, $m );
		return $m[1];
	}
}
