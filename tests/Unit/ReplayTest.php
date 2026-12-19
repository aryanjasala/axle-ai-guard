<?php
/**
 * Tests for testing a rule against the last days of calls.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Replay;
use AryanX\Axle\AiGuard\Usage;
use Brain\Monkey\Filters;

/**
 * Covers Replay.
 */
final class ReplayTest extends GuardTestCase {

	/**
	 * Adds a call to the log.
	 *
	 * @param string   $caller  Caller.
	 * @param string   $status  Status.
	 * @param array    $found   Findings by detector.
	 * @param string   $rule    Block rule.
	 * @param int|null $time    When, or now.
	 * @param array    $profile Extra profile fields.
	 */
	private function add( string $caller, string $status, array $found, string $rule = '', ?int $time = null, array $profile = array() ): void {
		$this->db->insert(
			'wp_axle_ai_guard_calls',
			array(
				'started_at'  => gmdate( 'Y-m-d H:i:s', null === $time ? time() - HOUR_IN_SECONDS : $time ),
				'caller_slug' => $caller,
				'status'      => $status,
				'block_rule'  => $rule,
				'profile'     => wp_json_encode( array_merge( array( 'findings' => $found ), $profile ) ),
			)
		);
	}

	public function test_it_counts_the_calls_a_rule_would_have_blocked_and_from_which_plugins(): void {
		$this->add( 'chat', 'ok', array( 'email' => 2 ) );
		$this->add( 'chat', 'ok', array( 'email' => 1 ) );
		$this->add( 'seo', 'ok', array( 'email' => 1, 'phone' => 1 ) );
		$this->add( 'seo', 'ok', array() );
		$this->add( 'seo', 'ok', array( 'phone' => 1 ) );

		$result = $this->reports->replay()->data_rule( 'email', 'block', 7 );

		$this->assertSame( 5, $result['total'] );
		$this->assertSame( 5, $result['scanned'] );
		$this->assertSame( 3, $result['matched'] );
		$this->assertSame( 3, $result['would_change'] );
		$this->assertSame( array( 'chat' => 2, 'seo' => 1 ), $result['callers'] );
		$this->assertSame( 3, count( $result['sample'] ) );
		$this->assertFalse( $result['truncated'] );
	}

	public function test_calls_that_were_blocked_by_the_same_rule_are_not_counted_as_new(): void {
		$this->add( 'chat', 'ok', array( 'email' => 1 ) );
		$this->add( 'chat', 'blocked', array( 'email' => 1 ), 'data:email' );

		$result = $this->reports->replay()->data_rule( 'email', 'block' );

		$this->assertSame( 2, $result['matched'] );
		$this->assertSame( 1, $result['already_there'] );
		$this->assertSame( 1, $result['would_change'] );
	}

	public function test_what_the_log_cannot_answer_is_counted_not_guessed(): void {
		$this->add( 'chat', 'ok', array( 'email' => 1 ) );
		$this->add( 'chat', 'blocked', array(), 'kill:global' );
		$this->db->insert( 'wp_axle_ai_guard_calls', array( 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'caller_slug' => 'chat', 'status' => 'ok' ) );
		$this->add( 'chat', 'ok', array(), '', null, array( 'too_large' => true ) );

		$result = $this->reports->replay()->data_rule( 'email', 'redact' );

		$this->assertSame( 4, $result['total'] );
		$this->assertSame( 2, $result['scanned'], 'A call with no profile, or too large to scan, says nothing.' );
		$this->assertSame( 2, $result['not_scanned'] );
	}

	public function test_only_the_window_is_read_and_the_window_is_clamped(): void {
		$this->add( 'chat', 'ok', array( 'email' => 1 ), '', time() - 10 * DAY_IN_SECONDS );
		$this->add( 'chat', 'ok', array( 'email' => 1 ), '', time() - DAY_IN_SECONDS );

		$this->assertSame( 1, $this->reports->replay()->data_rule( 'email', 'log', 7 )['matched'] );
		$this->assertSame( 2, $this->reports->replay()->data_rule( 'email', 'log', 30 )['matched'] );
		$this->assertSame( 30, Replay::days( 999 ) );
		$this->assertSame( 7, Replay::days() );

		Filters\expectApplied( 'axle_ai_guard_replay_days' )->once()->andReturn( 3 );
		$this->assertSame( 3, Replay::days() );
	}

	public function test_a_long_log_is_cut_and_says_so(): void {
		Filters\expectApplied( 'axle_ai_guard_replay_max_calls' )->once()->andReturn( 100 );
		for ( $i = 0; $i < 105; $i++ ) {
			$this->add( 'chat', 'ok', array( 'email' => 1 ) );
		}

		$result = $this->reports->replay()->data_rule( 'email', 'log' );

		$this->assertTrue( $result['truncated'] );
		$this->assertSame( 100, $result['total'] );
	}

	public function test_unknown_detectors_and_modes_are_refused(): void {
		$this->assertNull( $this->reports->replay()->data_rule( 'nope', 'block' ) );
		$this->assertNull( $this->reports->replay()->data_rule( 'email', 'off' ) );
	}

	public function test_a_daily_budget_is_compared_with_each_day(): void {
		$now = time();
		for ( $d = 0; $d < 4; $d++ ) {
			$this->db->usage[ 'd:' . Usage::local( 'Y-m-d', $now - $d * DAY_IN_SECONDS ) . '|global' ] = array( 'calls' => 1, 'tokens' => 0, 'cost_micros' => ( $d + 1 ) * 1000, 'blocked' => 0 );
		}

		$result = $this->reports->replay()->budget( 'global', 'daily_cost', 3000, 7 );

		$this->assertSame( 2, count( $result['reached'] ), 'The 3000 and the 4000 days.' );
		$this->assertSame( 4000, $result['peak'] );
		$this->assertSame( 4, $result['days_seen'] );
		$this->assertNull( $this->reports->replay()->budget( 'global', 'daily_cost', 0 ) );
		$this->assertNull( $this->reports->replay()->budget( 'user:5', 'daily_cost', 5 ) );
		$this->assertNull( $this->reports->replay()->budget( 'global', 'weekly_cost', 5 ) );
	}

	public function test_a_monthly_budget_finds_the_day_it_ran_out(): void {
		$now = (int) strtotime( '2026-12-19 12:00:00 UTC' );
		foreach ( array( '2026-12-15' => 400, '2026-12-16' => 400, '2026-12-17' => 400, '2026-12-18' => 400 ) as $day => $cost ) {
			$this->db->usage[ 'd:' . $day . '|plugin:chat' ] = array( 'calls' => 1, 'tokens' => 0, 'cost_micros' => $cost, 'blocked' => 0 );
		}

		$result = $this->reports->replay()->budget( 'plugin:chat', 'monthly_cost', 1000, 7, $now );

		$this->assertSame( array( '2026-12-17' ), $result['reached'] );
	}
}
