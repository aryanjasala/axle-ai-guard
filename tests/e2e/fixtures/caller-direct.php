<?php
/**
 * Plugin Name: AAG fixture direct caller
 * Description: Calls the fixture provider with wp_remote_post(), skipping the AI Client, plus one ordinary request. Test sites only.
 *
 * @package AryanX\Axle\AiGuard
 */

// phpcs:ignoreFile

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'caller-direct/v1',
			'/run',
			array(
				'methods'             => 'GET,POST',
				'permission_callback' => '__return_true',
				'callback'            => static function ( WP_REST_Request $request ) {
					$prompt = (string) ( $request['prompt'] ? $request['prompt'] : 'Hello from a direct call' );
					$body   = array(
						'model'    => 'fixture-direct',
						'messages' => array(
							array(
								'role'    => 'user',
								'content' => $prompt,
							),
						),
					);
					if ( $request['max_tokens'] ) {
						$body['max_tokens'] = (int) $request['max_tokens'];
					}
					// form: a body no rewriter can change. Anything else is JSON.
					$ai = wp_remote_post(
						'http://localhost/wp-json/aag-fixture/v1/chat/completions',
						'form' === $request['shape']
							? array( 'body' => array( 'prompt' => $prompt ) )
							: array(
								'headers' => array( 'Content-Type' => 'application/json' ),
								'body'    => wp_json_encode( $body ),
							)
					);
					$other = wp_remote_get( 'http://localhost/wp-json/' );

					return array(
						'ai'    => is_wp_error( $ai ) ? $ai->get_error_code() : wp_remote_retrieve_response_code( $ai ),
						'other' => is_wp_error( $other ) ? $other->get_error_code() : wp_remote_retrieve_response_code( $other ),
						'rule'  => is_wp_error( $ai ) && is_array( $ai->get_error_data() ) ? (string) ( $ai->get_error_data()['rule'] ?? '' ) : '',
					);
				},
			)
		);
	}
);
