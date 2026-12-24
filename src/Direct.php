<?php
/**
 * Optional monitoring of AI calls that skip the AI Client.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Requests through the WordPress HTTP API to a known provider host that did not
 * come through the AI Client transport. The setting has three values: off (left
 * alone), watch (logged and counted, stopped only by kill switches and caller
 * approval) and enforce (the same checks, in the same order, as an AI Client
 * call). Every other HTTP request is left alone. Calls made with cURL or Guzzle
 * directly cannot be seen.
 *
 * A request is seen up to three times: http_request_args, where data rules in
 * redact mode rewrite the body; pre_http_request, where it is allowed or
 * blocked and its estimate is held against the budgets; and http_api_debug,
 * where the hold is given back and the real size is counted.
 */
final class Direct implements Service {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The guard.
	 *
	 * @var Guard
	 */
	private Guard $guard;

	/**
	 * Kill switches.
	 *
	 * @var KillSwitch
	 */
	private KillSwitch $kill;

	/**
	 * Policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * The call log.
	 *
	 * @var Calls
	 */
	private Calls $calls;

	/**
	 * Prices.
	 *
	 * @var Prices
	 */
	private Prices $prices;

	/**
	 * Requests in flight, keyed by URL and body hash. A list per key: the same request can be
	 * in flight twice.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private array $open = array();

	/**
	 * What was redacted from a body, keyed by URL and the hash of the body after the rewrite.
	 *
	 * @var array<string, array<string, int>>
	 */
	private array $rewritten = array();

	/**
	 * Data rules.
	 *
	 * @var Detectors
	 */
	private Detectors $detectors;

	/**
	 * Sets up direct-call monitoring.
	 *
	 * @param Settings   $settings Settings.
	 * @param Guard      $guard    The guard.
	 * @param KillSwitch $kill     Kill switches.
	 * @param Policy     $policy   Policy.
	 * @param Calls      $calls    The call log.
	 * @param Prices     $prices   Prices.
	 * @param Detectors  $detectors Data rules.
	 */
	public function __construct( Settings $settings, Guard $guard, KillSwitch $kill, Policy $policy, Calls $calls, Prices $prices, Detectors $detectors ) {
		$this->detectors = $detectors;
		$this->settings  = $settings;
		$this->guard     = $guard;
		$this->kill      = $kill;
		$this->policy    = $policy;
		$this->calls     = $calls;
		$this->prices    = $prices;
	}

	/**
	 * Hooks into the HTTP API.
	 */
	public function register(): void {
		// phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- Changes the body only, never the timeout.
		add_filter( 'http_request_args', array( $this, 'rewrite' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', array( $this, 'pre' ), 1000, 3 );
		add_filter( 'pre_http_request', array( $this, 'short_circuited' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( $this, 'debug' ), 10, 5 );
		// Last, so a request sent from another shutdown hook is settled by its own answer.
		add_action( 'shutdown', array( $this, 'release_open' ), PHP_INT_MAX );
	}

	/**
	 * Known provider hosts: host, or host and path prefix, mapped to a provider id.
	 *
	 * @return array<string, string>
	 */
	public static function hosts(): array {
		$hosts = array(
			'api.openai.com'                    => 'openai',
			'api.anthropic.com'                 => 'anthropic',
			'generativelanguage.googleapis.com' => 'google',
			'api.mistral.ai'                    => 'mistral',
			'api.groq.com'                      => 'groq',
			'api.deepseek.com'                  => 'deepseek',
			'api.x.ai'                          => 'xai',
			'openrouter.ai/api'                 => 'openrouter',
			// Azure OpenAI has a host per customer.
			'*.openai.azure.com'                => 'azure-openai',
		);
		if ( function_exists( 'wp_get_connectors' ) ) {
			foreach ( (array) wp_get_connectors() as $id => $connector ) {
				$id   = sanitize_key( (string) $id );
				$base = self::connector_base( $connector );
				if ( '' !== $id && '' !== $base && ! in_array( $id, $hosts, true ) && ! isset( $hosts[ $base ] ) ) {
					$hosts[ $base ] = $id;
				}
			}
		}

		/**
		 * Filters the AI provider hosts direct-call monitoring watches.
		 *
		 * @param array $hosts Provider id keyed by host, or by host and path prefix (example.com/v1/ai).
		 *                     A host that starts with *. matches every subdomain.
		 */
		$filtered = apply_filters( 'axle_ai_guard_provider_hosts', $hosts );
		$clean    = array();
		foreach ( Hooks::arr( $filtered, $hosts ) as $host => $provider ) {
			$host = strtolower( trim( (string) $host, '/ ' ) );
			if ( '' !== $host ) {
				$clean[ $host ] = sanitize_key( (string) $provider );
			}
		}

		return $clean;
	}

	/**
	 * The host (and path prefix) a connector says it talks to, from its own data. A connector
	 * that does not expose one is not watched: a guessed host would miss its real calls and could
	 * match an unrelated site.
	 *
	 * @param mixed $connector One entry of wp_get_connectors().
	 * @return string Host, or host and path prefix, or ''.
	 */
	private static function connector_base( $connector ): string {
		if ( ! is_array( $connector ) ) {
			return '';
		}

		$candidates = array();
		foreach ( array( 'base_url', 'api_url', 'endpoint', 'url' ) as $key ) {
			$candidates[] = $connector[ $key ] ?? '';
			if ( isset( $connector['authentication'] ) && is_array( $connector['authentication'] ) ) {
				$candidates[] = $connector['authentication'][ $key ] ?? '';
			}
		}
		foreach ( $candidates as $candidate ) {
			$parts = is_string( $candidate ) && '' !== $candidate ? wp_parse_url( $candidate ) : false;
			if ( is_array( $parts ) && ! empty( $parts['host'] ) && isset( $parts['scheme'] ) && in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
				$path = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';

				return strtolower( (string) $parts['host'] ) . ( '' !== $path ? $path : '' );
			}
		}

		return '';
	}

	/**
	 * The provider a URL belongs to, or ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function provider_for( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$target = strtolower( $parts['host'] . ( $parts['path'] ?? '' ) );

		$name = strtolower( (string) $parts['host'] );
		foreach ( self::hosts() as $host => $provider ) {
			if ( 0 === strpos( $host, '*.' ) ) {
				$match = substr( $name, 1 - strlen( $host ) ) === substr( $host, 1 );
			} else {
				$match = false === strpos( $host, '/' ) ? $name === $host : 0 === strpos( $target, $host );
			}
			if ( $match ) {
				return $provider;
			}
		}

		return '';
	}

	/**
	 * Filter http_request_args: redacts the body of a direct call, when limits apply to it. The
	 * request cannot be changed any later than this. Whether every match is gone is checked
	 * again in pre(), which blocks the request when one is left.
	 *
	 * @param mixed  $args Request arguments.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function rewrite( $args, $url ) {
		$body = is_array( $args ) && isset( $args['body'] ) ? $args['body'] : '';
		if ( ! is_string( $body ) || '' === $body || $this->guard->is_sending() || $this->untouched() ) {
			return $args;
		}

		try {
			$provider = self::provider_for( (string) $url );
			$data     = '' === $provider ? null : Rewriters::decode( $body );
			if ( null === $data ) {
				return $args;
			}

			$call = $this->call( $provider, (string) $url, $data );
			if ( 'enforce' !== $this->mode( $call ) || $this->guard->is_own_request( $provider ) ) {
				return $args;
			}

			$ids       = $this->redact_ids( $call );
			$detectors = $this->detectors;
			$counts    = array();
			$rewritten = Rewriters::apply(
				$data,
				static function ( string $text ) use ( $detectors, $ids, &$counts ): string {
					list( $text, $found ) = $detectors->redact( $text, $ids );
					foreach ( $found as $id => $count ) {
						$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + $count;
					}

					return $text;
				}
			);
			$json      = $counts ? wp_json_encode( $rewritten ) : false;
			if ( is_string( $json ) ) {
				$args['body'] = $json;
				$this->rewritten[ self::key( (string) $url, $json ) ] = $counts;
			}
		} catch ( \Throwable $e ) {
			// The body stays as it was, and pre() blocks it if a redact rule matches.
			set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
		}

		return $args;
	}

	/**
	 * Filter pre_http_request: blocks a direct call when a rule says so, and holds its
	 * estimated size against the budgets when it may go.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param mixed  $args Request arguments.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function pre( $pre, $args, $url ) {
		if ( false !== $pre || $this->guard->is_sending() || $this->untouched() ) {
			return $pre;
		}

		$provider = self::provider_for( (string) $url );
		if ( '' === $provider ) {
			return $pre;
		}

		return $this->guard->guarded(
			function () use ( $pre, $args, $url, $provider ) {
				$body = is_array( $args ) && isset( $args['body'] ) ? $args['body'] : '';
				$read = DirectRequest::read( $body );
				$call = $this->call( $provider, (string) $url, $read['json'] );
				$mode = $this->mode( $call );
				if ( 'off' === $mode || $this->guard->is_own_request( $provider ) ) {
					return $pre;
				}

				// Lists of models, balances and the like: nothing to count and no budget to spend.
				$lookup   = self::is_lookup( is_array( $args ) ? $args : array(), $body );
				$key      = self::key( (string) $url, $body );
				$redacted = $this->rewritten[ $key ] ?? array();
				unset( $this->rewritten[ $key ] );

				$verdict = array(
					'block'   => null,
					'profile' => array(),
					'hold'    => null,
				);
				if ( 'enforce' === $mode && ! $lookup ) {
					$verdict = $this->guard->admit(
						$call,
						function () use ( $call, $read, $body, $url, $redacted ): array {
							return $this->profile( $call, $read, $body, (string) $url, $redacted );
						},
						function ( array $checked ) use ( $read ): ?array {
							return $this->unredacted( $checked, $read );
						}
					);
				} else {
					$rule = $this->kill->rule_for( $call );
					if ( '' === $rule && in_array( $this->settings->caller_status( (string) $call['caller']['slug'] ), array( 'pending', 'denied' ), true ) ) {
						$rule = 'caller';
					}
					if ( '' !== $rule ) {
						$verdict['block'] = $this->policy->decide( $call, 'pre', $this->policy->block( $rule, $call ) );
					}
				}

				if ( $verdict['block'] ) {
					return $this->refuse( $call, $verdict['block'], $verdict['profile'] );
				}
				if ( $lookup ) {
					return $pre;
				}

				$this->open[ $key ][] = array(
					'call'     => $call,
					'started'  => microtime( true ),
					'bytes'    => is_string( $body ) ? strlen( $body ) : strlen( (string) wp_json_encode( $body ) ),
					'input'    => (int) ceil( strlen( implode( '', $read['texts'] ) ) / 4 ),
					'output'   => DirectRequest::max_output( $read['json'] ),
					'profile'  => $verdict['profile'],
					'redacted' => $redacted,
					'hold'     => $verdict['hold'],
				);

				if ( $redacted ) {
					try {
						/**
						 * Fires when personal data was redacted from a direct call that is about to go out.
						 *
						 * @param array $call   Call details.
						 * @param array $counts Values replaced, per detector id.
						 */
						do_action( 'axle_ai_guard_direct_redacted', $call, $redacted );
					} catch ( \Throwable $e ) {
						// A listener must not decide whether the request goes, or leave its hold behind.
						set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
					}
				}

				return $pre;
			},
			$pre,
			// Failing closed never reaches a site that does not watch direct calls.
			'off' === $this->settings->get( 'direct_monitoring' ) ? $pre : new \WP_Error( 'axle_ai_guard_blocked', __( 'Axle AI Guard is not working, and this site blocks AI calls until it is fixed.', 'axle-ai-guard' ), array( 'status' => 503 ) )
		);
	}

	/**
	 * Filter pre_http_request, last: another plugin answered a request we let through, so it
	 * is not sent and http_api_debug will not run for it. Give its hold back.
	 *
	 * @param mixed  $pre  Short-circuit value.
	 * @param mixed  $args Request arguments.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function short_circuited( $pre, $args, $url ) {
		if ( false !== $pre && $this->open && ! ( $pre instanceof \WP_Error && 'axle_ai_guard_blocked' === $pre->get_error_code() ) ) {
			$open = $this->take( self::key( (string) $url, is_array( $args ) && isset( $args['body'] ) ? $args['body'] : '' ) );
			if ( $open ) {
				$this->policy->release( $open['hold'] );
			}
		}

		return $pre;
	}

	/**
	 * Shutdown: gives back the holds of requests that never got an answer.
	 */
	public function release_open(): void {
		foreach ( array_keys( $this->open ) as $key ) {
			$open = $this->take( (string) $key );
			while ( $open ) {
				$this->policy->release( $open['hold'] );
				$open = $this->take( (string) $key );
			}
		}
	}

	/**
	 * Action http_api_debug: logs a direct call that went out.
	 *
	 * @param mixed  $response Response or WP_Error.
	 * @param string $context  Always response.
	 * @param string $transport Transport class.
	 * @param mixed  $args     Request arguments.
	 * @param string $url      URL.
	 */
	public function debug( $response, $context, $transport, $args, $url ): void {
		unset( $transport );
		if ( 'response' !== $context || ! $this->open ) {
			return;
		}
		$open = $this->take( self::key( (string) $url, is_array( $args ) && isset( $args['body'] ) ? $args['body'] : '' ) );
		if ( ! $open ) {
			return;
		}

		try {
			// First, so nothing below can leave the hold behind, and before the real size is counted.
			$this->policy->release( $open['hold'] );

			$call   = $open['call'];
			$failed = is_wp_error( $response );
			$status = $failed ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$text   = $failed ? '' : (string) wp_remote_retrieve_body( $response );
			// A request nobody waits for has no status, but it was sent.
			$unread = ! $failed && isset( $args['blocking'] ) && ! $args['blocking'];
			$ok     = $unread || ( ! $failed && $status >= 200 && $status < 300 );
			$answer = DirectRequest::answer( $text );
			$usage  = $answer['usage'];

			if ( '' === $call['model'] ) {
				$call['model'] = $answer['model'];
			}

			$media     = DirectRequest::is_media( (string) $url );
			$estimated = null === $usage;
			if ( ! $estimated ) {
				$prompt = $usage['prompt'];
				$output = $usage['completion'];
			} elseif ( $media ) {
				// Images and audio are not priced by their size: the call is counted, not tokens.
				$prompt = 0;
				$output = 0;
			} else {
				$prompt = $open['input'];
				if ( DirectRequest::is_embedding( (string) $url ) ) {
					$output = 0;
				} elseif ( null !== $answer['stream'] ) {
					$output = (int) ceil( strlen( $answer['stream'] ) / 4 );
				} else {
					// An answer that went to a file, or was not waited for: what was asked for at most.
					$output = '' === $text ? $open['output'] : (int) ceil( strlen( $text ) / 4 );
				}
			}
			$total = $estimated ? $prompt + $output : max( $usage['total'], $prompt + $output );
			$cost  = $ok ? $this->prices->cost( (string) $call['provider'], (string) $call['model'], $prompt, $output ) : 0;

			$row = array_merge(
				Calls::row_for( $call, $ok ? 'ok' : 'error' ),
				array(
					'duration_ms'       => (int) round( ( microtime( true ) - $open['started'] ) * 1000 ),
					'prompt_tokens'     => $ok ? $prompt : 0,
					'completion_tokens' => $ok ? $output : 0,
					'total_tokens'      => $ok ? $total : 0,
					'estimated'         => $ok && $estimated && ! $media ? 1 : 0,
					'cost_micros'       => $cost,
					'currency'          => $this->prices->currency(),
					'request_bytes'     => (int) $open['bytes'],
					'response_bytes'    => strlen( $text ),
					'http_status'       => $status,
					'error_code'        => $failed ? substr( (string) $response->get_error_code(), 0, 100 ) : ( $ok ? '' : 'http_' . $status ),
				)
			);
			if ( $open['profile'] ) {
				$row['profile'] = $open['profile'];
			}
			$id = $this->calls->insert( $row );
			$this->policy->record( $call, $ok ? $total : 0, $cost );

			foreach ( $open['redacted'] as $detector => $count ) {
				/** This action is documented in src/Transport.php */
				do_action( 'axle_ai_guard_data_redacted', $detector, $count, $id );
			}

			if ( $ok ) {
				/** This action is documented in src/Guard.php */
				do_action( 'axle_ai_guard_call_finished', $id, $row, $call );
			} else {
				/** This action is documented in src/Guard.php */
				do_action( 'axle_ai_guard_call_failed', $id, (string) $row['error_code'], $call );
			}
		} catch ( \Throwable $e ) {
			set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
		}
	}

	/**
	 * Whether direct calls are off, and no code asks for some of them to be watched.
	 *
	 * @return bool
	 */
	private function untouched(): bool {
		return 'off' === $this->settings->get( 'direct_monitoring' ) && ! has_filter( 'axle_ai_guard_direct_mode' );
	}

	/**
	 * The details of a direct call.
	 *
	 * @param string     $provider Provider.
	 * @param string     $url      URL.
	 * @param array|null $json     Decoded body.
	 * @return array<string, mixed>
	 */
	private function call( string $provider, string $url, ?array $json ): array {
		$call             = Context::call( 'direct', Caller::detect() );
		$call['provider'] = $provider;
		$call['model']    = DirectRequest::model( $json, $url );

		return $call;
	}

	/**
	 * What applies to a direct call: off, watch or enforce.
	 *
	 * @param array $call Call details.
	 * @return string
	 */
	private function mode( array $call ): string {
		$mode = (string) $this->settings->get( 'direct_monitoring' );

		/**
		 * Filters what applies to one direct call: off (not watched), watch (logged, stopped only
		 * by kill switches and caller approval) or enforce (every budget, limit and rule).
		 *
		 * @param string $mode Default the Direct calls setting.
		 * @param array  $call Call details.
		 */
		$filtered = apply_filters( 'axle_ai_guard_direct_mode', $mode, $call );

		return in_array( $filtered, Settings::DIRECT_MODES, true ) ? (string) $filtered : $mode;
	}

	/**
	 * Whether a request only reads something, such as the list of models.
	 *
	 * @param array $args Request arguments.
	 * @param mixed $body Body.
	 * @return bool
	 */
	private static function is_lookup( array $args, $body ): bool {
		return in_array( strtoupper( (string) ( $args['method'] ?? 'GET' ) ), array( 'GET', 'HEAD', 'OPTIONS', 'DELETE' ), true ) && ( null === $body || '' === $body || array() === $body );
	}

	/**
	 * The data profile and estimate of a direct call, from its body.
	 *
	 * @param array  $call     Call details.
	 * @param array  $read     From DirectRequest::read().
	 * @param mixed  $body     Body as it will be sent.
	 * @param string $url      URL.
	 * @param array  $redacted Counts per detector already redacted from the body.
	 * @return array<string, mixed>
	 */
	private function profile( array $call, array $read, $body, string $url, array $redacted ): array {
		$messages = array(
			array(
				'role'  => 'user',
				'texts' => $read['texts'],
				'files' => $read['files'],
			),
		);
		$info     = array(
			'system'     => '',
			'max_tokens' => DirectRequest::max_output( $read['json'] ),
		);

		try {
			$profile = $this->guard->profile( $messages, $info, $call );
		} catch ( \Throwable $e ) {
			// A rule that broke: unredacted() blocks the call when a rule would have applied.
			set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
			$profile = array(
				'files'     => $read['files'],
				'findings'  => array(),
				'actions'   => array(),
				'too_large' => true,
				'estimate'  => array( 'tokens' => Guard::estimate_tokens( strlen( implode( '', $read['texts'] ) ), $info['max_tokens'], $call ) ),
			);
		}

		$tokens = DirectRequest::is_media( $url ) ? 0 : (int) $profile['estimate']['tokens'];

		/**
		 * Filters the estimated tokens of a direct call, held against the budgets while it runs.
		 *
		 * @param int    $tokens   Characters of the text / 4 plus the output limit; 0 for images, audio and video.
		 * @param mixed  $body     Request body.
		 * @param string $provider Provider id.
		 */
		$tokens = max( 0, (int) apply_filters( 'axle_ai_guard_direct_estimate', $tokens, $body, (string) $call['provider'] ) );
		$input  = min( $tokens, Guard::estimate_tokens( strlen( implode( '', $read['texts'] ) ), 0, $call ) );

		$profile['estimate'] = array(
			'tokens' => $tokens,
			'cost'   => $this->prices->cost( (string) $call['provider'], (string) $call['model'], $input, $tokens - $input ),
		);

		foreach ( $redacted as $id => $count ) {
			$profile['findings'][ $id ] = (int) ( $profile['findings'][ $id ] ?? 0 ) + $count;
			$profile['actions'][ $id ]  = 'redact';
		}
		if ( $redacted ) {
			$profile['redacted'] = $redacted;
		}

		return $profile;
	}

	/**
	 * The detectors whose matches must not leave the site in this call's body.
	 *
	 * @param array $call Call details.
	 * @return string[]
	 */
	private function redact_ids( array $call ): array {
		// When blocking is filtered off, block rules redact, as on the AI Client path.
		$modes = Guard::block_in_before( $call ) ? array( 'redact' ) : array( 'redact', 'block' );
		$ids   = array();
		foreach ( array_keys( $this->detectors->all() ) as $id ) {
			if ( in_array( $this->detectors->mode( (string) $id, (string) $call['caller']['slug'] ), $modes, true ) ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/**
	 * Whether any detector redacts or blocks for this caller.
	 *
	 * @param array $call Call details.
	 * @return bool
	 */
	private function has_rules( array $call ): bool {
		foreach ( array_keys( $this->detectors->all() ) as $id ) {
			if ( in_array( $this->detectors->mode( (string) $id, (string) $call['caller']['slug'] ), array( 'redact', 'block' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Blocks a body that still holds what a redact rule matches, or that cannot be read while a
	 * rule could apply to it. Text a redact rule covers is never sent as it was.
	 *
	 * @param array $call    Call details.
	 * @param array $read    From DirectRequest::read().
	 * @return array{rule: string, message: string}|null
	 */
	private function unredacted( array $call, array $read ): ?array {
		$block = null;
		try {
			$ids = $this->redact_ids( $call );
			if ( $read['opaque'] && ( $ids || $this->has_rules( $call ) ) ) {
				$block = $this->policy->block( 'scan', $call );
			}

			Detectors::failed();
			$check = $block || ! $ids ? array() : $read['texts'];
			foreach ( $check as $text ) {
				list( , $left ) = $this->detectors->redact( $text, $ids );
				if ( $left ) {
					$block = $this->policy->block( 'data:' . (string) array_key_first( $left ), $call );
					break;
				}
			}
			if ( Detectors::failed() && ! $block ) {
				$block = $this->policy->block( 'scan', $call );
			}
		} catch ( \Throwable $e ) {
			set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
			$block = $this->policy->block( 'scan', $call );
		}

		return $block ? $this->policy->decide( $call, 'data', $block ) : null;
	}

	/**
	 * Logs a blocked direct call and builds what the caller gets back.
	 *
	 * @param array $call    Call details.
	 * @param array $block   rule and message.
	 * @param array $profile Data profile, when known.
	 * @return \WP_Error
	 */
	private function refuse( array $call, array $block, array $profile ): \WP_Error {
		try {
			$this->guard->log_block( $call, $block, $profile );

			/**
			 * Fires when a direct call is blocked, before anything is sent.
			 *
			 * @param array $call  Call details.
			 * @param array $block rule and message.
			 */
			do_action( 'axle_ai_guard_direct_blocked', $call, $block );
		} catch ( \Throwable $e ) {
			// The decision stands when the log or a listener fails.
			set_transient( Guard::DEGRADED, substr( $e->getMessage(), 0, 300 ), DAY_IN_SECONDS );
		}

		return new \WP_Error(
			'axle_ai_guard_blocked',
			$block['message'],
			array(
				'status' => 503,
				'rule'   => $block['rule'],
			)
		);
	}

	/**
	 * Takes the newest request in flight under a key.
	 *
	 * @param string $key Key.
	 * @return array<string, mixed>|null
	 */
	private function take( string $key ): ?array {
		if ( empty( $this->open[ $key ] ) ) {
			return null;
		}
		$open = array_pop( $this->open[ $key ] );
		if ( ! $this->open[ $key ] ) {
			unset( $this->open[ $key ] );
		}

		return $open;
	}

	/**
	 * A key for a request in flight.
	 *
	 * @param string $url  URL.
	 * @param mixed  $body Body.
	 * @return string
	 */
	private static function key( string $url, $body ): string {
		return md5( $url . '|' . ( is_string( $body ) ? $body : (string) wp_json_encode( $body ) ) );
	}
}
