<?php
/**
 * Tests for the preview of limits on direct calls.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Calls;

/**
 * Covers Replay::direct().
 */
final class DirectReplayTest extends GuardTestCase {

	/**
	 * One logged call.
	 *
	 * @param array $row Columns over the defaults.
	 */
	private function logged( array $row ): void {
		$this->calls->insert(
			array_merge(
				Calls::row_for( self::call( 'bot', array( 'path' => 'direct' ) ), 'ok' ),
				array( 'total_tokens' => 100 ),
				$row
			)
		);
	}

	public function test_budgets_are_walked_in_order_and_stopped_calls_use_nothing(): void {
		$this->settings->save_policy( 'global', array( 'daily_tokens' => 250 ) );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->logged( array() );
		}
		$this->logged( array( 'status' => 'blocked' ) );

		$result = $this->reports->replay()->direct();
		$this->assertSame( 4, $result['total'] );
		$this->assertSame( 2, $result['would_block'] );
		$this->assertSame( array( 'bot' => 2 ), $result['callers'] );
		$this->assertSame( array( 'budget' => 2 ), $result['rules'] );
	}

	public function test_ai_client_calls_use_the_budget_but_are_not_counted_as_stopped(): void {
		$this->settings->save_policy( 'global', array( 'daily_tokens' => 150 ) );
		$this->logged( array( 'path' => 'client' ) );
		$this->logged( array() );

		$result = $this->reports->replay()->direct();
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 1, $result['would_block'] );
	}

	public function test_model_lists_and_rate_limits(): void {
		$this->settings->save( array( 'rate_plugin' => 1 ) );
		$this->settings->save_policy( 'plugin:bot', array( 'models' => 'gpt-*' ) );
		$this->logged( array( 'model' => 'claude-haiku' ) );
		$this->logged( array( 'model' => 'gpt-5' ) );
		$this->logged( array( 'model' => 'gpt-5' ) );

		$result = $this->reports->replay()->direct();
		$this->assertSame( 2, $result['would_block'] );
		$this->assertSame( 1, $result['rules']['model'] );
		$this->assertSame( 1, $result['rules']['rate'] );
	}

	public function test_callers_seen_only_directly_are_listed(): void {
		$this->logged( array() );
		$this->logged( array( 'path' => 'client', 'caller_slug' => 'other' ) );
		$this->assertSame( array( 'bot' => 1 ), $this->calls->direct_callers( '2000-01-01 00:00:00' ) );
	}
}
