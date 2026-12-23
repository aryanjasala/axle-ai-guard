<?php
/**
 * Reuse an identical answer: the same request, from a plugin that opted in, within a set time.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Stored answers live in transients (the object cache when there is one) for the time the
 * plugin's policy says, and are never kept longer. A call is eligible only when its plugin
 * has a reuse time above zero, it carries no files, and no data rule found anything in it.
 * The key holds the provider, model, request address, a hash of the body and the person it
 * was made for, so one person's answer is never handed to another unless the site says so.
 */
final class Reuse {

	/**
	 * Option that holds the generation. Raising it forgets every stored answer.
	 */
	public const GENERATION = 'axle_ai_guard_reuse_gen';

	/**
	 * The usage subject that counts reused calls, saved tokens and saved cost.
	 */
	public const SUBJECT = 'reuse';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the reuse.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Minutes an answer of a plugin is reused. 0 is off.
	 *
	 * @param string $caller Caller key.
	 * @return int
	 */
	public function minutes( string $caller ): int {
		$minutes = (int) $this->settings->policy( 'plugin:' . $caller )['reuse_minutes'];

		/**
		 * Filters how many minutes an identical answer of a plugin is reused. 0 turns it off for
		 * the plugin. Plugins opt in from Budgets and limits or with WP-CLI; this filter can
		 * add a plugin or take one out.
		 *
		 * @param int    $minutes Default the plugin's setting, 0 when it did not opt in.
		 * @param string $caller  Caller key.
		 */
		$filtered = (int) apply_filters( 'axle_ai_guard_reuse_minutes', $minutes, $caller );

		return max( 0, min( Settings::max_reuse_minutes(), $filtered ) );
	}

	/**
	 * How long a call's answer is reused: the minutes of its plugin when the call may be.
	 *
	 * @param array $call    Call details.
	 * @param array $profile Data profile from Guard::profile().
	 * @return int Minutes, 0 when the call must not be reused.
	 */
	public function plan( array $call, array $profile ): int {
		$minutes = $this->minutes( (string) ( $call['caller']['slug'] ?? '' ) );
		if ( $minutes <= 0 || ! empty( $profile['findings'] ) || ! empty( $profile['files'] ) || ! empty( $profile['too_large'] ) || 'client' !== ( $call['path'] ?? '' ) ) {
			return 0;
		}

		/**
		 * Filters whether a call may reuse and store an identical answer. Return false to keep
		 * a kind of call out, such as anything made for a signed-in person. A call with findings
		 * from the data rules or files is never reused, whatever this returns.
		 *
		 * @param bool  $allow   Default true.
		 * @param array $call    Call details.
		 * @param array $profile Data profile.
		 */
		return apply_filters( 'axle_ai_guard_reuse_allowed', true, $call, $profile ) ? $minutes : 0;
	}

	/**
	 * The key of a request.
	 *
	 * @param array  $call Call details.
	 * @param string $uri  Request address.
	 * @param string $body Request body.
	 * @return string
	 */
	public function key( array $call, string $uri, string $body ): string {
		$scope = 'user:' . (int) ( $call['user_id'] ?? 0 );

		/**
		 * Filters who an answer is shared with. The default is the person who made the call (user:0
		 * for every visitor who is not logged in). Return site to share it with everybody.
		 *
		 * @param string $scope user:<id> or site.
		 * @param array  $call  Call details.
		 */
		$scope = (string) apply_filters( 'axle_ai_guard_reuse_scope', $scope, $call );

		return 'axle_ai_guard_reuse_' . substr(
			hash(
				'sha256',
				implode(
					"\n",
					array(
						(string) get_option( self::GENERATION, 0 ),
						$scope,
						(string) ( $call['provider'] ?? '' ),
						(string) ( $call['model'] ?? '' ),
						$uri,
						$body,
					)
				)
			),
			0,
			40
		);
	}

	/**
	 * A stored answer.
	 *
	 * @param string $key From key().
	 * @return array{status: int, headers: array, body: string, cost: int, tokens: int}|null
	 */
	public function get( string $key ): ?array {
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || ! isset( $entry['status'], $entry['body'] ) ) {
			return null;
		}

		return array(
			'status'  => (int) $entry['status'],
			'headers' => (array) ( $entry['headers'] ?? array() ),
			'body'    => (string) $entry['body'],
			'cost'    => (int) ( $entry['cost'] ?? 0 ),
			'tokens'  => (int) ( $entry['tokens'] ?? 0 ),
		);
	}

	/**
	 * Stores an answer for a time.
	 *
	 * @param string $key     From key().
	 * @param array  $entry   status, headers, body, cost and tokens of the real call.
	 * @param int    $minutes Minutes to keep it.
	 * @return bool Whether it was stored.
	 */
	public function put( string $key, array $entry, int $minutes ): bool {
		/**
		 * Filters the largest answer, in bytes, that is stored for reuse.
		 *
		 * @param int $bytes Default 262144.
		 */
		$max = max( 1024, (int) apply_filters( 'axle_ai_guard_reuse_max_bytes', 262144 ) );
		if ( $minutes <= 0 || strlen( (string) ( $entry['body'] ?? '' ) ) > $max ) {
			return false;
		}

		return set_transient( $key, $entry, $minutes * MINUTE_IN_SECONDS );
	}

	/**
	 * Forgets every stored answer. They expire on their own; the new generation makes none
	 * of them match again.
	 */
	public function clear(): void {
		self::forget();
	}

	/**
	 * Forgets every stored answer without needing an instance, for the privacy eraser.
	 */
	public static function forget(): void {
		update_option( self::GENERATION, (int) get_option( self::GENERATION, 0 ) + 1, false );

		/**
		 * Fires when the stored answers are forgotten.
		 */
		do_action( 'axle_ai_guard_reuse_cleared' );
	}
}
