<?php
/**
 * Tests for the one monthly budget of a network and its share per site.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\NetworkBudget;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Covers NetworkBudget.
 */
final class NetworkBudgetTest extends GuardTestCase {

	/**
	 * Site options of the fake network.
	 *
	 * @var array
	 */
	private array $site_options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->site_options = array();
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'get_site_option' )->alias(
			function ( $key, $default = false ) {
				return $this->site_options[ $key ] ?? $default;
			}
		);
		Functions\when( 'update_site_option' )->alias(
			function ( $key, $value ) {
				$this->site_options[ $key ] = $value;
				return true;
			}
		);
	}

	public function test_without_a_network_budget_nothing_is_counted_or_blocked(): void {
		$this->assertFalse( NetworkBudget::active() );
		$this->policy->record( self::call(), 500, 900 );
		$this->assertArrayNotHasKey( 'm:' . gmdate( 'Y-m' ) . '|network', $this->db->usage );
		$this->assertNull( $this->policy->pre( self::call() ) );
	}

	public function test_a_call_counts_in_the_network_total_and_a_used_up_network_blocks_every_site(): void {
		NetworkBudget::save( array( 'monthly_cost' => 1000 ) );
		$this->policy->record( self::call(), 10, 600 );
		$this->assertSame( 600, $this->db->usage[ 'm:' . gmdate( 'Y-m' ) . '|network' ]['cost_micros'] );
		$this->assertNull( $this->policy->pre( self::call() ) );

		$this->policy->record( self::call(), 10, 400 );
		$this->assertSame( 'budget', $this->policy->pre( self::call() )['rule'] );
	}

	public function test_a_site_that_used_its_share_is_stopped_before_the_network_is(): void {
		NetworkBudget::save(
			array(
				'monthly_cost'  => 1000,
				'share_percent' => 25,
			)
		);
		$this->policy->record( self::call(), 0, 249 );
		$this->assertNull( $this->policy->pre( self::call() ) );

		$this->policy->record( self::call(), 0, 1 );
		$this->assertSame( 'budget', $this->policy->pre( self::call() )['rule'] );
		$this->assertSame( 'share_monthly_cost', ( new NetworkBudget( $this->usage ) )->over() );
	}

	public function test_the_estimate_counts_and_the_soft_alert_fires_once(): void {
		NetworkBudget::save( array( 'monthly_tokens' => 1000 ) );
		$this->assertNull( $this->policy->estimate( self::call(), 1000, 0 ) );
		$this->assertSame( 'budget', $this->policy->estimate( self::call(), 1001, 0 )['rule'] );

		Actions\expectDone( 'axle_ai_guard_network_budget_soft_reached' )->once()->with( 'monthly_tokens', 800, 1000 );
		$this->policy->record( self::call(), 799, 0 );
		$this->policy->record( self::call(), 1, 0 );
		$this->policy->record( self::call(), 50, 0 );
	}

	public function test_the_budget_is_clamped(): void {
		$saved = NetworkBudget::save(
			array(
				'monthly_cost'  => -5,
				'share_percent' => 400,
			)
		);
		$this->assertSame( 0, $saved['monthly_cost'] );
		$this->assertSame( 100, $saved['share_percent'] );
	}
}
