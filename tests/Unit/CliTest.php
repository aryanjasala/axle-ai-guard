<?php
/**
 * Tests for the WP-CLI context flag: --from, and the guard against WP-CLI's global --context.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Allowance;
use AryanX\Axle\AiGuard\Cleanup;
use AryanX\Axle\AiGuard\Cli\Command;
use AryanX\Axle\AiGuard\Requests;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

/**
 * Runs kill, resume and rules test the way WP-CLI hands them their flags.
 */
final class CliTest extends GuardTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();
	}

	protected function tearDown(): void {
		\WP_CLI::reset();
		parent::tearDown();
	}

	private function command(): Command {
		$requests = new Requests( new Allowance(), $this->alerts );

		return new Command( $this->settings, $this->kill, $this->detectors, $this->prices, $this->calls, $this->reports, new Cleanup( $this->settings, $this->calls, $this->usage, $this->prices, $requests ), $this->runaway, $this->forecast, $requests );
	}

	/**
	 * Runs a command and returns the error it stopped with, or '' when it ran.
	 *
	 * @param callable $run Runs the command.
	 * @return string
	 */
	private static function refusal( callable $run ): string {
		try {
			$run();
		} catch ( \RuntimeException $error ) {
			return $error->getMessage();
		}
		return '';
	}

	public function test_kill_and_resume_from_one_context_leave_the_rest_of_the_site_alone(): void {
		$this->command()->kill( array(), array( 'from' => 'Front' ) );

		$this->assertTrue( $this->kill->is_on( 'context', 'front' ) );
		$this->assertFalse( $this->kill->global_on() );
		$this->assertSame( 'Success: AI calls switched off for the front context.', end( \WP_CLI::$lines ) );

		$this->command()->resume( array(), array( 'from' => 'front' ) );
		$this->assertFalse( $this->kill->any_on() );
	}

	public function test_a_context_that_does_not_exist_is_refused(): void {
		$message = self::refusal(
			function () {
				$this->command()->kill( array(), array( 'from' => 'moon' ) );
			}
		);

		$this->assertSame( '--from takes one of: admin, front, cron, rest, ajax, cli.', $message );
		$this->assertFalse( $this->kill->any_on() );
	}

	public function test_the_global_context_flag_alone_is_refused_instead_of_working_the_site_wide_switch(): void {
		// What `wp axle-ai-guard kill --context=admin` gives the command: WP-CLI takes --context for itself.
		\WP_CLI::$runtime = array( 'context' => 'admin' );

		$message = self::refusal(
			function () {
				$this->command()->kill( array(), array() );
			}
		);
		$this->assertStringContainsString( 'use --from=admin', $message );
		$this->assertFalse( $this->kill->any_on(), 'Nothing was switched off.' );

		// The site-wide switch is on; resume --context=admin must not switch it back on.
		$this->kill->engage( 'global', '', 'Incident', 1 );
		$message = self::refusal(
			function () {
				$this->command()->resume( array(), array() );
			}
		);
		$this->assertStringContainsString( 'use --from=admin', $message );
		$this->assertTrue( $this->kill->global_on() );
	}

	public function test_the_global_context_flag_with_from_plugin_or_provider_runs(): void {
		\WP_CLI::$runtime = array( 'context' => 'admin' );

		$this->command()->kill( array(), array( 'from' => 'cron' ) );
		$this->command()->kill( array(), array( 'plugin' => 'chatbot' ) );
		$this->command()->kill( array(), array( 'provider' => 'openai' ) );

		$this->assertTrue( $this->kill->is_on( 'context', 'cron' ) );
		$this->assertTrue( $this->kill->is_on( 'plugin', 'chatbot' ) );
		$this->assertTrue( $this->kill->is_on( 'provider', 'openai' ) );
		$this->assertFalse( $this->kill->global_on() );
	}

	public function test_rules_test_runs_in_the_context_from_names(): void {
		$this->command()->rules( array( 'test', 'Mail jane@example.com' ), array( 'from' => 'front' ) );

		$this->assertSame( 'front', json_decode( (string) end( \WP_CLI::$lines ), true )['context'] );

		\WP_CLI::$runtime = array( 'context' => 'admin' );
		$message          = self::refusal(
			function () {
				$this->command()->rules( array( 'test', 'Mail jane@example.com' ), array( 'plugin' => 'seo-writer' ) );
			}
		);
		$this->assertStringContainsString( 'use --from=admin', $message );
	}

	public function test_reuse_set_opts_a_plugin_in_and_clear_bumps_the_generation(): void {
		$this->command()->reuse( array( 'set', 'seo-writer' ), array( 'minutes' => '45' ) );
		$this->assertSame( 45, $this->settings->policy( 'plugin:seo-writer' )['reuse_minutes'] );

		$message = self::refusal(
			function () {
				$this->command()->reuse( array( 'set', 'seo-writer' ), array() );
			}
		);
		$this->assertStringContainsString( 'reuse set <plugin>', $message );

		$this->command()->reuse( array( 'clear' ), array() );
		$this->assertSame( 1, (int) get_option( 'axle_ai_guard_reuse_gen', 0 ) );
	}

	public function test_replay_tests_a_rule_against_the_log_and_changes_nothing(): void {
		$this->db->insert(
			'wp_axle_ai_guard_calls',
			array(
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'caller_slug' => 'chat',
				'status'      => 'ok',
				'profile'     => wp_json_encode( array( 'findings' => array( 'email' => 1 ) ) ),
			)
		);

		$this->command()->replay( array( 'rule', 'email', 'block' ), array( 'format' => 'json' ) );
		$result = json_decode( (string) end( \WP_CLI::$lines ), true );

		$this->assertSame( 1, $result['would_change'] );
		$this->assertSame( 'log', $this->detectors->mode( 'email' ), 'The mode did not change.' );

		$this->assertStringContainsString(
			'detector id',
			self::refusal(
				function () {
					$this->command()->replay( array( 'rule', 'nope', 'block' ), array() );
				}
			)
		);
	}

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself and never passes them to a command.
		$global = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}
}
