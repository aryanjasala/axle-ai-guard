<?php
/**
 * Tests for the transport decorator and the body rewriters.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Rewriters;
use AryanX\Axle\AiGuard\Transport;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Mockery;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\Contracts\HttpTransporterInterface;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\DTO\Response;

/**
 * Covers Transport and Rewriters.
 */
final class TransportTest extends GuardTestCase {

	/** @var array Requests the inner transport got. */
	private $sent = array();

	/** @var int Status the inner transport answers with. */
	private $status = 200;

	protected function setUp(): void {
		parent::setUp();
		Filters\expectApplied( 'axle_ai_guard_caller' )->zeroOrMoreTimes()->andReturn( self::caller() );
		$this->settings->remember_caller( self::caller(), 'approved' );
		AiClient::$registry = null;
	}

	/**
	 * The inner transport.
	 *
	 * @return HttpTransporterInterface
	 */
	private function inner(): HttpTransporterInterface {
		$test = $this;
		return new class( $test ) implements HttpTransporterInterface {
			/** @var TransportTest */
			private $test;
			public function __construct( $test ) {
				$this->test = $test;
			}
			public function send( Request $request, ?RequestOptions $options = null ): Response {
				return $this->test->receive( $request );
			}
		};
	}

	/**
	 * What the inner transport does.
	 *
	 * @param Request $request Request.
	 * @return Response
	 */
	public function receive( Request $request ): Response {
		$this->sent[] = $request;
		if ( 0 === $this->status ) {
			throw new \RuntimeException( 'Network down' );
		}
		return new Response( $this->status, array(), '{"ok":true}' );
	}

	public function test_it_installs_around_the_existing_transport_once(): void {
		$registry              = AiClient::defaultRegistry();
		$registry->transporter = $this->inner();

		$this->guard->install_transport();
		$this->assertInstanceOf( Transport::class, $registry->transporter );
		$wrapped = $registry->transporter;
		$this->guard->install_transport();
		$this->assertSame( $wrapped, $registry->transporter );
	}

	public function test_it_redacts_an_openai_body_and_records_the_request(): void {
		Actions\expectDone( 'axle_ai_guard_data_redacted' )->once()->with( 'user_email', 2, 1 );
		$this->guard->before( self::event( 'Hi jane@example.com' ) );

		$transport = new Transport( $this->inner(), $this->guard, $this->detectors );
		$transport->send(
			new Request(
				'https://api.openai.com/v1/chat/completions',
				array(
					'model'    => 'jane@example.com-model',
					'messages' => array(
						array(
							'role'    => 'system',
							'content' => 'Reply to jane@example.com',
						),
						array(
							'role'    => 'user',
							'content' => array(
								array(
									'type' => 'text',
									'text' => 'Hi jane@example.com',
								),
							),
						),
					),
				)
			)
		);

		$data = $this->sent[0]->getData();
		$this->assertSame( 'Reply to [redacted:user_email]', $data['messages'][0]['content'] );
		$this->assertSame( 'Hi [redacted:user_email]', $data['messages'][1]['content'][0]['text'] );
		$this->assertSame( 'jane@example.com-model', $data['model'], 'Only text fields change.' );
		$this->assertSame( array( 'user_email' => 2 ), $this->guard->current()['redacted'] );
		$this->assertSame( 200, $this->guard->current()['http']['http_status'] );
	}

	/**
	 * One whole call through the transport: before event, request, after event.
	 *
	 * @param string $prompt  Prompt.
	 * @param array  $usage   Tokens in, out, thought.
	 * @param int    $user_id Person.
	 */
	private function run_call( string $prompt, array $usage = array( 1000, 500, 0 ), int $user_id = 0 ): void {
		$this->user = new \WP_User( $user_id );
		$transport  = new Transport( $this->inner(), $this->guard, $this->detectors );
		$this->guard->prevent( false );
		$this->guard->before( self::event( $prompt ) );
		$transport->send( new Request( 'https://api.example.test/v1/chat', array( 'prompt' => $prompt ) ) );
		$this->guard->after( self::event( $prompt, $usage ) );
	}

	public function test_an_identical_request_is_answered_from_a_stored_answer_when_the_plugin_opted_in(): void {
		$this->settings->save_policy( 'plugin:caller-a', array( 'reuse_minutes' => 30 ) );
		Filters\expectApplied( 'axle_ai_guard_reuse_minutes' )->zeroOrMoreTimes()->andReturnUsing(
			static function ( $minutes ) {
				return $minutes;
			}
		);

		$this->run_call( 'Summarise post 7' );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 1500, $this->db->calls[1]['total_tokens'] );

		$this->run_call( 'Summarise post 7' );
		$this->assertCount( 1, $this->sent, 'The provider was not called a second time.' );
		$second  = $this->db->calls[2];
		$profile = json_decode( $second['profile'], true );
		$this->assertSame( 'ok', $second['status'] );
		$this->assertSame( 0, $second['total_tokens'] );
		$this->assertSame( 0, $second['cost_micros'] );
		$this->assertSame( 1250, $profile['reused']['cost'] );
		$this->assertSame( 1500, $profile['reused']['tokens'] );

		$day = \AryanX\Axle\AiGuard\Usage::periods()['day'];
		$this->assertSame( 1500, $this->usage->get( $day, 'global' )['tokens'], 'Budgets are charged for the first call only.' );
		$this->assertSame( 1250, $this->usage->get( $day, 'reuse' )['cost'], 'What it saved is counted.' );

		$this->run_call( 'Summarise post 8' );
		$this->assertCount( 2, $this->sent, 'A different request is a different answer.' );
	}

	public function test_nothing_is_reused_without_opt_in_or_for_another_person_or_for_calls_with_findings(): void {
		$this->run_call( 'Summarise post 7' );
		$this->run_call( 'Summarise post 7' );
		$this->assertCount( 2, $this->sent, 'Off by default.' );

		$this->sent = array();
		$this->settings->save_policy( 'plugin:caller-a', array( 'reuse_minutes' => 30 ) );
		$this->run_call( 'Summarise post 9', array( 10, 5, 0 ), 5 );
		$this->run_call( 'Summarise post 9', array( 10, 5, 0 ), 6 );
		$this->assertCount( 2, $this->sent, 'One person never gets the answer of another.' );

		$this->sent = array();
		$this->run_call( 'Mail jane@example.com about post 9' );
		$this->run_call( 'Mail jane@example.com about post 9' );
		$this->assertCount( 2, $this->sent, 'A call with findings is never stored.' );
	}

	public function test_clearing_forgets_every_stored_answer_and_a_failed_call_stores_nothing(): void {
		$this->settings->save_policy( 'plugin:caller-a', array( 'reuse_minutes' => 30 ) );
		$this->run_call( 'Summarise post 7' );
		( new \AryanX\Axle\AiGuard\Reuse( $this->settings ) )->clear();
		$this->run_call( 'Summarise post 7' );
		$this->assertCount( 2, $this->sent );

		$this->sent   = array();
		$this->status = 500;
		try {
			$this->run_call( 'Summarise post 11' );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$this->guard->close_open();
		$this->status = 200;
		$this->run_call( 'Summarise post 11' );
		$this->assertCount( 2, $this->sent, 'An error is never stored.' );
	}

	public function test_redacting_a_string_body_keeps_empty_json_objects(): void {
		$this->guard->before( self::event( 'Hi jane@example.com' ) );

		$transport = new Transport( $this->inner(), $this->guard, $this->detectors );
		$transport->send(
			new Request(
				'https://api.openai.com/v1/chat/completions',
				'{"model":"m","messages":[{"role":"user","content":"Hi jane@example.com"}],"tools":[{"type":"function","function":{"name":"ping","parameters":{"type":"object","properties":{}}}}],"metadata":{},"stop":[]}'
			)
		);

		$body = (string) $this->sent[0]->getBody();
		$this->assertStringContainsString( '[redacted:user_email]', $body );
		$this->assertStringContainsString( '"properties":{}', $body );
		$this->assertStringContainsString( '"metadata":{}', $body );
		$this->assertStringContainsString( '"stop":[]', $body, 'An empty list stays a list.' );
	}

	public function test_requests_outside_a_call_pass_untouched(): void {
		$transport = new Transport( $this->inner(), $this->guard, $this->detectors );
		$request   = new Request( 'https://api.openai.com/v1/models', '{"q":"jane@example.com"}' );
		$transport->send( $request );
		$this->assertSame( $request, $this->sent[0] );
		$this->assertFalse( $this->guard->is_sending() );
	}

	public function test_a_raw_json_body_is_redacted_too(): void {
		$this->guard->before( self::event( 'Hi jane@example.com' ) );
		$transport = new Transport( $this->inner(), $this->guard, $this->detectors );
		$transport->send( new Request( 'https://generativelanguage.googleapis.com/v1/x', '{"contents":[{"parts":[{"text":"Hi jane@example.com"}]}]}' ) );

		$this->assertSame( '{"contents":[{"parts":[{"text":"Hi [redacted:user_email]"}]}]}', $this->sent[0]->getBody() );
	}

	public function test_failures_close_the_call(): void {
		$this->guard->before( self::event( 'One' ) );
		$this->status = 0;
		$transport    = new Transport( $this->inner(), $this->guard, $this->detectors );
		try {
			$transport->send( new Request( 'https://api.openai.com/v1/x', array( 'messages' => array() ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Network down', $e->getMessage() );
		}
		$this->assertSame( 'RuntimeException', $this->db->calls[1]['error_code'] );
		$this->assertNull( $this->guard->current() );
		$this->assertFalse( $this->guard->is_sending() );
	}

	public function test_the_rewriters_per_format(): void {
		$upper = 'strtoupper';
		$this->assertSame( array( 'system' => 'BE NICE', 'anthropic_version' => 'x', 'messages' => array( array( 'role' => 'user', 'content' => 'HI' ) ) ), Rewriters::apply( array( 'system' => 'be nice', 'anthropic_version' => 'x', 'messages' => array( array( 'role' => 'user', 'content' => 'hi' ) ) ), $upper ) );
		$this->assertSame( array( 'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => 'HI' ) ) ) ) ), Rewriters::apply( array( 'contents' => array( array( 'role' => 'user', 'parts' => array( array( 'text' => 'hi' ) ) ) ) ), $upper ) );
		$this->assertSame( array( 'model' => 'm', 'input' => array( 'A', 'B' ) ), Rewriters::apply( array( 'model' => 'm', 'input' => array( 'a', 'b' ) ), $upper ) );
		$this->assertSame( array( 'prompt' => 'X', 'model' => 'm' ), Rewriters::apply( array( 'prompt' => 'x', 'model' => 'm' ), $upper ) );
	}

	public function test_the_rewriters_filter(): void {
		Filters\expectApplied( 'axle_ai_guard_provider_body_rewriters' )->once()->with( Mockery::type( 'array' ) )->andReturn(
			array(
				'custom' => static function ( array $body, callable $redact ): array {
					$body['query'] = $redact( $body['query'] );
					return $body;
				},
				'broken' => 'not callable',
			)
		);
		$this->assertSame( array( 'query' => 'SECRET' ), Rewriters::apply( array( 'query' => 'secret' ), 'strtoupper' ) );
	}
}
