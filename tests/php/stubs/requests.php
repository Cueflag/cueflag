<?php
/**
 * Stand-ins for WordPress's bundled Requests library (wp-includes/Requests) and WP_HTTP_Proxy:
 * only what Fetch::many() touches. Requests::$handler answers request_multiple(); tests reset it.
 */

namespace WpOrg\Requests {
	if ( ! class_exists( Response::class ) ) {
		class Response {
			public $body        = '';
			public $status_code = false;
			public $redirects   = 0;
		}

		class Exception extends \Exception {}

		class Hooks {
			/** @var array<string, array<int, list<callable>>> by hook, then priority */
			public array $hooks = array();

			public function register( $hook, $callback, $priority = 0 ) {
				$this->hooks[ $hook ][ $priority ][] = $callback;
			}

			/** Lower priorities first, as Requests does. */
			public function dispatch( $hook, $parameters = array() ) {
				$by_priority = $this->hooks[ $hook ] ?? array();
				ksort( $by_priority );
				foreach ( $by_priority as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						$callback( ...$parameters );
					}
				}
				return true;
			}

			/** @return list<callable> */
			public function callbacks( $hook ): array {
				$by_priority = $this->hooks[ $hook ] ?? array();
				ksort( $by_priority );
				return array_merge( ...array_values( $by_priority ) ?: array( array() ) );
			}
		}

		final class Requests {
			/** @var null|callable(array, array): array */
			public static $handler = null;
			/** @var list<array{0: array, 1: array}> */
			public static array $calls = array();

			public static function request_multiple( $requests, $options = array() ) {
				self::$calls[] = array( $requests, $options );
				return ( self::$handler )( $requests, $options );
			}
		}
	}
}

namespace WpOrg\Requests\Transport {
	if ( ! class_exists( Curl::class ) ) {
		class Curl {
			public static bool $works = true;

			public static function test( $capabilities = array() ) {
				return self::$works;
			}
		}
	}
}

namespace {
	if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
		class WP_HTTP_Proxy {
			public static bool $enabled = false;

			public function is_enabled() {
				return self::$enabled;
			}

			public function send_through_proxy( $uri ) {
				return self::$enabled;
			}
		}
	}
}
