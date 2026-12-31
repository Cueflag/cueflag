<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mux\Client against fake HTTP (Brain Monkey stands in for wp_remote_request(), as FetchTest does
 * for wp_safe_remote_get()) and a fake transient store. No test calls api.mux.com, and the
 * credentials are fakes supplied through the cueflag_mux_credentials filter.
 */
final class MuxClientTest extends TestCase {
	private const ID     = 'cueflagtestid0001';
	private const SECRET = 'fakeSecret+for/cueflag=tests0123456789';
	private const PB     = 'Pb00abcDEF123';
	private const ASSET  = 'As00xyz789';

	/** @var array<string, array{value: mixed, ttl: int}> */
	private array $transients = array();
	/** @var list<array{url: string, args: array}> */
	private array $calls = array();
	/** @var list<array> */
	private array $scheduled = array();
	/** @var callable(string, string): array|\WP_Error the URL and the method */
	private $answer;
	private string $log = '';
	private ?Credentials $credentials = null;
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		$this->calls      = array();
		$this->scheduled  = array();
		$this->answer     = static fn( string $url ) => throw new \LogicException( 'unexpected request' );
		Functions\when( 'get_transient' )->alias( fn( $k ) => array_key_exists( $k, $this->transients ) ? $this->transients[ $k ]['value'] : false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$this->transients[ $k ] = array( 'value' => $v, 'ttl' => $ttl );
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			fn( $hook, $args = array() ) => in_array( array( $hook, $args ), $this->scheduled, true ) ? time() + 1 : false
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args = array() ) {
				$this->scheduled[] = array( $hook, $args );
				return true;
			}
		);
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) {
				$this->calls[] = array( 'url' => $url, 'args' => $args );
				return ( $this->answer )( $url, $args['method'] ?? 'GET' );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		// One expectation, answering whatever credentials the test last chose.
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( fn() => $this->credentials );
		$this->with_credentials();
		$this->log     = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$this->was_log = (string) ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		if ( is_file( $this->log ) ) {
			unlink( $this->log );
		}
		parent::tearDown();
	}

	private function with_credentials( string $id = self::ID ): Credentials {
		Credentials::reset();
		$this->credentials = new Credentials( $id, self::SECRET );
		return $this->credentials;
	}

	private function logged(): string {
		return (string) file_get_contents( $this->log );
	}

	private static function env( string $id = self::ID ): string {
		return substr( hash( 'sha256', 'cueflag-mux|' . $id ), 0, 12 );
	}

	private static function json( int $status, array $data, array $headers = array() ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => (string) json_encode( $data ), 'headers' => $headers );
	}

	private static function raw( int $status, string $body = '', array $headers = array() ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => $headers );
	}

	private static function playback( string $policy = 'signed', string $type = 'asset', string $object = self::ASSET ): array {
		return self::json( 200, array( 'data' => array( 'id' => self::PB, 'policy' => $policy, 'object' => array( 'type' => $type, 'id' => $object ) ) ) );
	}

	private static function asset( array $over = array() ): array {
		return self::json(
			200,
			array(
				'data' => $over + array(
					'id'           => self::ASSET,
					'status'       => 'ready',
					'duration'     => 754.321,
					'meta'         => array( 'title' => 'Lesson 7' ),
					'passthrough'  => 'private note',
					'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ) ),
				),
			)
		);
	}

	/** Answers the playback-ID request with $playback and the asset request with $asset. */
	private function answers( array|\WP_Error $playback, array|\WP_Error|null $asset = null ): void {
		$this->answer = static fn( string $url ) => str_contains( $url, '/playback-ids/' ) ? $playback : ( $asset ?? throw new \LogicException( 'unexpected asset request' ) );
	}

	private const GOOD = array(
		'policy'      => 'signed',
		'type'        => 'asset',
		'asset_id'    => self::ASSET,
		'duration_ds' => 7543,
		'title'       => 'Lesson 7',
		'status'      => 'ready',
		'generated'   => array(),
	);

	// lookup()

	public function test_lookup_reads_the_playback_id_then_its_asset(): void {
		$this->answers( self::playback(), self::asset() );
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertSame(
			array( 'https://api.mux.com/video/v1/playback-ids/' . self::PB, 'https://api.mux.com/video/v1/assets/' . self::ASSET ),
			array_column( $this->calls, 'url' )
		);
		foreach ( $this->calls as $call ) {
			$this->assertSame(
				array(
					'method'              => 'GET',
					'headers'             => array( 'Authorization' => 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), 'Accept' => 'application/json' ),
					'timeout'             => 5,
					'redirection'         => 0,
					'limit_response_size' => 1048577,
					'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
				),
				$call['args']
			);
		}
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( '', $this->logged() );
	}

	public function test_lookup_lists_the_asset_s_generated_text_tracks_at_no_extra_request(): void {
		// The owner's real asset: Mux names its generated English track "English CC".
		$tracks = array(
			array( 'id' => 'Vi00video', 'type' => 'video', 'status' => 'ready' ),
			array( 'id' => 'Tx00gen', 'type' => 'text', 'text_type' => 'subtitles', 'text_source' => 'generated_vod', 'language_code' => 'en', 'name' => 'English CC', 'status' => 'ready' ),
			array( 'id' => 'Tx00up', 'type' => 'text', 'text_type' => 'subtitles', 'text_source' => 'uploaded', 'language_code' => 'en', 'name' => 'English', 'status' => 'ready' ),
			array( 'id' => 'Tx00live', 'type' => 'text', 'text_source' => 'generated_live_final', 'language_code' => 'pt-BR', 'name' => "Portugu\u{00EA}s\u{0007}", 'status' => 'ready' ),
			array( 'id' => 'Tx00odd', 'type' => 'text', 'text_source' => 'generated_vod', 'language_code' => '../x', 'status' => 'ready' ),
			array( 'id' => 'Au00gen', 'type' => 'audio', 'text_source' => 'generated_vod', 'language_code' => 'en', 'name' => 'Not text' ),
			'not a track',
		);
		$this->answers( self::playback(), self::asset( array( 'tracks' => $tracks ) ) );
		$this->assertSame(
			array(
				array( 'language' => 'en', 'name' => 'English CC' ),
				array( 'language' => 'pt-br', 'name' => 'Português' ),
				array( 'language' => '', 'name' => '' ),
			),
			Client::lookup( self::PB )['generated']
		);
		$this->assertCount( 2, $this->calls ); // the playback ID and the asset, as before
		$this->assertSame( array( array( 'language' => 'en', 'name' => 'English CC' ) ), array_slice( Client::generated_tracks( self::PB ), 0, 1 ) );
	}

	public function test_generated_tracks_is_null_when_the_cache_doesn_t_know(): void {
		$this->answers( self::playback( 'public', 'live_stream', 'Ls00live1' ) );
		Client::lookup( self::PB );
		$this->assertNull( Client::generated_tracks( self::PB ) ); // a live stream lists none
		$this->assertNull( Client::generated_tracks( 'Unknown00id' ) ); // nothing cached: a background lookup is scheduled
	}

	public function test_a_live_stream_gives_policy_and_type_only(): void {
		$this->answers( self::playback( 'public', 'live_stream', 'Ls00live1' ) );
		$this->assertSame(
			array( 'policy' => 'public', 'type' => 'live_stream', 'asset_id' => null, 'duration_ds' => null, 'title' => '', 'status' => '' ),
			Client::lookup( self::PB )
		);
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_preparing_asset_has_no_duration_and_an_untitled_one_an_empty_title(): void {
		$this->answers( self::playback( 'public' ), self::asset( array( 'status' => 'preparing', 'duration' => null, 'meta' => null ) ) );
		$r = Client::lookup( self::PB );
		$this->assertSame( 'preparing', $r['status'] );
		$this->assertNull( $r['duration_ds'] );
		$this->assertSame( '', $r['title'] );
	}

	public function test_a_title_loses_control_characters_and_is_bounded(): void {
		$this->answers( self::playback(), self::asset( array( 'meta' => array( 'title' => "Lesson\x00 7\n" . str_repeat( 'é', 600 ) ) ) ) );
		$title = Client::lookup( self::PB )['title'];
		$this->assertStringStartsWith( 'Lesson 7', $title );
		$this->assertSame( 512, mb_strlen( $title ) );
		$this->assertTrue( mb_check_encoding( $title, 'UTF-8' ) );
	}

	public function test_a_lookup_is_cached_12_hours_with_a_7_day_last_good_copy(): void {
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->assertSame( 12 * HOUR_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertSame( 7 * DAY_IN_SECONDS, $this->transients[ $key . '_good' ]['ttl'] );
		// A second lookup answers from the cache.
		$this->calls = array();
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertSame( array(), $this->calls );
	}

	/** @return array<string, array{0: string}> */
	public static function unsettled_statuses(): array {
		return array(
			'preparing' => array( 'preparing' ),
			'errored'   => array( 'errored' ),
		);
	}

	#[DataProvider( 'unsettled_statuses' )]
	public function test_an_asset_that_isnt_ready_is_cached_5_minutes_and_never_as_the_last_good_copy( string $status ): void {
		$this->answers( self::playback(), self::asset( array( 'status' => $status, 'duration' => null ) ) );
		$r   = Client::lookup( self::PB );
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->assertSame( $status, $r['status'] );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertArrayNotHasKey( $key . '_good', $this->transients );
		$this->assertSame( '', Client::last_error() );
		// Within the 5 minutes, the cache answers: render, the editor and the policy read it.
		$this->calls = array();
		$this->assertSame( $r, Client::lookup( self::PB ) );
		$this->assertSame( $r, Client::cached( self::PB ) );
		$this->assertSame( 'signed', Client::policy( self::PB ) );
		$this->assertFalse( Client::pending( self::PB ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_preparing_answer_leaves_an_older_last_good_copy_alone(): void {
		$key  = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$good = array( 'id' => self::PB, 'data' => self::GOOD );
		$this->transients[ $key . '_good' ] = array( 'value' => $good, 'ttl' => 7 * DAY_IN_SECONDS );
		$this->answers( self::playback(), self::asset( array( 'status' => 'preparing', 'duration' => null ) ) );
		$this->assertSame( 'preparing', Client::lookup( self::PB )['status'] );
		$this->assertSame( $good, $this->transients[ $key . '_good' ]['value'] );
	}

	public function test_once_the_preparing_entry_lapses_render_schedules_a_lookup_that_caches_the_ready_answer_12_hours(): void {
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->answers( self::playback(), self::asset( array( 'status' => 'preparing', 'duration' => null ) ) );
		Client::lookup( self::PB );
		unset( $this->transients[ $key ] ); // the 5 minutes are over
		// Nothing known now: render is told it's pending (not page-cached), and one lookup is scheduled.
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertTrue( Client::pending( self::PB ) );
		$this->assertSame( array( array( Client::HOOK, array( self::PB ) ) ), $this->scheduled );
		$this->answers( self::playback(), self::asset() );
		Client::scheduled( self::PB );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
		$this->assertSame( 12 * HOUR_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertSame( 7 * DAY_IN_SECONDS, $this->transients[ $key . '_good' ]['ttl'] );
	}

	public function test_a_live_stream_is_still_cached_12_hours_with_a_last_good_copy(): void {
		$this->answers( self::playback( 'public', 'live_stream', 'Ls00live1' ) );
		Client::lookup( self::PB );
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->assertSame( 12 * HOUR_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertSame( 7 * DAY_IN_SECONDS, $this->transients[ $key . '_good' ]['ttl'] );
	}

	/** @return array<string, array{0: string}> */
	public static function bad_ids(): array {
		return array(
			'empty'          => array( '' ),
			'slash'          => array( 'abc/def' ),
			'dot dot'        => array( '..' ),
			'path'           => array( '../assets' ),
			'query'          => array( 'abc?x=1' ),
			'hash'           => array( 'abc#x' ),
			'space'          => array( 'abc def' ),
			'underscore'     => array( 'abc_def' ),
			'dash'           => array( 'abc-def' ),
			'newline after'  => array( "abc\n" ),
			'encoded'        => array( 'abc%2F' ),
			'too long'       => array( str_repeat( 'a', 129 ) ),
			'another host'   => array( '@evil.test' ),
		);
	}

	#[DataProvider( 'bad_ids' )]
	public function test_a_bad_id_makes_no_request_and_caches_nothing( string $id ): void {
		$this->assertNull( Client::lookup( $id ) );
		$this->assertNull( Client::cached( $id ) );
		Client::scheduled( $id );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_without_credentials_nothing_is_asked_scheduled_or_cached(): void {
		Credentials::reset();
		$this->credentials = null;
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertNull( Client::cached( self::PB ) );
		$page = Client::assets();
		$this->assertInstanceOf( \WP_Error::class, $page );
		$this->assertSame( 'not_configured', $page->get_error_code() );
		$this->assertSame( 'not_configured', Client::last_error() );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( array(), $this->scheduled );
	}

	/** @return array<string, array{0: array|\WP_Error, 1: string, 2: string}> */
	public static function failures(): array {
		return array(
			'401'          => array( self::raw( 401, '{"error":{"type":"unauthorized","messages":["token abc"]}}' ), 'unauthorized', '401' ),
			'403'          => array( self::raw( 403, '{"error":{}}' ), 'forbidden', '403' ),
			'429'          => array( self::raw( 429, '{}' ), 'rate_limited', '429' ),
			'500'          => array( self::raw( 500, 'oops' ), 'unavailable', '500' ),
			'502'          => array( self::raw( 502, '' ), 'unavailable', '502' ),
			'503'          => array( self::raw( 503, '' ), 'unavailable', '503' ),
			'400'          => array( self::raw( 400, '{}' ), 'bad_response', '400' ),
			'204'          => array( self::raw( 204, '' ), 'bad_response', '204' ),
			'301'          => array( self::raw( 301, '', array( 'location' => 'https://evil.test/' ) ), 'bad_response', '301' ),
			'302'          => array( self::raw( 302, '', array( 'location' => 'https://evil.test/' ) ), 'bad_response', '302' ),
			'307'          => array( self::raw( 307, '', array( 'location' => 'https://api.mux.com/x' ) ), 'bad_response', '307' ),
			'no answer'    => array( new \WP_Error( 'http_request_failed', 'cURL error 28: timed out after 5000 ms for ' . self::PB ), 'unavailable', '0' ),
			'html'         => array( self::raw( 200, '<html>' . self::PB . '</html>' ), 'bad_response', '200' ),
			'json list'    => array( self::raw( 200, '[1,2]' ), 'bad_response', '200' ),
			'no data'      => array( self::json( 200, array( 'id' => self::PB ) ), 'bad_response', '200' ),
			'data string'  => array( self::json( 200, array( 'data' => 'x' ) ), 'bad_response', '200' ),
			'no policy'    => array( self::json( 200, array( 'data' => array( 'object' => array( 'type' => 'asset', 'id' => self::ASSET ) ) ) ), 'bad_response', '200' ),
			'odd policy'   => array( self::json( 200, array( 'data' => array( 'policy' => 'secret', 'object' => array( 'type' => 'asset', 'id' => self::ASSET ) ) ) ), 'bad_response', '200' ),
			'no object'    => array( self::json( 200, array( 'data' => array( 'policy' => 'public' ) ) ), 'bad_response', '200' ),
			'odd type'     => array( self::playback( 'public', 'clip' ), 'bad_response', '200' ),
			'path in id'   => array( self::playback( 'public', 'asset', '../../system/v1/signing-keys' ), 'bad_response', '200' ),
			'oversized'    => array( self::raw( 200, '{"data":{"policy":"public","pad":"' . str_repeat( 'x', 1048576 ) . '"}}' ), 'bad_response', '200' ),
			'deep'         => array( self::raw( 200, str_repeat( '[', 100 ) . str_repeat( ']', 100 ) ), 'bad_response', '200' ),
		);
	}

	#[DataProvider( 'failures' )]
	public function test_failures_map_to_a_fixed_code_and_log_only_the_code_and_status( array|\WP_Error $answer, string $code, string $status ): void {
		$this->answers( $answer );
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertSame( $code, Client::last_error() );
		$this->assertCount( 1, $this->calls, 'one request: redirects are never followed' );
		$log = trim( $this->logged() );
		$this->assertSame( 1, preg_match( '/^\[[^\]]+\] Cueflag: the Mux API answered ' . $code . ' \(HTTP ' . $status . '\)\.$/D', $log ), 'the log line' );
		foreach ( array( self::PB, self::ASSET, self::ID, 'evil', 'token', 'oops', 'cURL', base64_encode( self::ID . ':' . self::SECRET ) ) as $never ) {
			$this->assertFalse( str_contains( $log, $never ), 'the log holds ' . $never );
		}
		$this->assertFalse( str_contains( $log, self::SECRET ), 'the log holds the secret' );
	}

	public function test_an_asset_failure_fails_the_lookup(): void {
		$this->answers( self::playback(), self::raw( 500, '' ) );
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertSame( 'unavailable', Client::last_error() );
		$this->answers( self::playback(), self::asset( array( 'status' => array( 'ready' ) ) ) );
		Client::reset();
		$this->transients = array();
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertSame( 'bad_response', Client::last_error() );
	}

	public function test_the_same_failure_is_logged_once_per_request(): void {
		$this->answers( self::raw( 503, '' ) );
		Client::lookup( self::PB );
		Client::lookup( 'Pb00other' );
		$this->assertSame( 1, substr_count( $this->logged(), 'Cueflag: the Mux API answered unavailable (HTTP 503).' ) );
	}

	public function test_not_found_is_cached_6_hours_drops_the_last_good_copy_and_is_not_logged(): void {
		$key                                = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->answers( self::raw( 404, '{"error":{"type":"not_found"}}' ) );
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertSame( 'not_found', Client::last_error() );
		$this->assertSame( 6 * HOUR_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertArrayNotHasKey( $key . '_good', $this->transients );
		$this->assertSame( '', $this->logged() );
		// Cached: no second request, and cached() agrees.
		$this->calls = array();
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_another_failure_is_cached_5_minutes_and_the_last_good_value_is_returned(): void {
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		unset( $this->transients[ $key ] ); // the 12 hours are up
		$this->answers( self::raw( 500, '' ) );
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertSame( 'unavailable', Client::last_error() );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		$this->assertArrayHasKey( $key . '_good', $this->transients );
		// For those 5 minutes: no request, still the last good value, from both.
		$this->calls = array();
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_a_429_honours_retry_after_and_pauses_the_whole_environment(): void {
		$this->answers( self::raw( 429, '', array( 'retry-after' => '900' ) ) );
		$this->assertNull( Client::lookup( self::PB ) );
		$env = self::env();
		$this->assertSame( 900, $this->transients[ 'cueflag_mux_' . $env . '_' . self::PB ]['ttl'] );
		$this->assertSame( 900, $this->transients[ 'cueflag_mux_' . $env . '__hold' ]['ttl'] );
		// Another ID, and a page of assets, wait too: no request.
		$this->calls = array();
		$this->assertNull( Client::lookup( 'Pb00other' ) );
		$this->assertSame( 'rate_limited', Client::last_error() );
		$page = Client::assets();
		$this->assertInstanceOf( \WP_Error::class, $page );
		$this->assertSame( 'rate_limited', $page->get_error_code() );
		$this->assertSame( array(), $this->calls );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '_Pb00other', $this->transients );
	}

	/** @return array<string, array{0: array<string, string>, 1: int, 2: int}> */
	public static function retry_afters(): array {
		return array(
			'none'       => array( array(), 300, 20 ),
			'a second'   => array( array( 'retry-after' => '1' ), 300, 20 ),
			'a minute'   => array( array( 'retry-after' => '60' ), 300, 60 ),
			'a day'      => array( array( 'retry-after' => '86400' ), 3600, 3600 ),
			'garbage'    => array( array( 'retry-after' => 'soon' ), 300, 20 ),
			'negative'   => array( array( 'retry-after' => '-5' ), 300, 20 ),
			'an http date, 10 minutes on' => array( array( 'retry-after' => 'DATE+600' ), 600, 600 ),
		);
	}

	#[DataProvider( 'retry_afters' )]
	public function test_retry_after_is_bounded( array $headers, int $failure_ttl, int $hold_ttl ): void {
		if ( isset( $headers['retry-after'] ) && str_starts_with( $headers['retry-after'], 'DATE+' ) ) {
			$headers['retry-after'] = gmdate( 'D, d M Y H:i:s', time() + (int) substr( $headers['retry-after'], 5 ) ) . ' GMT';
		}
		$this->answers( self::raw( 429, '', $headers ) );
		Client::lookup( self::PB );
		$env = self::env();
		$this->assertEqualsWithDelta( $failure_ttl, $this->transients[ 'cueflag_mux_' . $env . '_' . self::PB ]['ttl'], 2 );
		$this->assertEqualsWithDelta( $hold_ttl, $this->transients[ 'cueflag_mux_' . $env . '__hold' ]['ttl'], 2 );
	}

	public function test_cache_keys_are_namespaced_by_the_token_s_environment(): void {
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$this->assertArrayHasKey( 'cueflag_mux_' . self::env() . '_' . self::PB, $this->transients );
		// Another token (another Mux environment) sees nothing of it, and asks for itself.
		$this->with_credentials( 'cueflagtestid0002' );
		$this->calls = array();
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertCount( 2, $this->calls );
		$this->assertArrayHasKey( 'cueflag_mux_' . self::env( 'cueflagtestid0002' ) . '_' . self::PB, $this->transients );
		foreach ( array_keys( $this->transients ) as $key ) {
			$this->assertMatchesRegularExpression( '/^cueflag_mux_[0-9a-f]{12}_/', $key );
			$this->assertLessThanOrEqual( 172, strlen( $key ), 'WordPress transient names are 172 characters at most' );
		}
	}

	public function test_a_cached_value_for_another_id_is_a_miss(): void {
		// options.option_name compares without case, so "abc" can read the row "ABC" wrote.
		$key                      = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key ] = array( 'value' => array( 'id' => strtolower( self::PB ), 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertCount( 1, $this->scheduled );
		$this->answers( self::playback( 'public' ), self::asset() );
		$this->assertSame( 'public', Client::lookup( self::PB )['policy'] );
	}

	public function test_nothing_cached_holds_the_secret_or_the_authorization(): void {
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$this->answer = static fn() => self::json( 200, array( 'data' => array(), 'next_cursor' => null ) );
		Client::assets();
		$this->answers( self::raw( 401, '' ) );
		Client::lookup( 'Pb00other' );
		$stored = serialize( $this->transients ) . $this->logged();
		$this->assertFalse( str_contains( $stored, self::SECRET ), 'the secret is stored' );
		$this->assertFalse( str_contains( $stored, base64_encode( self::ID . ':' . self::SECRET ) ), 'the header is stored' );
		$this->assertFalse( str_contains( $stored, self::ID ), 'the token ID is stored' );
	}

	// cached()

	public function test_cached_never_makes_a_request(): void {
		Functions\expect( 'wp_remote_request' )->never();
		$this->assertNull( Client::cached( self::PB ) );
		$key                      = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
	}

	public function test_a_miss_schedules_one_lookup_per_id_per_5_minutes(): void {
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertNull( Client::cached( self::PB ) );
		$this->assertSame( array( array( 'cueflag_mux_lookup', array( self::PB ) ) ), $this->scheduled );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->transients[ 'cueflag_mux_' . self::env() . '_' . self::PB . '_q' ]['ttl'] );
		// Another ID has its own.
		Client::cached( 'Pb00other' );
		$this->assertCount( 2, $this->scheduled );
		$this->assertSame( array(), $this->calls );
	}

	// progress_duration(): the seam Progress\Routes reads

	public function test_progress_duration_answers_from_the_cache_for_a_mux_key(): void {
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertSame( 7543, Client::progress_duration( null, 'mux:' . self::PB ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_progress_duration_is_unchanged_when_unknown_invalid_or_live(): void {
		$this->assertNull( Client::progress_duration( null, 'mux:' . self::PB ), 'a miss' );
		$this->assertCount( 1, $this->scheduled );
		foreach ( array( 'youtube:abc', 'mux:', 'mux:a/b', 'mux:' . str_repeat( 'a', 129 ), '', 'abc', 42, null ) as $bad ) {
			$this->assertSame( 'kept', Client::progress_duration( 'kept', $bad ), var_export( $bad, true ) );
		}
		$this->assertCount( 1, $this->scheduled, 'an invalid key never reaches the cache' );
		$key = 'cueflag_mux_' . self::env() . '_Live1';
		$this->transients[ $key ] = array( 'value' => array( 'id' => 'Live1', 'data' => array( 'policy' => 'signed', 'type' => 'live_stream', 'asset_id' => null, 'duration_ds' => null, 'title' => '', 'status' => '' ) ), 'ttl' => 1 );
		$this->assertSame( 'kept', Client::progress_duration( 'kept', 'mux:Live1' ) );
	}

	public function test_progress_duration_only_answers_a_plausible_duration(): void {
		foreach ( array( 9 => 'kept', 10 => 10, 432000 => 432000, 432001 => 'kept' ) as $ds => $expected ) {
			$id  = 'Pb' . $ds;
			$key = 'cueflag_mux_' . self::env() . '_' . $id;
			$this->transients[ $key ] = array( 'value' => array( 'id' => $id, 'data' => array( 'duration_ds' => $ds ) + self::GOOD ), 'ttl' => 1 );
			$this->assertSame( $expected, Client::progress_duration( 'kept', 'mux:' . $id ), (string) $ds );
		}
	}

	// The cap on scheduled lookups (untrusted content can name any ID)

	public function test_at_most_50_lookups_are_scheduled_per_5_minutes(): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertNull( Client::cached( 'Pb' . $i ) );
		}
		$this->assertCount( 50, $this->scheduled );
		$this->assertEqualsWithDelta( 5 * MINUTE_IN_SECONDS, $this->transients[ 'cueflag_mux_' . self::env() . '__pending' ]['ttl'], 2 );
		// A capped ID isn't marked queued: it is scheduled once the window is over.
		$this->assertArrayNotHasKey( 'cueflag_mux_' . self::env() . '_Pb55_q', $this->transients );
		$this->assertSame( array(), $this->calls );
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__pending' ] );
		Client::cached( 'Pb55' );
		$this->assertCount( 51, $this->scheduled );
	}

	public function test_a_capped_miss_still_returns_the_last_good_copy(): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__pending' ] = array( 'value' => array( 'n' => 50, 'until' => time() + 100 ), 'ttl' => 100 );
		$key                                = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
		$this->assertSame( array(), $this->scheduled );
	}

	public function test_an_already_scheduled_lookup_is_not_scheduled_again(): void {
		$this->scheduled[] = array( 'cueflag_mux_lookup', array( self::PB ) );
		Client::cached( self::PB );
		$this->assertCount( 1, $this->scheduled );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . self::env() . '__pending', $this->transients, 'and it costs none of the cap' );
	}

	public function test_the_cap_window_resets_when_time_passes(): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__pending' ] = array( 'value' => array( 'n' => 50, 'until' => time() - 1 ), 'ttl' => 1 );
		Client::cached( self::PB );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( 1, $this->transients[ 'cueflag_mux_' . self::env() . '__pending' ]['value']['n'] );
	}

	public function test_a_throwing_cache_or_cron_is_a_miss_for_policy(): void {
		Functions\when( 'wp_schedule_single_event' )->alias( static fn() => throw new \RuntimeException( 'cron down' ) );
		$this->assertNull( Client::policy( self::PB ) );
		$this->assertFalse( Client::pending( 'a b' ) );
	}

	public function test_pending_is_true_only_with_credentials_and_nothing_known(): void {
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->assertTrue( Client::pending( self::PB ) );
		$this->assertSame( array(), $this->scheduled, 'pending() schedules nothing' );
		$this->assertFalse( Client::pending( 'a b' ), 'an invalid ID' );
		$this->transients[ $key . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertFalse( Client::pending( self::PB ), 'a last good answer' );
		unset( $this->transients[ $key . '_good' ] );
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'error' => 'not_found' ), 'ttl' => 1 );
		$this->assertFalse( Client::pending( self::PB ), 'not found' );
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'error' => 'unauthorized' ), 'ttl' => 1 );
		$this->assertFalse( Client::pending( self::PB ), 'a cached error' );
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertFalse( Client::pending( self::PB ), 'a hit' );
		$this->credentials = null;
		Credentials::reset();
		unset( $this->transients[ $key ] );
		$this->assertFalse( Client::pending( self::PB ), 'no credentials' );
	}

	public function test_would_request_is_true_only_for_a_real_miss_and_changes_nothing(): void {
		$key = 'cueflag_mux_' . self::env() . '_' . self::PB;
		Client::assets( 'a b' ); // last_error() is bad_cursor
		$this->assertTrue( Client::would_request( self::PB ) );
		$this->assertSame( array(), $this->scheduled, 'would_request() schedules nothing' );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( 'bad_cursor', Client::last_error(), 'and leaves last_error() alone' );
		$this->assertFalse( Client::would_request( 'a b' ), 'an invalid ID' );
		$this->transients[ $key . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertTrue( Client::would_request( self::PB ), 'a last good copy alone: lookup() asks Mux' );
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'error' => 'not_found' ), 'ttl' => 1 );
		$this->assertFalse( Client::would_request( self::PB ), 'a cached "not found"' );
		$this->transients[ $key ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertFalse( Client::would_request( self::PB ), 'a hit' );
		$this->transients[ $key ] = array( 'value' => array( 'id' => 'other', 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertTrue( Client::would_request( self::PB ), 'another ID\'s row' );
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertFalse( Client::would_request( self::PB ), 'on hold: lookup() asks nothing' );
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] );
		$this->credentials = null;
		Credentials::reset();
		$this->assertFalse( Client::would_request( self::PB ), 'no credentials' );
		$this->assertSame( 'bad_cursor', Client::last_error() );
	}

	public function test_would_request_page_is_true_only_for_an_uncached_page(): void {
		$this->assertTrue( Client::would_request_page( '' ) );
		$this->assertTrue( Client::would_request_page( 'abc+/=' ) );
		$this->assertFalse( Client::would_request_page( 'a b' ), 'a bad cursor asks nothing' );
		$this->transients[ 'cueflag_mux_' . self::env() . '__assets_' . md5( '' ) ] = array( 'value' => array( 'items' => array(), 'next' => '' ), 'ttl' => 300 );
		$this->assertFalse( Client::would_request_page( '' ), 'cached' );
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertFalse( Client::would_request_page( 'abc' ), 'on hold' );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_miss_with_a_last_good_copy_returns_it_and_refreshes(): void {
		$key                                = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$this->transients[ $key . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
		$this->assertCount( 1, $this->scheduled );
		$this->assertSame( array(), $this->calls );
	}

	public function test_the_scheduled_hook_validates_then_looks_up(): void {
		foreach ( array( null, 42, array( self::PB ), 'a/b', '' ) as $bad ) {
			Client::scheduled( $bad );
		}
		$this->assertSame( array(), $this->calls );
		$this->answers( self::playback(), self::asset() );
		Client::scheduled( self::PB );
		$this->assertCount( 2, $this->calls );
		$this->assertSame( self::GOOD, Client::cached( self::PB ) );
	}

	// assets()

	private static function page(): array {
		return self::json(
			200,
			array(
				'data'        => array(
					array(
						'id'           => self::ASSET,
						'created_at'   => '1764633600',
						'status'       => 'ready',
						'duration'     => 754.321,
						'meta'         => array( 'title' => 'Lesson 7', 'creator_id' => 'x' ),
						'passthrough'  => 'private note',
						'tracks'       => array( array( 'id' => 't1' ) ),
						'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ), array( 'id' => 'bad/id', 'policy' => 'public' ), array( 'id' => 'Pb00drm', 'policy' => 'drm' ) ),
					),
					array( 'id' => 'As00untitled', 'created_at' => '1764633601', 'status' => 'preparing', 'playback_ids' => array() ),
					array( 'id' => '../bad', 'status' => 'ready' ),
					'not an asset',
				),
				'next_cursor' => 'eyJwYWdlIjoyfQ==',
			)
		);
	}

	public function test_assets_lists_a_page_trimmed_to_the_allow_list(): void {
		$this->answer = static fn() => self::page();
		$this->assertSame(
			array(
				'items' => array(
					array(
						'asset_id'     => self::ASSET,
						'title'        => 'Lesson 7',
						'duration'     => 754.3,
						'status'       => 'ready',
						'created_at'   => 1764633600,
						'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ), array( 'id' => 'Pb00drm', 'policy' => 'drm' ) ),
					),
					array(
						'asset_id'     => 'As00untitled',
						'title'        => '',
						'duration'     => null,
						'status'       => 'preparing',
						'created_at'   => 1764633601,
						'playback_ids' => array(),
					),
				),
				'next'  => 'eyJwYWdlIjoyfQ==',
			),
			Client::assets()
		);
		$this->assertSame( array( 'https://api.mux.com/video/v1/assets?limit=100' ), array_column( $this->calls, 'url' ) );
	}

	public function test_assets_follows_a_cursor_and_caches_each_page_5_minutes(): void {
		$this->answer = static fn() => self::json( 200, array( 'data' => array(), 'next_cursor' => null ) );
		$this->assertSame( array( 'items' => array(), 'next' => '' ), Client::assets( 'abc_DEF-12=' ) );
		$this->assertSame( 'https://api.mux.com/video/v1/assets?limit=100&cursor=abc_DEF-12%3D', $this->calls[0]['url'] );
		$this->calls = array();
		Client::assets( 'abc_DEF-12=' );
		$this->assertSame( array(), $this->calls );
		$key = 'cueflag_mux_' . self::env() . '__assets_' . md5( 'abc_DEF-12=' );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->transients[ $key ]['ttl'] );
		// The first page is another entry.
		Client::assets();
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_bad_cursor_makes_no_request(): void {
		foreach ( array( 'a&limit=1', 'a b', 'a?b', 'a#b', 'a%2Fb', 'a.b', str_repeat( 'a', 513 ), "a\n", 'é' ) as $cursor ) {
			$page = Client::assets( $cursor );
			$this->assertInstanceOf( \WP_Error::class, $page );
			$this->assertSame( 'bad_cursor', $page->get_error_code() );
		}
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_base64_cursor_is_accepted_and_encoded(): void {
		$this->answer = static fn() => self::json( 200, array( 'data' => array(), 'next_cursor' => 'ab+c/d==' ) );
		$this->assertSame( 'ab+c/d==', Client::assets( 'xy+z/w=' )['next'] );
		$this->assertSame( 'https://api.mux.com/video/v1/assets?limit=100&cursor=xy%2Bz%2Fw%3D', $this->calls[0]['url'] );
		$this->assertSame( '', $this->logged() );
	}

	public function test_an_odd_next_cursor_ends_the_list_and_is_logged_once(): void {
		$this->answer = static fn() => self::json( 200, array( 'data' => array(), 'next_cursor' => 'a b' ) );
		$this->assertSame( '', Client::assets()['next'] );
		$this->assertSame( '', Client::assets( 'p2' )['next'] );
		$this->assertSame( 1, substr_count( $this->logged(), 'Cueflag: the Mux API answered bad_response (HTTP 200).' ) );
		$this->assertStringNotContainsString( 'a b', $this->logged() );
		// The end of the list (null, or no key) is no error.
		Client::reset();
		file_put_contents( $this->log, '' );
		$this->answer = static fn() => self::json( 200, array( 'data' => array(), 'next_cursor' => null ) );
		Client::assets( 'p3' );
		$this->answer = static fn() => self::json( 200, array( 'data' => array() ) );
		Client::assets( 'p4' );
		$this->assertSame( '', $this->logged() );
	}

	public function test_a_throwing_http_layer_is_unavailable_and_its_trace_goes_nowhere(): void {
		$this->answer = static function () {
			throw new \RuntimeException( 'another plugin\'s pre_http_request broke' );
		};
		$this->assertNull( Client::lookup( self::PB ) );
		$this->assertSame( 'unavailable', Client::last_error() );
		$page = Client::assets();
		$this->assertInstanceOf( \WP_Error::class, $page );
		$this->assertSame( 'unavailable', $page->get_error_code() );
		$log = $this->logged();
		$this->assertSame( 1, substr_count( $log, 'Cueflag: the Mux API answered unavailable (HTTP 0).' ) );
		$this->assertStringNotContainsString( 'broke', $log );
		$this->assertFalse( str_contains( $log, base64_encode( self::ID . ':' . self::SECRET ) ), 'the log holds the header' );
	}

	public function test_cached_leaves_last_error_alone(): void {
		$this->answers( self::raw( 503, '' ) );
		Client::lookup( self::PB );
		$this->assertSame( 'unavailable', Client::last_error() );
		Client::cached( 'Pb00other' ); // a miss
		Client::cached( self::PB ); // a cached failure
		Client::cached( 'bad/id' );
		$this->assertSame( 'unavailable', Client::last_error() );
		$this->answers( self::playback(), self::asset() );
		Client::lookup( 'Pb00third' );
		$this->assertSame( '', Client::last_error() );
		Client::cached( self::PB );
		$this->assertSame( '', Client::last_error() );
	}

	public function test_an_invalid_id_leaves_no_error(): void {
		$this->assertNull( Client::lookup( 'bad/id' ) );
		$this->assertSame( '', Client::last_error() );
	}

	public function test_titles_lose_c1_controls_and_bidi_overrides(): void {
		$title = "Lesson\u{0085}\u{009B} 7 \u{202E}evil\u{202C}\u{2066}x\u{2069}\u{202A}\u{202B}\u{202D}\u{2067}\u{2068}: \u{00E9}t\u{00E9}";
		$this->answers( self::playback(), self::asset( array( 'meta' => array( 'title' => $title ) ) ) );
		$this->assertSame( 'Lesson 7 evilx: été', Client::lookup( self::PB )['title'] );
		$this->answer = static fn() => self::json( 200, array( 'data' => array( array( 'id' => self::ASSET, 'status' => 'ready', 'meta' => array( 'title' => $title ) ) ) ) );
		$this->assertSame( 'Lesson 7 evilx: été', Client::assets()['items'][0]['title'] );
	}

	public function test_assets_failures_are_fixed_codes_and_not_cached(): void {
		$this->answer = static fn() => self::raw( 401, '{"error":"no"}' );
		$page         = Client::assets();
		$this->assertInstanceOf( \WP_Error::class, $page );
		$this->assertSame( 'unauthorized', $page->get_error_code() );
		$this->assertSame( 'The Mux API token was refused.', $page->get_error_message() ); // fixed text, never Mux's
		$this->assertSame( '', $page->get_error_data() );
		$this->assertSame( array(), $this->transients );
		$this->answer = static fn() => self::raw( 200, '{"next_cursor":null}' );
		$this->assertSame( 'bad_response', Client::assets()->get_error_code() );
	}

	// Where the header goes.

	public function test_the_authorization_header_only_ever_goes_to_api_mux_com(): void {
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$this->answer = static fn() => self::page();
		Client::assets();
		Client::assets( 'abc' );
		$this->answers( self::raw( 302, '', array( 'location' => 'https://evil.test/' ) ) );
		Client::lookup( 'Pb00other' );
		$this->assertCount( 5, $this->calls );
		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( 'https://api.mux.com/video/v1/', $call['url'] );
			$this->assertSame( 'api.mux.com', parse_url( $call['url'], PHP_URL_HOST ) );
			$this->assertSame( 0, $call['args']['redirection'] );
		}
	}

	public function test_only_client_reads_the_authorization_and_only_it_sends_one(): void {
		$dir   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( CUEFLAG_DIR, \FilesystemIterator::SKIP_DOTS ) );
		$users = array();
		$sends = array();
		foreach ( $dir as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// The code without its comments (prose like "a nonce is not authorization: …" isn't a header).
			$src = '';
			foreach ( \PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				$src .= $token->is( array( T_COMMENT, T_DOC_COMMENT ) ) ? ' ' : $token->text;
			}
			$name = substr( $file->getPathname(), strlen( CUEFLAG_DIR ) );
			// A call on an object, a static or first-class callable, or a string callable: any way of reaching it.
			if ( preg_match( '/(?:->|::|[\'"])\s*authorization\b/i', $src ) ) {
				$users[] = $name;
			}
			// As an array key, an assignment to one, or a raw header line.
			if ( preg_match( '/[\'"]Authorization[\'"]\s*=>|\[\s*[\'"]Authorization[\'"]\s*\]\s*=|Authorization\s*:/i', $src ) ) {
				$sends[] = $name;
			}
		}
		$this->assertSame( array( 'includes/Mux/Client.php' ), $users );
		$this->assertSame( array( 'includes/Mux/Client.php' ), $sends );
		// And in Client, one HTTP call: the helper.
		$client = (string) file_get_contents( CUEFLAG_DIR . 'includes/Mux/Client.php' );
		$this->assertSame( 1, substr_count( $client, 'wp_remote_request(' ) );
		$this->assertSame( 0, substr_count( $client, 'wp_remote_get(' ) );
	}

	// ---- Writes (captions plan Task 1) ---------------------------------------------------------------

	private const TRACK      = 'Tr00abcDEF456';
	private const FILE_URL   = 'https://site.test/wp-content/uploads/2026/12/lesson.en.vtt';
	private const PASS       = 'cueflag:123:0123456789ab';
	private const PROBE_BODY = array(
		'url'           => 'https://example.invalid/cueflag-probe.vtt',
		'type'          => 'text',
		'text_type'     => 'subtitles',
		'language_code' => 'en',
	);

	/** The asset, with every kind of track Mux lists, some of them odd. */
	private static function asset_with_tracks( array $over = array() ): array {
		return self::asset(
			$over + array(
				'tracks' => array(
					array( 'id' => 'Vi00video', 'type' => 'video', 'max_width' => 1920, 'status' => 'ready' ),
					array( 'id' => 'Au00audio', 'type' => 'audio', 'language_code' => 'en', 'status' => 'ready' ),
					array(
						'id'              => 'Tx00gen',
						'type'            => 'text',
						'text_type'       => 'subtitles',
						'text_source'     => 'generated_vod',
						'language_code'   => 'en',
						'name'            => 'English (generated)',
						'closed_captions' => true,
						'status'          => 'ready',
					),
					array(
						'id'              => 'Tx00ours',
						'type'            => 'text',
						'text_type'       => 'subtitles',
						'text_source'     => 'uploaded',
						'language_code'   => 'es',
						'name'            => "Espa\u{00F1}ol\u{202E}",
						'closed_captions' => false,
						'passthrough'     => self::PASS,
						'status'          => 'preparing',
						'url'             => 'https://private.test/secret.vtt',
					),
					array(
						'id'            => 'Tx00theirs',
						'type'          => 'text',
						'text_type'     => 'subtitles',
						'text_source'   => 'uploaded',
						'language_code' => 'fr',
						'name'          => 'French',
						'passthrough'   => 'private note: client 42',
						'status'        => 'errored',
						'error'         => array( 'type' => 'download_failed', 'messages' => array( 'https://private.test/secret.vtt could not be downloaded.' ) ),
					),
					array( 'id' => 'Tx00fake', 'type' => 'text', 'text_source' => 'uploaded', 'language_code' => 'de', 'passthrough' => 'cueflag:but not ours', 'status' => 'ready' ),
					array( 'id' => '../x', 'type' => 'text', 'status' => 'ready' ),
					array( 'id' => 'Tx00nostatus', 'type' => 'text' ),
					'not a track',
				),
			)
		);
	}

	private const TRACKS = array(
		'status'       => 'ready',
		'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ) ),
		'tracks'       => array(
			array(
				'id'              => 'Tx00gen',
				'text_type'       => 'subtitles',
				'text_source'     => 'generated_vod',
				'language_code'   => 'en',
				'name'            => 'English (generated)',
				'closed_captions' => true,
				'status'          => 'ready',
			),
			array(
				'id'              => 'Tx00ours',
				'text_type'       => 'subtitles',
				'text_source'     => 'uploaded',
				'language_code'   => 'es',
				'name'            => "Espa\u{00F1}ol",
				'closed_captions' => false,
				'status'          => 'preparing',
				'passthrough'     => self::PASS,
			),
			array(
				'id'              => 'Tx00theirs',
				'text_type'       => 'subtitles',
				'text_source'     => 'uploaded',
				'language_code'   => 'fr',
				'name'            => 'French',
				'closed_captions' => false,
				'status'          => 'errored',
				'problem'         => 'download_failed',
			),
			array(
				'id'              => 'Tx00fake',
				'text_type'       => '',
				'text_source'     => 'uploaded',
				'language_code'   => 'de',
				'name'            => '',
				'closed_captions' => false,
				'status'          => 'ready',
			),
		),
	);

	private function tracks_key( string $asset = self::ASSET ): string {
		return 'cueflag_mux_' . self::env() . '__tracks_' . $asset;
	}

	private function write_key(): string {
		return 'cueflag_mux_' . self::env() . '__write';
	}

	private static function track( array $over = array() ): array {
		return $over + array( 'url' => self::FILE_URL, 'language_code' => 'en', 'name' => 'English', 'closed_captions' => true, 'passthrough' => self::PASS );
	}

	private static function created( string $status = 'preparing' ): array {
		return self::json( 201, array( 'data' => array( 'id' => self::TRACK, 'type' => 'text', 'status' => $status, 'passthrough' => self::PASS, 'name' => 'English' ) ) );
	}

	/** The log, and no trace in it of a body, a URL, an ID or the token. */
	private function assert_clean_log(): void {
		$log = $this->logged();
		foreach ( array( self::PB, self::ASSET, self::TRACK, self::ID, 'http', 'site.test', 'example.invalid', 'cueflag:', 'lesson', 'Mux says', 'error', base64_encode( self::ID . ':' . self::SECRET ) ) as $never ) {
			$this->assertFalse( str_contains( $log, $never ), 'the log holds ' . $never );
		}
		$this->assertSame( 1, preg_match( '/^(\[[^\]]+\] Cueflag: the Mux API answered [a-z_]+ \(HTTP \d+\)\.\n)*$/D', $log ), 'only fixed log lines: ' . $log );
	}

	// asset_tracks()

	public function test_asset_tracks_reads_the_asset_fresh_and_trims_its_text_tracks(): void {
		// The 12-hour lookup cache knows this asset, but asset_tracks() never reads it.
		$this->answers( self::playback(), self::asset() );
		Client::lookup( self::PB );
		$this->calls  = array();
		$this->answer = static fn() => self::asset_with_tracks();
		$this->assertSame( self::TRACKS, Client::asset_tracks( self::ASSET ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'https://api.mux.com/video/v1/assets/' . self::ASSET, $this->calls[0]['url'] );
		$this->assertSame( 'GET', $this->calls[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->calls[0]['args'] );
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( '', $this->logged() );
	}

	public function test_a_passthrough_that_isnt_cueflags_never_comes_back(): void {
		$this->answer = static fn() => self::asset_with_tracks();
		$tracks       = Client::asset_tracks( self::ASSET );
		$stored       = serialize( $tracks ) . serialize( $this->transients );
		foreach ( array( 'private note', 'client 42', 'cueflag:but', 'secret.vtt', 'private.test' ) as $never ) {
			$this->assertFalse( str_contains( $stored, $never ), 'kept ' . $never );
		}
		$this->assertSame( array( self::PASS ), array_values( array_filter( array_column( $tracks['tracks'], 'passthrough' ) ) ) );
	}

	public function test_asset_tracks_is_held_20_seconds_per_asset(): void {
		$this->answer = static fn() => self::asset_with_tracks();
		Client::asset_tracks( self::ASSET );
		$this->assertSame( 20, $this->transients[ $this->tracks_key() ]['ttl'] );
		$this->calls = array();
		$this->assertSame( self::TRACKS, Client::asset_tracks( self::ASSET ) );
		$this->assertSame( array(), $this->calls, 'a list and the add right after it cost one request' );
		// Another asset is another entry; a row written for another ID (the same but for case) is a miss.
		Client::asset_tracks( 'As00other' );
		$this->assertCount( 1, $this->calls );
		$this->transients[ $this->tracks_key( 'As00Case' ) ] = array( 'value' => array( 'id' => 'as00case', 'data' => self::TRACKS ), 'ttl' => 20 );
		Client::asset_tracks( 'As00Case' );
		$this->assertCount( 2, $this->calls );
	}

	public function test_a_fresh_asset_tracks_skips_the_held_list_and_holds_its_own(): void {
		// A list GET that landed after a write cleared the hold could have stored a stale list:
		// the checks before a write read past it.
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => array( 'status' => 'ready', 'playback_ids' => array(), 'tracks' => array() ) ), 'ttl' => 20 );
		$this->answer = static fn() => self::asset_with_tracks();
		$this->assertSame( self::TRACKS, Client::asset_tracks( self::ASSET, true ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( array( 'id' => self::ASSET, 'data' => self::TRACKS ), $this->transients[ $this->tracks_key() ]['value'], 'the fresh list is held for the next read' );
		$this->assertSame( 20, $this->transients[ $this->tracks_key() ]['ttl'] );
		$this->assertSame( self::TRACKS, Client::asset_tracks( self::ASSET ) );
		$this->assertCount( 1, $this->calls, 'an ordinary read uses it' );
		Client::asset_tracks( self::ASSET, true );
		$this->assertCount( 2, $this->calls, 'a fresh read asks every time' );
		// A failed fresh read leaves the held list alone, and the GET hold still stops it.
		$this->answer = static fn() => self::raw( 500 );
		$this->assertSame( 'unavailable', Client::asset_tracks( self::ASSET, true )->get_error_code() );
		$this->assertSame( self::TRACKS, $this->transients[ $this->tracks_key() ]['value']['data'] );
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertSame( 'rate_limited', Client::asset_tracks( self::ASSET, true )->get_error_code() );
		$this->assertCount( 3, $this->calls );
	}

	public function test_asset_tracks_failures_are_fixed_codes_and_not_cached(): void {
		foreach ( array( 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 500 => 'unavailable', 302 => 'bad_response' ) as $status => $code ) {
			$this->answer = static fn() => self::raw( $status, '{"error":{"messages":["Mux says no"]}}', array( 'location' => 'https://evil.test/' ) );
			$r            = Client::asset_tracks( self::ASSET );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( $code, $r->get_error_code(), (string) $status );
			$this->assertSame( Client::message( $code ), $r->get_error_message() );
			$this->assertSame( $code, Client::last_error() );
			$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients );
		}
		foreach ( array( array( 'ready' ), 'Ready!', null ) as $status ) {
			$this->answer = static fn() => self::asset_with_tracks( array( 'status' => $status ) );
			$this->assertSame( 'bad_response', Client::asset_tracks( self::ASSET )->get_error_code() );
			$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients );
		}
		$this->assert_clean_log();
		// No list of tracks is an empty list.
		$this->answer = static fn() => self::asset_with_tracks( array( 'tracks' => 'x' ) );
		$this->assertSame( array(), Client::asset_tracks( self::ASSET )['tracks'] );
	}

	public function test_asset_tracks_too_long_or_rate_limited(): void {
		$this->answer = static fn() => self::raw( 200, '{"data":{"status":"ready","pad":"' . str_repeat( 'x', 1048576 ) . '"}}' );
		$this->assertSame( 'bad_response', Client::asset_tracks( self::ASSET )->get_error_code() );
		$this->answer = static fn() => self::raw( 429, '{"error":{"messages":["Mux says slow down"]}}', array( 'retry-after' => '30' ) );
		$this->assertSame( 'rate_limited', Client::asset_tracks( self::ASSET )->get_error_code() );
		$this->assertSame( 30, $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . self::env() . '__hold_post', $this->transients );
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients );
		$this->assertCount( 2, $this->calls );
		$this->assert_clean_log();
	}

	public function test_asset_tracks_refuses_without_asking(): void {
		foreach ( array( '', 'a/b', '../assets', str_repeat( 'a', 129 ), 'As00 x' ) as $bad ) {
			$this->assertSame( 'not_found', Client::asset_tracks( $bad )->get_error_code(), $bad );
		}
		// The GET hold stops it; the POST hold doesn't.
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold_post' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->answer = static fn() => self::asset_with_tracks();
		$this->assertSame( self::TRACKS, Client::asset_tracks( self::ASSET ) );
		$this->assertCount( 1, $this->calls );
		$this->calls = array();
		unset( $this->transients[ $this->tracks_key() ] );
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertSame( 'rate_limited', Client::asset_tracks( self::ASSET )->get_error_code() );
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'not_configured', Client::asset_tracks( self::ASSET )->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	// create_text_track()

	public function test_create_text_track_posts_the_track_and_answers_its_id_and_status(): void {
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->answer = static fn( string $url, string $method ) => self::created();
		$this->assertSame( array( 'id' => self::TRACK, 'status' => 'preparing' ), Client::create_text_track( self::ASSET, self::track( array( 'type' => 'video', 'text_type' => 'chapters', 'extra' => 'x' ) ) ) );
		$this->assertCount( 1, $this->calls );
		$call = $this->calls[0];
		$this->assertSame( 'https://api.mux.com/video/v1/assets/' . self::ASSET . '/tracks', $call['url'] );
		$body = $call['args']['body'];
		unset( $call['args']['body'] );
		$this->assertSame(
			array(
				'method'              => 'POST',
				'headers'             => array( 'Authorization' => 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), 'Accept' => 'application/json', 'Content-Type' => 'application/json' ),
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 1048577,
				'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
			),
			$call['args']
		);
		// Always a subtitles text track, whatever the caller passed; only the allowed keys.
		$this->assertSame(
			array(
				'url'             => self::FILE_URL,
				'type'            => 'text',
				'text_type'       => 'subtitles',
				'language_code'   => 'en',
				'name'            => 'English',
				'closed_captions' => true,
				'passthrough'     => self::PASS,
			),
			json_decode( $body, true )
		);
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients, 'the held list is stale now' );
		$this->assertSame( '', $this->logged() );
	}

	public function test_create_text_track_sends_only_what_it_is_given(): void {
		$this->answer = static fn() => self::created( 'ready' );
		$this->assertSame( 'ready', Client::create_text_track( self::ASSET, array( 'url' => self::FILE_URL, 'language_code' => 'pt-BR' ) )['status'] );
		$this->assertSame(
			array( 'url' => self::FILE_URL, 'type' => 'text', 'text_type' => 'subtitles', 'language_code' => 'pt-BR', 'closed_captions' => false ),
			json_decode( $this->calls[0]['args']['body'], true )
		);
	}

	/** @return array<string, array{0: string, 1: array, 2: string}> */
	public static function bad_tracks(): array {
		return array(
			'bad asset'          => array( 'a/b', array(), 'not_found' ),
			'no url'             => array( self::ASSET, array( 'url' => null ), 'bad_track' ),
			'http'               => array( self::ASSET, array( 'url' => 'http://site.test/a.vtt' ), 'bad_track' ),
			'javascript'         => array( self::ASSET, array( 'url' => 'javascript:alert(1)' ), 'bad_track' ),
			'no host'            => array( self::ASSET, array( 'url' => 'https:///a.vtt' ), 'bad_track' ),
			'space in url'       => array( self::ASSET, array( 'url' => 'https://site.test/a b.vtt' ), 'bad_track' ),
			'newline in url'     => array( self::ASSET, array( 'url' => "https://site.test/a.vtt\n" ), 'bad_track' ),
			'long url'           => array( self::ASSET, array( 'url' => 'https://site.test/' . str_repeat( 'a', 2048 ) ), 'bad_track' ),
			'no language'        => array( self::ASSET, array( 'language_code' => '' ), 'bad_track' ),
			'odd language'       => array( self::ASSET, array( 'language_code' => 'english' ), 'bad_track' ),
			'language injection' => array( self::ASSET, array( 'language_code' => 'en","type":"video' ), 'bad_track' ),
			'empty name'         => array( self::ASSET, array( 'name' => " \n" ), 'bad_track' ),
			'name not text'      => array( self::ASSET, array( 'name' => array( 'x' ) ), 'bad_track' ),
			'long name'          => array( self::ASSET, array( 'name' => str_repeat( 'a', 256 ) ), 'bad_track' ),
			'bad utf-8 name'     => array( self::ASSET, array( 'name' => "\xC3\x28" ), 'bad_track' ),
			'sdh not a bool'     => array( self::ASSET, array( 'closed_captions' => 'yes' ), 'bad_track' ),
			'foreign passthrough' => array( self::ASSET, array( 'passthrough' => 'private note' ), 'bad_track' ),
			'long passthrough'   => array( self::ASSET, array( 'passthrough' => 'cueflag:' . str_repeat( '1', 30 ) . ':0123456789ab' ), 'bad_track' ),
		);
	}

	#[DataProvider( 'bad_tracks' )]
	public function test_create_text_track_refuses_a_bad_track_without_asking( string $asset, array $over, string $code ): void {
		$held                                    = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->transients[ $this->tracks_key() ] = $held;
		$r = Client::create_text_track( $asset, $over + self::track() );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertSame( Client::message( $code ), $r->get_error_message() );
		$this->assertSame( $code, Client::last_error() );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( $held, $this->transients[ $this->tracks_key() ], 'nothing was sent: the held list still holds' );
		$this->assertSame( '', $this->logged() );
	}

	public function test_create_text_track_cleans_a_name_of_controls(): void {
		$this->answer = static fn() => self::created();
		Client::create_text_track( self::ASSET, self::track( array( 'name' => "Eng\u{202E}lish\n " ) ) );
		$this->assertSame( 'English', json_decode( $this->calls[0]['args']['body'], true )['name'] );
	}

	// Write failures: both writes, one table.

	/** @return array<string, array{0: array|\WP_Error, 1: string, 2: string}> */
	public static function write_failures(): array {
		$mux = '{"error":{"type":"invalid_parameters","messages":["Mux says lesson.en.vtt at https://site.test is bad for ' . self::ASSET . '"]}}';
		return array(
			'400'          => array( self::raw( 400, $mux ), 'rejected', '400' ),
			'422'          => array( self::raw( 422, $mux ), 'rejected', '422' ),
			'401'          => array( self::raw( 401, $mux ), 'unauthorized', '401' ),
			'403'          => array( self::raw( 403, $mux ), 'read_only', '403' ),
			'409'          => array( self::raw( 409, $mux ), 'bad_response', '409' ),
			'429'          => array( self::raw( 429, $mux, array( 'retry-after' => '30' ) ), 'rate_limited', '429' ),
			'500'          => array( self::raw( 500, $mux ), 'unavailable', '500' ),
			'503'          => array( self::raw( 503, '' ), 'unavailable', '503' ),
			'301'          => array( self::raw( 301, '', array( 'location' => 'https://evil.test/' ) ), 'bad_response', '301' ),
			'307'          => array( self::raw( 307, '', array( 'location' => 'https://api.mux.com/x' ) ), 'bad_response', '307' ),
			'202'          => array( self::json( 202, array( 'data' => array( 'id' => self::TRACK, 'status' => 'ready' ) ) ), 'bad_response', '202' ),
			'no answer'    => array( new \WP_Error( 'http_request_failed', 'cURL error 28 for ' . self::ASSET ), 'unavailable', '0' ),
		);
	}

	#[DataProvider( 'write_failures' )]
	public function test_a_failed_create_is_a_fixed_code_never_mux_s_words( array|\WP_Error $answer, string $code, string $status ): void {
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->answer = static fn() => $answer;
		$r            = Client::create_text_track( self::ASSET, self::track() );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertSame( Client::message( $code ), $r->get_error_message() );
		$this->assertSame( '', $r->get_error_data() );
		$this->assertSame( $code, Client::last_error() );
		$this->assertCount( 1, $this->calls, 'one request: redirects are never followed' );
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients, 'a failed write may still have landed: the held list is stale' );
		$this->assertSame( "Cueflag: the Mux API answered {$code} (HTTP {$status}).", preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
		$this->assert_clean_log();
	}

	/** @return array<string, array{0: array|\WP_Error, 1: string, 2: string}> */
	public static function delete_failures(): array {
		return self::write_failures();
	}

	#[DataProvider( 'delete_failures' )]
	public function test_a_failed_delete_is_a_fixed_code_never_mux_s_words( array|\WP_Error $answer, string $code, string $status ): void {
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->answer = static fn() => $answer;
		$r            = Client::delete_track( self::ASSET, self::TRACK );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertSame( Client::message( $code ), $r->get_error_message() );
		$this->assertCount( 1, $this->calls );
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients, 'a failed delete may still have landed: the held list is stale' );
		$this->assertSame( "Cueflag: the Mux API answered {$code} (HTTP {$status}).", preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
		$this->assert_clean_log();
	}

	/** @return array<string, array{0: array}> */
	public static function bad_creates(): array {
		return array(
			'204'       => array( self::raw( 204, '' ) ),
			'no data'   => array( self::json( 201, array( 'id' => self::TRACK ) ) ),
			'no id'     => array( self::json( 201, array( 'data' => array( 'status' => 'preparing' ) ) ) ),
			'odd id'    => array( self::json( 201, array( 'data' => array( 'id' => '../x', 'status' => 'preparing' ) ) ) ),
			'no status' => array( self::json( 201, array( 'data' => array( 'id' => self::TRACK ) ) ) ),
			'html'      => array( self::raw( 201, '<html>Mux says</html>' ) ),
			'too long'  => array( self::raw( 201, '{"data":{"id":"' . self::TRACK . '","status":"ready","pad":"' . str_repeat( 'x', 1048576 ) . '"}}' ) ),
		);
	}

	#[DataProvider( 'bad_creates' )]
	public function test_a_create_answer_that_cant_be_read_is_bad_response( array $answer ): void {
		$this->answer = static fn() => $answer;
		$this->assertSame( 'bad_response', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->assert_clean_log();
	}

	public function test_an_unreadable_create_answer_logs_its_real_status(): void {
		foreach ( array( 200, 201 ) as $status ) {
			Client::reset();
			file_put_contents( $this->log, '' );
			$this->answer = static fn() => self::json( $status, array( 'data' => array( 'id' => '../x', 'status' => 'preparing' ) ) );
			$this->assertSame( 'bad_response', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
			$this->assertSame( "Cueflag: the Mux API answered bad_response (HTTP {$status}).", preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
		}
	}

	// delete_track()

	public function test_delete_track_sends_a_delete_and_a_204_is_done(): void {
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->answer = static fn() => self::raw( 204, '' );
		$this->assertTrue( Client::delete_track( self::ASSET, self::TRACK ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'https://api.mux.com/video/v1/assets/' . self::ASSET . '/tracks/' . self::TRACK, $this->calls[0]['url'] );
		$this->assertSame( 'DELETE', $this->calls[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->calls[0]['args'] );
		$this->assertArrayNotHasKey( 'Content-Type', $this->calls[0]['args']['headers'] );
		$this->assertSame( 0, $this->calls[0]['args']['redirection'] );
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients, 'the held list is stale now' );
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( '', $this->logged() );
	}

	public function test_delete_track_ignores_a_204_s_body_and_a_404_is_done_too(): void {
		$this->answer = static fn() => self::raw( 204, 'whatever' );
		$this->assertTrue( Client::delete_track( self::ASSET, self::TRACK ) );
		$this->transients[ $this->tracks_key() ] = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->answer = static fn() => self::raw( 404, '{"error":{"type":"not_found"}}' );
		$this->assertTrue( Client::delete_track( self::ASSET, self::TRACK ) );
		$this->assertArrayNotHasKey( $this->tracks_key(), $this->transients );
		$this->assertSame( '', $this->logged(), 'an already-gone track is no failure' );
	}

	public function test_a_post_succeeds_on_200_or_201_with_a_readable_body_and_a_delete_on_200_or_204_with_any(): void {
		$this->answer = static fn() => self::json( 200, array( 'data' => array( 'id' => self::TRACK, 'status' => 'preparing' ) ) );
		$this->assertSame( array( 'id' => self::TRACK, 'status' => 'preparing' ), Client::create_text_track( self::ASSET, self::track() ) );
		$this->answer = static fn() => self::raw( 200, '' );
		$this->assertSame( 'bad_response', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->answer = static fn() => self::raw( 201, '' );
		$this->assertSame( 'bad_response', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		// A DELETE's 200 or 204 is done, whatever its body: nothing in it is used.
		foreach ( array( self::json( 200, array( 'data' => array() ) ), self::raw( 200, '<html>Mux says</html>' ), self::raw( 200, '' ), self::raw( 204, '{"data":"x"}' ) ) as $answer ) {
			$this->answer = static fn() => $answer;
			$this->assertTrue( Client::delete_track( self::ASSET, self::TRACK ) );
		}
		// A GET still needs its 200.
		foreach ( array( 201, 204 ) as $status ) {
			$this->answer = static fn() => self::json( $status, array( 'data' => array( 'status' => 'ready' ) ) );
			$this->assertSame( 'bad_response', Client::asset_tracks( self::ASSET )->get_error_code(), (string) $status );
		}
		$this->assert_clean_log();
	}

	public function test_a_get_400_from_asset_tracks_is_bad_response_not_rejected(): void {
		$this->answer = static fn() => self::raw( 400, '{"error":{"messages":["Mux says no"]}}' );
		$this->assertSame( 'bad_response', Client::asset_tracks( self::ASSET )->get_error_code() );
		$this->assertSame( 'bad_response', Client::last_error() );
		$this->assert_clean_log();
	}

	public function test_a_post_hold_leaves_the_held_list_alone_and_a_get_hold_stops_a_delete_before_it_asks(): void {
		$held                                    = array( 'value' => array( 'id' => self::ASSET, 'data' => self::TRACKS ), 'ttl' => 20 );
		$this->transients[ $this->tracks_key() ] = $held;
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold_post' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertSame( 'rate_limited', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->assertSame( $held, $this->transients[ $this->tracks_key() ] );
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->assertSame( 'rate_limited', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( $held, $this->transients[ $this->tracks_key() ] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_delete_track_refuses_bad_ids_without_asking(): void {
		foreach ( array( array( 'a/b', self::TRACK ), array( self::ASSET, '../x' ), array( self::ASSET, '' ), array( '', self::TRACK ), array( self::ASSET, self::TRACK . '?x=1' ) ) as [ $asset, $track ] ) {
			$this->assertSame( 'not_found', Client::delete_track( $asset, $track )->get_error_code() );
		}
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'not_configured', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( 'not_configured', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	// Holds: POST has its own bucket at Mux (20, refilled at 1 a second); the rest share the GET one.

	/** @return array<string, array{0: array<string, string>, 1: int}> */
	public static function post_retry_afters(): array {
		return array(
			'none'     => array( array(), 20 ),
			'a second' => array( array( 'retry-after' => '1' ), 20 ),
			'a minute' => array( array( 'retry-after' => '60' ), 60 ),
			'a day'    => array( array( 'retry-after' => '86400' ), 3600 ),
			'garbage'  => array( array( 'retry-after' => 'soon' ), 20 ),
		);
	}

	#[DataProvider( 'post_retry_afters' )]
	public function test_a_post_429_sets_its_own_hold_from_20_seconds_to_an_hour( array $headers, int $hold ): void {
		$this->answer = static fn() => self::raw( 429, '', $headers );
		$this->assertSame( 'rate_limited', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$env = self::env();
		$this->assertSame( $hold, $this->transients[ 'cueflag_mux_' . $env . '__hold_post' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '__hold', $this->transients, 'GETs go on' );
	}

	public function test_post_and_get_holds_are_independent(): void {
		$env = self::env();
		// A POST 429: writes and the probe wait; GETs and DELETEs go on.
		$this->answer = static fn() => self::raw( 429, '', array( 'retry-after' => '30' ) );
		Client::create_text_track( self::ASSET, self::track() );
		$this->calls = array();
		$this->assertSame( 'rate_limited', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->assertSame( 'unknown', Client::write_access() );
		$this->assertSame( array(), $this->calls );
		$this->answers( self::playback(), self::asset() );
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->answer = static fn() => self::raw( 204, '' );
		$this->assertTrue( Client::delete_track( self::ASSET, self::TRACK ) );
		$this->assertCount( 3, $this->calls );

		// A GET 429: GETs and DELETEs wait (one bucket at Mux); POSTs go on.
		unset( $this->transients[ 'cueflag_mux_' . $env . '__hold_post' ] );
		$this->answer = static fn() => self::raw( 429, '' );
		Client::asset_tracks( self::ASSET );
		$this->assertSame( 20, $this->transients[ 'cueflag_mux_' . $env . '__hold' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '__hold_post', $this->transients );
		$this->calls = array();
		$this->assertSame( 'rate_limited', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( 'rate_limited', Client::asset_tracks( 'As00other' )->get_error_code() );
		$this->assertSame( array(), $this->calls );
		$this->answer = static fn() => self::created();
		$this->assertSame( self::TRACK, Client::create_text_track( self::ASSET, self::track() )['id'] );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_delete_429_holds_the_shared_bucket(): void {
		$this->answer = static fn() => self::raw( 429, '', array( 'retry-after' => '45' ) );
		$this->assertSame( 'rate_limited', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( 45, $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . self::env() . '__hold_post', $this->transients );
		$this->assertFalse( Client::would_request( self::PB ) );
	}

	// write_access(): the probe

	/** @return array<string, array{0: array|\WP_Error, 1: string, 2: int}> */
	public static function probe_answers(): array {
		return array(
			'404: may write'   => array( self::raw( 404, '{"error":{"type":"not_found"}}' ), 'yes', 12 * HOUR_IN_SECONDS ),
			'403: read only'   => array( self::raw( 403, '{"error":{"type":"forbidden"}}' ), 'no', 12 * HOUR_IN_SECONDS ),
			// What Mux really answers a Read and Write token (seen 2026-12-14): it checks permission, then can't parse the made-up ID.
			'400: may write'   => array( self::raw( 400, '{"error":{"type":"invalid_parameters","messages":["Failed to parse ID \\"x\\""]}}' ), 'yes', 12 * HOUR_IN_SECONDS ),
			'422: may write'   => array( self::raw( 422, '{}' ), 'yes', 12 * HOUR_IN_SECONDS ),
			'401'              => array( self::raw( 401, '{}' ), 'unknown', 5 * MINUTE_IN_SECONDS ),
			'429'              => array( self::raw( 429, '' ), 'unknown', 5 * MINUTE_IN_SECONDS ),
			'500'              => array( self::raw( 500, '' ), 'unknown', 5 * MINUTE_IN_SECONDS ),
			'302'              => array( self::raw( 302, '', array( 'location' => 'https://evil.test/' ) ), 'unknown', 5 * MINUTE_IN_SECONDS ),
			'201'              => array( self::created(), 'unknown', 5 * MINUTE_IN_SECONDS ),
			'no answer'        => array( new \WP_Error( 'http_request_failed', 'timed out' ), 'unknown', 5 * MINUTE_IN_SECONDS ),
		);
	}

	#[DataProvider( 'probe_answers' )]
	public function test_write_access_maps_the_probe_s_answer_and_caches_it( array|\WP_Error $answer, string $access, int $ttl ): void {
		$this->answer = static fn() => $answer;
		$this->assertSame( $access, Client::write_access() );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( $access, $this->transients[ $this->write_key() ]['value'] );
		$this->assertSame( $ttl, $this->transients[ $this->write_key() ]['ttl'] );
		$this->calls = array();
		$this->assertSame( $access, Client::write_access() );
		$this->assertSame( array(), $this->calls, 'cached' );
		$this->assert_clean_log();
	}

	public function test_the_probe_is_one_complete_post_to_an_asset_that_cant_exist(): void {
		$this->answer = static fn() => self::raw( 404, '' );
		Client::write_access();
		Client::forget_write_access();
		Client::write_access();
		$this->assertCount( 2, $this->calls );
		$ids = array();
		foreach ( $this->calls as $call ) {
			$this->assertSame( 1, preg_match( '#^https://api\.mux\.com/video/v1/assets/([A-Za-z]{40})/tracks$#D', $call['url'], $m ), $call['url'] );
			$ids[] = $m[1];
			$this->assertSame( 'POST', $call['args']['method'] );
			$this->assertSame( self::PROBE_BODY, json_decode( $call['args']['body'], true ) );
			$this->assertSame( 0, $call['args']['redirection'] );
		}
		$this->assertNotSame( $ids[0], $ids[1], 'a fresh random asset each time' );
		$this->assertSame( '', $this->logged(), 'a 404 is the answer hoped for' );
	}

	public function test_the_probe_s_400_is_not_logged(): void {
		$this->answer = static fn() => self::raw( 400, '{"error":{"type":"invalid_parameters"}}' );
		$this->assertSame( 'yes', Client::write_access() );
		$this->assertSame( '', $this->logged(), 'the probe expects a 400' );
		Client::forget_write_access();
		$this->assertSame( 'yes', Client::write_access() );
		$this->assertSame( '', $this->logged(), 'and again' );
	}

	public function test_forget_write_access_clears_only_this_environment_s_answer(): void {
		$this->transients[ $this->write_key() ] = array( 'value' => 'no', 'ttl' => 1 );
		$other                                  = 'cueflag_mux_' . self::env( 'cueflagtestid0002' ) . '__write';
		$this->transients[ $other ]             = array( 'value' => 'yes', 'ttl' => 1 );
		$this->assertSame( 'no', Client::write_access() );
		Client::forget_write_access();
		$this->assertArrayNotHasKey( $this->write_key(), $this->transients );
		$this->assertArrayHasKey( $other, $this->transients );
		$this->answer = static fn() => self::raw( 404, '' );
		$this->assertSame( 'yes', Client::write_access() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_real_write_s_403_stores_no_at_once(): void {
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		$this->answer = static fn() => self::raw( 403, '' );
		$this->assertSame( 'read_only', Client::create_text_track( self::ASSET, self::track() )->get_error_code() );
		$this->assertSame( array( 'value' => 'no', 'ttl' => 12 * HOUR_IN_SECONDS ), $this->transients[ $this->write_key() ] );
		$this->assertSame( 'no', Client::write_access() );
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		$this->assertSame( 'read_only', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( 'no', Client::write_access() );
		$this->assertCount( 2, $this->calls );
		// A GET's 403 is still "forbidden", and says nothing about writing.
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		$this->assertSame( 'forbidden', Client::asset_tracks( self::ASSET )->get_error_code() );
		$this->assertSame( 'yes', Client::write_access() );
	}

	public function test_write_access_without_credentials_or_with_an_odd_cache_entry(): void {
		$this->transients[ $this->write_key() ] = array( 'value' => 'maybe', 'ttl' => 1 );
		$this->answer                           = static fn() => self::raw( 403, '' );
		$this->assertSame( 'no', Client::write_access(), 'an odd entry is a miss' );
		$this->calls = array();
		Credentials::reset();
		$this->credentials = null;
		$this->transients  = array();
		$this->assertSame( 'unknown', Client::write_access() );
		Client::forget_write_access();
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->transients );
	}

	public function test_write_access_is_kept_per_environment(): void {
		$this->answer = static fn() => self::raw( 403, '' );
		$this->assertSame( 'no', Client::write_access() );
		$this->with_credentials( 'cueflagtestid0002' );
		$this->answer = static fn() => self::raw( 404, '' );
		$this->assertSame( 'yes', Client::write_access() );
		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'no', $this->transients[ $this->write_key() ]['value'] );
	}

	public function test_known_write_access_reads_the_cache_only(): void {
		$this->assertSame( 'unknown', Client::known_write_access(), 'nothing learned yet' );
		foreach ( array( 'yes', 'no', 'unknown' ) as $access ) {
			$this->transients[ $this->write_key() ] = array( 'value' => $access, 'ttl' => 1 );
			$this->assertSame( $access, Client::known_write_access() );
		}
		$this->transients[ $this->write_key() ] = array( 'value' => 'maybe', 'ttl' => 1 );
		$this->assertSame( 'unknown', Client::known_write_access() );
		// Another environment's answer isn't this one's.
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		$this->with_credentials( 'cueflagtestid0002' );
		$this->assertSame( 'unknown', Client::known_write_access() );
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'unknown', Client::known_write_access() );
		$this->assertSame( array(), $this->calls, 'never asks Mux' );
		$this->assertSame( array( $this->write_key() ), array_keys( $this->transients ), 'and stores nothing' );
	}

	public function test_write_access_leaves_last_error_alone(): void {
		Client::assets( 'a b' );
		$this->answer = static fn() => self::raw( 500, '' );
		Client::write_access();
		$this->assertSame( 'bad_cursor', Client::last_error() );
	}

	// Where the header goes, and what's never kept.

	public function test_every_write_goes_to_api_mux_com_only_never_redirected(): void {
		$this->answer = static fn( string $url, string $method ) => match ( $method ) {
			'POST'   => str_contains( $url, '/assets/' . self::ASSET . '/' ) ? self::created() : self::raw( 404, '' ),
			'DELETE' => self::raw( 204, '' ),
			default  => self::asset_with_tracks(),
		};
		Client::asset_tracks( self::ASSET );
		Client::create_text_track( self::ASSET, self::track() );
		Client::delete_track( self::ASSET, self::TRACK );
		Client::write_access();
		$this->assertSame( array( 'GET', 'POST', 'DELETE', 'POST' ), array_map( static fn( $c ) => $c['args']['method'], $this->calls ) );
		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( 'https://api.mux.com/video/v1/assets/', $call['url'] );
			$this->assertSame( 'api.mux.com', parse_url( $call['url'], PHP_URL_HOST ) );
			$this->assertSame( 0, $call['args']['redirection'] );
			$this->assertSame( 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), $call['args']['headers']['Authorization'] );
		}
		$stored = serialize( $this->transients ) . $this->logged();
		foreach ( array( self::SECRET, base64_encode( self::ID . ':' . self::SECRET ), self::ID, self::FILE_URL ) as $never ) {
			$this->assertFalse( str_contains( $stored, $never ), 'kept ' . $never );
		}
	}

	public function test_the_write_codes_have_fixed_messages(): void {
		foreach ( array( 'read_only', 'rejected', 'bad_track' ) as $code ) {
			$this->assertNotSame( Client::message( 'bad_response' ), Client::message( $code ), $code );
			$this->assertContains( $code, Client::ERRORS );
		}
		$this->assertStringContainsString( 'Read and Write', Client::message( 'read_only' ) );
		// A track refused before asking isn't Mux's refusal.
		$this->assertNotSame( Client::message( 'rejected' ), Client::message( 'bad_track' ) );
		$this->assertStringNotContainsString( 'Mux', Client::message( 'bad_track' ) );
	}

	public function test_no_page_render_path_asks_whether_the_token_may_write(): void {
		// The probe is a POST to Mux: only these files may ask it, and none of them renders a page.
		// Add a caller here only when it can never run during a page render.
		$allowed = array(
			'includes/Mux/Client.php',
			'includes/Mux/Tracks.php', // list(), for the Captions panel's route only
			'includes/Mux/Uploads.php', // start(), for the upload route only (upload plan Task 3)
			'includes/Admin.php', // check_write_access(): the settings page's "Check again" POST handler (admin-post.php, manage_options and a nonce); the page itself reads known_write_access()
		);
		$dir     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( CUEFLAG_DIR, \FilesystemIterator::SKIP_DOTS ) );
		$callers = array();
		foreach ( $dir as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$src = '';
			foreach ( \PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				$src .= $token->is( array( T_COMMENT, T_DOC_COMMENT ) ) ? ' ' : $token->text;
			}
			if ( preg_match( '/(?:->|::|[\'"])\s*write_access\b/i', $src ) ) {
				$callers[] = substr( $file->getPathname(), strlen( CUEFLAG_DIR ) );
			}
		}
		$this->assertSame( array(), array_diff( $callers, $allowed ) );
	}

	// ---- Direct uploads (upload plan Task 1) ---------------------------------------------------------

	private const UPLOAD     = 'Up00abcDEF789';
	private const UPLOAD_URL = 'https://storage.googleapis.com/video-storage-gcp-us-east1-vop1-uploads/Up00abcDEF789?Expires=1765843200&GoogleAccessId=uploader&Signature=s3cr3t%2Bsig';
	private const ORIGIN     = 'https://site.test';

	/** What Uploads (Task 3) passes: everything set, nothing optional on. */
	private static function upload_input( array $over = array() ): array {
		return $over + array(
			'cors_origin' => self::ORIGIN,
			'timeout'     => 21600,
			'policy'      => 'public',
			'quality'     => 'basic',
			'mp4'         => false,
			'captions'    => null,
			'title'       => 'Lesson 7',
			'creator_id'  => '',
			'external_id' => '',
			'passthrough' => 'cueflag:upload:12',
		);
	}

	/** Mux's 201 for a new direct upload, with everything Mux sends back. */
	private static function upload_created( array $over = array(), int $status = 201 ): array {
		return self::json(
			$status,
			array(
				'data' => $over + array(
					'id'                 => self::UPLOAD,
					'url'                => self::UPLOAD_URL,
					'timeout'            => 21600,
					'status'             => 'waiting',
					'cors_origin'        => self::ORIGIN,
					'new_asset_settings' => array( 'playback_policies' => array( 'public' ), 'passthrough' => 'cueflag:upload:12' ),
				),
			)
		);
	}

	/** Mux's answer to GET /uploads/{id}: it carries the URL too, which must never come back. */
	private static function upload_status( array $over = array() ): array {
		return self::json(
			200,
			array(
				'data' => $over + array(
					'id'          => self::UPLOAD,
					'url'         => self::UPLOAD_URL,
					'timeout'     => 21600,
					'status'      => 'waiting',
					'cors_origin' => self::ORIGIN,
				),
			)
		);
	}

	/** No trace of the upload's URL, ID or origin in the log, the transients or last_error(). */
	private function assert_upload_kept_nowhere(): void {
		$this->assert_clean_log();
		$stored = serialize( $this->transients ) . $this->logged() . Client::last_error();
		foreach ( array( self::UPLOAD_URL, 'storage.googleapis', 'Signature', 's3cr3t', self::UPLOAD, 'site.test', 'cueflag:upload' ) as $never ) {
			$this->assertFalse( str_contains( $stored, $never ), 'kept ' . $never );
		}
	}

	// create_upload()

	public function test_create_upload_posts_the_upload_and_answers_id_url_and_timeout(): void {
		$this->answer = static fn() => self::upload_created();
		$this->assertSame(
			array( 'id' => self::UPLOAD, 'url' => self::UPLOAD_URL, 'timeout' => 21600 ),
			Client::create_upload( self::upload_input() )
		);
		$this->assertCount( 1, $this->calls );
		$call = $this->calls[0];
		$this->assertSame( 'https://api.mux.com/video/v1/uploads', $call['url'] );
		$body = $call['args']['body'];
		unset( $call['args']['body'] );
		$this->assertSame(
			array(
				'method'              => 'POST',
				'headers'             => array( 'Authorization' => 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), 'Accept' => 'application/json', 'Content-Type' => 'application/json' ),
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 1048577,
				'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
			),
			$call['args']
		);
		$this->assertSame(
			array(
				'cors_origin'        => self::ORIGIN,
				'timeout'            => 21600,
				'new_asset_settings' => array(
					'playback_policies' => array( 'public' ),
					'video_quality'     => 'basic',
					'meta'              => array( 'title' => 'Lesson 7' ),
					'passthrough'       => 'cueflag:upload:12',
				),
			),
			json_decode( $body, true )
		);
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( '', $this->logged() );
		$this->assertSame( array(), $this->transients, 'nothing about the upload is kept' );
	}

	public function test_create_upload_sends_every_option_in_mux_s_current_form(): void {
		$this->answer = static fn() => self::upload_created();
		Client::create_upload(
			self::upload_input(
				array(
					'cors_origin' => 'http://localhost:8080',
					'timeout'     => 60,
					'policy'      => 'signed',
					'quality'     => 'plus',
					'mp4'         => true,
					'captions'    => 'auto',
					'title'       => 'Week 1: Welcome',
					'creator_id'  => 'author-7',
					'external_id' => 'course-3/lesson-12',
					'passthrough' => 'cueflag:upload:1',
				)
			)
		);
		$body = $this->calls[0]['args']['body'];
		$this->assertSame(
			array(
				'cors_origin'        => 'http://localhost:8080',
				'timeout'            => 60,
				'new_asset_settings' => array(
					'playback_policies' => array( 'signed' ),
					'video_quality'     => 'plus',
					'static_renditions' => array( array( 'resolution' => 'highest' ) ),
					'inputs'            => array( array( 'generated_subtitles' => array( array( 'language_code' => 'auto' ) ) ) ),
					'meta'              => array( 'title' => 'Week 1: Welcome', 'creator_id' => 'author-7', 'external_id' => 'course-3/lesson-12' ),
					'passthrough'       => 'cueflag:upload:1',
				),
			),
			json_decode( $body, true )
		);
		// Never the deprecated forms.
		foreach ( array( 'mp4_support', '"playback_policy"', 'capped-1080p', '"url"' ) as $never ) {
			$this->assertStringNotContainsString( $never, $body );
		}
	}

	public function test_create_upload_sends_the_exact_body_for_every_combination_of_options(): void {
		$this->answer = static fn() => self::upload_created();
		$metas        = array(
			'none'     => array( array( 'title' => '', 'creator_id' => '', 'external_id' => '' ), null ),
			'title'    => array( array( 'title' => 'T', 'creator_id' => '', 'external_id' => '' ), array( 'title' => 'T' ) ),
			'ids only' => array( array( 'title' => '', 'creator_id' => 'c', 'external_id' => 'e' ), array( 'creator_id' => 'c', 'external_id' => 'e' ) ),
			'all'      => array( array( 'title' => 'T', 'creator_id' => 'c', 'external_id' => 'e' ), array( 'title' => 'T', 'creator_id' => 'c', 'external_id' => 'e' ) ),
		);
		$n = 0;
		foreach ( array( 'public', 'signed' ) as $policy ) {
			foreach ( array( 'basic', 'plus' ) as $quality ) {
				foreach ( array( false, true ) as $mp4 ) {
					foreach ( array( null, 'en', 'pt', 'auto' ) as $captions ) {
						foreach ( $metas as [ $meta, $sent_meta ] ) {
							$this->calls = array();
							$r           = Client::create_upload( self::upload_input( array( 'policy' => $policy, 'quality' => $quality, 'mp4' => $mp4, 'captions' => $captions ) + $meta ) );
							$this->assertSame( self::UPLOAD, $r['id'] );
							$settings = array( 'playback_policies' => array( $policy ), 'video_quality' => $quality );
							if ( $mp4 ) {
								$settings['static_renditions'] = array( array( 'resolution' => 'highest' ) );
							}
							if ( null !== $captions ) {
								$settings['inputs'] = array( array( 'generated_subtitles' => array( array( 'language_code' => $captions ) ) ) );
							}
							if ( null !== $sent_meta ) {
								$settings['meta'] = $sent_meta;
							}
							$settings['passthrough'] = 'cueflag:upload:12';
							$body                    = $this->calls[0]['args']['body'];
							$this->assertSame(
								array( 'cors_origin' => self::ORIGIN, 'timeout' => 21600, 'new_asset_settings' => $settings ),
								json_decode( $body, true ),
								"{$policy} {$quality} mp4:" . var_export( $mp4, true ) . ' captions:' . var_export( $captions, true )
							);
							$this->assertStringNotContainsString( 'mp4_support', $body );
							$this->assertStringNotContainsString( '"playback_policy"', $body );
							++$n;
						}
					}
				}
			}
		}
		$this->assertSame( 128, $n );
	}

	public function test_create_upload_ignores_keys_it_does_not_know_and_leaves_out_a_blank_passthrough(): void {
		$this->answer = static fn() => self::upload_created();
		Client::create_upload(
			self::upload_input(
				array(
					'new_asset_settings' => array( 'input' => 'https://evil.test/a.mp4' ),
					'url'                => 'https://evil.test/a.mp4',
					'test'               => true,
					'playback_policy'    => 'signed',
					'mp4_support'        => 'capped-1080p',
					'meta'               => array( 'secret' => 'x' ),
				)
			)
		);
		$this->assertSame(
			array(
				'cors_origin'        => self::ORIGIN,
				'timeout'            => 21600,
				'new_asset_settings' => array(
					'playback_policies' => array( 'public' ),
					'video_quality'     => 'basic',
					'meta'              => array( 'title' => 'Lesson 7' ),
					'passthrough'       => 'cueflag:upload:12',
				),
			),
			json_decode( $this->calls[0]['args']['body'], true )
		);
		// mp4 and captions may be left out; a blank or missing passthrough is too.
		foreach ( array( '', null ) as $passthrough ) {
			$this->calls = array();
			$input       = self::upload_input( array( 'passthrough' => $passthrough, 'title' => '' ) );
			unset( $input['mp4'], $input['captions'], $input['creator_id'], $input['external_id'] );
			$this->assertSame( self::UPLOAD, Client::create_upload( $input )['id'] );
			$this->assertSame(
				array( 'playback_policies' => array( 'public' ), 'video_quality' => 'basic' ),
				json_decode( $this->calls[0]['args']['body'], true )['new_asset_settings']
			);
		}
	}

	public function test_create_upload_cleans_text_of_controls_and_counts_code_points(): void {
		$this->answer = static fn() => self::upload_created();
		Client::create_upload( self::upload_input( array( 'title' => "Les\u{202E}son\u{0085} 7\n", 'creator_id' => "\u{2066}\u{2069}", 'external_id' => "ext\u{0000}-1" ) ) );
		$this->assertSame( array( 'title' => 'Lesson 7', 'external_id' => 'ext-1' ), json_decode( $this->calls[0]['args']['body'], true )['new_asset_settings']['meta'] );
		// At the limits exactly, in code points (each é is two bytes).
		$this->calls = array();
		Client::create_upload( self::upload_input( array( 'title' => str_repeat( 'é', 512 ), 'creator_id' => str_repeat( 'é', 128 ), 'external_id' => str_repeat( 'a', 128 ), 'passthrough' => str_repeat( 'é', 255 ) ) ) );
		$settings = json_decode( $this->calls[0]['args']['body'], true )['new_asset_settings'];
		$this->assertSame( 512, mb_strlen( $settings['meta']['title'] ) );
		$this->assertSame( 128, mb_strlen( $settings['meta']['creator_id'] ) );
		$this->assertSame( 128, strlen( $settings['meta']['external_id'] ) );
		$this->assertSame( 255, mb_strlen( $settings['passthrough'] ) );
	}

	public function test_create_upload_takes_each_caption_language_mux_lists(): void {
		$this->assertSame(
			array( 'en', 'es', 'it', 'pt', 'de', 'fr', 'pl', 'ru', 'nl', 'ca', 'tr', 'sv', 'uk', 'no', 'fi', 'sk', 'el', 'cs', 'hr', 'da', 'ro', 'bg', 'auto' ),
			Client::UPLOAD_CAPTION_LANGUAGES
		);
		$this->answer = static fn() => self::upload_created();
		foreach ( Client::UPLOAD_CAPTION_LANGUAGES as $language ) {
			$this->calls = array();
			Client::create_upload( self::upload_input( array( 'captions' => $language ) ) );
			$this->assertSame(
				array( array( 'generated_subtitles' => array( array( 'language_code' => $language ) ) ) ),
				json_decode( $this->calls[0]['args']['body'], true )['new_asset_settings']['inputs']
			);
		}
	}

	/** @return array<string, array{0: array}> */
	public static function bad_uploads(): array {
		return array(
			'origin with a path'      => array( array( 'cors_origin' => 'https://site.test/wp-admin/' ) ),
			'origin with a slash'     => array( array( 'cors_origin' => 'https://site.test/' ) ),
			'origin with a query'     => array( array( 'cors_origin' => 'https://site.test?x=1' ) ),
			'origin with a fragment'  => array( array( 'cors_origin' => 'https://site.test#x' ) ),
			'origin with a user'      => array( array( 'cors_origin' => 'https://u@site.test' ) ),
			'origin without scheme'   => array( array( 'cors_origin' => 'site.test' ) ),
			'origin of ftp'           => array( array( 'cors_origin' => 'ftp://site.test' ) ),
			'origin javascript'       => array( array( 'cors_origin' => 'javascript:alert(1)' ) ),
			'origin any'              => array( array( 'cors_origin' => '*' ) ),
			'origin null'             => array( array( 'cors_origin' => 'null' ) ),
			'origin empty'            => array( array( 'cors_origin' => '' ) ),
			'origin no host'          => array( array( 'cors_origin' => 'https://' ) ),
			'origin newline'          => array( array( 'cors_origin' => "https://site.test\n" ) ),
			'origin bad port'         => array( array( 'cors_origin' => 'https://site.test:99999' ) ),
			'origin port 0'           => array( array( 'cors_origin' => 'https://site.test:0' ) ),
			'origin empty port'       => array( array( 'cors_origin' => 'https://site.test:' ) ),
			'origin not text'         => array( array( 'cors_origin' => array( self::ORIGIN ) ) ),
			'origin missing'          => array( array( 'cors_origin' => null ) ),
			'timeout too short'       => array( array( 'timeout' => 59 ) ),
			'timeout too long'        => array( array( 'timeout' => 604801 ) ),
			'timeout as text'         => array( array( 'timeout' => '21600' ) ),
			'timeout as float'        => array( array( 'timeout' => 21600.0 ) ),
			'timeout missing'         => array( array( 'timeout' => null ) ),
			'policy drm'              => array( array( 'policy' => 'drm' ) ),
			'policy capitalised'      => array( array( 'policy' => 'Public' ) ),
			'policy missing'          => array( array( 'policy' => null ) ),
			'policy list'             => array( array( 'policy' => array( 'public' ) ) ),
			'quality premium'         => array( array( 'quality' => 'premium' ) ),
			'quality smart'           => array( array( 'quality' => 'smart' ) ),
			'quality missing'         => array( array( 'quality' => null ) ),
			'mp4 not a bool'          => array( array( 'mp4' => 'yes' ) ),
			'mp4 as 1'                => array( array( 'mp4' => 1 ) ),
			'captions unknown'        => array( array( 'captions' => 'ja' ) ),
			'captions capitalised'    => array( array( 'captions' => 'EN' ) ),
			'captions with region'    => array( array( 'captions' => 'en-US' ) ),
			'captions word'           => array( array( 'captions' => 'english' ) ),
			'captions blank'          => array( array( 'captions' => '' ) ),
			'captions true'           => array( array( 'captions' => true ) ),
			'title too long'          => array( array( 'title' => str_repeat( 'é', 513 ) ) ),
			'title not text'          => array( array( 'title' => array( 'x' ) ) ),
			'title bad utf-8'         => array( array( 'title' => "\xC3\x28" ) ),
			'creator id too long'     => array( array( 'creator_id' => str_repeat( 'a', 129 ) ) ),
			'creator id not text'     => array( array( 'creator_id' => 7 ) ),
			'external id too long'    => array( array( 'external_id' => str_repeat( 'é', 129 ) ) ),
			'external id bad utf-8'   => array( array( 'external_id' => "\xFF" ) ),
			'passthrough too long'    => array( array( 'passthrough' => str_repeat( 'a', 256 ) ) ),
			'passthrough not text'    => array( array( 'passthrough' => array( 'cueflag:upload:12' ) ) ),
		);
	}

	#[DataProvider( 'bad_uploads' )]
	public function test_create_upload_refuses_what_it_cant_send_without_asking( array $over ): void {
		$r = Client::create_upload( self::upload_input( $over ) );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'bad_upload', $r->get_error_code() );
		$this->assertSame( Client::message( 'bad_upload' ), $r->get_error_message() );
		$this->assertSame( 'bad_upload', Client::last_error() );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( '', $this->logged() );
	}

	public function test_create_upload_takes_any_plain_origin(): void {
		$this->answer = static fn() => self::upload_created();
		foreach ( array( 'https://site.test', 'http://localhost', 'http://localhost:8080', 'https://www.example.co.uk:443', 'http://127.0.0.1:8881', 'http://[::1]:8080', 'https://my-site.localhost', 'https://site.test:65535' ) as $origin ) {
			$this->calls = array();
			$this->assertSame( self::UPLOAD, Client::create_upload( self::upload_input( array( 'cors_origin' => $origin ) ) )['id'], $origin );
			$this->assertSame( $origin, json_decode( $this->calls[0]['args']['body'], true )['cors_origin'] );
		}
	}

	/** @return array<string, array{0: array|\WP_Error, 1: string, 2: string}> */
	public static function upload_write_failures(): array {
		$mux = '{"error":{"type":"invalid_parameters","messages":["Mux says ' . self::UPLOAD_URL . ' for https://site.test is bad"]}}';
		return array(
			'400'       => array( self::raw( 400, $mux ), 'rejected', '400' ),
			'422'       => array( self::raw( 422, $mux ), 'rejected', '422' ),
			'401'       => array( self::raw( 401, $mux ), 'unauthorized', '401' ),
			'403'       => array( self::raw( 403, $mux ), 'read_only', '403' ),
			// A 404 can't mean "no such upload" for a POST: Mux's path moved, or a proxy answered.
			'404'       => array( self::raw( 404, $mux ), 'bad_response', '404' ),
			'409'       => array( self::raw( 409, $mux ), 'bad_response', '409' ),
			'429'       => array( self::raw( 429, $mux, array( 'retry-after' => '30' ) ), 'rate_limited', '429' ),
			'500'       => array( self::raw( 500, $mux ), 'unavailable', '500' ),
			'503'       => array( self::raw( 503, '' ), 'unavailable', '503' ),
			'301'       => array( self::raw( 301, '', array( 'location' => 'https://evil.test/' ) ), 'bad_response', '301' ),
			'307'       => array( self::raw( 307, '', array( 'location' => 'https://api.mux.com/x' ) ), 'bad_response', '307' ),
			'202'       => array( self::upload_created( array(), 202 ), 'bad_response', '202' ),
			'no answer' => array( new \WP_Error( 'http_request_failed', 'cURL error 28 for ' . self::UPLOAD_URL ), 'unavailable', '0' ),
		);
	}

	#[DataProvider( 'upload_write_failures' )]
	public function test_a_failed_create_upload_is_a_fixed_code_never_mux_s_words( array|\WP_Error $answer, string $code, string $status ): void {
		$this->answer = static fn() => $answer;
		$r            = Client::create_upload( self::upload_input() );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertSame( Client::message( $code ), $r->get_error_message() );
		$this->assertSame( '', $r->get_error_data() );
		$this->assertSame( $code, Client::last_error() );
		$this->assertCount( 1, $this->calls, 'one request: redirects are never followed' );
		$this->assertSame( "Cueflag: the Mux API answered {$code} (HTTP {$status}).", preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
		$this->assert_upload_kept_nowhere();
	}

	/** @return array<string, array{0: array}> */
	public static function bad_upload_answers(): array {
		return array(
			'204'            => array( self::raw( 204, '' ) ),
			'no data'        => array( self::json( 201, array( 'id' => self::UPLOAD, 'url' => self::UPLOAD_URL ) ) ),
			'no id'          => array( self::upload_created( array( 'id' => null ) ) ),
			'odd id'         => array( self::upload_created( array( 'id' => '../x' ) ) ),
			'long id'        => array( self::upload_created( array( 'id' => str_repeat( 'a', 129 ) ) ) ),
			'no url'         => array( self::upload_created( array( 'url' => null ) ) ),
			'url not text'   => array( self::upload_created( array( 'url' => array( self::UPLOAD_URL ) ) ) ),
			'http url'       => array( self::upload_created( array( 'url' => 'http://storage.googleapis.com/up?Signature=s3cr3t' ) ) ),
			'javascript url' => array( self::upload_created( array( 'url' => 'javascript:alert(1)' ) ) ),
			'no host'        => array( self::upload_created( array( 'url' => 'https:///up?Signature=s3cr3t' ) ) ),
			'space in url'   => array( self::upload_created( array( 'url' => 'https://storage.googleapis.com/a b?Signature=s3cr3t' ) ) ),
			'newline in url' => array( self::upload_created( array( 'url' => self::UPLOAD_URL . "\n" ) ) ),
			'long url'       => array( self::upload_created( array( 'url' => 'https://storage.googleapis.com/' . str_repeat( 'a', 4066 ) ) ) ),
			'html'           => array( self::raw( 201, '<html>' . self::UPLOAD_URL . '</html>' ) ),
			'too long'       => array( self::raw( 201, '{"data":{"id":"' . self::UPLOAD . '","url":"' . self::UPLOAD_URL . '","pad":"' . str_repeat( 'x', 1048576 ) . '"}}' ) ),
		);
	}

	#[DataProvider( 'bad_upload_answers' )]
	public function test_a_create_upload_answer_that_cant_be_used_is_bad_response( array $answer ): void {
		$this->answer = static fn() => $answer;
		$r            = Client::create_upload( self::upload_input() );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'bad_response', $r->get_error_code() );
		$this->assertSame( 'bad_response', Client::last_error() );
		$this->assertStringNotContainsString( 'storage.googleapis', serialize( $r ) );
		$this->assert_upload_kept_nowhere();
	}

	public function test_a_create_upload_answer_at_the_limits_is_taken(): void {
		$url          = 'https://storage.googleapis.com/' . str_repeat( 'a', 4096 - 31 );
		$this->answer = static fn() => self::upload_created( array( 'url' => $url ), 200 );
		$this->assertSame( 4096, strlen( $url ) );
		$this->assertSame( array( 'id' => self::UPLOAD, 'url' => $url, 'timeout' => 21600 ), Client::create_upload( self::upload_input() ) );
		// A timeout Mux didn't give back (or gave oddly) is the one asked for.
		foreach ( array( null, '600', 59, 0 ) as $odd ) {
			$this->answer = static fn() => self::upload_created( array( 'timeout' => $odd ) );
			$this->assertSame( 3600, Client::create_upload( self::upload_input( array( 'timeout' => 3600 ) ) )['timeout'], var_export( $odd, true ) );
		}
		$this->answer = static fn() => self::upload_created( array( 'timeout' => 7200 ) );
		$this->assertSame( 7200, Client::create_upload( self::upload_input( array( 'timeout' => 3600 ) ) )['timeout'] );
	}

	public function test_a_create_upload_403_is_read_only_and_stores_no_as_other_writes_do(): void {
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		$this->answer                           = static fn() => self::raw( 403, '{"error":{"type":"forbidden"}}' );
		$this->assertSame( 'read_only', Client::create_upload( self::upload_input() )->get_error_code() );
		$this->assertSame( array( 'value' => 'no', 'ttl' => 12 * HOUR_IN_SECONDS ), $this->transients[ $this->write_key() ] );
		$this->assertSame( 'no', Client::write_access() );
		$this->assertCount( 1, $this->calls );
	}

	public function test_a_create_upload_body_that_cant_be_encoded_is_bad_upload_and_nothing_is_sent(): void {
		// upload_body() lets only plain UTF-8 through, so only a failing encoder (json_encode is
		// redefinable through patchwork.json) can reach this: it's bad_upload, not a track's code.
		Functions\when( 'json_encode' )->alias( static fn() => throw new \JsonException( 'Malformed UTF-8 characters' ) );
		$r = Client::create_upload( self::upload_input() );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'bad_upload', $r->get_error_code() );
		$this->assertSame( Client::message( 'bad_upload' ), $r->get_error_message() );
		$this->assertSame( 'bad_upload', Client::last_error() );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( '', $this->logged() );
	}

	public function test_create_upload_draws_on_the_post_bucket(): void {
		$env = self::env();
		// A 429 holds POSTs only.
		$this->answer = static fn() => self::raw( 429, '', array( 'retry-after' => '45' ) );
		$this->assertSame( 'rate_limited', Client::create_upload( self::upload_input() )->get_error_code() );
		$this->assertSame( 45, $this->transients[ 'cueflag_mux_' . $env . '__hold_post' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '__hold', $this->transients );
		// A POST hold stops it before it asks; a GET hold doesn't.
		$this->calls = array();
		$this->assertSame( 'rate_limited', Client::create_upload( self::upload_input() )->get_error_code() );
		$this->assertSame( array(), $this->calls );
		unset( $this->transients[ 'cueflag_mux_' . $env . '__hold_post' ] );
		$this->transients[ 'cueflag_mux_' . $env . '__hold' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->answer                                         = static fn() => self::upload_created();
		$this->assertSame( self::UPLOAD, Client::create_upload( self::upload_input() )['id'] );
		$this->assertCount( 1, $this->calls );
		// No credentials: nothing asked.
		$this->calls = array();
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'not_configured', Client::create_upload( self::upload_input() )->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	// upload()

	public function test_upload_reads_the_upload_and_never_returns_its_url(): void {
		$this->answer = static fn() => self::upload_status();
		$r            = Client::upload( self::UPLOAD );
		$this->assertSame( array( 'status' => 'waiting', 'asset_id' => null, 'error_type' => null ), $r );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'https://api.mux.com/video/v1/uploads/' . self::UPLOAD, $this->calls[0]['url'] );
		$this->assertSame( 'GET', $this->calls[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->calls[0]['args'] );
		$this->assertSame( 0, $this->calls[0]['args']['redirection'] );
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( array(), $this->transients, 'nothing about the upload is kept' );
		$this->assertSame( '', $this->logged() );
	}

	/** @return array<string, array{0: array, 1: array}> */
	public static function upload_states(): array {
		$error = array( 'type' => 'invalid_input', 'message' => 'Mux says the file at ' . self::UPLOAD_URL . ' is bad' );
		return array(
			'waiting'                 => array( array( 'status' => 'waiting', 'asset_id' => 'As00early', 'error' => $error ), array( 'status' => 'waiting', 'asset_id' => null, 'error_type' => null ) ),
			'asset created'           => array( array( 'status' => 'asset_created', 'asset_id' => self::ASSET ), array( 'status' => 'asset_created', 'asset_id' => self::ASSET, 'error_type' => null ) ),
			'asset created, an error' => array( array( 'status' => 'asset_created', 'asset_id' => self::ASSET, 'error' => $error ), array( 'status' => 'asset_created', 'asset_id' => self::ASSET, 'error_type' => null ) ),
			'errored'                 => array( array( 'status' => 'errored', 'error' => $error ), array( 'status' => 'errored', 'asset_id' => null, 'error_type' => 'invalid_input' ) ),
			'errored, an asset'       => array( array( 'status' => 'errored', 'asset_id' => self::ASSET, 'error' => $error ), array( 'status' => 'errored', 'asset_id' => null, 'error_type' => 'invalid_input' ) ),
			'errored, odd type'       => array( array( 'status' => 'errored', 'error' => array( 'type' => 'Bad Input!', 'message' => 'x' ) ), array( 'status' => 'errored', 'asset_id' => null, 'error_type' => null ) ),
			'errored, no error'       => array( array( 'status' => 'errored' ), array( 'status' => 'errored', 'asset_id' => null, 'error_type' => null ) ),
			'cancelled'               => array( array( 'status' => 'cancelled' ), array( 'status' => 'cancelled', 'asset_id' => null, 'error_type' => null ) ),
			'timed out'               => array( array( 'status' => 'timed_out' ), array( 'status' => 'timed_out', 'asset_id' => null, 'error_type' => null ) ),
		);
	}

	#[DataProvider( 'upload_states' )]
	public function test_upload_answers_its_status_trimmed_to_the_allow_list( array $data, array $expected ): void {
		$this->answer = static fn() => self::upload_status( $data );
		$r            = Client::upload( self::UPLOAD );
		$this->assertSame( $expected, $r );
		$this->assertStringNotContainsString( 'Mux says', serialize( $r ) );
		$this->assert_upload_kept_nowhere();
	}

	/** @return array<string, array{0: array}> */
	public static function bad_upload_states(): array {
		return array(
			'no status'                => array( array( 'status' => null ) ),
			'unknown status'           => array( array( 'status' => 'finished' ) ),
			'capitalised status'       => array( array( 'status' => 'Waiting' ) ),
			'status list'              => array( array( 'status' => array( 'waiting' ) ) ),
			'created without an asset' => array( array( 'status' => 'asset_created' ) ),
			'created, odd asset'       => array( array( 'status' => 'asset_created', 'asset_id' => '../assets' ) ),
			'created, long asset'      => array( array( 'status' => 'asset_created', 'asset_id' => str_repeat( 'a', 129 ) ) ),
		);
	}

	#[DataProvider( 'bad_upload_states' )]
	public function test_an_upload_answer_that_cant_be_read_is_bad_response( array $data ): void {
		$this->answer = static fn() => self::upload_status( $data );
		$this->assertSame( 'bad_response', Client::upload( self::UPLOAD )->get_error_code() );
		$this->assertSame( 'Cueflag: the Mux API answered bad_response (HTTP 200).', preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
		$this->assert_upload_kept_nowhere();
	}

	public function test_upload_failures_are_fixed_codes(): void {
		$mux = '{"error":{"messages":["Mux says ' . self::UPLOAD_URL . '"]}}';
		foreach ( array( 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 400 => 'bad_response', 500 => 'unavailable', 302 => 'bad_response', 201 => 'bad_response' ) as $status => $code ) {
			Client::reset();
			$this->answer = static fn() => self::raw( $status, $mux, array( 'location' => 'https://evil.test/' ) );
			$r            = Client::upload( self::UPLOAD );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( $code, $r->get_error_code(), (string) $status );
			$this->assertSame( Client::message( $code ), $r->get_error_message() );
			$this->assertSame( $code, Client::last_error() );
		}
		$this->assertStringNotContainsString( 'not_found', $this->logged(), 'an upload Mux doesn\'t have isn\'t logged' );
		// A GET's 403 says nothing about writing.
		$this->assertArrayNotHasKey( $this->write_key(), $this->transients );
		$this->answer = static fn() => self::raw( 200, '{"data":{"status":"waiting","pad":"' . str_repeat( 'x', 1048576 ) . '"}}' );
		$this->assertSame( 'bad_response', Client::upload( self::UPLOAD )->get_error_code() );
		$this->answer = static fn() => new \WP_Error( 'http_request_failed', 'cURL error 28 for ' . self::UPLOAD );
		$this->assertSame( 'unavailable', Client::upload( self::UPLOAD )->get_error_code() );
		$this->assertCount( 9, $this->calls );
		$this->assert_upload_kept_nowhere();
	}

	public function test_upload_draws_on_the_get_bucket_and_refuses_bad_ids_without_asking(): void {
		$env = self::env();
		foreach ( array( '', 'a/b', '../uploads', str_repeat( 'a', 129 ), 'Up00 x', 'Up00x?y=1', 'Up00_x' ) as $bad ) {
			$this->assertSame( 'not_found', Client::upload( $bad )->get_error_code(), $bad );
		}
		$this->assertSame( array(), $this->calls );
		$this->answer = static fn() => self::raw( 429, '', array( 'retry-after' => '30' ) );
		$this->assertSame( 'rate_limited', Client::upload( self::UPLOAD )->get_error_code() );
		$this->assertSame( 30, $this->transients[ 'cueflag_mux_' . $env . '__hold' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '__hold_post', $this->transients );
		$this->calls = array();
		$this->assertSame( 'rate_limited', Client::upload( self::UPLOAD )->get_error_code() );
		$this->assertSame( array(), $this->calls );
		unset( $this->transients[ 'cueflag_mux_' . $env . '__hold' ] );
		$this->transients[ 'cueflag_mux_' . $env . '__hold_post' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->answer = static fn() => self::upload_status();
		$this->assertSame( 'waiting', Client::upload( self::UPLOAD )['status'] );
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'not_configured', Client::upload( self::UPLOAD )->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	// cancel_upload()

	public function test_cancel_upload_puts_the_cancel_and_a_200_is_done(): void {
		$this->answer = static fn() => self::upload_status( array( 'status' => 'cancelled' ) );
		$this->assertTrue( Client::cancel_upload( self::UPLOAD ) );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'https://api.mux.com/video/v1/uploads/' . self::UPLOAD . '/cancel', $this->calls[0]['url'] );
		$this->assertSame( 'PUT', $this->calls[0]['args']['method'] );
		$this->assertArrayNotHasKey( 'body', $this->calls[0]['args'] );
		$this->assertArrayNotHasKey( 'Content-Type', $this->calls[0]['args']['headers'] );
		$this->assertSame( 0, $this->calls[0]['args']['redirection'] );
		$this->assertSame( '', Client::last_error() );
		$this->assertSame( array(), $this->transients );
		$this->assertSame( '', $this->logged() );
		// Its body is never read: nothing in it is used.
		foreach ( array( self::raw( 200, '' ), self::raw( 200, '<html>Mux says</html>' ) ) as $answer ) {
			$this->answer = static fn() => $answer;
			$this->assertTrue( Client::cancel_upload( self::UPLOAD ) );
		}
		// An upload Mux doesn't have is already gone: done, and not logged.
		$this->answer = static fn() => self::raw( 404, '{"error":{"type":"not_found"}}' );
		$this->assertTrue( Client::cancel_upload( self::UPLOAD ) );
		$this->assertSame( '', $this->logged() );
	}

	public function test_a_cancel_403_is_too_late_and_leaves_write_access_as_it_was(): void {
		$this->answer = static fn() => self::raw( 403, '{"error":{"type":"forbidden","messages":["Cancellation no longer possible"]}}' );
		foreach ( array( 'yes', 'unknown', null ) as $known ) {
			Client::reset();
			if ( null === $known ) {
				unset( $this->transients[ $this->write_key() ] );
			} else {
				$this->transients[ $this->write_key() ] = array( 'value' => $known, 'ttl' => 1 );
			}
			$r = Client::cancel_upload( self::UPLOAD );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( 'too_late', $r->get_error_code() );
			$this->assertSame( Client::message( 'too_late' ), $r->get_error_message() );
			$this->assertSame( 'too_late', Client::last_error() );
			if ( null === $known ) {
				$this->assertArrayNotHasKey( $this->write_key(), $this->transients, 'nothing learned about the token' );
			} else {
				$this->assertSame( array( 'value' => $known, 'ttl' => 1 ), $this->transients[ $this->write_key() ], 'nothing learned about the token' );
			}
		}
		$this->transients[ $this->write_key() ] = array( 'value' => 'yes', 'ttl' => 1 );
		Client::cancel_upload( self::UPLOAD );
		$this->assertSame( 'yes', Client::known_write_access() );
		$this->assertSame( '', $this->logged(), 'an expected race, as a 404 is: not logged' );
		$this->assert_upload_kept_nowhere();
		// And the 403 rule for the other writes still holds.
		$this->answer = static fn() => self::raw( 403, '' );
		$this->assertSame( 'read_only', Client::delete_track( self::ASSET, self::TRACK )->get_error_code() );
		$this->assertSame( 'no', Client::known_write_access() );
	}

	public function test_cancel_upload_failures_are_fixed_codes(): void {
		$mux = '{"error":{"messages":["Mux says ' . self::UPLOAD_URL . '"]}}';
		foreach ( array( 400 => 'rejected', 422 => 'rejected', 401 => 'unauthorized', 409 => 'bad_response', 500 => 'unavailable', 503 => 'unavailable', 307 => 'bad_response', 201 => 'bad_response', 204 => 'bad_response' ) as $status => $code ) {
			Client::reset();
			file_put_contents( $this->log, '' );
			$this->answer = static fn() => self::raw( $status, $mux, array( 'location' => 'https://evil.test/' ) );
			$r            = Client::cancel_upload( self::UPLOAD );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( $code, $r->get_error_code(), (string) $status );
			$this->assertSame( Client::message( $code ), $r->get_error_message() );
			$this->assertSame( "Cueflag: the Mux API answered {$code} (HTTP {$status}).", preg_replace( '/^\[[^\]]+\] /', '', trim( $this->logged() ) ) );
			$this->assert_upload_kept_nowhere();
		}
		$this->assertArrayNotHasKey( $this->write_key(), $this->transients );
		$this->assertCount( 9, $this->calls, 'one request each: redirects are never followed' );
	}

	public function test_cancel_upload_draws_on_the_get_bucket_and_refuses_bad_ids_without_asking(): void {
		$env = self::env();
		foreach ( array( '', 'a/b', '../uploads', str_repeat( 'a', 129 ), 'Up00 x', 'Up00x/cancel' ) as $bad ) {
			$this->assertSame( 'not_found', Client::cancel_upload( $bad )->get_error_code(), $bad );
		}
		$this->assertSame( array(), $this->calls );
		// A PUT draws on the bucket of 100, as GET and DELETE do.
		$this->answer = static fn() => self::raw( 429, '', array( 'retry-after' => '40' ) );
		$this->assertSame( 'rate_limited', Client::cancel_upload( self::UPLOAD )->get_error_code() );
		$this->assertSame( 40, $this->transients[ 'cueflag_mux_' . $env . '__hold' ]['ttl'] );
		$this->assertArrayNotHasKey( 'cueflag_mux_' . $env . '__hold_post', $this->transients );
		$this->assertFalse( Client::would_request( self::PB ), 'lookups wait too' );
		$this->calls = array();
		$this->assertSame( 'rate_limited', Client::cancel_upload( self::UPLOAD )->get_error_code() );
		$this->assertSame( array(), $this->calls );
		unset( $this->transients[ 'cueflag_mux_' . $env . '__hold' ] );
		$this->transients[ 'cueflag_mux_' . $env . '__hold_post' ] = array( 'value' => 1, 'ttl' => 20 );
		$this->answer = static fn() => self::raw( 200, '' );
		$this->assertTrue( Client::cancel_upload( self::UPLOAD ) );
		Credentials::reset();
		$this->credentials = null;
		$this->assertSame( 'not_configured', Client::cancel_upload( self::UPLOAD )->get_error_code() );
		$this->assertCount( 1, $this->calls );
	}

	// forget()

	public function test_forget_makes_the_next_lookup_ask_mux(): void {
		$this->answers( self::playback(), self::asset( array( 'status' => 'preparing', 'duration' => null ) ) );
		Client::lookup( self::PB );
		Client::lookup( 'Pb00other' );
		$key   = 'cueflag_mux_' . self::env() . '_' . self::PB;
		$other = 'cueflag_mux_' . self::env( 'cueflagtestid0002' ) . '_' . self::PB;
		$this->transients[ $other ]           = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->transients[ $other . '_good' ] = array( 'value' => array( 'id' => self::PB, 'data' => self::GOOD ), 'ttl' => 1 );
		$this->transients[ $key . '_q' ]      = array( 'value' => 1, 'ttl' => 1 );
		$this->assertCount( 4, $this->calls );
		Client::forget( self::PB );
		$this->assertArrayNotHasKey( $key, $this->transients );
		$this->assertArrayNotHasKey( $key . '_good', $this->transients );
		$this->assertArrayNotHasKey( $key . '_q', $this->transients, 'a render may schedule a lookup again at once' );
		$this->assertArrayHasKey( 'cueflag_mux_' . self::env() . '_Pb00other', $this->transients, 'another ID is untouched' );
		$this->assertArrayHasKey( $other, $this->transients, 'another environment is untouched' );
		$this->assertArrayHasKey( $other . '_good', $this->transients );
		$this->assertSame( array(), array_slice( $this->calls, 4 ), 'forget() itself asks nothing' );
		// The next lookup asks Mux, and learns the duration.
		$this->answers( self::playback(), self::asset() );
		$this->assertSame( self::GOOD, Client::lookup( self::PB ) );
		$this->assertCount( 6, $this->calls );
	}

	public function test_forget_leaves_last_error_alone_and_does_nothing_without_credentials_or_a_valid_id(): void {
		Client::assets( 'a b' );
		$this->transients = array( 'x' => array( 'value' => 1, 'ttl' => 1 ) );
		Client::forget( 'bad/id' );
		Client::forget( '' );
		$this->assertSame( 'bad_cursor', Client::last_error() );
		Credentials::reset();
		$this->credentials = null;
		Client::forget( self::PB );
		$this->assertSame( 'bad_cursor', Client::last_error() );
		$this->assertSame( array( 'x' => array( 'value' => 1, 'ttl' => 1 ) ), $this->transients );
		$this->assertSame( array(), $this->calls );
	}

	// All three, together.

	public function test_every_upload_request_goes_to_api_mux_com_only_and_the_url_only_to_the_caller(): void {
		$this->answer = static fn( string $url, string $method ) => match ( $method ) {
			'POST'  => self::upload_created(),
			'PUT'   => self::raw( 403, '{"error":{"messages":["' . self::UPLOAD_URL . '"]}}' ),
			default => self::upload_status( array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) ),
		};
		$created = Client::create_upload( self::upload_input() );
		$this->assertSame( self::UPLOAD_URL, $created['url'] );
		$status = Client::upload( self::UPLOAD );
		Client::cancel_upload( self::UPLOAD );
		$this->assertSame( array( 'POST', 'GET', 'PUT' ), array_map( static fn( $c ) => $c['args']['method'], $this->calls ) );
		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( 'https://api.mux.com/video/v1/uploads', $call['url'] );
			$this->assertSame( 'api.mux.com', parse_url( $call['url'], PHP_URL_HOST ) );
			$this->assertSame( 0, $call['args']['redirection'] );
		}
		$this->assertStringNotContainsString( 'storage.googleapis', serialize( $status ) );
		$this->assertSame( '', $this->logged(), 'too_late is an expected race: not logged' );
		$this->assert_upload_kept_nowhere();
		$this->assertSame( array(), $this->transients );
	}

	public function test_the_upload_codes_have_fixed_messages(): void {
		foreach ( array( 'bad_upload', 'too_late' ) as $code ) {
			$this->assertNotSame( Client::message( 'bad_response' ), Client::message( $code ), $code );
			$this->assertContains( $code, Client::ERRORS );
		}
		$this->assertNotSame( Client::message( 'rejected' ), Client::message( 'bad_upload' ) );
		$this->assertStringNotContainsString( 'Mux', Client::message( 'bad_upload' ) );
		// Mux answers 403 for an upload that's cancelled, timed out or errored too: nothing about why.
		$this->assertSame( 'That upload can no longer be cancelled.', Client::message( 'too_late' ) );
		$this->assertStringContainsString( 'upload', Client::message( 'read_only' ) );
	}
}
