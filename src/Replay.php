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
	 * Policy, for the direct call preview.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Settings, for the direct call preview.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the replay.
	 *
	 * @param Calls     $calls     The call log.
	 * @param Usage     $usage     Usage counters.
	 * @param Detectors $detectors Data rules.
	 * @param Policy    $policy    Policy.
	 * @param Settings  $settings  Settings.
	 */
	public function __construct( Calls $calls, Usage $usage, Detectors $detectors, Policy $policy, Settings $settings ) {
		$this->calls     = $calls;
		$this->usage     = $usage;
		$this->detectors = $detectors;
		$this->policy    = $policy;
		$this->settings  = $settings;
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
	 * Which of the last days' direct calls the limits would have stopped, had they applied:
	 * caller approval, contexts, model lists, budgets and rate limits, walked in the order the
	 * calls were made. A stopped call is left out of the counters, as it would have been. Data
	 * rules are not replayed: the text of a watched call was never scanned. Kill switches and
	 * roles are left out too.
	 *
	 * @param int $days Days back, or 0 for the default.
	 * @param int $now  Unix time, or 0 for now.
	 * @return array<string, mixed>
	 */
	public function direct( int $days = 0, int $now = 0 ): array {
		$days  = self::days( $days );
		$now   = $now > 0 ? $now : time();
		$first = $now - ( $days - 1 ) * DAY_IN_SECONDS;
		$from  = Usage::start_utc( $first );

		/** This filter is documented in Replay::data_rule(). */
		$max   = max( 100, min( 50000, (int) apply_filters( 'axle_ai_guard_replay_max_calls', 5000 ) ) );
		$batch = 500;

		$used      = array();
		$minutes   = array();
		$total     = 0;
		$seen      = 0;
		$blocked   = 0;
		$callers   = array();
		$rules     = array();
		$truncated = false;
		$after     = 0;
		$more      = true;

		while ( $more ) {
			$rows = $this->calls->replay_rows( $from, $after, $batch );
			$more = count( $rows ) === $batch;
			foreach ( $rows as $row ) {
				$after = max( $after, (int) $row['id'] );
				if ( $seen >= $max ) {
					$truncated = true;
					break 2;
				}
				++$seen;

				// A call that was stopped then never used anything.
				if ( 'blocked' === $row['status'] ) {
					continue;
				}

				$time     = (int) strtotime( $row['started_at'] . ' UTC' );
				$day      = Usage::local( 'Y-m-d', $time );
				$month    = substr( $day, 0, 7 );
				$minute   = substr( (string) $row['started_at'], 0, 16 );
				$caller   = (string) $row['caller_slug'];
				$subjects = array( 'global', 'plugin:' . $caller );
				$direct   = 'direct' === $row['path'];
				$tokens   = (int) $row['total_tokens'];
				$cost     = (int) $row['cost_micros'];

				foreach ( $subjects as $subject ) {
					if ( ! isset( $used[ $subject ][ $month ] ) ) {
						$used[ $subject ][ $month ] = $this->before_window( $subject, $month, $first );
					}
					if ( ! isset( $used[ $subject ][ $day ] ) ) {
						$used[ $subject ][ $day ] = array(
							'tokens' => 0,
							'cost'   => 0,
						);
					}
				}

				$rule = '';
				if ( $direct ) {
					++$total;
					$rule = $this->list_rule( $row );
					foreach ( '' === $rule ? $subjects : array() as $subject ) {
						$budget = $this->policy->budget( $subject );
						foreach ( Policy::LIMITS as $key ) {
							$unit   = false !== strpos( $key, 'tokens' ) ? 'tokens' : 'cost';
							$period = 0 === strpos( $key, 'monthly' ) ? $month : $day;
							$add    = 'tokens' === $unit ? $tokens : $cost;
							if ( $budget[ $key ] > 0 && ( $used[ $subject ][ $period ][ $unit ] >= $budget[ $key ] || $used[ $subject ][ $period ][ $unit ] + $add > $budget[ $key ] ) ) {
								$rule = 'budget';
							}
						}
					}
				}

				$rated = $subjects;
				if ( $row['user_id'] ) {
					$rated[] = 'user:' . (int) $row['user_id'];
				}
				foreach ( '' === $rule ? $rated : array() as $subject ) {
					$minutes[ $subject ][ $minute ] = ( $minutes[ $subject ][ $minute ] ?? 0 ) + 1;
					$limit                          = $this->policy->rate_limit( $subject );
					if ( $direct && $limit > 0 && $minutes[ $subject ][ $minute ] > $limit ) {
						$rule = 'rate';
						break;
					}
				}

				if ( '' !== $rule ) {
					++$blocked;
					$callers[ $caller ] = ( $callers[ $caller ] ?? 0 ) + 1;
					$rules[ $rule ]     = ( $rules[ $rule ] ?? 0 ) + 1;
					continue;
				}

				foreach ( $subjects as $subject ) {
					foreach ( array( $day, $month ) as $period ) {
						$used[ $subject ][ $period ]['tokens'] += $tokens;
						$used[ $subject ][ $period ]['cost']   += $cost;
					}
				}
			}
		}

		arsort( $callers );
		arsort( $rules );

		return array(
			'kind'        => 'direct',
			'days'        => $days,
			'total'       => $total,
			'would_block' => $blocked,
			'callers'     => $callers,
			'rules'       => $rules,
			'truncated'   => $truncated,
		);
	}

	/**
	 * What a subject had used in a month before the replay window began.
	 *
	 * @param string $subject Subject.
	 * @param string $month   Y-m.
	 * @param int    $first   Unix time on the first day of the window.
	 * @return array{tokens: int, cost: int}
	 */
	private function before_window( string $subject, string $month, int $first ): array {
		$sum = array(
			'tokens' => 0,
			'cost'   => 0,
		);
		if ( Usage::local( 'Y-m', $first ) !== $month || '01' === Usage::local( 'd', $first ) ) {
			return $sum;
		}

		$start = (int) strtotime( Usage::start_utc( $first, true ) . ' UTC' );
		foreach ( $this->usage->days( $subject, $start, $first - DAY_IN_SECONDS ) as $row ) {
			$sum['tokens'] += $row['tokens'];
			$sum['cost']   += $row['cost'];
		}

		return $sum;
	}

	/**
	 * The rule of the caller, context and model lists that would stop a logged call, or ''.
	 *
	 * @param array $row Call row.
	 * @return string
	 */
	private function list_rule( array $row ): string {
		if ( in_array( $this->settings->caller_status( (string) $row['caller_slug'] ), array( 'pending', 'denied' ), true ) ) {
			return 'caller';
		}

		foreach ( array( 'global', 'plugin:' . $row['caller_slug'] ) as $subject ) {
			$policy = $this->settings->policy( $subject );
			if ( $policy['contexts'] && ! in_array( (string) $row['context'], $policy['contexts'], true ) ) {
				return 'context';
			}
			if ( $policy['providers'] && ! in_array( strtolower( (string) $row['provider'] ), $policy['providers'], true ) ) {
				return 'provider';
			}
			if ( $policy['models'] && ! Policy::model_allowed( (string) $row['provider'], (string) $row['model'], $policy['models'] ) ) {
				return 'model';
			}
		}

		return '';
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
