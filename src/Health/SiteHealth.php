<?php
/**
 * Site Health tests.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Health;

use AryanX\Axle\AiGuard\Admin\Page;
use AryanX\Axle\AiGuard\Calls;
use AryanX\Axle\AiGuard\Context;
use AryanX\Axle\AiGuard\Forecast;
use AryanX\Axle\AiGuard\Policy;
use AryanX\Axle\AiGuard\Runaway;
use AryanX\Axle\AiGuard\Service;
use AryanX\Axle\AiGuard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Eight checks: AI calls without any budget, providers with their own
 * transport (no redaction), many unknown callers, double logging with the AI
 * plugin, connector keys stored in the database, a runaway caller, and a
 * budget that runs out before the month does.
 */
final class SiteHealth implements Service {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The call log.
	 *
	 * @var Calls
	 */
	private Calls $calls;

	/**
	 * Policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Runaway guard.
	 *
	 * @var Runaway
	 */
	private Runaway $runaway;

	/**
	 * Forecast.
	 *
	 * @var Forecast
	 */
	private Forecast $forecast;

	/**
	 * Sets up the tests.
	 *
	 * @param Settings $settings Settings.
	 * @param Calls    $calls    The call log.
	 * @param Policy   $policy   Policy.
	 * @param Runaway  $runaway  Runaway guard.
	 * @param Forecast $forecast Forecast.
	 */
	public function __construct( Settings $settings, Calls $calls, Policy $policy, Runaway $runaway, Forecast $forecast ) {
		$this->settings = $settings;
		$this->calls    = $calls;
		$this->policy   = $policy;
		$this->runaway  = $runaway;
		$this->forecast = $forecast;
	}

	/**
	 * Adds the tests.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'tests' ) );
	}

	/**
	 * Registers the tests.
	 *
	 * @param mixed $tests Tests.
	 * @return array
	 */
	public function tests( $tests ): array {
		$tests = (array) $tests;
		foreach ( array( 'budget', 'transport', 'unknown', 'double_log', 'keys', 'runaway', 'forecast', 'visitor_ip', 'direct' ) as $test ) {
			$tests['direct'][ 'axle_ai_guard_' . $test ] = array(
				'label' => __( 'Axle AI Guard', 'axle-ai-guard' ),
				'test'  => array( $this, 'test_' . $test ),
			);
		}

		return $tests;
	}

	/**
	 * One Site Health test result, good or recommended.
	 *
	 * @param string $id          Test id.
	 * @param bool   $good        Whether it passed.
	 * @param string $label       Heading.
	 * @param string $description Text.
	 * @return array
	 */
	private static function result( string $id, bool $good, string $label, string $description ): array {
		return array(
			'label'       => $label,
			'status'      => $good ? 'good' : 'recommended',
			'badge'       => array(
				'label' => __( 'AI', 'axle-ai-guard' ),
				'color' => $good ? 'blue' : 'orange',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $good ? '' : sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url( 'budgets' ) ), esc_html__( 'Open AI Guard', 'axle-ai-guard' ) ),
			'test'        => 'axle_ai_guard_' . $id,
		);
	}

	/**
	 * Health numbers for the last 30 days.
	 *
	 * @return array{calls: int, unknown: int, untransported: string[]}
	 */
	private function recent(): array {
		return $this->calls->health( gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
	}

	/**
	 * AI calls happen and no budget is set.
	 *
	 * @return array
	 */
	public function test_budget(): array {
		$has = (bool) array_filter( $this->policy->budget( 'global' ) );
		foreach ( array_keys( $this->settings->policies() ) as $subject ) {
			$has = $has || (bool) array_filter( $this->policy->budget( $subject ) );
		}
		$good = $has || 0 === $this->recent()['calls'];

		return self::result(
			'budget',
			$good,
			$good ? __( 'AI spending has a limit, or there is none to limit', 'axle-ai-guard' ) : __( 'AI calls happen with no budget', 'axle-ai-guard' ),
			$good ? __( 'Either a budget is set, or no AI calls were made in the last 30 days.', 'axle-ai-guard' ) : __( 'Plugins made AI calls in the last 30 days and no budget is set, so nothing stops a runaway loop from running up the bill. Set a monthly money budget for the site.', 'axle-ai-guard' )
		);
	}

	/**
	 * Providers whose calls never went through the transport, so redaction cannot reach them.
	 *
	 * @return array
	 */
	public function test_transport(): array {
		$own  = $this->recent()['untransported'];
		$good = ! $own;

		return self::result(
			'transport',
			$good,
			$good ? __( 'AI requests go through the WordPress transport', 'axle-ai-guard' ) : __( 'An AI provider sends requests on its own', 'axle-ai-guard' ),
			$good
				? __( 'Data rules in redact mode can rewrite what providers receive.', 'axle-ai-guard' )
				/* translators: %s: provider ids. */
				: sprintf( __( 'These providers send requests without the AI Client transport, so personal data can be blocked but not redacted: %s.', 'axle-ai-guard' ), implode( ', ', $own ) )
		);
	}

	/**
	 * More than 10% of calls come from callers that could not be attributed.
	 *
	 * @return array
	 */
	public function test_unknown(): array {
		$recent = $this->recent();
		$good   = 0 === $recent['calls'] || $recent['unknown'] * 10 <= $recent['calls'];

		return self::result(
			'unknown',
			$good,
			$good ? __( 'AI calls are attributed to their plugins', 'axle-ai-guard' ) : __( 'Many AI calls come from unknown callers', 'axle-ai-guard' ),
			$good ? __( 'Most calls in the last 30 days were traced to a plugin, theme or mu-plugin.', 'axle-ai-guard' ) : __( 'More than 1 in 10 AI calls in the last 30 days could not be traced to a plugin, so per-plugin budgets and switches do not apply to them. The Calls screen shows the file each call came from; rules for the caller "unknown" cover them.', 'axle-ai-guard' )
		);
	}

	/**
	 * The AI plugin logs requests too.
	 *
	 * @return array
	 */
	public function test_double_log(): array {
		$good = ! Page::ai_plugin_feature( 'ai-request-logging' );

		return self::result(
			'double_log',
			$good,
			$good ? __( 'AI calls are logged once', 'axle-ai-guard' ) : __( 'AI calls are logged twice', 'axle-ai-guard' ),
			$good ? __( 'Only Axle AI Guard logs AI calls.', 'axle-ai-guard' ) : __( 'The AI plugin\'s request logging is also on. Both work side by side; you may want to keep only one log.', 'axle-ai-guard' )
		);
	}

	/**
	 * Connector API keys stored in the database.
	 *
	 * @return array
	 */
	public function test_keys(): array {
		$stored = array();
		if ( function_exists( 'wp_get_connectors' ) ) {
			foreach ( array_keys( (array) wp_get_connectors() ) as $id ) {
				$value = get_option( 'connectors_ai_' . sanitize_key( (string) $id ) . '_api_key', '' );
				if ( is_string( $value ) && '' !== $value ) {
					$stored[] = (string) $id;
				}
			}
		}
		$good = ! $stored;

		return self::result(
			'keys',
			$good,
			$good ? __( 'No AI API keys are stored in the database', 'axle-ai-guard' ) : __( 'AI API keys are stored in the database', 'axle-ai-guard' ),
			$good
				? __( 'Connector keys come from environment variables or constants, or none are set.', 'axle-ai-guard' )
				/* translators: %s: connector ids. */
				: sprintf( __( 'The keys of these connectors are stored as plain text options: %s. Anyone with a database copy can use them. Move them to an environment variable or a constant in wp-config.php.', 'axle-ai-guard' ), implode( ', ', $stored ) )
		);
	}

	/**
	 * A caller was flagged as a runaway and nobody dealt with it, or the guard is off.
	 *
	 * @return array
	 */
	public function test_runaway(): array {
		$open = $this->runaway->open_events();
		$off  = 'off' === $this->runaway->mode();
		$good = ! $open && ! $off;

		if ( $open ) {
			$names = implode( ', ', array_unique( array_map( 'strval', array_column( $open, 'caller' ) ) ) );
			$label = __( 'A plugin made far more AI calls than usual', 'axle-ai-guard' );
			/* translators: %s: caller keys. */
			$description = sprintf( __( 'These plugins went past their normal number of AI calls: %s. Open AI Guard to resume them, raise the limit, or dismiss the warning.', 'axle-ai-guard' ), $names );
		} elseif ( $off ) {
			$label       = __( 'Runaway protection is off', 'axle-ai-guard' );
			$description = __( 'Nothing watches for a plugin that suddenly calls AI in a loop. Turn it on in the AI Guard settings.', 'axle-ai-guard' );
		} else {
			$label       = __( 'No plugin is running away', 'axle-ai-guard' );
			$description = __( 'Every plugin makes about as many AI calls as it normally does.', 'axle-ai-guard' );
		}

		return self::result( 'runaway', $good, $label, $description );
	}

	/**
	 * A monthly budget runs out before the month ends at the current pace.
	 *
	 * @return array
	 */
	public function test_forecast(): array {
		$crossing = array();
		foreach ( $this->forecast->all() as $forecast ) {
			if ( $forecast['crosses'] || 'reached' === $forecast['state'] ) {
				$crossing[] = (string) $forecast['subject'];
			}
		}
		$good = ! $crossing;

		return self::result(
			'forecast',
			$good,
			$good ? __( 'Monthly AI budgets last until month end', 'axle-ai-guard' ) : __( 'A monthly AI budget runs out early', 'axle-ai-guard' ),
			$good
				? __( 'At the pace of the last seven days, no monthly budget is used up before the month ends.', 'axle-ai-guard' )
				/* translators: %s: budget subjects. */
				: sprintf( __( 'At the pace of the last seven days, the monthly budget of %s is used up before the month ends, and AI calls stop until the next one.', 'axle-ai-guard' ), implode( ', ', $crossing ) )
		);
	}

	/**
	 * Plugins call AI providers directly and are only watched. Also says what cannot be seen.
	 *
	 * @return array
	 */
	public function test_direct(): array {
		$mode    = (string) $this->settings->get( 'direct_monitoring' );
		$callers = 'watch' === $mode ? $this->calls->direct_callers( gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) : array();
		$good    = ! $callers;

		if ( 'enforce' === $mode ) {
			$label = __( 'AI Guard limits direct AI calls too', 'axle-ai-guard' );
		} elseif ( 'off' === $mode ) {
			$label = __( 'AI Guard does not watch direct AI calls', 'axle-ai-guard' );
		} elseif ( $good ) {
			$label = __( 'No plugin calls AI directly', 'axle-ai-guard' );
		} else {
			$label = __( 'Some plugins call AI directly and are not limited', 'axle-ai-guard' );
		}

		$result = self::result( 'direct', $good, $label, Page::unseen_calls() );
		if ( ! $good ) {
			$result['actions'] = sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url( 'overview' ) ), esc_html__( 'Open AI Guard', 'axle-ai-guard' ) );
		}

		return $result;
	}

	/**
	 * The visitor rate limit cannot tell visitors apart because the site sits behind a proxy.
	 *
	 * @return array
	 */
	public function test_visitor_ip(): array {
		$check = Context::proxy_check();
		$limit = $this->policy->rate_limit( 'ip:0' );
		$good  = 'ok' === $check['state'] || $limit <= 0;

		if ( $good ) {
			$label       = __( 'Visitors are told apart for the AI rate limit', 'axle-ai-guard' );
			$description = __( 'The per visitor rate limit sees each visitor\'s own address, or it is off.', 'axle-ai-guard' );
		} elseif ( 'missing' === $check['state'] ) {
			$label = __( 'The visitor address header is not sent', 'axle-ai-guard' );
			/* translators: %s: header name. */
			$description = sprintf( __( 'AXLE_AI_GUARD_IP_HEADER names %s, but this request does not carry it. Visitors who are not logged in may all share one rate limit. Check the header name against your proxy or CDN.', 'axle-ai-guard' ), $check['header'] );
		} else {
			$label = __( 'All visitors may share one AI rate limit', 'axle-ai-guard' );
			$hint  = '' !== $check['header']
				/* translators: %s: header name. */
				? sprintf( __( 'This request carries %1$s. Add define( \'AXLE_AI_GUARD_IP_HEADER\', \'%1$s\' ); to wp-config.php, and list your proxies in AXLE_AI_GUARD_TRUSTED_PROXIES.', 'axle-ai-guard' ), $check['header'] )
				: __( 'Set AXLE_AI_GUARD_IP_HEADER in wp-config.php to the header your proxy uses, or turn the per visitor limit off.', 'axle-ai-guard' );
			/* translators: 1: the address the server sees, 2: what to do. */
			$description = sprintf( __( 'The server sees the connection from %1$s, which looks like a proxy or CDN. Every visitor who is not logged in counts against the same per visitor limit, so a front end AI feature can start failing under light traffic. %2$s', 'axle-ai-guard' ), '' !== $check['remote'] ? $check['remote'] : __( 'an unknown address', 'axle-ai-guard' ), $hint );
		}

		return self::result( 'visitor_ip', $good, $label, $description );
	}
}
