<?php
/**
 * `wp axle-ai-guard calls --format=ids`.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Tests\Unit;

use AryanX\Axle\AiGuard\Allowance;
use AryanX\Axle\AiGuard\Calls;
use AryanX\Axle\AiGuard\Cleanup;
use AryanX\Axle\AiGuard\Cli\Command;
use AryanX\Axle\AiGuard\Requests;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class round8_CliIdsTest extends GuardTestCase {

	public function test_ids_are_the_call_ids(): void {
		\WP_CLI::reset();
		foreach ( array( 'ok', 'blocked' ) as $status ) {
			$this->calls->insert(
				array(
					'block_rule'   => '',
					'total_tokens' => 0,
					'cost_micros'  => 0,
					'currency'     => 'USD',
					'http_status'  => 200,
				) + Calls::row_for(
					array(
						'path'     => 'client',
						'caller'   => array( 'type' => 'plugin', 'slug' => 'seo', 'file' => '', 'line' => 0 ),
						'context'  => 'admin',
						'user_id'  => 1,
						'roles'    => array(),
						'ip'       => '',
						'ip_key'   => '',
						'provider' => 'openai',
						'model'    => 'gpt',
					),
					$status
				)
			);
		}
		$requests = new Requests( new Allowance(), $this->alerts );
		$command  = new Command( $this->settings, $this->kill, $this->detectors, $this->prices, $this->calls, $this->reports, new Cleanup( $this->settings, $this->calls, $this->usage, $this->prices, $requests ), $this->runaway, $this->forecast, $requests );

		$command->calls( array(), array( 'format' => 'ids' ) );

		$items = \WP_CLI::$formatted[0]['items'];
		$this->assertCount( 2, $items );
		// What WP-CLI does with "ids": it joins the items.
		$this->assertMatchesRegularExpression( '/^\d+ \d+$/', implode( ' ', $items ) );
		\WP_CLI::reset();
	}
}
