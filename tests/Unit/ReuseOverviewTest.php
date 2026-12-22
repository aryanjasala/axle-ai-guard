<?php
/**
 * Tests the reuse numbers the Overview shows.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

/**
 * Covers Reports::reused().
 */
final class ReuseOverviewTest extends GuardTestCase {

	public function test_nothing_is_reused_at_first(): void {
		$this->assertSame( 0, $this->reports->reused( 'month' )['calls'] );
	}

	public function test_reused_answers_are_counted_with_what_they_saved(): void {
		$this->policy->record_reuse( 300, 1200 );
		$this->policy->record_reuse( 100, 400 );

		$month = $this->reports->reused( 'month' );
		$this->assertSame( 2, $month['calls'] );
		$this->assertSame( 400, $month['tokens'] );
		$this->assertSame( 1600, $month['cost'] );
		$this->assertSame( 2, $this->reports->reused( 'day' )['calls'] );
	}

	public function test_reuse_does_not_count_as_a_call_or_spend(): void {
		$this->policy->record_reuse( 300, 1200 );

		$this->assertSame( 0, $this->reports->totals( 'month' )['calls'] );
		$this->assertSame( 0, $this->reports->totals( 'month' )['cost'] );
	}
}
