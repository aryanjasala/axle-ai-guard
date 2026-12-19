<?php
/**
 * One monthly budget for a whole network, with an optional share per site.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard;

defined( 'ABSPATH' ) || exit;

/**
 * The network total is a usage row on the main site (subject network), written next to each
 * site's own write. Nothing is read or written unless a network budget is set, so a site
 * without one makes no extra queries. A site is stopped when its own month passes its share
 * of the budget; every site is stopped when the network total passes the whole budget.
 */
final class NetworkBudget {

	/**
	 * Site option that holds the budget.
	 */
	public const OPTION = 'axle_ai_guard_network_budget';

	/**
	 * The usage subject of the network total.
	 */
	public const SUBJECT = 'network';

	/**
	 * Usage counters.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Alerts.
	 *
	 * @var Alerts|null
	 */
	private ?Alerts $alerts;

	/**
	 * Sets up the network budget.
	 *
	 * @param Usage       $usage  Usage counters.
	 * @param Alerts|null $alerts Alerts, to warn at the soft ratio.
	 */
	public function __construct( Usage $usage, ?Alerts $alerts = null ) {
		$this->usage  = $usage;
		$this->alerts = $alerts;
	}

	/**
	 * The budget: monthly_tokens and monthly_cost (micro-units, 0 is no limit) and share_percent
	 * (the most of either one site may use, 0 is no cap per site).
	 *
	 * @return array{monthly_tokens: int, monthly_cost: int, share_percent: int}
	 */
	public static function get(): array {
		$saved  = function_exists( 'get_site_option' ) ? get_site_option( self::OPTION, array() ) : array();
		$saved  = is_array( $saved ) ? $saved : array();
		$budget = array(
			'monthly_tokens' => max( 0, (int) ( $saved['monthly_tokens'] ?? 0 ) ),
			'monthly_cost'   => max( 0, (int) ( $saved['monthly_cost'] ?? 0 ) ),
			'share_percent'  => max( 0, min( 100, (int) ( $saved['share_percent'] ?? 0 ) ) ),
		);

		/**
		 * Filters the network budget.
		 *
		 * @param array $budget monthly_tokens, monthly_cost (micro-units), share_percent (0 to 100).
		 */
		$filtered = apply_filters( 'axle_ai_guard_network_budget', $budget );
		$filtered = Hooks::arr( $filtered, $budget );

		return array(
			'monthly_tokens' => isset( $filtered['monthly_tokens'] ) ? max( 0, (int) $filtered['monthly_tokens'] ) : $budget['monthly_tokens'],
			'monthly_cost'   => isset( $filtered['monthly_cost'] ) ? max( 0, (int) $filtered['monthly_cost'] ) : $budget['monthly_cost'],
			'share_percent'  => isset( $filtered['share_percent'] ) ? max( 0, min( 100, (int) $filtered['share_percent'] ) ) : $budget['share_percent'],
		);
	}

	/**
	 * Saves the budget.
	 *
	 * @param array $values Any of monthly_tokens, monthly_cost, share_percent.
	 * @return array The saved budget.
	 */
	public static function save( array $values ): array {
		$budget = array_merge( self::get(), array_intersect_key( $values, array_flip( array( 'monthly_tokens', 'monthly_cost', 'share_percent' ) ) ) );
		$clean  = array(
			'monthly_tokens' => max( 0, (int) $budget['monthly_tokens'] ),
			'monthly_cost'   => max( 0, (int) $budget['monthly_cost'] ),
			'share_percent'  => max( 0, min( 100, (int) $budget['share_percent'] ) ),
		);
		update_site_option( self::OPTION, $clean );

		return $clean;
	}

	/**
	 * Whether a network budget is set on a network.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		$budget = self::get();

		return $budget['monthly_tokens'] > 0 || $budget['monthly_cost'] > 0;
	}

	/**
	 * The network's usage this month, from the main site.
	 *
	 * @return array{tokens: int, cost: int}
	 */
	public function used(): array {
		$period = Usage::periods()['month'];
		$row    = $this->on_main(
			function () use ( $period ) {
				return Schema::ready() ? $this->usage->get( $period, self::SUBJECT ) : null;
			}
		);

		return array(
			'tokens' => (int) ( $row['tokens'] ?? 0 ),
			'cost'   => (int) ( $row['cost'] ?? 0 ),
		);
	}

	/**
	 * Counts a call against the network total, and warns once a month at the soft ratio.
	 *
	 * @param int $tokens Tokens.
	 * @param int $cost   Cost in micro-units.
	 */
	public function add( int $tokens, int $cost ): void {
		if ( ! self::active() ) {
			return;
		}
		$before = $this->used();
		$period = Usage::periods()['month'];
		$this->on_main(
			function () use ( $period, $tokens, $cost ) {
				if ( Schema::ready() ) {
					$this->usage->bump( $period, self::SUBJECT, 1, $tokens, $cost );
				}
				return null;
			}
		);
		$after  = array(
			'tokens' => $before['tokens'] + $tokens,
			'cost'   => $before['cost'] + $cost,
		);
		$budget = self::get();

		/**
		 * Filters the share of the network budget at which the alert goes out.
		 *
		 * @param float $ratio Default 0.8.
		 */
		$ratio = (float) apply_filters( 'axle_ai_guard_network_soft_ratio', 0.8 );
		$ratio = max( 0.01, min( 1.0, $ratio ) );
		foreach ( array(
			'monthly_tokens' => 'tokens',
			'monthly_cost'   => 'cost',
		) as $key => $field ) {
			$limit = $budget[ $key ];
			if ( $limit <= 0 || $before[ $field ] >= $limit * $ratio || $after[ $field ] < $limit * $ratio ) {
				continue;
			}

			/**
			 * Fires when the network passes the soft share of its monthly budget.
			 *
			 * @param string $limit  monthly_tokens or monthly_cost.
			 * @param int    $used   Usage now.
			 * @param int    $budget The limit.
			 */
			do_action( 'axle_ai_guard_network_budget_soft_reached', $key, $after[ $field ], $limit );
			if ( $this->alerts ) {
				$this->alerts->send(
					'budget_soft',
					'network:' . $key . ':' . $period,
					sprintf(
						/* translators: 1: percentage, 2: limit name. */
						__( 'The network used %1$d%% of its %2$s budget.', 'axle-ai-guard' ),
						(int) round( $after[ $field ] / $limit * 100 ),
						str_replace( '_', ' ', $key )
					),
					array(
						'limit'  => $key,
						'used'   => $after[ $field ],
						'budget' => $limit,
					)
				);
			}
		}
	}

	/**
	 * The first network limit this site is over, or ''. A site is over when its own month has
	 * reached its share, or the whole network has reached the budget.
	 *
	 * @param int  $tokens    Tokens to add.
	 * @param int  $cost      Cost to add.
	 * @param bool $exceeding True: over when used plus the addition goes past the limit.
	 * @return string network_monthly_tokens, network_monthly_cost, share_monthly_tokens, share_monthly_cost, or ''.
	 */
	public function over( int $tokens = 0, int $cost = 0, bool $exceeding = false ): string {
		if ( ! self::active() ) {
			return '';
		}
		$budget  = self::get();
		$network = $this->used();
		$site    = $this->usage->get( Usage::periods()['month'], 'global' );
		$fields  = array(
			'monthly_tokens' => array( 'tokens', $tokens ),
			'monthly_cost'   => array( 'cost', $cost ),
		);

		foreach ( $fields as $key => $field ) {
			$limit = $budget[ $key ];
			if ( $limit <= 0 ) {
				continue;
			}
			if ( self::reached( $network[ $field[0] ] + $field[1], $limit, $exceeding ) ) {
				return 'network_' . $key;
			}
			if ( $budget['share_percent'] > 0 && self::reached( $site[ $field[0] ] + $field[1], (int) floor( $limit * $budget['share_percent'] / 100 ), $exceeding ) ) {
				return 'share_' . $key;
			}
		}

		return '';
	}

	/**
	 * Whether a value has reached or passed a limit.
	 *
	 * @param int  $value     Value.
	 * @param int  $limit     Limit.
	 * @param bool $exceeding True: passed. False: reached.
	 * @return bool
	 */
	private static function reached( int $value, int $limit, bool $exceeding ): bool {
		return $exceeding ? $value > $limit : $value >= $limit;
	}

	/**
	 * Runs something on the main site, and comes back.
	 *
	 * @param callable $run What to run.
	 * @return mixed
	 */
	private function on_main( callable $run ) {
		$main   = function_exists( 'get_main_site_id' ) ? (int) get_main_site_id() : 1;
		$switch = function_exists( 'get_current_blog_id' ) && (int) get_current_blog_id() !== $main;
		if ( $switch ) {
			switch_to_blog( $main );
		}
		try {
			return $run();
		} finally {
			if ( $switch ) {
				restore_current_blog();
			}
		}
	}
}
