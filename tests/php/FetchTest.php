<?php
namespace Cueflag\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Fetch;
use PHPUnit\Framework\Attributes\DataProvider;
use WpOrg\Requests\Hooks;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;
use WpOrg\Requests\Transport\Curl;

final class FetchTest extends TestCase {
	/** @var list<string> hosts the resolver was asked about */
	private array $lookups = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		// No real DNS in tests: every host is one public address unless a test says otherwise.
		$this->lookups   = array();
		Fetch::$resolver = function ( string $host ) {
			$this->lookups[] = $host;
			return array( '93.184.215.14' );
		};
		Requests::$handler = null;
		Requests::$calls   = array();
		Curl::$works       = true;
		\WP_HTTP_Proxy::$enabled = false;
	}

	private static function ok( string $body ): array {
		return array( 'response' => array( 'code' => 200 ), 'body' => $body );
	}

	private static function response( int $status, string $body, int $redirects = 0 ): Response {
		$r              = new Response();
		$r->status_code = $status;
		$r->body        = $body;
		$r->redirects   = $redirects;
		return $r;
	}

	/** A request_multiple() stand-in that answers each request from $answer( $url ), in reverse order. */
	private static function multi( callable $answer ): callable {
		return static function ( array $requests ) use ( $answer ): array {
			$responses = array();
			foreach ( array_reverse( array_keys( $requests ), true ) as $id ) { // completion order isn't request order
				$responses[ $id ] = $answer( $requests[ $id ]['url'] );
			}
			return $responses;
		};
	}

	/**
	 * A request_multiple() stand-in that answers with raw HTTP from $raw( $url ) and runs the
	 * request's `transport.internal.parse_response` hooks over it, with a parse_multiple()
	 * stand-in at priority 0 that inflates any body with a Content-Encoding, as Requests does.
	 */
	private static function multi_raw( callable $raw ): callable {
		return static function ( array $requests ) use ( $raw ): array {
			$responses = array();
			foreach ( $requests as $id => $request ) {
				$hooks = $request['options']['hooks'];
				$hooks->register(
					'transport.internal.parse_response',
					static function ( &$response ) {
						[ $head, $body ] = explode( "\r\n\r\n", $response, 2 ) + array( '', '' );
						preg_match( '#^HTTP/1\.1 (\d+)#', $head, $m );
						if ( preg_match( '/^content-encoding:/im', $head ) ) {
							$body = (string) gzdecode( $body );
						}
						$response = self::response( (int) $m[1], $body );
					},
					0
				);
				$responses[ $id ] = $raw( $request['url'] );
				$hooks->dispatch( 'transport.internal.parse_response', array( &$responses[ $id ], $request ) );
			}
			return $responses;
		};
	}

	/** Fetch's cURL options for these pins, and the flag its size abort sets. */
	private static function curl_options( array $pins, int $max_bytes, bool $direct, bool &$capped ): array {
		$method = new \ReflectionMethod( Fetch::class, 'curl_options' );
		return $method->invokeArgs( null, array( $pins, $max_bytes, $direct, &$capped ) );
	}

	/** The cURL options a hook closure applies (the variable it closes over). */
	private static function options_of( callable $closure ): array {
		return ( new \ReflectionFunction( \Closure::fromCallable( $closure ) ) )->getStaticVariables()['options']
			?? ( new \ReflectionFunction( \Closure::fromCallable( $closure ) ) )->getStaticVariables()['opts'];
	}

	// get()

	public function test_https_only(): void {
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->assertSame( 'not_https', Fetch::get( 'http://example.com/a.vtt', 100 )['error'] );
		$this->assertSame( 'not_https', Fetch::get( 'file:///etc/passwd', 100 )['error'] );
		$this->assertSame( 'not_https', Fetch::get( '//example.com/a.vtt', 100 )['error'] );
		$this->assertSame( 'not_https', Fetch::get( ' https://example.com/a.vtt', 100 )['error'] );
	}

	public static function bad_urls(): array {
		return array(
			'userinfo'               => array( 'https://user:pw@example.com/a.vtt' ),
			'userinfo hiding a host' => array( 'https://stream.mux.com@evil.net/a.vtt' ),
			'backslash trick'        => array( 'https://evil.net\\@stream.mux.com/a.vtt' ),
			'another port'           => array( 'https://example.com:8443/a.vtt' ),
			'port 4430'              => array( 'https://example.com:4430/a.vtt' ),
			'IPv6 literal'           => array( 'https://[::1]/a.vtt' ),
			'no host'                => array( 'https:///a.vtt' ),
			'empty label'            => array( 'https://a..example.com/a.vtt' ),
			'trailing dot'           => array( 'https://example.com./a.vtt' ),
			'whitespace'             => array( "https://example.com/a b.vtt" ),
			'newline'                => array( "https://example.com/a.vtt\r\nHost: evil" ),
			'non-ASCII host'         => array( 'https://exämple.com/a.vtt' ),
			'NUL'                    => array( "https://example.com\0.evil.net/" ),
		);
	}

	#[DataProvider( 'bad_urls' )]
	public function test_refuses_urls_parsers_disagree_on( string $url ): void {
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->assertSame( 'bad_url', Fetch::get( $url, 100 )['error'] );
		$this->assertSame( array(), $this->lookups );
	}

	public function test_passes_timeout_cap_and_no_redirects(): void {
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function ( $url, $args ) {
			$this->assertSame( 'https://Example.com:443/a.vtt?x=1', $url );
			$this->assertSame( 5, $args['timeout'] );
			$this->assertSame( 0, $args['redirection'] );
			$this->assertSame( 101, $args['limit_response_size'] ); // one byte over the cap
			$this->assertSame( 'identity', $args['headers']['Accept-Encoding'] );
			return self::ok( 'WEBVTT' );
		} );
		$r = Fetch::get( 'https://Example.com:443/a.vtt?x=1', 100 );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'WEBVTT', $r['body'] );
		$this->assertSame( array( 'example.com' ), $this->lookups );
	}

	public function test_too_large_non_200_redirects_and_errors(): void {
		Functions\when( 'wp_safe_remote_get' )->alias( static fn( $url ) => match ( true ) {
			str_contains( $url, 'big' )   => self::ok( str_repeat( 'x', 101 ) ),
			str_contains( $url, 'gone' )  => array( 'response' => array( 'code' => 404 ), 'body' => 'nope' ),
			str_contains( $url, 'moved' ) => array( 'response' => array( 'code' => 302 ), 'body' => '' ),
			default                       => new \WP_Error( 'http_request_failed', 'timeout' ),
		} );
		$this->assertSame( 'too_large', Fetch::get( 'https://e.com/big', 100 )['error'] );
		$this->assertSame( 'http_404', Fetch::get( 'https://e.com/gone', 100 )['error'] );
		$this->assertSame( 'http_302', Fetch::get( 'https://e.com/moved', 100 )['error'] );
		$this->assertSame( 'http_request_failed', Fetch::get( 'https://e.com/slow', 100 )['error'] );
		$this->assertSame( '', Fetch::get( 'https://e.com/slow', 100 )['body'] );
	}

	public static function addresses(): array {
		return array(
			'loopback'          => array( array( '127.0.0.1' ), 'not_public' ),
			'private 10/8'      => array( array( '10.1.2.3' ), 'not_public' ),
			'private 172.16/12' => array( array( '172.20.0.1' ), 'not_public' ),
			'private 192.168'   => array( array( '192.168.1.10' ), 'not_public' ),
			'cloud metadata'    => array( array( '169.254.169.254' ), 'not_public' ),
			'this network'      => array( array( '0.0.0.0' ), 'not_public' ),
			'CGNAT'             => array( array( '100.64.0.1' ), 'not_public' ),
			'TEST-NET'          => array( array( '192.0.2.1' ), 'not_public' ),
			'benchmarking'      => array( array( '198.18.0.1' ), 'not_public' ),
			'multicast'         => array( array( '224.0.0.1' ), 'not_public' ),
			'6to4 relay'        => array( array( '192.88.99.1' ), 'not_public' ),
			'broadcast'         => array( array( '255.255.255.255' ), 'not_public' ),
			'one bad of two'    => array( array( '8.8.8.8', '10.0.0.1' ), 'not_public' ),
			'not an address'    => array( array( 'example.com' ), 'not_public' ),
			'no answer'         => array( false, 'dns_failed' ),
			'empty answer'      => array( array(), 'dns_failed' ),
		);
	}

	#[DataProvider( 'addresses' )]
	public function test_refuses_hosts_that_resolve_inward( array|false $ips, string $error ): void {
		Fetch::$resolver = static fn() => $ips;
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->assertSame( $error, Fetch::get( 'https://rebind.example.net/a.vtt', 100 )['error'] );
	}

	#[DataProvider( 'addresses' )]
	public function test_is_public_host_applies_the_same_address_rules( array|false $ips, string $error ): void {
		Fetch::$resolver = static fn() => $ips;
		$this->assertFalse( Fetch::is_public_host( 'rebind.example.net' ), $error );
	}

	public function test_is_public_host_passes_public_addresses_only(): void {
		Fetch::$resolver = static fn( $host ) => 'cdn.example.com' === $host ? array( '93.184.215.14', '151.101.1.1' ) : false;
		$this->assertTrue( Fetch::is_public_host( 'cdn.example.com' ) );
		$this->assertFalse( Fetch::is_public_host( 'other.example.com' ) );
		$this->assertFalse( Fetch::is_public_host( '' ) );
	}

	public function test_pins_the_checked_address_for_the_request_only(): void {
		$pin = null;
		Actions\expectAdded( 'http_api_curl' )->once()->whenHappen( static function ( $callback ) use ( &$pin ) {
			$pin = $callback;
		} );
		Actions\expectRemoved( 'http_api_curl' )->once();
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$pin ) {
			$this->assertIsCallable( $pin );
			$handle = curl_init();
			$pin( $handle, array(), 'https://example.com/a.vtt' );
			// HTTPS is now the only protocol the handle may use, so a file:// URL can't be read.
			curl_setopt( $handle, CURLOPT_URL, 'file:///etc/hosts' );
			curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
			$this->assertFalse( curl_exec( $handle ) );
			$this->assertSame( CURLE_UNSUPPORTED_PROTOCOL, curl_errno( $handle ) );
			// Another request made while this one runs (say, from a filter) is left alone.
			$other = curl_init( 'file:///etc/hosts' );
			$pin( $other, array(), 'https://other.example.org/' );
			curl_setopt( $other, CURLOPT_RETURNTRANSFER, true );
			$this->assertNotFalse( curl_exec( $other ) );
			return self::ok( 'WEBVTT' );
		} );
		$this->assertTrue( Fetch::get( 'https://example.com/a.vtt', 100 )['ok'] );
	}

	public function test_the_fake_replaces_the_network(): void {
		Fetch::$resolver = static fn() => false;
		Fetch::$fake     = static fn( $url, $max ) => array( 'ok' => true, 'status' => 200, 'body' => "$url $max", 'error' => '' );
		$this->assertSame( 'https://e.com/a 100', Fetch::get( 'https://e.com/a', 100 )['body'] );
		$this->assertSame( 'not_https', Fetch::get( 'http://e.com/a', 100 )['error'] ); // the URL checks still apply
	}

	// host_allowed()

	public function test_host_suffixes(): void {
		$this->assertTrue( Fetch::host_allowed( 'stream.mux.com', array( 'stream.mux.com' ) ) );
		$this->assertTrue( Fetch::host_allowed( 'chunk-x.fastly.mux.com', array( '.mux.com' ) ) );
		$this->assertTrue( Fetch::host_allowed( 'mux.com', array( '.mux.com' ) ) );
		$this->assertTrue( Fetch::host_allowed( 'Stream.MUX.com', array( 'stream.mux.com' ) ) );
		$this->assertFalse( Fetch::host_allowed( 'evilmux.com', array( '.mux.com' ) ) );
		$this->assertFalse( Fetch::host_allowed( 'mux.com.evil.net', array( '.mux.com' ) ) );
		$this->assertFalse( Fetch::host_allowed( 'a.stream.mux.com', array( 'stream.mux.com' ) ) );
		$this->assertFalse( Fetch::host_allowed( '', array( '.', '' ) ) );
		$this->assertFalse( Fetch::host_allowed( 'anything.com', array( '.', '' ) ) );
	}

	// many()

	public function test_many_checks_every_url_and_each_host_once(): void {
		Functions\expect( 'wp_http_validate_url' )->once()->andReturnFirstArg();
		Fetch::$fake = static fn( $url ) => array( 'ok' => true, 'status' => 200, 'body' => basename( parse_url( $url, PHP_URL_PATH ) ), 'error' => '' );
		$urls = array( 'https://a.mux.com/0.vtt', 'https://a.mux.com/1.vtt' );
		$this->assertSame( array( '0.vtt', '1.vtt' ), Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_refuses_a_foreign_host_or_plain_http(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => 'x', 'error' => '' );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0.vtt', 'https://evil.net/1.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertNull( Fetch::many( array( 'http://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com@evil.net/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0.vtt', 42 ), array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_refuses_a_host_wordpress_refuses(): void {
		Functions\when( 'wp_http_validate_url' )->justReturn( false );
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => 'x', 'error' => '' );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_refuses_too_many_urls(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => '', 'error' => '' );
		$urls = array_map( static fn( $i ) => "https://a.mux.com/$i.vtt", range( 1, Fetch::MAX_URLS ) );
		$this->assertCount( Fetch::MAX_URLS, Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
		$urls[] = 'https://a.mux.com/one-more.vtt';
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_of_nothing_is_nothing(): void {
		$this->assertSame( array(), Fetch::many( array(), array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_enforces_the_total(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => str_repeat( 'x', 60 ), 'error' => '' );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0', 'https://a.mux.com/1' ), array( '.mux.com' ), 100, 100 ) );
	}

	public function test_many_in_parallel_keeps_order_and_locks_the_requests_down(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\expect( 'wp_safe_remote_get' )->never();
		Requests::$handler = self::multi( static fn( $url ) => self::response( 200, basename( $url ) ) );
		$urls = array_map( static fn( $i ) => 'https://' . ( $i % 2 ? 'a' : 'b' ) . ".mux.com/$i.vtt", range( 0, 39 ) );

		$bodies = Fetch::many( $urls, array( '.mux.com' ), 100, 10000 );

		$this->assertSame( array_map( static fn( $i ) => "$i.vtt", range( 0, 39 ) ), $bodies );
		$this->assertSame( array( 'b.mux.com', 'a.mux.com' ), $this->lookups ); // once per host
		$this->assertCount( 2, Requests::$calls );                              // batches of 32
		[ $requests, $options ] = Requests::$calls[0];
		$this->assertCount( 32, $requests );
		$this->assertFalse( $options['follow_redirects'] );
		$this->assertSame( 101, $options['max_bytes'] );
		$this->assertSame( Curl::class, $options['transport'] ); // never a transport that ignores the pins
		$this->assertEquals( 5, $options['timeout'] );
		$this->assertStringStartsWith( 'Cueflag/', $options['useragent'] );
		$this->assertSame( 'https://b.mux.com/0.vtt', $requests[0]['url'] );
		$hooks = $requests[0]['options']['hooks'];
		$this->assertInstanceOf( Hooks::class, $hooks );
		$this->assertNotSame( $hooks, $requests[1]['options']['hooks'] );
		// The hook locks each handle to HTTPS (and pins the checked addresses) before it's added.
		$handle = curl_init();
		$hooks->dispatch( 'curl.before_multi_add', array( &$handle ) );
		curl_setopt( $handle, CURLOPT_URL, 'file:///etc/hosts' );
		curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
		$this->assertFalse( curl_exec( $handle ) );
		$this->assertSame( CURLE_UNSUPPORTED_PROTOCOL, curl_errno( $handle ) );
	}

	public static function bad_responses(): array {
		return array(
			'not 200'       => array( static fn() => self::response( 404, 'nope' ) ),
			'a redirect'    => array( static fn() => self::response( 302, '' ) ),
			'redirected'    => array( static fn() => self::response( 200, 'x', 1 ) ),
			'too large'     => array( static fn() => self::response( 200, str_repeat( 'x', 101 ) ) ),
			'an exception'  => array( static fn() => new \WpOrg\Requests\Exception( 'cURL error 28' ) ),
			'no status'     => array( static fn() => new Response() ),
			'not a reply'   => array( static fn() => 'HTTP/1.1 200 OK' ),
		);
	}

	#[DataProvider( 'bad_responses' )]
	public function test_many_in_parallel_fails_closed( callable $bad ): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Requests::$handler = self::multi( static fn( $url ) => str_ends_with( $url, '/1.vtt' ) ? $bad() : self::response( 200, 'ok' ) );
		$urls = array( 'https://a.mux.com/0.vtt', 'https://a.mux.com/1.vtt', 'https://a.mux.com/2.vtt' );
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 10000 ) );
	}

	public function test_many_in_parallel_fails_closed_on_a_missing_reply_or_a_throw(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		$urls = array( 'https://a.mux.com/0.vtt', 'https://a.mux.com/1.vtt' );
		Requests::$handler = static fn() => array( 0 => self::response( 200, 'ok' ) );
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 10000 ) );
		Requests::$handler = static fn() => throw new \WpOrg\Requests\Exception( 'notransport' );
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 10000 ) );
	}

	public function test_many_in_parallel_enforces_the_total(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Requests::$handler = self::multi( static fn() => self::response( 200, str_repeat( 'x', 60 ) ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0', 'https://a.mux.com/1' ), array( '.mux.com' ), 100, 100 ) );
		$this->assertCount( 2, Fetch::many( array( 'https://a.mux.com/0', 'https://a.mux.com/1' ), array( '.mux.com' ), 100, 120 ) );
	}

	public function test_many_in_parallel_refuses_a_host_that_resolves_inward(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$resolver   = static fn( $host ) => 'b.mux.com' === $host ? array( '127.0.0.1' ) : array( '93.184.215.14' );
		Requests::$handler = self::multi( static fn() => self::response( 200, 'ok' ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0', 'https://b.mux.com/1' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertSame( array(), Requests::$calls );
	}

	public function test_many_stops_at_the_time_budget(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		$now          = 1000.0;
		Fetch::$clock = static function () use ( &$now ) {
			return $now;
		};
		$answer            = self::multi( static fn() => self::response( 200, 'ok' ) );
		Requests::$handler = static function ( $requests, $options ) use ( &$now, $answer ) {
			$now += Fetch::BUDGET - 0.5; // a slow first batch leaves half a second
			return $answer( $requests, $options );
		};
		$urls = array_map( static fn( $i ) => "https://a.mux.com/$i.vtt", range( 0, 39 ) );
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 10000 ) );
		$this->assertCount( 1, Requests::$calls );
	}

	public function test_many_falls_back_to_one_at_a_time_when_parallel_is_off(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Filters\expectApplied( 'cueflag_fetch_parallel' )->once()->with( true )->andReturn( false );
		Functions\expect( 'wp_safe_remote_get' )->twice()->andReturnUsing( static fn( $url ) => self::ok( basename( $url ) ) );
		$this->assertSame( array( '0.vtt', '1.vtt' ), Fetch::many( array( 'https://a.mux.com/0.vtt', 'https://a.mux.com/1.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertSame( array(), Requests::$calls );
	}

	public function test_many_falls_back_without_curl_or_behind_a_proxy(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\when( 'wp_safe_remote_get' )->alias( static fn( $url ) => self::ok( basename( $url ) ) );
		Curl::$works = false;
		$this->assertSame( array( '0.vtt' ), Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		Curl::$works             = true;
		\WP_HTTP_Proxy::$enabled = true;
		$this->assertSame( array( '0.vtt' ), Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertSame( array(), Requests::$calls );
	}

	public function test_one_at_a_time_fails_closed_and_keeps_to_the_total(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Filters\expectApplied( 'cueflag_fetch_parallel' )->andReturn( false );
		Functions\when( 'wp_safe_remote_get' )->alias( static fn( $url ) => str_contains( $url, 'gone' ) ? array( 'response' => array( 'code' => 404 ), 'body' => '' ) : self::ok( str_repeat( 'x', 60 ) ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0', 'https://a.mux.com/gone' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0', 'https://a.mux.com/1' ), array( '.mux.com' ), 100, 100 ) );
	}
	// The hardening review's additions.

	public function test_curl_options_lock_the_handle_down(): void {
		$capped = false;
		$o      = self::curl_options( array( 'a.mux.com:443:93.184.215.14,93.184.215.15' ), 100, true, $capped );
		$this->assertSame( array( 'a.mux.com:443:93.184.215.14,93.184.215.15' ), $o[ CURLOPT_RESOLVE ] );
		$this->assertFalse( $o[ CURLOPT_FOLLOWLOCATION ] );
		$this->assertSame( 'identity', $o[ CURLOPT_ENCODING ] );        // ask for no compression
		$this->assertFalse( $o[ CURLOPT_HTTP_CONTENT_DECODING ] );      // and never inflate one
		$this->assertSame( '', $o[ CURLOPT_PROXY ] );                   // no https_proxy / ALL_PROXY from the environment
		$this->assertFalse( $o[ CURLOPT_NOPROGRESS ] );
		if ( defined( 'CURLOPT_PROTOCOLS_STR' ) ) {
			$this->assertSame( 'https', $o[ CURLOPT_PROTOCOLS_STR ] );
			$this->assertSame( 'https', $o[ CURLOPT_REDIR_PROTOCOLS_STR ] );
		} else { // cURL before 7.85, as on Ubuntu 22.04
			$this->assertSame( CURLPROTO_HTTPS, $o[ CURLOPT_PROTOCOLS ] );
			$this->assertSame( CURLPROTO_HTTPS, $o[ CURLOPT_REDIR_PROTOCOLS ] );
		}
		$this->assertArrayNotHasKey( CURLOPT_PROXY, self::curl_options( array(), 100, false, $capped ) ); // a WordPress proxy is left alone
	}

	public function test_the_size_abort_stops_one_byte_past_the_cap(): void {
		$capped = false;
		$abort  = self::curl_options( array(), 100, true, $capped )[ CURLOPT_XFERINFOFUNCTION ];
		$this->assertSame( 0, $abort( null, 0, 100 ) );
		$this->assertFalse( $capped );
		$this->assertSame( 1, $abort( null, 0, 101 ) );
		$this->assertTrue( $capped );
		$capped = false;
		$this->assertSame( 1, $abort( null, 5000, 0 ) ); // a Content-Length over the cap: stop before reading
		$this->assertTrue( $capped );
	}

	public function test_get_pins_every_checked_address(): void {
		Fetch::$resolver = static fn() => array( '93.184.215.14', '93.184.215.15', '93.184.215.14' );
		$pin             = null;
		Actions\expectAdded( 'http_api_curl' )->whenHappen( static function ( $callback ) use ( &$pin ) {
			$pin = $callback;
		} );
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$pin ) {
			$this->assertSame( array( 'example.com:443:93.184.215.14,93.184.215.15' ), self::options_of( $pin )[ CURLOPT_RESOLVE ] );
			$this->assertSame( '', self::options_of( $pin )[ CURLOPT_PROXY ] );
			return self::ok( 'WEBVTT' );
		} );
		$this->assertTrue( Fetch::get( 'https://example.com/a.vtt', 100 )['ok'] );
	}

	public function test_get_through_a_wordpress_proxy_keeps_it(): void {
		\WP_HTTP_Proxy::$enabled = true;
		$pin                     = null;
		Actions\expectAdded( 'http_api_curl' )->whenHappen( static function ( $callback ) use ( &$pin ) {
			$pin = $callback;
		} );
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$pin ) {
			$this->assertArrayNotHasKey( CURLOPT_PROXY, self::options_of( $pin ) );
			return self::ok( 'WEBVTT' );
		} );
		$this->assertTrue( Fetch::get( 'https://example.com/a.vtt', 100 )['ok'] );
	}

	public function test_get_pin_matches_an_upper_case_host(): void {
		$pin = null;
		Actions\expectAdded( 'http_api_curl' )->whenHappen( static function ( $callback ) use ( &$pin ) {
			$pin = $callback;
		} );
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$pin ) {
			$handle = curl_init();
			$pin( $handle, array(), 'https://EXAMPLE.COM/a.vtt' );
			curl_setopt( $handle, CURLOPT_URL, 'file:///etc/hosts' );
			curl_setopt( $handle, CURLOPT_RETURNTRANSFER, true );
			$this->assertFalse( curl_exec( $handle ) );
			$this->assertSame( CURLE_UNSUPPORTED_PROTOCOL, curl_errno( $handle ) );
			return self::ok( 'WEBVTT' );
		} );
		$this->assertTrue( Fetch::get( 'HTTPS://Example.COM/a.vtt', 100 )['ok'] );
		$this->assertSame( array( 'example.com' ), $this->lookups );
	}

	public function test_get_reports_the_size_abort(): void {
		$pin = null;
		Actions\expectAdded( 'http_api_curl' )->whenHappen( static function ( $callback ) use ( &$pin ) {
			$pin = $callback;
		} );
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( static function () use ( &$pin ) {
			self::options_of( $pin )[ CURLOPT_XFERINFOFUNCTION ]( null, 0, 101 ); // cURL aborts…
			return new \WP_Error( 'http_request_failed', 'cURL error 42: Callback aborted' ); // …and WordPress reports it
		} );
		$this->assertSame( 'too_large', Fetch::get( 'https://example.com/a.vtt', 100 )['error'] );
	}

	public static function encoded_heads(): array {
		return array(
			'gzip'                => array( "HTTP/1.1 200 OK\r\nContent-Type: text/vtt\r\nContent-Encoding: gzip\r\n\r\n" ),
			'identity'            => array( "HTTP/1.1 200 OK\r\ncontent-encoding: identity\r\n\r\n" ),
			'odd case and spaces' => array( "HTTP/1.1 200 OK\r\nCONTENT-ENCODING : deflate\r\n\r\n" ),
			'bare newlines'       => array( "HTTP/1.1 200 OK\nContent-Encoding: gzip\n\r\n\r\n" ),
		);
	}

	#[DataProvider( 'encoded_heads' )]
	public function test_get_refuses_an_encoded_body_before_requests_inflates_it( string $head ): void {
		$refuse = null;
		Actions\expectAdded( 'requests-requests.before_parse' )->once()->whenHappen( static function ( $callback, $priority, $args ) use ( &$refuse ) {
			$refuse = $callback;
			self::assertGreaterThanOrEqual( 2, $args );
		} );
		Actions\expectRemoved( 'requests-requests.before_parse' )->once();
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$refuse, $head ) {
			$raw = $head . gzencode( str_repeat( 'x', 1000000 ) ); // 1 MB in under 2 KB
			$refuse( $raw, 'https://example.com/a.vtt' );
			$this->assertSame( "HTTP/1.1 502 Bad Gateway\r\n\r\n", $raw ); // nothing left to inflate
			return array( 'response' => array( 'code' => 502 ), 'body' => '' );
		} );
		$this->assertSame( 'encoded', Fetch::get( 'https://example.com/a.vtt', 100 )['error'] );
	}

	public function test_get_leaves_a_plain_body_and_other_requests_alone(): void {
		$refuse = null;
		Actions\expectAdded( 'requests-requests.before_parse' )->whenHappen( static function ( $callback ) use ( &$refuse ) {
			$refuse = $callback;
		} );
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( function () use ( &$refuse ) {
			$plain = "HTTP/1.1 200 OK\r\nContent-Type: text/vtt\r\n\r\nWEBVTT\nContent-Encoding: gzip";
			$copy  = $plain;
			$refuse( $copy, 'https://example.com/a.vtt' );
			$this->assertSame( $plain, $copy ); // a header-like line in the body is just body
			$other = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\n\r\n";
			$copy  = $other;
			$refuse( $copy, 'https://other.example.org/' );
			$this->assertSame( $other, $copy );
			return self::ok( 'WEBVTT' );
		} );
		$this->assertTrue( Fetch::get( 'https://example.com/a.vtt', 100 )['ok'] );
	}

	public static function numeric_hosts(): array {
		return array( array( '2130706433' ), array( '0177.0.0.1' ), array( '0x7f000001' ), array( '127.1' ), array( '0x7f.1' ) );
	}

	#[DataProvider( 'numeric_hosts' )]
	public function test_numeric_loopback_spellings_are_refused_with_the_real_resolver( string $host ): void {
		Fetch::$resolver = null; // gethostbynamel() reads these without asking DNS
		Functions\expect( 'wp_safe_remote_get' )->never();
		// Linux's gethostbynamel() doesn't read the hexadecimal ones at all: refused either way.
		$this->assertContains( Fetch::get( "https://$host/a.vtt", 100 )['error'], str_starts_with( $host, '0x' ) ? array( 'not_public', 'dns_failed' ) : array( 'not_public' ) );
	}

	public function test_many_gives_each_handle_its_own_hosts_pin_and_verifies_certificates(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$resolver   = static fn( $host ) => 'a.mux.com' === $host ? array( '93.184.215.14', '93.184.215.15' ) : array( '151.101.1.1' );
		Requests::$handler = self::multi( static fn( $url ) => self::response( 200, 'ok' ) );
		$this->assertCount( 2, Fetch::many( array( 'https://a.mux.com/0.vtt', 'https://b.mux.com/1.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		[ $requests ] = Requests::$calls[0];
		$a = self::options_of( $requests[0]['options']['hooks']->callbacks( 'curl.before_multi_add' )[0] );
		$b = self::options_of( $requests[1]['options']['hooks']->callbacks( 'curl.before_multi_add' )[0] );
		$this->assertSame( array( 'a.mux.com:443:93.184.215.14,93.184.215.15' ), $a[ CURLOPT_RESOLVE ] );
		$this->assertSame( array( 'b.mux.com:443:151.101.1.1' ), $b[ CURLOPT_RESOLVE ] );
		$this->assertTrue( $a[ CURLOPT_SSL_VERIFYPEER ] );
		$this->assertSame( 2, $a[ CURLOPT_SSL_VERIFYHOST ] );
		$this->assertSame( ABSPATH . WPINC . '/certificates/ca-bundle.crt', $a[ CURLOPT_CAINFO ] );
		$this->assertSame( '', $a[ CURLOPT_PROXY ] );
		$this->assertFalse( $a[ CURLOPT_HTTP_CONTENT_DECODING ] );
		$this->assertSame( 'identity', $requests[0]['headers']['Accept-Encoding'] );
	}

	public function test_many_refuses_an_encoded_body_before_requests_inflates_it(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		$urls              = array( 'https://a.mux.com/0.vtt', 'https://a.mux.com/1.vtt' );
		Requests::$handler = self::multi_raw( static fn( $url ) => "HTTP/1.1 200 OK\r\n\r\nWEBVTT" );
		$this->assertSame( array( 'WEBVTT', 'WEBVTT' ), Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
		Requests::$handler = self::multi_raw(
			static fn( $url ) => str_ends_with( $url, '/1.vtt' )
				? "HTTP/1.1 200 OK\r\nContent-Encoding: identity\r\n\r\n" . gzencode( str_repeat( 'x', 1000000 ) )
				: "HTTP/1.1 200 OK\r\n\r\nWEBVTT"
		);
		// Caps big enough to hold the inflated body: only the refusal stops it.
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 2000000, 4000000 ) );
	}

	public function test_many_reports_the_size_abort(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		$answer            = self::multi( static fn() => self::response( 200, 'ok' ) );
		Requests::$handler = static function ( $requests, $options ) use ( $answer ) {
			$add = $requests[0]['options']['hooks']->callbacks( 'curl.before_multi_add' )[0];
			self::options_of( $add )[ CURLOPT_XFERINFOFUNCTION ]( null, 0, 101 );
			return $answer( $requests, $options ); // Requests would hand back a CurlException; be lenient
		};
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_refuses_too_many_hosts(): void {
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => 'x', 'error' => '' );
		$urls        = array_map( static fn( $i ) => "https://h$i.mux.com/0.vtt", range( 1, Fetch::MAX_HOSTS ) );
		$this->assertCount( Fetch::MAX_HOSTS, Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
		$urls[] = 'https://one-more.mux.com/0.vtt';
		$this->assertNull( Fetch::many( $urls, array( '.mux.com' ), 100, 1000 ) );
	}

	public function test_many_counts_its_checks_against_the_budget(): void {
		$now          = 1000.0;
		Fetch::$clock = static function () use ( &$now ) {
			return $now;
		};
		Functions\when( 'wp_http_validate_url' )->alias( static function ( $url ) use ( &$now ) {
			$now += Fetch::BUDGET; // a resolver that hangs
			return $url;
		} );
		Requests::$handler = self::multi( static fn() => self::response( 200, 'ok' ) );
		$this->assertNull( Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertSame( array(), $this->lookups );
		$this->assertSame( array(), Requests::$calls );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_many_falls_back_under_wp_http_block_external(): void {
		define( 'WP_HTTP_BLOCK_EXTERNAL', true );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\expect( 'wp_safe_remote_get' )->once()->andReturnUsing( static fn( $url ) => self::ok( basename( $url ) ) );
		$this->assertSame( array( '0.vtt' ), Fetch::many( array( 'https://a.mux.com/0.vtt' ), array( '.mux.com' ), 100, 1000 ) );
		$this->assertSame( array(), Requests::$calls );
	}

	public function test_host_is_the_urls_host_when_get_would_take_it(): void {
		$this->assertSame( 'cdn.test', Fetch::host( 'https://CDN.test:443/a?b=1' ) );
		foreach ( array( 'http://cdn.test/', 'https://cdn.test:8443/', 'https://u@cdn.test/', 'https://[::1]/', "https://cdn.test/\u{e9}", 'https://cdn.test/a b' ) as $url ) {
			$this->assertNull( Fetch::host( $url ), $url );
		}
	}
}
