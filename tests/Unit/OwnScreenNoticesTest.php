<?php
/**
 * Tests that the notices only show on the AI Guard screen.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Admin\Page;
use Brain\Monkey\Functions;

/**
 * Covers Page::on_own_screen().
 */
final class OwnScreenNoticesTest extends GuardTestCase {

	public function test_the_ai_guard_screen_is_recognised(): void {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => 'tools_page_axle-ai-guard' ) );
		$this->assertTrue( Page::on_own_screen() );
	}

	public function test_other_screens_are_not(): void {
		foreach ( array( 'dashboard', 'plugins', 'tools_page_other', 'settings_page_axle-ai-guard' ) as $id ) {
			Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $id ) );
			$this->assertFalse( Page::on_own_screen(), $id );
		}
	}

	public function test_no_screen_is_not_the_ai_guard_screen(): void {
		Functions\when( 'get_current_screen' )->justReturn( null );
		$this->assertFalse( Page::on_own_screen() );
	}
}
