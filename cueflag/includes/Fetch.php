<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Server-side fetches of sidecar files (design §13 R3). Callers pass only URLs that came from an
 * authorized resource or from a provider's own manifest, never from a request parameter, but an
 * author who can write post content can still type any URL, and a manifest names whatever it
 * likes. So every fetch, whoever asked for it:
 *
 * - is HTTPS on port 443, to a plain host name or IPv4 address: no user info, no other port, no
 *   IPv6 literal, nothing (whitespace, backslashes, non-ASCII) that URL parsers read differently;
 * - goes only to a host whose every IPv4 address is public, and cURL is pinned to the addresses
 *   that were checked, so DNS can't change its answer between the check and the connection
 *   (rebinding), and an AAAA record can't point somewhere wp_http_validate_url() never looked.
 *   cURL ignores proxy environment variables (https_proxy, ALL_PROXY), which would skip the pin;
 * - asks for an unencoded body and refuses one that arrives with a Content-Encoding, since
 *   Requests would inflate it with no limit;
 * - follows no redirects, stops after TIMEOUT seconds, and aborts once it has read past its cap.
 *
 * `http_request_host_is_external` can't widen this, and many() always verifies certificates
 * against WordPress's bundle whatever `https_ssl_verify` says: Cueflag only ever needs public CDNs.
 */
final class Fetch {
	public const TIMEOUT   = 5;     // seconds, for each request
	public const BUDGET    = 20;    // seconds, for one many(), checks included (plus at most one TIMEOUT when sequential)
	public const MAX_URLS  = 2000;  // one many(): 30 s segments cover 16 hours
	public const MAX_HOSTS = 8;     // one many(): Mux uses two
	private const BATCH    = 32;
	private const REFUSED  = "HTTP/1.1 502 Bad Gateway\r\n\r\n"; // what an encoded response is replaced with

	/** @var null|callable(string, int): array{ok: bool, status: int, body: string, error: string} Test hook: replaces the network. */
	public static $fake = null;

	/** @var null|callable(string): (list<string>|false) Test hook: replaces DNS (gethostbynamel). */
	public static $resolver = null;

	/** @var null|callable(): float Test hook: replaces the clock, in seconds. */
	public static $clock = null;

	public static function reset(): void {
		self::$fake     = null;
		self::$resolver = null;
		self::$clock    = null;
	}

	/**
	 * One file, through wp_safe_remote_get() (which also applies WordPress's own URL checks and
	 * WP_HTTP_BLOCK_EXTERNAL), with this class's checks and address pin on top.
	 *
	 * The pin and the size abort are cURL options, set on `http_api_curl`: without the curl
	 * extension WordPress falls back to fsockopen, which doesn't fire it, and only WordPress's own
	 * checks and the Content-Encoding refusal apply. A proxy configured in WordPress (WP_PROXY_HOST)
	 * is trusted to do its own DNS, so a request sent through it isn't pinned.
	 *
	 * Errors: not_https, bad_url, dns_failed, not_public, too_large, encoded, http_<status>, or the
	 * WP_Error's code (http_request_failed, for a timeout or a refused connection).
	 *
	 * @param string $referer sent as the Referer header, for a host that asks for one; '' = none
	 * @return array{ok: bool, status: int, body: string, error: string}
	 */
	public static function get( string $url, int $max_bytes, string $referer = '' ): array {
		$host = self::host_of( $url, $error );
		if ( null === $host ) {
			return self::fail( $error );
		}
		if ( self::$fake ) {
			return ( self::$fake )( $url, $max_bytes );
		}
		$ips = self::public_ips( $host, $error );
		if ( null === $ips ) {
			return self::fail( $error );
		}
		$proxy   = new \WP_HTTP_Proxy();
		$direct  = ! ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) );
		$capped  = false;
		$encoded = false;
		$options = self::curl_options( array( self::pin( $host, $ips ) ), $max_bytes, $direct, $capped );
		$pin     = static function ( $handle, $args = null, $request_url = '' ) use ( $host, $options ): void {
			if ( self::host_is( $request_url, $host ) ) {
				self::apply( $handle, $options );
			}
		};
		$refuse  = static function ( &$raw, $request_url = '' ) use ( $host, &$encoded ): void {
			if ( self::host_is( $request_url, $host ) ) {
				self::refuse_encoded( $raw, $encoded );
			}
		};
		add_action( 'http_api_curl', $pin, 10, 3 );
		add_action( 'requests-requests.before_parse', $refuse, 10, 2 ); // Requests' raw response, before it inflates anything
		try {
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => self::TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => $max_bytes + 1, // a body this long was cut off: too large
					'headers'             => array( 'Accept' => '*/*', 'Accept-Encoding' => 'identity' ) + ( '' !== $referer ? array( 'Referer' => $referer ) : array() ),
					'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin, 10 );
			remove_action( 'requests-requests.before_parse', $refuse, 10 );
		}
		if ( $capped ) {
			return self::fail( 'too_large' );
		}
		if ( $encoded ) {
			return self::fail( 'encoded' );
		}
		if ( is_wp_error( $response ) ) {
			return self::fail( (string) $response->get_error_code() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== $status ) {
			return self::fail( 'http_' . $status, $status ); // a redirect too: none are followed
		}
		if ( strlen( $body ) > $max_bytes ) {
			return self::fail( 'too_large', $status );
		}
		return array( 'ok' => true, 'status' => 200, 'body' => $body, 'error' => '' );
	}

	/**
	 * Many small files from a provider's own hosts, such as an HLS subtitle playlist's VTT segments
	 * (166 for an 83-minute video). Every URL must pass get()'s URL checks and be on one of $hosts
	 * (at most MAX_HOSTS of them), and each host must pass wp_http_validate_url() and the
	 * public-address check once. They are fetched 32 at a time with WordPress's bundled Requests
	 * library and cURL, each handle pinned to its own host's checked addresses.
	 *
	 * `cueflag_fetch_parallel` set to false, a site without cURL, a WordPress proxy, or
	 * WP_HTTP_BLOCK_EXTERNAL fetches them one at a time through get() instead.
	 *
	 * Requests' request_multiple() polls curl_multi_exec() without curl_multi_select(), so a batch
	 * keeps one CPU core busy until it finishes: about 0.2 s for 32 segments, TIMEOUT at most.
	 *
	 * @param list<string> $urls
	 * @param list<string> $hosts exact hosts, or suffixes starting with "."
	 * @return list<string>|null the bodies, in the order of $urls; null if any fails, there are more
	 *                           than MAX_URLS or MAX_HOSTS, the total passes $max_total, or the whole
	 *                           call, checks included, takes over BUDGET
	 */
	public static function many( array $urls, array $hosts, int $max_each, int $max_total ): ?array {
		$deadline = self::now() + self::BUDGET;
		if ( count( $urls ) > self::MAX_URLS ) {
			return null;
		}
		$urls    = array_values( $urls );
		$of      = array(); // each URL's host
		$checked = array();
		foreach ( $urls as $i => $url ) {
			$host = is_string( $url ) ? self::host_of( $url ) : null;
			if ( null === $host || ! self::host_allowed( $host, $hosts ) ) {
				return null;
			}
			if ( ! isset( $checked[ $host ] ) ) {
				if ( count( $checked ) >= self::MAX_HOSTS || ! wp_http_validate_url( $url ) ) {
					return null;
				}
				$checked[ $host ] = true;
			}
			$of[ $i ] = $host;
		}
		if ( self::now() >= $deadline ) {
			return null;
		}
		if ( self::$fake || ! self::parallel() ) {
			return self::sequential( $urls, $max_each, $max_total, $deadline );
		}

		$capped  = false;
		$encoded = false;
		$options = array(); // cURL options, by host
		foreach ( array_keys( $checked ) as $host ) {
			$ips = self::public_ips( $host );
			if ( null === $ips ) {
				return null;
			}
			$options[ $host ] = self::curl_options( array( self::pin( $host, $ips ) ), $max_each, true, $capped ) + array(
				// request_multiple() ignores the `verify` option, so set what WordPress would.
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_CAINFO         => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			);
		}
		if ( self::now() >= $deadline ) {
			return null;
		}
		$refuse = static function ( &$raw ) use ( &$encoded ): void {
			self::refuse_encoded( $raw, $encoded );
		};
		$bodies = array();
		$total  = 0;
		foreach ( array_chunk( $urls, self::BATCH, true ) as $batch ) {
			$left = $deadline - self::now();
			if ( $left < 1 ) {
				return null;
			}
			$requests = array();
			foreach ( $batch as $i => $url ) {
				$opts  = $options[ $of[ $i ] ];
				$hooks = new \WpOrg\Requests\Hooks();
				$hooks->register(
					'curl.before_multi_add',
					static function ( $handle ) use ( $opts ): void {
						self::apply( $handle, $opts );
					}
				);
				// Before Requests' own parse_multiple (priority 0), which would inflate an encoded body.
				$hooks->register( 'transport.internal.parse_response', $refuse, -1 );
				$requests[ $i ] = array(
					'url'     => $url,
					'type'    => 'GET',
					'headers' => array( 'Accept' => '*/*', 'Accept-Encoding' => 'identity' ),
					'options' => array( 'hooks' => $hooks ),
				);
			}
			try {
				$responses = \WpOrg\Requests\Requests::request_multiple(
					$requests,
					array(
						'timeout'          => min( self::TIMEOUT, $left ),
						'connect_timeout'  => min( self::TIMEOUT, $left ),
						'follow_redirects' => false,
						'max_bytes'        => $max_each + 1,
						'useragent'        => 'Cueflag/' . CUEFLAG_VERSION,
						'transport'        => \WpOrg\Requests\Transport\Curl::class, // the pins are cURL options
					)
				);
			} catch ( \Throwable $e ) {
				return null;
			}
			if ( $capped || $encoded ) {
				return null;
			}
			// Responses arrive keyed by request, in the order they finished.
			foreach ( array_keys( $batch ) as $i ) {
				$r = $responses[ $i ] ?? null;
				if ( ! $r instanceof \WpOrg\Requests\Response || 200 !== $r->status_code || $r->redirects
					|| ! is_string( $r->body ) || strlen( $r->body ) > $max_each ) {
					return null;
				}
				$total += strlen( $r->body );
				if ( $total > $max_total ) {
					return null;
				}
				$bodies[] = $r->body;
			}
		}
		return $bodies;
	}

	/** @param list<string> $hosts exact hosts, or suffixes starting with "." (".mux.com" also allows "mux.com") */
	public static function host_allowed( string $host, array $hosts ): bool {
		$host = strtolower( $host );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $hosts as $allowed ) {
			$allowed = strtolower( (string) $allowed );
			$bare    = ltrim( $allowed, '.' );
			if ( '' === $bare ) {
				continue;
			}
			if ( $host === $bare || ( str_starts_with( $allowed, '.' ) && str_ends_with( $host, '.' . $bare ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function parallel(): bool {
		/**
		 * False fetches one URL at a time through wp_safe_remote_get(): ~25 times slower for a
		 * long video's captions, measured on Local (7.6 s against 0.19 s).
		 */
		if ( ! apply_filters( 'cueflag_fetch_parallel', true ) ) {
			return false;
		}
		if ( ! \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => true ) ) ) {
			return false;
		}
		// WordPress applies these in WP_Http::request(), which request_multiple() bypasses.
		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
			return false;
		}
		return ! ( new \WP_HTTP_Proxy() )->is_enabled();
	}

	/** @param list<string> $urls */
	private static function sequential( array $urls, int $max_each, int $max_total, float $deadline ): ?array {
		$bodies = array();
		$total  = 0;
		foreach ( $urls as $url ) {
			if ( self::now() >= $deadline ) {
				return null;
			}
			$r = self::get( $url, $max_each );
			if ( ! $r['ok'] ) {
				return null;
			}
			$total += strlen( $r['body'] );
			if ( $total > $max_total ) {
				return null;
			}
			$bodies[] = $r['body'];
		}
		return $bodies;
	}

	/**
	 * Whether $host (a name or an IPv4 address) resolves, and only to public IPv4 addresses, by
	 * the same rules (and through the same $resolver test hook) as a fetch. For a host Cueflag
	 * hands to someone else to fetch (Mux\TrackPolicy), where no pin can follow.
	 */
	public static function is_public_host( string $host ): bool {
		return '' !== $host && null !== self::public_ips( $host );
	}

	/** The host (lower case) of a URL this class would fetch, judged by its URL checks alone; null if it would refuse it. */
	public static function host( string $url ): ?string {
		return self::host_of( $url );
	}

	/**
	 * The lower-case host of an https URL that every parser reads the same way, or null with
	 * $error set to not_https or bad_url. The scheme may be in any case, as a browser reads it.
	 */
	private static function host_of( string $url, ?string &$error = null ): ?string {
		if ( ! preg_match( '#^https://#i', $url ) ) {
			$error = 'not_https';
			return null;
		}
		$error = 'bad_url';
		// Whitespace, control bytes, non-ASCII and backslashes are where PHP, cURL and browsers disagree.
		if ( preg_match( '/[^\x21-\x7E]|\\\\/', $url ) ) {
			return null;
		}
		// The authority is a bare host, with :443 at most: no "user@", no other port, no "[::1]".
		if ( ! preg_match( '#^https://([a-z0-9.-]{1,253})(?::443)?(?=[/?\#]|$)#i', $url, $m ) ) {
			return null;
		}
		$host = strtolower( $m[1] );
		if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host )
			|| strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
			return null;
		}
		$error = '';
		return $host;
	}

	/** Whether a URL handed to a hook is on $host (lower case), whatever case it's written in. */
	private static function host_is( mixed $url, string $host ): bool {
		return is_string( $url ) && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $host;
	}

	/**
	 * The host's IPv4 addresses, if there are any and all of them are public. Null with $error set
	 * to dns_failed or not_public otherwise. Decimal, octal and hex forms ("2130706433",
	 * "0177.0.0.1", "0x7f000001", "127.1") resolve to what they mean, so they're checked too.
	 *
	 * @return list<string>|null
	 */
	private static function public_ips( string $host, ?string &$error = null ): ?array {
		$ips = self::$resolver ? ( self::$resolver )( $host ) : gethostbynamel( $host );
		if ( ! is_array( $ips ) || ! $ips ) {
			$error = 'dns_failed';
			return null;
		}
		$ips = array_values( array_unique( array_map( 'strval', $ips ) ) );
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ipv4( $ip ) ) {
				$error = 'not_public';
				return null;
			}
		}
		return $ips;
	}

	/** Globally routable unicast IPv4: the ranges wp_http_validate_url() refuses, and RFC 6890's. */
	private static function is_public_ipv4( string $ip ): bool {
		$flags = FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
			return false;
		}
		$p = array_map( 'intval', explode( '.', $ip ) );
		return $p[0] < 224                                        // not multicast (224/4), which GLOBAL_RANGE allows
			&& ! ( 192 === $p[0] && 88 === $p[1] && 99 === $p[2] ); // nor the 6to4 relay (192.88.99/24)
	}

	/** @param list<string> $ips */
	private static function pin( string $host, array $ips ): string {
		return $host . ':443:' . implode( ',', $ips );
	}

	/**
	 * HTTPS only, no redirects, no proxy from the environment (when $direct), connect only to the
	 * pinned addresses, no transfer encoding, and abort (rather than read on and discard, as
	 * Requests' max_bytes does) once the transfer passes the cap. Without content decoding the
	 * bytes counted are the bytes kept.
	 *
	 * @param list<string> $pins "host:443:ip1,ip2"
	 * @return array<int, mixed>
	 */
	private static function curl_options( array $pins, int $max_bytes, bool $direct, bool &$capped ): array {
		$options = array(
			CURLOPT_RESOLVE               => $pins,
			CURLOPT_FOLLOWLOCATION        => false,
			CURLOPT_ENCODING              => 'identity',
			CURLOPT_HTTP_CONTENT_DECODING => false,
			CURLOPT_NOPROGRESS            => false,
			CURLOPT_XFERINFOFUNCTION      => static function ( $h, $down_total, $down_now ) use ( $max_bytes, &$capped ): int {
				if ( $down_total > $max_bytes || $down_now > $max_bytes ) {
					$capped = true;
					return 1; // non-zero aborts the transfer
				}
				return 0;
			},
		);
		if ( defined( 'CURLOPT_PROTOCOLS_STR' ) ) { // PHP 8.3+, cURL 7.85+
			$options[ CURLOPT_PROTOCOLS_STR ]       = 'https';
			$options[ CURLOPT_REDIR_PROTOCOLS_STR ] = 'https';
		} else {
			$options[ CURLOPT_PROTOCOLS ]       = CURLPROTO_HTTPS;
			$options[ CURLOPT_REDIR_PROTOCOLS ] = CURLPROTO_HTTPS;
		}
		if ( $direct ) {
			$options[ CURLOPT_PROXY ] = ''; // "" overrides https_proxy, HTTPS_PROXY and ALL_PROXY
		}
		return $options;
	}

	/**
	 * Sets the options, or, if cURL refuses one, blanks the URL so the request fails before it
	 * connects anywhere unpinned.
	 *
	 * @param \CurlHandle $handle
	 */
	private static function apply( $handle, array $options ): void {
		// The handle is WordPress's own (its HTTP API's cURL hook): only cURL can pin the address it connects to.
		if ( ! curl_setopt_array( $handle, $options ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
			curl_setopt( $handle, CURLOPT_URL, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		}
	}

	/**
	 * Requests inflates any body that comes with a Content-Encoding header (identity included),
	 * with no size limit: a small gzip body can become a huge one. Replace such a raw response,
	 * before Requests parses it, with a bodiless 502.
	 */
	private static function refuse_encoded( mixed &$raw, bool &$encoded ): void {
		if ( ! is_string( $raw ) ) {
			return;
		}
		$end  = strpos( $raw, "\r\n\r\n" );
		$head = false === $end ? $raw : substr( $raw, 0, $end );
		if ( preg_match( '/^content-encoding[ \t]*:/im', str_replace( "\r", "\n", $head ) ) ) {
			$encoded = true;
			$raw     = self::REFUSED;
		}
	}

	private static function now(): float {
		return self::$clock ? (float) ( self::$clock )() : microtime( true );
	}

	private static function fail( string $error, int $status = 0 ): array {
		return array( 'ok' => false, 'status' => $status, 'body' => '', 'error' => $error );
	}
}
