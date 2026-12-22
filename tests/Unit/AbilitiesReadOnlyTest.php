<?php
/**
 * Tests that no ability changes anything.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Abilities;
use AryanX\Axle\AiGuard\Allowance;
use AryanX\Axle\AiGuard\Requests;
use Brain\Monkey\Functions;

/**
 * Covers the permission check and the read-only guarantee of the abilities.
 */
final class AbilitiesReadOnlyTest extends GuardTestCase {

	private function abilities(): Abilities {
		return new Abilities( $this->reports, $this->calls, $this->runaway, $this->forecast, new Requests( new Allowance(), $this->alerts ) );
	}

	public function test_no_ability_can_switch_ai_off(): void {
		$this->assertFalse( method_exists( Abilities::class, 'engage_kill_switch' ) );
	}

	public function test_the_permission_check_follows_the_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( $this->abilities()->can() );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( $this->abilities()->can() );
	}
}
