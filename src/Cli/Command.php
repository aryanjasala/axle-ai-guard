<?php
/**
 * WP-CLI: wp axle-ai-guard.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard\Cli;

use AryanX\Axle\AiGuard\Calls;
use AryanX\Axle\AiGuard\Cleanup;
use AryanX\Axle\AiGuard\Detectors;
use AryanX\Axle\AiGuard\KillSwitch;
use AryanX\Axle\AiGuard\NetworkBudget;
use AryanX\Axle\AiGuard\Forecast;
use AryanX\Axle\AiGuard\Prices;
use AryanX\Axle\AiGuard\Reports;
use AryanX\Axle\AiGuard\Requests;
use AryanX\Axle\AiGuard\Reuse;
use AryanX\Axle\AiGuard\Runaway;
use AryanX\Axle\AiGuard\Settings;
use AryanX\Axle\AiGuard\Usage;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * See and control the AI calls plugins make: usage, calls, kill switches, budgets, rate limits, data rules and prices.
 */
final class Command {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Kill switches.
	 *
	 * @var KillSwitch
	 */
	private KillSwitch $kill;

	/**
	 * Data rules.
	 *
	 * @var Detectors
	 */
	private Detectors $detectors;

	/**
	 * Prices.
	 *
	 * @var Prices
	 */
	private Prices $prices;

	/**
	 * The call log.
	 *
	 * @var Calls
	 */
	private Calls $calls;

	/**
	 * Reports.
	 *
	 * @var Reports
	 */
	private Reports $reports;

	/**
	 * Clean-up.
	 *
	 * @var Cleanup
	 */
	private Cleanup $cleanup;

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
	 * Requests for more AI.
	 *
	 * @var Requests
	 */
	private Requests $requests;

	/**
	 * Sets up the command.
	 *
	 * @param Settings   $settings  Settings.
	 * @param KillSwitch $kill      Kill switches.
	 * @param Detectors  $detectors Data rules.
	 * @param Prices     $prices    Prices.
	 * @param Calls      $calls     The call log.
	 * @param Reports    $reports   Reports.
	 * @param Cleanup    $cleanup   Clean-up.
	 * @param Runaway    $runaway   Runaway guard.
	 * @param Forecast   $forecast  Forecast.
	 * @param Requests   $requests  Requests for more AI.
	 */
	public function __construct( Settings $settings, KillSwitch $kill, Detectors $detectors, Prices $prices, Calls $calls, Reports $reports, Cleanup $cleanup, Runaway $runaway, Forecast $forecast, Requests $requests ) {
		$this->settings  = $settings;
		$this->kill      = $kill;
		$this->detectors = $detectors;
		$this->prices    = $prices;
		$this->calls     = $calls;
		$this->reports   = $reports;
		$this->cleanup   = $cleanup;
		$this->runaway   = $runaway;
		$this->forecast  = $forecast;
		$this->requests  = $requests;
	}

	/**
	 * Shows AI usage for today or this month.
	 *
	 * ## OPTIONS
	 *
	 * [--period=<period>]
	 * : day or month.
	 * ---
	 * default: month
	 * ---
	 *
	 * [--by=<group>]
	 * : plugin, provider, model or user.
	 * ---
	 * default: plugin
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard usage --period=day --by=model
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function usage( $args, $assoc ): void {
		$period   = 'day' === ( $assoc['period'] ?? '' ) ? 'day' : 'month';
		$currency = $this->prices->currency();
		$rows     = array();
		foreach ( $this->reports->usage( $period, (string) ( $assoc['by'] ?? 'plugin' ) ) as $row ) {
			$row['cost'] = Prices::format( (int) $row['cost'], $currency );
			$rows[]      = $row;
		}
		$total = $this->reports->totals( $period );
		if ( 'table' === ( $assoc['format'] ?? 'table' ) ) {
			/* translators: 1: calls, 2: tokens, 3: cost, 4: blocked. */
			WP_CLI::log( sprintf( __( 'Total: %1$d calls, %2$d tokens, %3$s, %4$d blocked.', 'axle-ai-guard' ), $total['calls'], $total['tokens'], Prices::format( $total['cost'], $currency ), $total['blocked'] ) );
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'name', 'calls', 'tokens', 'cost', 'blocked' ) );
	}

	/**
	 * Shows AI usage per user or per role for a period.
	 *
	 * Each user counts under their first role. Cost is listed per currency, as
	 * a plain number in that currency.
	 *
	 * ## OPTIONS
	 *
	 * [--period=<period>]
	 * : today, 7d, 30d, month or last_month.
	 * ---
	 * default: month
	 * ---
	 *
	 * [--by=<group>]
	 * : user or role.
	 * ---
	 * default: user
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard user-usage --period=7d --by=role
	 *     wp axle-ai-guard user-usage --format=csv > usage.csv
	 *
	 * @subcommand user-usage
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function user_usage( $args, $assoc ): void {
		$by     = 'role' === ( $assoc['by'] ?? '' ) ? 'role' : 'user';
		$report = $this->reports->user_usage( (string) ( $assoc['period'] ?? 'month' ) );
		$rows   = $this->reports->user_usage_csv( $report, $by );
		$header = array_shift( $rows );
		$items  = array();
		foreach ( $rows as $row ) {
			$items[] = array_combine( $header, $row );
		}
		if ( 'table' === ( $assoc['format'] ?? 'table' ) ) {
			/* translators: 1: period name, 2: first day, 3: calls. */
			WP_CLI::log( sprintf( __( '%1$s (from %2$s UTC): %3$d calls.', 'axle-ai-guard' ), $report['label'], substr( $report['since'], 0, 10 ), $report['totals']['calls'] ) );
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $items, $header );
	}

	/**
	 * Lists logged AI calls, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : pending, ok, error or blocked.
	 *
	 * [--plugin=<caller>]
	 * : Caller key, such as a plugin folder.
	 *
	 * [--provider=<provider>]
	 * : Provider id.
	 *
	 * [--since=<date>]
	 * : UTC date or datetime.
	 *
	 * [--limit=<limit>]
	 * : How many.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function calls( $args, $assoc ): void {
		$since = isset( $assoc['since'] ) ? strtotime( (string) $assoc['since'] . ' UTC' ) : false;
		$rows  = $this->calls->query(
			array(
				'status'   => (string) ( $assoc['status'] ?? '' ),
				'caller'   => (string) ( $assoc['plugin'] ?? '' ),
				'provider' => (string) ( $assoc['provider'] ?? '' ),
				'since'    => $since ? gmdate( 'Y-m-d H:i:s', $since ) : '',
				'per_page' => (int) ( $assoc['limit'] ?? 20 ),
			)
		)['rows'];

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'id'         => $row['id'],
				'started_at' => $row['started_at'],
				'status'     => $row['status'],
				'rule'       => $row['block_rule'],
				'caller'     => $row['caller_slug'],
				'context'    => $row['context'],
				'provider'   => $row['provider'],
				'model'      => $row['model'],
				'tokens'     => $row['total_tokens'],
				'cost'       => Prices::format( (int) $row['cost_micros'], '' !== (string) $row['currency'] ? (string) $row['currency'] : $this->prices->currency() ),
				'http'       => $row['http_status'],
				'path'       => $row['path'],
			);
		}
		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			// WP-CLI joins the items it is given, so it gets the IDs, not the rows.
			$items = array_column( $items, 'id' );
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'id', 'started_at', 'status', 'rule', 'caller', 'context', 'provider', 'model', 'tokens', 'cost', 'http', 'path' ) );
	}

	/**
	 * Shows one call with its data profile.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Call id.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function call( $args, $assoc ): void {
		unset( $assoc );
		$row = $this->calls->get( (int) ( $args[0] ?? 0 ) );
		if ( ! $row ) {
			WP_CLI::error( __( 'No call with that ID.', 'axle-ai-guard' ) );
			return;
		}
		$data           = Reports::present( $row, true );
		$data['prompt'] = $this->calls->prompt( (int) $row['id'] );
		WP_CLI::line( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Switches AI calls off: for the site, a plugin, a provider or a context.
	 *
	 * ## OPTIONS
	 *
	 * [--plugin=<caller>]
	 * : Caller key.
	 *
	 * [--provider=<provider>]
	 * : Provider id.
	 *
	 * [--from=<context>]
	 * : Calls made from this context: admin, front, cron, rest, ajax or cli.
	 *
	 * [--reason=<reason>]
	 * : Why.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard kill --plugin=chatbot --reason="Loop on the contact page"
	 *     wp axle-ai-guard kill --from=front --reason="No AI for visitors"
	 *     wp axle-ai-guard kill
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function kill( $args, $assoc ): void {
		list( $scope, $subject ) = self::scope( $assoc );
		$changed                 = $this->kill->engage( $scope, $subject, (string) ( $assoc['reason'] ?? '' ), get_current_user_id() );
		$what                    = KillSwitch::describe( $scope, $subject );
		/* translators: %s: what was switched off. */
		WP_CLI::success( $changed ? sprintf( __( 'AI calls switched off for %s.', 'axle-ai-guard' ), $what ) : sprintf( __( 'AI calls were already off for %s.', 'axle-ai-guard' ), $what ) );
	}

	/**
	 * Switches AI calls back on.
	 *
	 * ## OPTIONS
	 *
	 * [--plugin=<caller>]
	 * : Caller key.
	 *
	 * [--provider=<provider>]
	 * : Provider id.
	 *
	 * [--from=<context>]
	 * : Calls made from this context: admin, front, cron, rest, ajax or cli.
	 *
	 * [--all]
	 * : Every switch on this site.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function resume( $args, $assoc ): void {
		if ( ! empty( $assoc['all'] ) ) {
			/* translators: %d: number of switches. */
			WP_CLI::success( sprintf( __( 'Turned %d switches off.', 'axle-ai-guard' ), $this->kill->release_all( get_current_user_id() ) ) );
			return;
		}
		list( $scope, $subject ) = self::scope( $assoc );
		$changed                 = $this->kill->release( $scope, $subject, get_current_user_id() );
		$what                    = KillSwitch::describe( $scope, $subject );
		/* translators: %s: what was switched on. */
		WP_CLI::success( $changed ? sprintf( __( 'AI calls switched back on for %s.', 'axle-ai-guard' ), $what ) : sprintf( __( 'No switch was on for %s.', 'axle-ai-guard' ), $what ) );
		if ( 'global' === $scope && $this->kill->global_on() ) {
			WP_CLI::warning( __( 'AI is still off: the AXLE_AI_GUARD_KILL constant or the network switch is on.', 'axle-ai-guard' ) );
		}
	}

	/**
	 * Lists the switches that are on.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand switches
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function switches( $args, $assoc ): void {
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $this->kill->active(), array( 'scope', 'subject', 'reason', 'by', 'at', 'source' ) );
	}

	/**
	 * Lists or sets budgets.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or set.
	 *
	 * [<subject>]
	 * : For set: global or plugin:<caller>.
	 *
	 * [--daily-tokens=<n>]
	 * : Tokens per day, 0 for none.
	 *
	 * [--monthly-tokens=<n>]
	 * : Tokens per month.
	 *
	 * [--daily-cost=<amount>]
	 * : Money per day, in the site currency, such as 2.50.
	 *
	 * [--monthly-cost=<amount>]
	 * : Money per month.
	 *
	 * [--format=<format>]
	 * : For list.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard budget set global --monthly-cost=50
	 *     wp axle-ai-guard budget set plugin:chatbot --daily-tokens=200000
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function budget( $args, $assoc ): void {
		if ( 'set' === ( $args[0] ?? '' ) ) {
			$subject = Settings::subject( (string) ( $args[1] ?? '' ) );
			if ( '' === $subject ) {
				WP_CLI::error( __( 'Give a subject: global or plugin:<caller>.', 'axle-ai-guard' ) );
				return;
			}
			$values = array();
			foreach ( array( 'daily-tokens', 'monthly-tokens' ) as $key ) {
				if ( isset( $assoc[ $key ] ) ) {
					$values[ str_replace( '-', '_', $key ) ] = max( 0, (int) $assoc[ $key ] );
				}
			}
			foreach ( array( 'daily-cost', 'monthly-cost' ) as $key ) {
				if ( isset( $assoc[ $key ] ) ) {
					$values[ str_replace( '-', '_', $key ) ] = Prices::to_micros( $assoc[ $key ] );
				}
			}
			$this->settings->save_policy( $subject, $values );
			/* translators: %s: subject. */
			WP_CLI::success( sprintf( __( 'Budget of %s saved.', 'axle-ai-guard' ), $subject ) );
			return;
		}

		$currency = $this->prices->currency();
		$rows     = array();
		foreach ( $this->reports->limits()['budgets'] as $entry ) {
			$rows[] = array(
				'subject'        => $entry['subject'],
				'daily_tokens'   => $entry['used']['daily_tokens'] . ' / ' . ( $entry['budget']['daily_tokens'] ? $entry['budget']['daily_tokens'] : '-' ),
				'monthly_tokens' => $entry['used']['monthly_tokens'] . ' / ' . ( $entry['budget']['monthly_tokens'] ? $entry['budget']['monthly_tokens'] : '-' ),
				'daily_cost'     => Prices::format( $entry['used']['daily_cost'], $currency ) . ' / ' . ( $entry['budget']['daily_cost'] ? Prices::format( $entry['budget']['daily_cost'], $currency ) : '-' ),
				'monthly_cost'   => Prices::format( $entry['used']['monthly_cost'], $currency ) . ' / ' . ( $entry['budget']['monthly_cost'] ? Prices::format( $entry['budget']['monthly_cost'], $currency ) : '-' ),
				'per_minute'     => $entry['per_minute'],
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'subject', 'daily_tokens', 'monthly_tokens', 'daily_cost', 'monthly_cost', 'per_minute' ) );
	}

	/**
	 * Sets a rate limit.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : set.
	 *
	 * <subject>
	 * : global, plugin:<caller>, or the defaults: plugins, users, ips.
	 *
	 * --per-minute=<n>
	 * : Calls per minute. 0 turns it off; -1 puts a plugin back on the default.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard limit set plugin:chatbot --per-minute=10
	 *     wp axle-ai-guard limit set ips --per-minute=3
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function limit( $args, $assoc ): void {
		$subject = strtolower( (string) ( $args[1] ?? '' ) );
		$value   = (int) ( $assoc['per-minute'] ?? 0 );
		$map     = array(
			'plugins' => 'rate_plugin',
			'users'   => 'rate_user',
			'ips'     => 'rate_ip',
		);

		if ( isset( $map[ $subject ] ) ) {
			$this->settings->save( array( $map[ $subject ] => max( 0, $value ) ) );
		} elseif ( 'global' === $subject ) {
			$this->settings->save( array( 'rate_global' => max( 0, $value ) ) );
		} elseif ( '' !== Settings::subject( $subject ) ) {
			$this->settings->save_policy( $subject, array( 'per_minute' => max( -1, $value ) ) );
		} else {
			WP_CLI::error( __( 'Give a subject: global, plugin:<caller>, plugins, users or ips.', 'axle-ai-guard' ) );
			return;
		}
		/* translators: %s: subject. */
		WP_CLI::success( sprintf( __( 'Rate limit of %s saved.', 'axle-ai-guard' ), $subject ) );
	}

	/**
	 * Lets a plugin reuse identical answers, or forgets every stored answer.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : set, or clear.
	 *
	 * [<plugin>]
	 * : The plugin's caller key, for set.
	 *
	 * [--minutes=<n>]
	 * : Minutes an identical answer is reused. 0 turns it off.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard reuse set seo-writer --minutes=60
	 *     wp axle-ai-guard reuse clear
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function reuse( $args, $assoc ): void {
		$action = strtolower( (string) ( $args[0] ?? '' ) );
		if ( 'clear' === $action ) {
			( new Reuse( $this->settings ) )->clear();
			WP_CLI::success( __( 'Every stored answer was forgotten.', 'axle-ai-guard' ) );
			return;
		}

		$plugin = sanitize_key( (string) ( $args[1] ?? '' ) );
		if ( 'set' !== $action || '' === $plugin || ! isset( $assoc['minutes'] ) ) {
			WP_CLI::error( __( 'Use: reuse set <plugin> --minutes=<n>, or reuse clear.', 'axle-ai-guard' ) );
			return;
		}
		$this->settings->save_policy( 'plugin:' . $plugin, array( 'reuse_minutes' => (int) $assoc['minutes'] ) );
		/* translators: %s: plugin. */
		WP_CLI::success( sprintf( __( 'Reuse of identical answers saved for %s.', 'axle-ai-guard' ), $plugin ) );
	}

	/**
	 * Shows or sets the one monthly budget of a network.
	 *
	 * ## OPTIONS
	 *
	 * [--monthly-cost=<amount>]
	 * : Money per month, in the currency of the main site. 0 is no limit.
	 *
	 * [--monthly-tokens=<n>]
	 * : Tokens per month. 0 is no limit.
	 *
	 * [--share=<percent>]
	 * : The most one site may use, as a percent of the budget. 0 is no cap per site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard network-budget --monthly-cost=500 --share=10
	 *     wp axle-ai-guard network-budget
	 *
	 * @subcommand network-budget
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function network_budget( $args, $assoc ): void {
		unset( $args );
		if ( ! is_multisite() ) {
			WP_CLI::error( __( 'This is not a multisite network.', 'axle-ai-guard' ) );
			return;
		}
		$values = array();
		if ( isset( $assoc['monthly-cost'] ) ) {
			$values['monthly_cost'] = Prices::to_micros( $assoc['monthly-cost'] );
		}
		if ( isset( $assoc['monthly-tokens'] ) ) {
			$values['monthly_tokens'] = (int) $assoc['monthly-tokens'];
		}
		if ( isset( $assoc['share'] ) ) {
			$values['share_percent'] = (int) $assoc['share'];
		}
		$budget = $values ? NetworkBudget::save( $values ) : NetworkBudget::get();
		$used   = ( new NetworkBudget( new Usage() ) )->used();
		WP_CLI\Utils\format_items(
			'table',
			array(
				array(
					'monthly_cost'   => $budget['monthly_cost'] / 1000000,
					'monthly_tokens' => $budget['monthly_tokens'],
					'share_percent'  => $budget['share_percent'],
					'used_cost'      => $used['cost'] / 1000000,
					'used_tokens'    => $used['tokens'],
				),
			),
			array( 'monthly_cost', 'monthly_tokens', 'share_percent', 'used_cost', 'used_tokens' )
		);
	}

	/**
	 * Lists, sets or tests the data rules.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, set or test.
	 *
	 * [<value>...]
	 * : For set: detector and mode (off, log, redact, block). For test: the text, or - to read standard input.
	 *
	 * [--plugin=<caller>]
	 * : For test: the caller whose rules apply, such as seo-writer.
	 *
	 * [--from=<context>]
	 * : For test: the context the call is made from: admin, front, cron, rest, ajax or cli. Default admin.
	 *
	 * [--format=<format>]
	 * : For list.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard rules set email redact
	 *     wp axle-ai-guard rules test "Mail admin@example.com"
	 *     wp axle-ai-guard rules test "Mail admin@example.com" --plugin=seo-writer --from=front
	 *     cat prompt.txt | wp axle-ai-guard rules test -
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function rules( $args, $assoc ): void {
		$action = (string) ( $args[0] ?? 'list' );

		if ( 'set' === $action ) {
			$id   = sanitize_key( (string) ( $args[1] ?? '' ) );
			$mode = (string) ( $args[2] ?? '' );
			if ( ! isset( $this->detectors->all()[ $id ] ) || ! in_array( $mode, Detectors::MODES, true ) ) {
				WP_CLI::error( __( 'Give a detector id from "rules list" and a mode: off, log, redact or block.', 'axle-ai-guard' ) );
				return;
			}
			$this->detectors->save( array( $id => $mode ) );
			/* translators: 1: detector, 2: mode. */
			WP_CLI::success( sprintf( __( '%1$s is now %2$s.', 'axle-ai-guard' ), $id, $mode ) );
			return;
		}

		if ( 'test' === $action ) {
			$text = implode( ' ', array_slice( $args, 1 ) );
			if ( '-' === $text ) {
				$text = (string) file_get_contents( 'php://stdin' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile -- Standard input.
			}
			self::check_from( $assoc, false );
			WP_CLI::line( (string) wp_json_encode( $this->reports->test_rules( $text, (string) ( $assoc['plugin'] ?? '' ), strtolower( (string) ( $assoc['from'] ?? '' ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$rows = array();
		foreach ( $this->detectors->all() as $id => $detector ) {
			$rows[] = array(
				'id'    => $id,
				'label' => $detector['label'],
				'mode'  => $this->detectors->mode( $id ),
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'id', 'label', 'mode' ) );
	}

	/**
	 * Tests a data rule or a budget against the last days of calls, changing nothing.
	 *
	 * ## OPTIONS
	 *
	 * [<kind>]
	 * : rule, budget or direct. direct shows which direct calls your limits would have stopped,
	 *   before you apply them.
	 *
	 * [<target>]
	 * : For rule, a detector id from "rules list". For budget, global or plugin:<caller>.
	 *
	 * [<value>]
	 * : For rule, the mode to test: log, redact or block. For budget, the limit to test: daily_tokens, monthly_tokens, daily_cost or monthly_cost.
	 *
	 * [<amount>]
	 * : For budget, the limit: tokens, or money in the site currency.
	 *
	 * [--days=<days>]
	 * : Days back, 1 to 30. Default 7.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard replay direct
	 *     wp axle-ai-guard replay rule email block
	 *     wp axle-ai-guard replay rule user_email block --days=14 --format=json
	 *     wp axle-ai-guard replay budget plugin:seo-writer daily_cost 2.50
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function replay( $args, $assoc ): void {
		$replay = $this->reports->replay();
		$kind   = (string) ( $args[0] ?? '' );
		$days   = isset( $assoc['days'] ) ? absint( $assoc['days'] ) : 0;
		$format = (string) ( $assoc['format'] ?? 'table' );

		if ( 'direct' === $kind ) {
			$result = $replay->direct( $days );
			if ( 'table' !== $format ) {
				WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			/* translators: 1: calls stopped, 2: direct calls, 3: days. */
			WP_CLI::log( sprintf( __( 'Your limits would have stopped %1$d of %2$d direct calls in the last %3$d days.', 'axle-ai-guard' ), $result['would_block'], $result['total'], $result['days'] ) );
			$rows = array();
			foreach ( $result['callers'] as $caller => $count ) {
				$rows[] = array(
					'plugin' => $caller,
					'calls'  => $count,
				);
			}
			if ( $rows ) {
				\WP_CLI\Utils\format_items( 'table', $rows, array( 'plugin', 'calls' ) );
			}
			WP_CLI::log( __( 'Data rules are not part of this: the text of direct calls was never scanned.', 'axle-ai-guard' ) );
			return;
		}

		if ( 'rule' === $kind ) {
			$result = $replay->data_rule( sanitize_text_field( (string) ( $args[1] ?? '' ) ), strtolower( (string) ( $args[2] ?? '' ) ), $days );
			if ( ! $result ) {
				WP_CLI::error( __( 'Give a detector id from "rules list" and a mode to test: log, redact or block.', 'axle-ai-guard' ) );
				return;
			}
			if ( 'table' !== $format ) {
				WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			/* translators: 1: detector, 2: mode, 3: calls it would change, 4: calls with a record, 5: days, 6: plugins. */
			WP_CLI::log( sprintf( __( '%1$s in %2$s mode would have changed %3$d of %4$d calls in the last %5$d days, from %6$d plugins.', 'axle-ai-guard' ), $result['detector'], $result['mode'], $result['would_change'], $result['scanned'], $result['days'], count( $result['callers'] ) ) );
			$rows = array();
			foreach ( $result['callers'] as $caller => $count ) {
				$rows[] = array(
					'plugin' => $caller,
					'calls'  => $count,
				);
			}
			if ( $rows ) {
				\WP_CLI\Utils\format_items( 'table', $rows, array( 'plugin', 'calls' ) );
			}
			if ( $result['not_scanned'] ) {
				/* translators: %d: calls. */
				WP_CLI::log( sprintf( __( '%d calls have no record of what they carried and are left out.', 'axle-ai-guard' ), $result['not_scanned'] ) );
			}
			if ( 'off' === $result['current_mode'] ) {
				WP_CLI::warning( __( 'This detector is off now. Calls made while it was off count as not matching. Turn it on in log mode and test again later.', 'axle-ai-guard' ) );
			}
			return;
		}

		if ( 'budget' === $kind ) {
			$limit  = (string) ( $args[2] ?? '' );
			$amount = false !== strpos( $limit, 'cost' ) ? Prices::to_micros( $args[3] ?? '' ) : absint( $args[3] ?? 0 );
			$result = $replay->budget( sanitize_text_field( (string) ( $args[1] ?? '' ) ), $limit, $amount, $days );
			if ( ! $result ) {
				WP_CLI::error( __( 'Give global or plugin:<caller>, a limit (daily_tokens, monthly_tokens, daily_cost or monthly_cost) and an amount above zero.', 'axle-ai-guard' ) );
				return;
			}
			if ( 'table' !== $format ) {
				WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
				return;
			}
			/* translators: 1: limit, 2: subject, 3: days it would have been used up, 4: days with usage. */
			WP_CLI::log( sprintf( __( 'A %1$s of that size for %2$s would have been used up on %3$d of %4$d days with usage.', 'axle-ai-guard' ), $result['limit'], $result['subject'], count( $result['reached'] ), $result['days_seen'] ) );
			foreach ( $result['reached'] as $day ) {
				WP_CLI::log( '  ' . $day );
			}
			return;
		}

		WP_CLI::error( __( 'The first argument is rule, budget or direct.', 'axle-ai-guard' ) );
	}

	/**
	 * Lists or sets prices, resets them or recalculates costs.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, set, reset, undo, export, import, missing or recalc.
	 *
	 * [<model>]
	 * : For set: provider/model, such as openai/gpt-5-mini (a * at the end matches more). For import: a JSON file, or - to read standard input.
	 *
	 * [--input=<price>]
	 * : Input price per million tokens.
	 *
	 * [--output=<price>]
	 * : Output price per million tokens.
	 *
	 * [--thought=<price>]
	 * : Thought price per million tokens. Default: the output price.
	 *
	 * [--days=<days>]
	 * : For recalc.
	 *
	 * [--dry-run]
	 * : For recalc: count what would change and change nothing.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--format=<format>]
	 * : For list.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function prices( $args, $assoc ): void {
		$action = (string) ( $args[0] ?? 'list' );

		if ( 'set' === $action ) {
			if ( ! isset( $assoc['input'], $assoc['output'] ) || ! is_numeric( $assoc['input'] ) || ! is_numeric( $assoc['output'] ) ) {
				WP_CLI::error( __( 'Give --input and --output prices per million tokens.', 'axle-ai-guard' ) );
				return;
			}
			$thought = isset( $assoc['thought'] ) && is_numeric( $assoc['thought'] ) ? (float) $assoc['thought'] : null;
			if ( ! $this->prices->set( (string) ( $args[1] ?? '' ), (float) $assoc['input'], (float) $assoc['output'], $thought ) ) {
				WP_CLI::error( __( 'Give the model as provider/model.', 'axle-ai-guard' ) );
				return;
			}
			WP_CLI::success( __( 'Price saved.', 'axle-ai-guard' ) );
			return;
		}
		if ( 'reset' === $action ) {
			$this->prices->reset();
			WP_CLI::success( __( 'Prices are back to the shipped table.', 'axle-ai-guard' ) );
			return;
		}
		if ( 'undo' === $action ) {
			if ( $this->prices->undo() ) {
				WP_CLI::success( __( 'The last price change was undone.', 'axle-ai-guard' ) );
				return;
			}
			WP_CLI::error( __( 'There is no price change to undo.', 'axle-ai-guard' ) );
			return;
		}
		if ( 'export' === $action ) {
			WP_CLI::line( $this->prices->export_json() );
			return;
		}
		if ( 'import' === $action ) {
			$source = (string) ( $args[1] ?? '' );
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData -- A local file the operator named, or standard input.
			$json = '-' === $source ? (string) file_get_contents( 'php://stdin' ) : ( '' !== $source && is_readable( $source ) ? (string) file_get_contents( $source ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsRemoteFile -- A local file or standard input.
			// phpcs:enable
			$result = $this->prices->import_json( $json );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
				return;
			}
			/* translators: 1: models imported, 2: models skipped. */
			WP_CLI::success( sprintf( __( 'Imported %1$d prices, skipped %2$d. "wp axle-ai-guard prices undo" puts the old table back.', 'axle-ai-guard' ), $result['imported'], $result['skipped'] ) );
			return;
		}
		if ( 'missing' === $action ) {
			\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $this->reports->unpriced_models(), array( 'provider', 'model', 'calls', 'tokens' ) );
			return;
		}
		if ( 'recalc' === $action ) {
			$dry    = ! empty( $assoc['dry-run'] );
			$after  = 0;
			$totals = array(
				'rows'    => 0,
				'changed' => 0,
			);
			do {
				$result             = $this->cleanup->recalculate( (int) ( $assoc['days'] ?? 30 ), $dry, $after );
				$totals['rows']    += $result['rows'];
				$totals['changed'] += $result['changed'];
				$after              = $result['next'];
			} while ( ! $result['complete'] );
			/* translators: 1: changed rows, 2: rows checked. */
			WP_CLI::success( sprintf( $dry ? __( 'Dry run: %1$d of %2$d calls would change.', 'axle-ai-guard' ) : __( 'Recalculated: %1$d of %2$d calls changed.', 'axle-ai-guard' ), $totals['changed'], $totals['rows'] ) );
			return;
		}

		$rows = array();
		foreach ( $this->prices->table() as $key => $row ) {
			$rows[] = array( 'model' => $key ) + $row;
		}
		if ( 'table' === ( $assoc['format'] ?? 'table' ) ) {
			/* translators: 1: currency, 2: date. */
			WP_CLI::log( sprintf( __( 'Per million tokens, in %1$s. Prices as of %2$s.', 'axle-ai-guard' ), $this->prices->currency(), $this->prices->as_of() ) );
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'model', 'input', 'output', 'thought' ) );
	}

	/**
	 * Shows runaway protection, or resumes a paused caller.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : status, resume or dismiss.
	 * ---
	 * default: status
	 * ---
	 *
	 * [<caller>]
	 * : For resume and dismiss: the caller key, or an event id.
	 *
	 * [--raise-limit]
	 * : For resume: also raise the caller's floor to twice what ran away.
	 *
	 * [--format=<format>]
	 * : For status: table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard runaway status
	 *     wp axle-ai-guard runaway resume seo-writer --raise-limit
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function runaway( $args, $assoc ): void {
		$action = (string) ( $args[0] ?? 'status' );

		if ( 'resume' === $action || 'dismiss' === $action ) {
			$target = (string) ( $args[1] ?? '' );
			$found  = '';
			foreach ( $this->runaway->open_events() as $event ) {
				if ( $target === $event['id'] || $target === $event['caller'] ) {
					$found = (string) $event['id'];
				}
			}
			if ( '' === $found ) {
				WP_CLI::error( __( 'No open runaway event for that caller or id. "wp axle-ai-guard runaway status" lists them.', 'axle-ai-guard' ) );
				return;
			}
			if ( 'dismiss' === $action ) {
				$this->runaway->dismiss( $found, get_current_user_id() );
				WP_CLI::success( __( 'Event dismissed.', 'axle-ai-guard' ) );
				return;
			}
			$this->runaway->resume( $found, get_current_user_id(), ! empty( $assoc['raise-limit'] ) );
			WP_CLI::success( __( 'AI calls resumed.', 'axle-ai-guard' ) );
			return;
		}

		$format = (string) ( $assoc['format'] ?? 'table' );
		if ( 'table' === $format ) {
			/* translators: %s: off, alert or pause. */
			WP_CLI::log( sprintf( __( 'Runaway protection: %s.', 'axle-ai-guard' ), $this->runaway->mode() ) );
		}
		$rows = array();
		foreach ( $this->runaway->callers() as $row ) {
			$row['paused'] = $row['paused'] ? 'yes' : 'no';
			$row['exempt'] = $row['exempt'] ? 'yes' : 'no';
			$rows[]        = $row;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'caller', 'calls_hour', 'base_calls', 'calls_limit', 'paused', 'exempt', 'event' ) );

		if ( 'table' === $format ) {
			foreach ( $this->forecast->all() as $forecast ) {
				WP_CLI::log(
					sprintf(
						/* translators: 1: subject, 2: state. */
						__( 'Forecast for %1$s: %2$s', 'axle-ai-guard' ),
						$forecast['subject'],
						$forecast['crosses'] ? sprintf( /* translators: %s: day of the month. */ __( 'the monthly budget runs out on the %s.', 'axle-ai-guard' ), wp_date( 'jS', $forecast['runs_out'] ) ) : ( 'reached' === $forecast['state'] ? __( 'the monthly budget is used up.', 'axle-ai-guard' ) : __( 'the monthly budget lasts to the end of the month.', 'axle-ai-guard' ) )
					)
				);
			}
		}
	}

	/**
	 * Lists callers with their approval status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function callers( $args, $assoc ): void {
		$rows = array();
		foreach ( $this->settings->callers() as $key => $caller ) {
			$rows[] = array(
				'caller' => $key,
				'type'   => (string) ( $caller['type'] ?? '' ),
				'status' => (string) ( $caller['status'] ?? '' ),
				'file'   => (string) ( $caller['file'] ?? '' ),
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'caller', 'type', 'status', 'file' ) );
	}

	/**
	 * Approves a caller, so its AI calls are allowed.
	 *
	 * ## OPTIONS
	 *
	 * <caller>
	 * : Caller key.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function approve( $args, $assoc ): void {
		unset( $assoc );
		$this->set_caller( (string) ( $args[0] ?? '' ), 'approved' );
	}

	/**
	 * Denies a caller, so its AI calls are blocked.
	 *
	 * ## OPTIONS
	 *
	 * <caller>
	 * : Caller key.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function deny( $args, $assoc ): void {
		unset( $assoc );
		$this->set_caller( (string) ( $args[0] ?? '' ), 'denied' );
	}

	/**
	 * Shows or changes settings.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : list or set.
	 * ---
	 * default: list
	 * ---
	 *
	 * [<key>]
	 * : Setting name, for set.
	 *
	 * [<value>]
	 * : New value, for set.
	 *
	 * [--format=<format>]
	 * : For list.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp axle-ai-guard settings set direct_monitoring enforce
	 *     wp axle-ai-guard settings set new_caller deny
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function settings( $args, $assoc ): void {
		if ( 'set' === ( $args[0] ?? 'list' ) ) {
			$key = (string) ( $args[1] ?? '' );
			if ( ! array_key_exists( $key, Settings::defaults() ) ) {
				WP_CLI::error( __( 'Unknown setting. Run "wp axle-ai-guard settings" for the list.', 'axle-ai-guard' ) );
				return;
			}
			if ( 'direct_monitoring' === $key && ! in_array( (string) ( $args[2] ?? '' ), array_merge( Settings::DIRECT_MODES, array( '0', '1' ) ), true ) ) {
				WP_CLI::error( __( 'Direct calls take off, watch or enforce.', 'axle-ai-guard' ) );
				return;
			}
			$saved = $this->settings->save( array( $key => (string) ( $args[2] ?? '' ) ) );
			/* translators: 1: setting, 2: value. */
			WP_CLI::success( sprintf( __( '%1$s is now %2$s.', 'axle-ai-guard' ), $key, is_bool( $saved[ $key ] ) ? ( $saved[ $key ] ? 'on' : 'off' ) : (string) $saved[ $key ] ) );
			return;
		}

		$rows = array();
		foreach ( $this->settings->all() as $key => $value ) {
			$rows[] = array(
				'setting' => $key,
				'value'   => is_bool( $value ) ? ( $value ? 'on' : 'off' ) : (string) $value,
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'setting', 'value' ) );
	}

	/**
	 * Deletes old calls, usage rows and stored prompts.
	 *
	 * ## OPTIONS
	 *
	 * [--older-than=<days>]
	 * : Delete calls older than this many days. Default: the retention setting.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function prune( $args, $assoc ): void {
		$counts = $this->cleanup->prune( isset( $assoc['older-than'] ) ? (int) $assoc['older-than'] : null );
		/* translators: 1: calls, 2: usage rows, 3: prompts. */
		WP_CLI::success( sprintf( __( 'Deleted %1$d calls, %2$d usage rows and %3$d stored prompts.', 'axle-ai-guard' ), $counts['calls'], $counts['usage'], $counts['prompts'] ) );
	}

	/**
	 * Changes a caller's status.
	 *
	 * @param string $caller Caller key.
	 * @param string $status approved or denied.
	 */
	private function set_caller( string $caller, string $status ): void {
		if ( ! $this->settings->set_caller_status( $caller, $status ) ) {
			WP_CLI::error( __( 'No caller with that key. Run "wp axle-ai-guard callers".', 'axle-ai-guard' ) );
			return;
		}
		/* translators: 1: caller, 2: status. */
		WP_CLI::success( sprintf( __( '%1$s is now %2$s.', 'axle-ai-guard' ), $caller, $status ) );
	}

	/**
	 * The scope and subject from --plugin, --provider or --from.
	 *
	 * @param array $assoc Options.
	 * @return array{0: string, 1: string}
	 */
	private static function scope( array $assoc ): array {
		self::check_from( $assoc, ! empty( $assoc['plugin'] ) || ! empty( $assoc['provider'] ) );
		foreach ( array(
			'plugin'   => 'plugin',
			'provider' => 'provider',
			'from'     => 'context',
		) as $flag => $scope ) {
			if ( ! empty( $assoc[ $flag ] ) ) {
				return array( $scope, strtolower( (string) $assoc[ $flag ] ) );
			}
		}

		return array( 'global', '' );
	}

	/**
	 * Stops when --from names no context, or when WP-CLI's --context stands in for it.
	 *
	 * The flag is not called --context: WP-CLI keeps --context for itself, to
	 * choose how it loads WordPress, and never passes it on. Without this check,
	 * `kill --context=admin` would switch AI off for the whole site, and
	 * `resume --context=admin` would switch the site-wide switch back on.
	 *
	 * @param array $assoc  Options.
	 * @param bool  $scoped Whether --plugin or --provider already says what to work on.
	 */
	private static function check_from( array $assoc, bool $scoped ): void {
		if ( isset( $assoc['from'] ) ) {
			if ( ! in_array( strtolower( (string) $assoc['from'] ), Settings::CONTEXTS, true ) ) {
				/* translators: %s: list of contexts. */
				WP_CLI::error( sprintf( __( '--from takes one of: %s.', 'axle-ai-guard' ), implode( ', ', Settings::CONTEXTS ) ) );
			}
			return;
		}

		$runtime = (array) WP_CLI::get_runner()->runtime_config;
		if ( $scoped || ! isset( $runtime['context'] ) || ! is_scalar( $runtime['context'] ) ) {
			return;
		}
		/* translators: %s: the value given to --context, such as admin. */
		WP_CLI::error( sprintf( __( '--context=%1$s only tells WP-CLI how to load WordPress, and this command never sees it. To pick the %1$s context, use --from=%1$s.', 'axle-ai-guard' ), (string) $runtime['context'] ) );
	}

	/**
	 * Lists the requests people made for more AI.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : open, allowed, dismissed or all.
	 * ---
	 * default: open
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function requests( $args, $assoc ): void {
		unset( $args );
		$status = (string) ( $assoc['status'] ?? 'open' );
		$rows   = array();
		foreach ( \AryanX\Axle\AiGuard\Rest\Controller::present_requests( $this->requests->all() ) as $request ) {
			if ( 'all' === $status || $request['status'] === $status ) {
				$rows[] = $request;
			}
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $rows, array( 'id', 'user_id', 'user', 'rule', 'caller', 'at', 'status', 'calls' ) );
	}

	/**
	 * Allows a person more AI calls for the rest of today (UTC). Kill switches, caller approval and data rules still apply.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email.
	 *
	 * [--calls=<calls>]
	 * : How many calls. Default 20.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function allow( $args, $assoc ): void {
		$user  = self::find_user( (string) ( $args[0] ?? '' ) );
		$by    = get_current_user_id();
		$calls = $this->requests->allow_user( (int) $user->ID, $by, (int) ( $assoc['calls'] ?? 0 ) );
		/* translators: 1: user login, 2: number of calls. */
		WP_CLI::success( sprintf( __( '%1$s may make %2$d more AI calls until the end of today (UTC).', 'axle-ai-guard' ), $user->user_login, $calls ) );
	}

	/**
	 * Ends a person's allowance for today. What they used stays counted.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID, login or email.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 */
	public function unallow( $args, $assoc ): void {
		unset( $assoc );
		$user = self::find_user( (string) ( $args[0] ?? '' ) );
		$left = $this->requests->revoke_user( (int) $user->ID, get_current_user_id() );
		/* translators: 1: user login, 2: calls that were left. */
		WP_CLI::success( sprintf( __( 'Ended the allowance for %1$s (%2$d calls were left).', 'axle-ai-guard' ), $user->user_login, $left ) );
	}

	/**
	 * Finds a user by ID, login or email, or stops.
	 *
	 * @param string $who ID, login or email.
	 * @return \WP_User
	 */
	private static function find_user( string $who ) {
		$user = is_numeric( $who ) ? get_userdata( (int) $who ) : ( false !== strpos( $who, '@' ) ? get_user_by( 'email', $who ) : get_user_by( 'login', $who ) );
		if ( ! $user ) {
			WP_CLI::error( __( 'No such user.', 'axle-ai-guard' ) );
		}

		return $user;
	}
}
