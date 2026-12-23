<?php
/**
 * Stand-ins for the WP-CLI pieces the commands use, so they run in unit tests.
 *
 * @package AryanX\Axle\AiGuard
 */

// phpcs:ignoreFile

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		/**
		 * Records what a command printed. error() throws, as the real one exits.
		 */
		class WP_CLI {
			/** @var string[] */
			public static $lines = array();
			/** @var array[] */
			public static $formatted = array();
			/** @var array Global parameters given on the command line, such as user. */
			public static $runtime = array();

			public static function reset() {
				self::$lines     = array();
				self::$formatted = array();
				self::$runtime   = array();
			}

			public static function get_runner() {
				return (object) array( 'runtime_config' => self::$runtime );
			}

			public static function line( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function log( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function success( $message ) {
				self::$lines[] = 'Success: ' . $message;
			}

			public static function warning( $message ) {
				self::$lines[] = 'Warning: ' . $message;
			}

			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}

			public static function confirm( $question, $assoc_args = array() ) {
				if ( empty( $assoc_args['yes'] ) ) {
					throw new \RuntimeException( 'Asked: ' . $question );
				}
			}
		}
	}
}

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\Utils\format_items' ) ) {
		/**
		 * Records the rows a command would print.
		 *
		 * @param string $format Format.
		 * @param array  $items  Rows.
		 * @param array  $fields Fields.
		 */
		function format_items( $format, $items, $fields ) {
			\WP_CLI::$formatted[] = array(
				'format' => $format,
				'items'  => $items,
				'fields' => $fields,
			);
		}
	}

	if ( ! function_exists( 'WP_CLI\Utils\get_flag_value' ) ) {
		/**
		 * A flag's value, as WP-CLI reads it.
		 *
		 * @param array  $assoc_args Named arguments.
		 * @param string $flag       Flag.
		 * @param mixed  $default    Value when it is missing.
		 * @return mixed
		 */
		function get_flag_value( $assoc_args, $flag, $default = null ) {
			return $assoc_args[ $flag ] ?? $default;
		}
	}
}
