<?php
/**
 * Test a rule against the calls of the last days before it is turned on.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Read only. It answers from what the log kept, and says what it cannot answer instead of
 * guessing: a call stores which data rules found something and how much, never the text, so
 * a data rule can only be replayed for calls made while that rule was on (log, redact or
 * block), and a budget only from the usage counters.
 */
final class Replay {

	/**
	 * Largest window in days.
	 */
	public const MAX_DAYS = 30;

	/**
	 * The call log.
	 *
	 * @var Calls
	 */
	private Calls $calls;

	/**
	 * Usage counters.
	 *
	 * @var Usage
	 */
	private Usage $usage;

	/**
	 * Data rules.
	 *
	 * @var Detectors
	 */
	private Detectors $detectors;

	/**
	 * Sets up the replay.
	 *
	 * @param Calls     $calls     The call log.
	 * @param Usage     $usage     Usage counters.
	 * @param Detectors $detectors Data rules.
	 */
	public function __construct( Calls $calls, Usage $usage, Detectors $detectors ) {
		$this->calls     = $calls;
		$this->usage     = $usage;
		$this->detectors = $detectors;
	}

	/**
	 * The window to replay, in days.
	 *
	 * @param int $days Asked for, or 0 for the default.
	 * @return int
	 */
	public static function days( int $days = 0 ): int {
		/**
		 * Filters the default number of days a rule is tested against.
		 *
		 * @param int $days Default 7. At most 30 (the longest the usage counters are guaranteed to cover).
		 */
		$default = (int) apply_filters( 'axle_ai_guard_replay_days', 7 );
		$days    = $days > 0 ? $days : $default;

		return max( 1, min( self::MAX_DAYS, $days ) );
	}

	/**
	 * Which of the last days' calls a data rule would have changed in a mode.
	 *
	 * @param string $detector Detector id, such as user_email or custom-0.
	 * @param string $mode     log, redact or block: the mode to test.
	 * @param int    $days     Days back, or 0 for the default.
	 * @return array<string, mixed>|null Null when the detector or the mode is unknown.
	 */
	public function data_rule( string $detector, string $mode, int $days = 0 ): ?array {
		$all = $this->detectors->all();
		if ( ! isset( $all[ $detector ] ) || ! in_array( $mode, array( 'log', 'redact', 'block' ), true ) ) {
			return null;
		}

		$days = self::days( $days );
		$from = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		/**
		 * Filters the most calls a replay reads, newest window first. A bigger number reads more
		 * rows of the call log in one request.
		 *
		 * @param int $max Default 5000, between 100 and 50000.
		 */
		$max   = max( 100, min( 50000, (int) apply_filters( 'axle_ai_guard_replay_max_calls', 5000 ) ) );
		$batch = 500;

		$total     = 0;
		$scanned   = 0;
		$matched   = 0;
		$already   = 0;
		$callers   = array();
		$sample    = array();
		$after     = 0;
		$truncated = false;

		$more = true;
		while ( $more ) {
			$rows = $this->calls->replay_rows( $from, $after, $batch );
			$more = count( $rows ) === $batch;
			foreach ( $rows as $row ) {
				$after = max( $after, (int) $row['id'] );
				if ( $total >= $max ) {
					$truncated = true;
					break 2;
				}
				++$total;

				$profile = $row['profile'];
				if ( ! $profile || ! isset( $profile['findings'] ) || ! empty( $profile['too_large'] ) ) {
					continue;
				}
				++$scanned;

				$count = (int) ( $profile['findings'][ $detector ] ?? 0 );
				if ( $count <= 0 ) {
					continue;
				}
				++$matched;
				$caller             = (string) $row['caller_slug'];
				$callers[ $caller ] = ( $callers[ $caller ] ?? 0 ) + 1;
				if ( 'blocked' === $row['status'] && 'data:' . $detector === (string) $row['block_rule'] ) {
					++$already;
				}
				$sample[] = array(
					'id'      => (int) $row['id'],
					'when'    => (string) $row['started_at'],
					'caller'  => $caller,
					'found'   => $count,
					'status'  => (string) $row['status'],
					'blocked' => 'blocked' === $row['status'],
				);
			}
		}

		arsort( $callers );
		$sample = array_slice( array_reverse( $sample ), 0, 10 );

		return array(
			'kind'          => 'data',
			'detector'      => $detector,
			'label'         => (string) $all[ $detector ]['label'],
			'mode'          => $mode,
			'current_mode'  => $this->detectors->mode( $detector ),
			'days'          => $days,
			'total'         => $total,
			'scanned'       => $scanned,
			'not_scanned'   => $total - $scanned,
			'matched'       => $matched,
			'would_change'  => 'block' === $mode ? $matched - $already : $matched,
			'already_there' => 'block' === $mode ? $already : 0,
			'callers'       => $callers,
			'sample'        => $sample,
			'truncated'     => $truncated,
		);
	}

	/**
	 * How many days of the last ones a budget would have been used up, from the day counters.
	 *
	 * @param string $subject global or plugin:<caller>.
	 * @param string $limit   daily_tokens, monthly_tokens, daily_cost or monthly_cost.
	 * @param int    $amount  The limit: tokens, or micro-units of money.
	 * @param int    $days    Days back, or 0 for the default.
	 * @param int    $now     Unix time, or 0 for now.
	 * @return array<string, mixed>|null Null when the subject, limit or amount is not valid.
	 */
	public function budget( string $subject, string $limit, int $amount, int $days = 0, int $now = 0 ): ?array {
		if ( ! in_array( $limit, Policy::LIMITS, true ) || $amount <= 0 || ! ( 'global' === $subject || 0 === strpos( $subject, 'plugin:' ) ) ) {
			return null;
		}

		$days   = self::days( $days );
		$now    = $now > 0 ? $now : time();
		$unit   = false !== strpos( $limit, 'tokens' ) ? 'tokens' : 'cost';
		$month  = 0 === strpos( $limit, 'monthly' );
		$rows   = $this->usage->days( $subject, $now - ( $days - 1 ) * DAY_IN_SECONDS, $now );
		$hit    = array();
		$peak   = 0;
		$totals = array();
		$window = Usage::local( 'Y-m-d', $now - ( $days - 1 ) * DAY_IN_SECONDS );

		// Month totals start from the first of the month, even before the window.
		if ( $month ) {
			$first = (int) strtotime( Usage::start_utc( $now, true ) . ' UTC' );
			$rows  = $this->usage->days( $subject, min( $first, $now - ( $days - 1 ) * DAY_IN_SECONDS ), $now );
		}

		foreach ( $rows as $period => $row ) {
			$day = substr( (string) $period, 2 );
			if ( $month ) {
				$key            = substr( $day, 0, 7 );
				$totals[ $key ] = ( $totals[ $key ] ?? 0 ) + $row[ $unit ];
				$value          = $totals[ $key ];
				if ( ! isset( $hit[ $key ] ) && $value >= $amount && $day >= $window ) {
					$hit[ $key ] = $day;
				}
			} else {
				$value = $row[ $unit ];
				if ( $value >= $amount && $day >= $window ) {
					$hit[ $day ] = $day;
				}
			}
			$peak = max( $peak, $value );
		}

		return array(
			'kind'      => 'budget',
			'subject'   => $subject,
			'limit'     => $limit,
			'amount'    => $amount,
			'unit'      => $unit,
			'days'      => $days,
			'days_seen' => count(
				array_filter(
					array_keys( $rows ),
					static function ( string $period ) use ( $window ): bool {
						return substr( $period, 2 ) >= $window;
					} 
				) 
			),
			'reached'   => array_values( $hit ),
			'peak'      => $peak,
		);
	}
}
