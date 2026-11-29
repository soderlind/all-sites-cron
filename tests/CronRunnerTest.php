<?php
/**
 * Tests for the Cron_Runner class.
 *
 * @package All_Sites_Cron
 */

namespace Soderlind\Multisite\AllSitesCron\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Soderlind\Multisite\AllSitesCron\Cron_Runner;

/**
 * @covers \Soderlind\Multisite\AllSitesCron\Cron_Runner
 */
class CronRunnerTest extends TestCase {

	// ------------------------------------------------------------------
	// Non-multisite guard
	// ------------------------------------------------------------------

	public function test_run_all_sites_fails_on_single_site(): void {
		Functions\when( 'is_multisite' )->justReturn( false );

		$runner = new Cron_Runner();
		$result = $runner->run_all_sites();

		$this->assertFalse( $result[ 'success' ] );
		$this->assertStringContainsString( 'Multisite', $result[ 'message' ] );
	}

	// ------------------------------------------------------------------
	// Multisite — basic execution
	// ------------------------------------------------------------------

	public function test_run_all_sites_returns_success_on_multisite(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'get_sites' )->justReturn( [ $this->createMockSite( 'https://example.com' ) ] );

		$runner = new Cron_Runner();
		$result = $runner->run_all_sites();

		$this->assertTrue( $result[ 'success' ] );
		$this->assertGreaterThanOrEqual( 1, $result[ 'count' ] );
	}

	// ------------------------------------------------------------------
	// Filter: max_sites
	// ------------------------------------------------------------------

	public function test_max_sites_filter_caps_count(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_remote_post' )->justReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'get_sites' )->justReturn( [ $this->createMockSite( 'https://example.com' ) ] );

		add_filter(
			'all_sites_cron_number_of_sites',
			function () {
				return 1;
			}
		);

		$runner = new Cron_Runner();
		$result = $runner->run_all_sites();

		$this->assertLessThanOrEqual( 1, $result[ 'count' ] );
	}

	// ------------------------------------------------------------------
	// Dispatch URL — regression: a doing_wp_cron key without a matching
	// per-site doing_cron transient makes core's wp-cron.php bail out.
	// ------------------------------------------------------------------

	public function test_dispatches_plain_wp_cron_url_without_lock_key(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'get_sites' )->justReturn( [ $this->createMockSite( 'https://example.com/sub/' ) ] );

		$urls = [];
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url ) use ( &$urls ) {
				$urls[] = $url;
				return [];
			}
		);

		( new Cron_Runner() )->run_all_sites();

		$this->assertSame( [ 'https://example.com/sub/wp-cron.php' ], $urls );
	}

	public function test_max_sites_is_exact_across_batches(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_remote_post' )->justReturn( [] );

		$requested = [];
		Functions\when( 'get_sites' )->alias(
			function ( array $args ) use ( &$requested ) {
				$requested[] = $args[ 'number' ];
				return array_fill( 0, $args[ 'number' ], $this->createMockSite( 'https://example.com' ) );
			}
		);

		Filters\expectApplied( 'all_sites_cron_batch_size' )->andReturn( 2 );
		Filters\expectApplied( 'all_sites_cron_number_of_sites' )->andReturn( 5 );

		$result = ( new Cron_Runner() )->run_all_sites();

		$this->assertSame( 5, $result[ 'count' ] );
		$this->assertSame( [ 2, 2, 1 ], $requested );
	}

	public function test_aborts_when_lock_is_lost_between_batches(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_remote_post' )->justReturn( [] );
		Functions\when( 'get_sites' )->alias(
			fn( array $args ) => array_fill( 0, $args[ 'number' ], $this->createMockSite( 'https://example.com' ) )
		);
		Filters\expectApplied( 'all_sites_cron_batch_size' )->andReturn( 2 );

		$lock = \Mockery::mock( \Soderlind\Multisite\AllSitesCron\Lock::class );
		$lock->shouldReceive( 'refresh' )->once()->andReturn( false );

		$result = ( new Cron_Runner() )->run_all_sites( $lock );

		$this->assertFalse( $result[ 'success' ] );
		$this->assertSame( 'LOCK_LOST', $result[ 'error_code' ] );
		$this->assertSame( 2, $result[ 'count' ] );
	}

	// ------------------------------------------------------------------
	// execute_and_cleanup — rate-limit marker lifecycle
	// ------------------------------------------------------------------

	public function test_queued_run_does_not_restart_cooldown(): void {
		$this->stubSuccessfulRun();
		Functions\expect( 'set_site_transient' )->never();

		( new Cron_Runner() )->execute_and_cleanup( time(), $this->heldLock(), false );
	}

	public function test_exception_before_dispatch_clears_marker(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'set_site_transient' )->justReturn( true );
		Functions\when( 'get_sites' )->alias( fn() => throw new \RuntimeException( 'db down' ) );
		Functions\expect( 'delete_site_transient' )->once()->with( 'all_sites_cron_last_run_ts' );

		$result = ( new Cron_Runner() )->execute_and_cleanup( time(), $this->heldLock() );

		$this->assertFalse( $result[ 'success' ] );
		$this->assertSame( 0, $result[ 'count' ] );
	}

	public function test_exception_after_dispatch_keeps_marker(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'set_site_transient' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( [
			$this->createMockSite( 'https://a.example.com' ),
			$this->createMockSite( 'https://b.example.com' ),
		] );
		$calls = 0;
		Functions\when( 'wp_remote_post' )->alias(
			function () use ( &$calls ) {
				if ( ++$calls > 1 ) {
					throw new \RuntimeException( 'boom' );
				}
				return [];
			}
		);
		Functions\expect( 'delete_site_transient' )->never();

		$result = ( new Cron_Runner() )->execute_and_cleanup( time(), $this->heldLock() );

		$this->assertFalse( $result[ 'success' ] );
		$this->assertSame( 1, $result[ 'count' ] );
	}

	// ------------------------------------------------------------------
	// Helper
	// ------------------------------------------------------------------

	private function stubSuccessfulRun(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_remote_post' )->justReturn( [] );
		Functions\when( 'get_sites' )->justReturn( [ $this->createMockSite( 'https://example.com' ) ] );
	}

	private function heldLock(): \Soderlind\Multisite\AllSitesCron\Lock {
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		$lock = new \Soderlind\Multisite\AllSitesCron\Lock( 300, new \Soderlind\Multisite\AllSitesCron\Tests\FakeLockDb() );
		$this->assertTrue( $lock->acquire() );
		return $lock;
	}

	/**
	 * Create a mock site object with a __get method (mimics WP_Site).
	 */
	private function createMockSite( string $url ): object {
		return new class ($url) {
			private string $siteurl;

			public function __construct( string $siteurl ) {
				$this->siteurl = $siteurl;
			}

			/**
			 * @return mixed
			 */
			public function __get( string $name ) {
				return match ( $name ) {
					'siteurl' => $this->siteurl,
					default   => null,
				};
			}
		};
	}
}
