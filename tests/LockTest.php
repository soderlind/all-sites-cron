<?php
/**
 * Tests for the Lock class (database CAS lock).
 *
 * @package All_Sites_Cron
 */

namespace Soderlind\Multisite\AllSitesCron\Tests;

use Brain\Monkey\Functions;
use Soderlind\Multisite\AllSitesCron\Lock;

/**
 * @covers \Soderlind\Multisite\AllSitesCron\Lock
 */
class LockTest extends TestCase {

	private FakeLockDb $db;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		$this->db = new FakeLockDb();
	}

	public function test_acquire_succeeds_when_free(): void {
		$lock = new Lock( 60, $this->db );

		$this->assertTrue( $lock->acquire() );
		$this->assertTrue( $lock->is_held() );
		$this->assertNotNull( $this->db->row );
	}

	public function test_second_contender_gets_409_while_held(): void {
		( new Lock( 60, $this->db ) )->acquire();

		$error = ( new Lock( 60, $this->db ) )->acquire();

		$this->assertWPError( $error );
		$this->assertSame( 'all_sites_cron_locked', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()[ 'status' ] );
	}

	public function test_release_by_non_owner_does_not_free_lock(): void {
		$owner = new Lock( 60, $this->db );
		$owner->acquire();
		$held = $this->db->row;

		( new Lock( 60, $this->db ) )->release();

		$this->assertSame( $held, $this->db->row );
	}

	public function test_release_by_owner_allows_reacquire(): void {
		$owner = new Lock( 60, $this->db );
		$owner->acquire();
		$owner->release();

		$this->assertNull( $this->db->row );
		$this->assertTrue( ( new Lock( 60, $this->db ) )->acquire() );
	}

	public function test_stale_lock_is_taken_over_and_old_owner_cannot_release_it(): void {
		$old = new Lock( 60, $this->db );
		$old->acquire();
		$this->db->row = 'deadbeef|' . ( time() - 600 ); // Simulate an old owner.

		$new = new Lock( 60, $this->db );
		$this->assertTrue( $new->acquire() );
		$taken = $this->db->row;

		$old->release();
		$this->assertSame( $taken, $this->db->row );
		$this->assertFalse( $old->refresh() );
	}

	public function test_stale_steal_loses_cas_race(): void {
		$this->db->row = 'deadbeef|' . ( time() - 600 );

		// Another process wins the steal between our SELECT and UPDATE.
		$db = new class () extends FakeLockDb {
			public function get_var( ?string $sql = null, int $x = 0, int $y = 0 ) {
				$seen      = $this->row;
				$this->row = 'winner|' . time();
				return $seen;
			}
		};
		$db->row = $this->db->row;

		$this->assertWPError( ( new Lock( 60, $db ) )->acquire() );
		$this->assertStringStartsWith( 'winner|', $db->row );
	}

	public function test_refresh_keeps_ownership(): void {
		$lock = new Lock( 60, $this->db );
		$lock->acquire();

		$this->assertTrue( $lock->refresh() );
		$this->assertTrue( $lock->is_held() );
	}

	public function test_force_release_removes_any_lock(): void {
		( new Lock( 60, $this->db ) )->acquire();

		( new Lock( 60, $this->db ) )->force_release();

		$this->assertNull( $this->db->row );
	}

	public function test_uses_main_site_options_table(): void {
		Functions\when( 'get_main_site_id' )->justReturn( 3 );

		( new Lock( 60, $this->db ) )->acquire();

		$this->assertStringContainsString( 'INTO wp_3_options', $this->db->log[0] );
	}
}
