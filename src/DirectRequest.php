<?php
/**
 * Reads the request and the answer of an AI call that skips the AI Client.
 *
 * @package AryanX\Axle\AiGuard
 */

namespace AryanX\Axle\AiGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions over a request body and a response body: the text they carry,
 * the files, the model, the output limit and the token counts. Nothing is kept.
 */
final class DirectRequest {

	private const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=';

	/**
	 * What a request body carries.
	 *
	 * @param mixed $body Body as given to the HTTP API: a string, or an array that becomes a form.
	 * @return array{json: array|null, texts: string[], files: array<int, array{mime: string, bytes: int}>, opaque: bool}
	 *         opaque is true when the body holds something that cannot be read.
	 */
	public static function read( $body ): array {
		$out = array(
			'json'   => null,
			'texts'  => array(),
			'files'  => array(),
			'opaque' => false,
		);

		if ( is_array( $body ) || is_object( $body ) ) {
			self::collect( (array) $body, $out );

			return $out;
		}
		if ( ! is_string( $body ) || '' === $body ) {
			return $out;
		}

		$json = Rewriters::decode( $body );
		if ( null !== $json ) {
			$out['json'] = $json;
			self::collect( $json, $out );

			return $out;
		}

		if ( 0 === strpos( $body, '--' ) && false !== stripos( $body, 'Content-Disposition:' ) ) {
			self::multipart( $body, $out );

			return $out;
		}

		$out['texts'][] = $body;
		$first          = substr( ltrim( $body ), 0, 1 );
		if ( '{' === $first || '[' === $first || 1 !== preg_match( '//u', $body ) ) {
			$out['opaque'] = true;
		} elseif ( false !== strpos( $body, '=' ) && strcspn( $body, " \r\n" ) === strlen( $body ) ) {
			// A form written by hand: an address is %40 encoded until it is parsed.
			$fields = array();
			parse_str( $body, $fields );
			$out['texts'] = array();
			self::collect( $fields, $out );
		}

		return $out;
	}

	/**
	 * Every string in a value, with embedded files counted apart.
	 *
	 * @param array $data Data.
	 * @param array $out  Result of read(), added to.
	 */
	private static function collect( array $data, array &$out ): void {
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				self::collect( $value, $out );
			} elseif ( is_string( $value ) && '' !== $value ) {
				if ( 0 === strpos( $value, 'data:' ) && false !== strpos( substr( $value, 0, 200 ), ';base64,' ) ) {
					$mime           = (string) substr( $value, 5, (int) strpos( $value, ';' ) - 5 );
					$out['files'][] = array(
						'mime'  => $mime,
						'bytes' => (int) floor( strlen( $value ) * 3 / 4 ),
					);
					if ( 0 === strpos( $mime, 'text/' ) || 'application/json' === $mime ) {
						// A text file is text: the rules read it too.
						// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reads the file a request carries, to check it.
						$out['texts'][] = (string) base64_decode( (string) substr( $value, (int) strpos( $value, ',' ) + 1 ) );
					}
				} elseif ( strlen( $value ) > 4096 && strspn( $value, self::BASE64 ) === strlen( $value ) ) {
					$out['files'][] = array(
						'mime'  => '',
						'bytes' => (int) floor( strlen( $value ) * 3 / 4 ),
					);
				} else {
					$out['texts'][] = $value;
				}
			}
		}
	}

	/**
	 * A multipart body: fields are text, parts with a file name are files.
	 *
	 * @param string $body Body.
	 * @param array  $out  Result of read(), added to.
	 */
	private static function multipart( string $body, array &$out ): void {
		$boundary = rtrim( (string) strtok( $body, "\n" ), "\r" );
		foreach ( explode( $boundary, $body ) as $part ) {
			$pieces = preg_split( '/\r?\n\r?\n/', $part, 2 );
			if ( ! is_array( $pieces ) || 2 !== count( $pieces ) ) {
				continue;
			}
			list( $head, $value ) = $pieces;
			$value                = (string) preg_replace( '/\r?\n$/', '', $value );
			if ( preg_match( '/filename\*?=/i', $head ) ) {
				preg_match( '/Content-Type:\s*([^\r\n;]+)/i', $head, $type );
				$out['files'][] = array(
					'mime'  => trim( (string) ( $type[1] ?? '' ) ),
					'bytes' => strlen( $value ),
				);
				// An uploaded text file is text: the rules read it too.
				if ( false === strpos( $value, "\0" ) && 1 === preg_match( '//u', $value ) ) {
					$out['texts'][] = $value;
				}
			} elseif ( '' !== $value ) {
				$out['texts'][] = $value;
				if ( preg_match( '/name="model"/i', $head ) ) {
					$out['json'] = array( 'model' => trim( $value ) );
				}
			}
		}
	}

	/**
	 * The model a request names, in the body or in the address.
	 *
	 * @param array|null $json Decoded body.
	 * @param string     $url  Address.
	 * @return string
	 */
	public static function model( ?array $json, string $url ): string {
		if ( isset( $json['model'] ) && is_string( $json['model'] ) ) {
			return $json['model'];
		}
		if ( preg_match( '~/(?:models|deployments)/([^/:?#]+)(?=[:/]|$|\?)~', $url, $match ) ) {
			return rawurldecode( $match[1] );
		}

		return '';
	}

	/**
	 * The most tokens the request asks the model to write, 0 when it does not say.
	 *
	 * @param array|null $json Decoded body.
	 * @return int
	 */
	public static function max_output( ?array $json ): int {
		if ( ! $json ) {
			return 0;
		}
		$config = isset( $json['generationConfig'] ) && is_array( $json['generationConfig'] ) ? $json['generationConfig'] : array();
		$max    = 0;
		foreach ( array( $json['max_tokens'] ?? 0, $json['max_completion_tokens'] ?? 0, $json['max_output_tokens'] ?? 0, $config['maxOutputTokens'] ?? 0 ) as $value ) {
			$max = is_numeric( $value ) ? max( $max, (int) $value ) : $max;
		}
		$choices = $json['n'] ?? $config['candidateCount'] ?? 1;

		// Clamped, so a huge number in a body cannot overflow.
		return (int) min( 100000000, max( 0, $max ) * max( 1, min( 100, is_numeric( $choices ) ? (int) $choices : 1 ) ) );
	}

	/**
	 * Whether an address makes or reads images, audio or video, which are not priced by their size.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_media( string $url ): bool {
		return 1 === preg_match( '~/(images|audio|videos)(/|\?|$)~', $url );
	}

	/**
	 * Whether an address asks for embeddings, which have no written output.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_embedding( string $url ): bool {
		return 1 === preg_match( '~(/embeddings|:(batch)?embedContents?)(\?|$)~i', $url );
	}

	/**
	 * Token counts, model and written text of an answer: one JSON object, a list of them, or a
	 * stream of server-sent events.
	 *
	 * @param string $text Response body.
	 * @return array{usage: array{prompt: int, completion: int, total: int}|null, model: string, stream: string|null}
	 *         stream is the text of a streamed answer, null when it was not streamed.
	 */
	public static function answer( string $text ): array {
		$out    = array(
			'usage'  => null,
			'model'  => '',
			'stream' => null,
		);
		$chunks = array();
		$data   = json_decode( $text, true );

		if ( is_array( $data ) ) {
			$chunks = isset( $data[0] ) ? $data : array( $data );
		} elseif ( preg_match( '/^(data|event):/m', $text ) ) {
			$out['stream'] = '';
			foreach ( (array) preg_split( '/\r?\n/', $text ) as $line ) {
				if ( 0 === strpos( (string) $line, 'data:' ) ) {
					$chunk = json_decode( trim( substr( (string) $line, 5 ) ), true );
					if ( is_array( $chunk ) ) {
						$chunks[] = $chunk;
						self::written( $chunk, $out['stream'] );
					}
				}
			}
		}

		foreach ( $chunks as $chunk ) {
			if ( ! is_array( $chunk ) ) {
				continue;
			}
			// Anthropic and the Responses API wrap the first and last events.
			foreach ( array( $chunk, $chunk['message'] ?? null, $chunk['response'] ?? null ) as $body ) {
				if ( ! is_array( $body ) ) {
					continue;
				}
				if ( '' === $out['model'] && isset( $body['model'] ) && is_string( $body['model'] ) ) {
					$out['model'] = $body['model'];
				}
				$usage = Sdk::usage_from_body( $body );
				if ( $usage ) {
					$prompt       = max( $usage['prompt'], $out['usage']['prompt'] ?? 0 );
					$completion   = max( $usage['completion'], $out['usage']['completion'] ?? 0 );
					$out['usage'] = array(
						'prompt'     => $prompt,
						'completion' => $completion,
						'total'      => max( $usage['total'], $out['usage']['total'] ?? 0, $prompt + $completion ),
					);
				}
			}
		}

		return $out;
	}

	/**
	 * Adds the text a streamed event carries.
	 *
	 * @param array  $chunk Event.
	 * @param string $into  Text so far.
	 */
	private static function written( array $chunk, string &$into ): void {
		foreach ( $chunk as $key => $value ) {
			if ( is_array( $value ) ) {
				self::written( $value, $into );
			} elseif ( is_string( $value ) && in_array( $key, array( 'content', 'text', 'delta', 'partial_json', 'arguments' ), true ) ) {
				$into .= $value;
			}
		}
	}
}
