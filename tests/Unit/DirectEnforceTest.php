<?php
/**
 * Tests for budgets and data rules on direct calls.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Direct;
use AryanX\Axle\AiGuard\DirectRequest;
use AryanX\Axle\AiGuard\Schema;
use AryanX\Axle\AiGuard\Settings;
use AryanX\Axle\AiGuard\Usage;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Covers Direct when limits apply.
 */
final class DirectEnforceTest extends GuardTestCase {

	private const OPENAI    = 'https://api.openai.com/v1/chat/completions';
	private const ANTHROPIC = 'https://api.anthropic.com/v1/messages';
	private const GOOGLE    = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent';

	/** @var Direct */
	private $direct;

	protected function setUp(): void {
		parent::setUp();
		Filters\expectApplied( 'axle_ai_guard_caller' )->zeroOrMoreTimes()->andReturn( self::caller( 'seo-tool' ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return $response['response']['code'];
			}
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			static function ( $response ) {
				return $response['body'];
			}
		);
		$this->direct = new Direct( $this->settings, $this->guard, $this->kill, $this->policy, $this->calls, $this->prices, $this->detectors );
		$this->settings->save( array( 'direct_monitoring' => 'enforce' ) );
	}

	/**
	 * Request arguments of a JSON post.
	 *
	 * @param array $body Body.
	 * @return array
	 */
	private static function args( array $body ): array {
		return array(
			'method' => 'POST',
			'body'   => (string) json_encode( $body ),
		);
	}

	/**
	 * A chat body.
	 *
	 * @param string $text  Prompt.
	 * @param array  $extra More fields.
	 * @return array
	 */
	private static function chat( string $text, array $extra = array() ): array {
		return self::args(
			array_merge(
				array(
					'model'    => 'gpt-5-mini',
					'messages' => array(
						array(
							'role'    => 'user',
							'content' => $text,
						),
					),
				),
				$extra
			)
		);
	}

	/**
	 * What WP_Http does: the args filter, the pre filters and, when it goes out, the answer.
	 *
	 * @param array  $args Arguments.
	 * @param string $url  URL.
	 * @return array{sent: array|null, result: mixed} sent is null when the request was blocked.
	 */
	private function send( array $args, string $url = self::OPENAI ): array {
		$args = $this->direct->rewrite( $args, $url );
		$pre  = $this->direct->pre( false, $args, $url );
		$pre  = $this->direct->short_circuited( $pre, $args, $url );

		return array(
			'sent'   => false === $pre ? $args : null,
			'result' => $pre,
		);
	}

	/**
	 * Delivers an answer.
	 *
	 * @param array  $args Arguments as sent.
	 * @param mixed  $body Response body, or a WP_Error.
	 * @param string $url  URL.
	 */
	private function answer( array $args, $body = '{"usage":{"prompt_tokens":10,"completion_tokens":5}}', string $url = self::OPENAI ): void {
		$response = $body instanceof \WP_Error ? $body : array(
			'response' => array( 'code' => 200 ),
			'body'     => $body,
		);
		$this->direct->debug( $response, 'response', 'Requests', $args, $url );
	}

	private function month( string $subject = 'global' ): array {
		return $this->usage->get( Usage::periods()['month'], $subject );
	}

	public function test_a_budget_stops_the_call_that_would_cross_it(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 1000 ) );
		Actions\expectDone( 'axle_ai_guard_direct_blocked' )->once()->with( Mockery::type( 'array' ), Mockery::type( 'array' ) );

		$first = $this->send( self::chat( 'Hi', array( 'max_tokens' => 900 ) ) );
		$this->assertNotNull( $first['sent'] );
		$this->assertGreaterThanOrEqual( 900, $this->month()['tokens'], 'The estimate is held while it runs.' );

		$second = $this->send( self::chat( 'Again', array( 'max_completion_tokens' => 200 ) ) );
		$this->assertNull( $second['sent'] );
		$this->assertSame( 'axle_ai_guard_blocked', $second['result']->get_error_code() );
		$this->assertSame( 'budget', $second['result']->get_error_data()['rule'] );

		$this->answer( $first['sent'] );
		$this->assertSame( 15, $this->month()['tokens'], 'Hold given back, real size counted once.' );
		$this->assertSame( 1, $this->month()['calls'] );
	}

	public function test_watch_does_not_stop_on_a_budget_but_enforce_does(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 1 ) );
		$this->settings->save( array( 'direct_monitoring' => 'watch' ) );
		$this->assertNotNull( $this->send( self::chat( 'A long enough prompt to pass one token' ) )['sent'] );

		$this->settings->save( array( 'direct_monitoring' => 'enforce' ) );
		$this->assertNull( $this->send( self::chat( 'A long enough prompt to pass one token' ) )['sent'] );
	}

	public function test_the_model_list_and_rate_limit_apply(): void {
		$this->settings->save_policy( 'global', array( 'models' => 'claude-*' ) );
		$this->assertSame( 'model', $this->send( self::chat( 'Hi' ) )['result']->get_error_data()['rule'] );

		$this->settings->save_policy( 'global', array( 'models' => '' ) );
		$this->settings->save( array( 'rate_plugin' => 2 ) );
		$this->assertNotNull( $this->send( self::chat( 'Hi' ) )['sent'] );
		$this->assertSame( 'rate', $this->send( self::chat( 'Hi' ) )['result']->get_error_data()['rule'] );
	}

	public function test_a_model_in_the_address_is_checked(): void {
		$this->settings->save_policy( 'global', array( 'models' => 'gemini-2.5-pro' ) );
		$out = $this->send( self::args( array( 'contents' => array() ) ), self::GOOGLE );
		$this->assertSame( 'model', $out['result']->get_error_data()['rule'] );
		$this->assertSame( 'gemini-2.5-flash', $this->db->calls[1]['model'] );
	}

	public function test_a_new_caller_is_held_when_the_site_says_so(): void {
		$this->settings->save( array( 'new_caller' => 'deny' ) );
		$this->assertSame( 'caller', $this->send( self::chat( 'Hi' ) )['result']->get_error_data()['rule'] );
	}

	/**
	 * @return array<string, array{0: array, 1: string}>
	 */
	public function shapes(): array {
		$text = 'Write to jane@example.com today';

		return array(
			'openai chat'      => array( array( 'model' => 'm', 'messages' => array( array( 'role' => 'user', 'content' => $text ) ) ), self::OPENAI ),
			'openai parts'     => array( array( 'model' => 'm', 'messages' => array( array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => $text ) ) ) ) ), self::OPENAI ),
			'openai responses' => array( array( 'model' => 'm', 'instructions' => $text, 'input' => $text ), 'https://api.openai.com/v1/responses' ),
			'anthropic'        => array( array( 'model' => 'm', 'system' => $text, 'messages' => array( array( 'role' => 'user', 'content' => $text ) ) ), self::ANTHROPIC ),
			'google'           => array( array( 'contents' => array( array( 'parts' => array( array( 'text' => $text ) ) ) ), 'systemInstruction' => array( 'parts' => array( array( 'text' => $text ) ) ) ), self::GOOGLE ),
			'azure'            => array( array( 'messages' => array( array( 'role' => 'user', 'content' => $text ) ) ), 'https://shop.openai.azure.com/openai/deployments/gpt/chat/completions?api-version=2024-10-21' ),
		);
	}

	/**
	 * @dataProvider shapes
	 */
	public function test_redaction_rewrites_each_provider_shape( array $body, string $url ): void {
		Actions\expectDone( 'axle_ai_guard_direct_redacted' )->once()->with( Mockery::type( 'array' ), Mockery::type( 'array' ) );
		$out = $this->send( self::args( $body ), $url );

		$this->assertNotNull( $out['sent'] );
		$this->assertStringNotContainsString( 'jane@example.com', $out['sent']['body'] );
		$this->assertStringContainsString( '[redacted:user_email]', $out['sent']['body'] );

		$this->answer( $out['sent'], '{"usage":{"prompt_tokens":10,"completion_tokens":5}}', $url );
		$row = $this->calls->get( 1 );
		$this->assertSame( 'ok', $row['status'], 'Paired with the body after the rewrite.' );
		$this->assertSame( 'user_email', array_keys( $row['profile']['redacted'] )[0] );
		$this->assertStringNotContainsString( 'jane@', (string) json_encode( $row ) );
	}

	public function test_an_empty_object_stays_an_object(): void {
		$args = array(
			'method' => 'POST',
			'body'   => '{"model":"m","messages":[{"role":"user","content":"jane@example.com"}],"tools":[{"parameters":{"properties":{}}}]}',
		);
		$this->assertStringContainsString( '"properties":{}', $this->send( $args )['sent']['body'] );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function unreadable(): array {
		$mail = 'jane@example.com';

		return array(
			'a key no rewriter knows' => array( (string) json_encode( array( 'model' => 'm', 'message' => $mail ) ) ),
			'tool call arguments'     => array( (string) json_encode( array( 'model' => 'm', 'messages' => array( array( 'role' => 'assistant', 'tool_calls' => array( array( 'function' => array( 'arguments' => '{"to":"' . $mail . '"}' ) ) ) ) ) ) ) ),
			'unicode escapes'         => array( '{"model":"m","message":"jane\u0040example.com"}' ),
			'a form array'            => array( array( 'prompt' => $mail ) ),
			'a form string'           => array( 'prompt=jane%40example.com&n=1' ),
			'a multipart field'       => array( "--x\r\nContent-Disposition: form-data; name=\"prompt\"\r\n\r\n{$mail}\r\n--x--\r\n" ),
			'an uploaded text file'   => array( "--x\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.jsonl\"\r\n\r\n{\"m\":\"{$mail}\"}\r\n--x--\r\n" ),
			'JSON lines'              => array( "{\"m\":\"{$mail}\"}\n{\"m\":\"b\"}" ),
			'compressed bytes'        => array( "\x1f\x8b\x08\x00\xff\xfe" ),
		);
	}

	/**
	 * @dataProvider unreadable
	 * @param mixed $body Body.
	 */
	public function test_a_body_that_cannot_be_rewritten_is_blocked( $body ): void {
		$out = $this->send(
			array(
				'method' => 'POST',
				'body'   => $body,
			)
		);

		$this->assertNull( $out['sent'] );
		$this->assertContains( $out['result']->get_error_data()['rule'], array( 'data:user_email', 'scan' ) );
		$this->assertSame( 0, $this->month()['tokens'], 'Nothing held for a blocked call.' );
	}

	public function test_a_custom_pattern_that_cannot_run_blocks(): void {
		$this->detectors->save( array(), array( array( 'label' => 'x', 'type' => 'regex', 'pattern' => '/(a+)+$/', 'mode' => 'redact' ) ) );
		$limit = ini_set( 'pcre.backtrack_limit', '10' );
		$jit   = ini_set( 'pcre.jit', '0' );
		$out   = $this->send( self::chat( str_repeat( 'a', 40 ) . '!' ) );
		ini_set( 'pcre.backtrack_limit', (string) $limit );
		ini_set( 'pcre.jit', (string) $jit );

		$this->assertNull( $out['sent'] );
		$this->assertSame( 'scan', $out['result']->get_error_data()['rule'] );
	}

	public function test_a_block_rule_refuses_before_sending(): void {
		$out = $this->send( self::chat( 'hash $P$BIRXVj/ZG0YRiBH8gnRy0chBx67WuK/' ) );
		$this->assertNull( $out['sent'] );
		$this->assertSame( 'data:password_hash', $out['result']->get_error_data()['rule'] );
		$this->assertSame( 'direct', $this->db->calls[1]['path'] );
	}

	public function test_the_estimate_filter(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 1000 ) );
		Filters\expectApplied( 'axle_ai_guard_direct_estimate' )->once()->with( Mockery::type( 'int' ), Mockery::type( 'string' ), 'openai' )->andReturn( 5000 );
		$this->assertNull( $this->send( self::chat( 'Hi' ) )['sent'] );
	}

	public function test_the_mode_filter_can_turn_it_on_for_one_call(): void {
		$this->settings->save( array( 'direct_monitoring' => 'off' ) );
		$this->kill->engage( 'global', '', '', 1 );
		$this->assertNotNull( $this->send( self::chat( 'Hi' ) )['sent'], 'Off leaves it alone.' );

		Filters\expectApplied( 'axle_ai_guard_direct_mode' )->andReturn( 'enforce' );
		add_filter( 'axle_ai_guard_direct_mode', '__return_empty_string' );
		$this->assertNull( $this->send( self::chat( 'Hi' ) )['sent'] );
	}

	/**
	 * Holds a call of 900 tokens and returns what was sent.
	 */
	private function hold(): array {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 100000 ) );
		$out = $this->send( self::chat( 'Hi', array( 'max_tokens' => 900 ) ) );
		$this->assertGreaterThan( 0, $this->month()['tokens'] );

		return $out['sent'];
	}

	public function test_released_on_an_error_answer(): void {
		$args = $this->hold();
		$this->answer( $args, new \WP_Error( 'http_request_failed', 'timeout' ) );
		$this->assertSame( 0, $this->month()['tokens'] );
		$this->assertSame( 'error', $this->db->calls[1]['status'] );
	}

	public function test_released_when_another_plugin_answers_instead(): void {
		$args = $this->hold();
		$this->direct->release_open();
		$this->assertSame( 0, $this->month()['tokens'] );

		$this->assertFalse( $this->direct->pre( false, $args, self::OPENAI ) );
		$this->direct->short_circuited( array( 'response' => array( 'code' => 200 ) ), $args, self::OPENAI );
		$this->assertSame( 0, $this->month()['tokens'] );
		$this->assertCount( 0, $this->db->calls, 'Nothing was sent, so nothing is logged.' );
	}

	public function test_released_at_shutdown(): void {
		$args = $this->hold();
		$this->send( $args );
		$this->direct->release_open();
		$this->assertSame( 0, $this->month()['tokens'] );
	}

	public function test_a_listener_that_throws_leaves_no_hold_behind(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 100000 ) );
		Actions\expectDone( 'axle_ai_guard_direct_redacted' )->whenHappen(
			static function () {
				throw new \RuntimeException( 'listener' );
			}
		);
		$out = $this->send( self::chat( 'jane@example.com' ) );
		$this->assertNotNull( $out['sent'] );
		$this->answer( $out['sent'] );
		$this->assertSame( 15, $this->month()['tokens'] );
	}

	public function test_identical_requests_in_flight_are_both_counted_once(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 100000 ) );
		$args = self::chat( 'Same', array( 'max_tokens' => 100 ) );
		$this->send( $args );
		$this->send( $args );
		$this->answer( $args );
		$this->answer( $args );
		$this->answer( $args );

		$this->assertSame( 2, $this->month()['calls'] );
		$this->assertSame( 30, $this->month()['tokens'] );
		$this->assertCount( 2, $this->db->calls );
	}

	public function test_a_nested_send_does_not_end_the_outer_one(): void {
		$this->guard->set_sending( true );
		$this->guard->set_sending( true );
		$this->guard->set_sending( false );
		$this->send( self::chat( 'Hi' ) );
		$this->assertCount( 0, $this->db->calls );
		$this->assertTrue( $this->guard->is_sending() );
		$this->guard->set_sending( false );
		$this->assertFalse( $this->guard->is_sending() );
	}

	public function test_a_provider_that_sends_on_its_own_is_counted_once(): void {
		$this->guard->before( self::event( 'Hi' ) );
		$sdk = new class() {
			public function generateTextResult( callable $send ) {
				return $send();
			}
		};
		$out = $sdk->generateTextResult(
			function () {
				return $this->send( self::chat( 'Hi' ) );
			}
		);
		$this->assertNotNull( $out['sent'] );
		$this->answer( $out['sent'] );
		$this->assertCount( 1, $this->db->calls, 'Only the AI Client row.' );

		// A direct call of its own while that row is still open is not the Client's.
		$this->send( self::chat( 'Other' ) );
		$this->answer( self::chat( 'Other' ) );
		$this->assertCount( 2, $this->db->calls );
	}

	public function test_a_lookup_is_neither_counted_nor_stopped_by_a_budget(): void {
		$this->settings->save_policy( 'global', array( 'monthly_tokens' => 1 ) );
		$this->usage->add( array( 'global' ), 1, 50, 0 );
		$out = $this->send( array( 'method' => 'GET' ), 'https://api.openai.com/v1/models' );
		$this->assertNotNull( $out['sent'] );
		$this->answer( $out['sent'], '{"data":[]}', 'https://api.openai.com/v1/models' );
		$this->assertCount( 0, $this->db->calls );

		$this->kill->engage( 'global', '', '', 1 );
		$this->assertNull( $this->send( array( 'method' => 'GET' ), 'https://api.openai.com/v1/models' )['sent'] );
	}

	public function test_a_stream_is_estimated_unless_it_says_what_it_used(): void {
		$args = $this->send( self::chat( str_repeat( 'a', 40 ), array( 'stream' => true ) ) )['sent'];
		$this->answer( $args, "data: {\"choices\":[{\"delta\":{\"content\":\"12345678\"}}]}\n\ndata: [DONE]\n\n" );
		$this->assertSame( 1, $this->db->calls[1]['estimated'] );
		$this->assertSame( 2, $this->db->calls[1]['completion_tokens'] );

		$answer = DirectRequest::answer( "event: message_start\ndata: {\"message\":{\"usage\":{\"input_tokens\":7,\"output_tokens\":1}}}\n\nevent: message_delta\ndata: {\"usage\":{\"output_tokens\":30}}\n" );
		$this->assertSame( array( 'prompt' => 7, 'completion' => 30, 'total' => 37 ), $answer['usage'] );
	}

	public function test_an_image_is_counted_as_a_call_only(): void {
		$url  = 'https://api.openai.com/v1/images/generations';
		$args = $this->send( self::args( array( 'model' => 'img', 'prompt' => 'A cart' ) ), $url )['sent'];
		$this->answer( $args, '{"data":[{"b64_json":"' . str_repeat( 'A', 9000 ) . '"}]}', $url );
		$this->assertSame( 0, $this->db->calls[1]['total_tokens'] );
		$this->assertSame( 1, $this->month()['calls'] );
	}

	public function test_a_request_nobody_waits_for_is_still_counted(): void {
		$args             = $this->send( self::chat( str_repeat( 'a', 400 ), array( 'max_tokens' => 50 ) ) )['sent'];
		$args['blocking'] = false;
		$this->direct->debug( array( 'response' => array( 'code' => false ), 'body' => '' ), 'response', 'Requests', $args, self::OPENAI );
		$this->assertSame( 'ok', $this->db->calls[1]['status'] );
		$this->assertGreaterThan( 100, $this->month()['tokens'] );
	}

	public function test_azure_hosts(): void {
		$this->assertSame( 'azure-openai', Direct::provider_for( 'https://shop.openai.azure.com/openai/v1/chat/completions' ) );
		$this->assertSame( '', Direct::provider_for( 'https://openai.azure.com.evil.test/x' ) );
		$this->assertSame( '', Direct::provider_for( 'https://evilopenai.azure.com/x' ) );
	}

	public function test_the_old_on_setting_becomes_watch(): void {
		$this->assertSame( 'off', Settings::sanitize( array() )['direct_monitoring'] );
		foreach ( array( true, 1, '1' ) as $on ) {
			$this->assertSame( 'watch', Settings::sanitize( array( 'direct_monitoring' => $on ) )['direct_monitoring'] );
		}
		foreach ( array( false, 0, '0', 'loud' ) as $off ) {
			$this->assertSame( 'off', Settings::sanitize( array( 'direct_monitoring' => $off ) )['direct_monitoring'] );
		}
		$this->assertSame( 'enforce', Settings::sanitize( array( 'direct_monitoring' => 'enforce' ) )['direct_monitoring'] );
	}

	public function test_only_a_new_install_starts_watching(): void {
		$this->options = array();
		Schema::first_settings();
		$this->assertSame( 'watch', $this->options[ Settings::OPTION ]['direct_monitoring'] );

		foreach ( array( array( Schema::OPTION => '1' ), array( Settings::OPTION => array( 'currency' => 'EUR' ) ) ) as $existing ) {
			$this->options = $existing;
			Schema::first_settings();
			$this->assertSame( 'off', $this->settings->get( 'direct_monitoring' ) );
		}
	}
}
