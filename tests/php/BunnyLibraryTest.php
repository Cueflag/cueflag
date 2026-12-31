<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Admin;
use Cueflag\Bunny\Client;
use Cueflag\Bunny\Credentials;
use Cueflag\Bunny\Routes;
use Cueflag\Bunny\Signer;
use Cueflag\Bunny\Uploads;
use Cueflag\Captions;
use Cueflag\Captions\BunnyStream;
use Cueflag\Fetch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** Bunny's API: the library list, lookups and uploads. Fake keys only; nothing leaves the machine. */
final class BunnyLibraryTest extends TestCase {
	private const KEY   = 'fake-bunny-api-key-0123456789abcdef';
	private const VIDEO = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
	private const API   = 'https://video.bunnycdn.com/library/7/videos';

	/** @var array<string, mixed> */
	private array $store = array();
	/** @var list<array{0: string, 1: ?array, 2: array}> "METHOD url", the body, the arguments */
	private array $asked = array();
	/** @var list<array{0: int, 1: int|string}|callable> the answers to come: [ status, body, headers? ] */
	private array $answers = array();
	/** @var array<string, mixed> what add_option() stored */
	private array $options = array();
	/** @var list<array> scheduled events */
	private array $events = array();
	/** @var array<string, bool> */
	private array $caps = array();
	private int $user = 5;
	private array $settings = array( 'bunny_zone' => 'vz-1', 'bunny_library' => '7' );

	protected function setUp(): void {
		parent::setUp();
		$this->caps = array( 'edit_posts' => true, 'edit_others_posts' => true, 'upload_files' => true, 'edit_post' => true );
		Functions\when( 'get_option' )->alias( fn() => $this->settings );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $k, $v ) {
			$this->assertLessThanOrEqual( 172, strlen( $k ) );
			$this->store[ $k ] = $v;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function ( $k ) {
			unset( $this->store[ $k ], $this->options[ '_transient_' . $k ] );
			return true;
		} );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'add_option' )->alias( function ( $k, $v ) { // the database's: a second INSERT of the same row changes nothing
			if ( isset( $this->options[ $k ] ) ) {
				return false;
			}
			$this->options[ $k ] = $v;
			return true;
		} );
		Functions\when( 'wp_clear_scheduled_hook' )->alias( function ( $hook, $args ) {
			$this->events = array_values( array_filter( $this->events, static fn( $e ) => array( $hook, $args ) !== array( $e[1], $e[2] ) ) );
			return 1;
		} );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias( function ( ...$event ) {
			$this->events[] = $event;
			return true;
		} );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $this->caps[ $cap ] ?? false );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->user > 0 );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( $s ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_remote_request' )->alias( function ( $url, $args ) {
			$this->asked[] = array( $args['method'] . ' ' . $url, isset( $args['body'] ) ? json_decode( $args['body'], true ) : null, $args );
			$answer        = array_shift( $this->answers ) ?? array( 500, '' );
			return is_callable( $answer ) ? $answer() : $answer;
		} );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r[0] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r[1] ) ? (string) json_encode( $r[1] ) : $r[1] );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => $r[2][ $h ] ?? '' );
		Functions\when( 'rest_convert_error_to_response' )->alias( static fn( \WP_Error $e ) => new \WP_REST_Response(
			array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message() ),
			(int) ( $e->get_error_data()['status'] ?? 500 )
		) );
		ini_set( 'error_log', '/dev/null' );
	}

	protected function tearDown(): void {
		ini_restore( 'error_log' );
		Admin::$stop = null;
		unset( $_POST['video'] );
		parent::tearDown();
	}

	private function connect(): void {
		Filters\expectApplied( 'cueflag_bunny_credentials' )->andReturn( new Credentials( '7', self::KEY ) );
	}

	private static function video( array $over = array() ): array {
		return $over + array(
			'guid' => self::VIDEO, 'title' => "Lesson \u{202E}one", 'length' => 61, 'status' => 4, 'encodeProgress' => 100, 'dateUploaded' => '2026-12-01T10:00:00.123',
			'captions' => array( array( 'srclang' => 'fr', 'label' => 'French' ), array( 'srclang' => '../x' ) ),
			'chapters' => array( array( 'title' => 'Start', 'start' => 0, 'end' => 30 ), array( 'title' => '', 'start' => 30 ) ),
			'videoLibraryId' => 7, 'secretField' => 'x',
		);
	}

	private function request( array $params = array(), array $path = array() ): \WP_REST_Request {
		$r = new \WP_REST_Request( 'GET', '/' );
		$r->set_url_params( $path );
		$r->set_query_params( $params );
		return $r;
	}

	private function code( mixed $r ): string {
		return $r instanceof \WP_Error ? $r->get_error_code() . ':' . $r->get_error_data()['status'] : ( $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok' );
	}

	// ---- keys ----------------------------------------------------------------------------------------

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_key_needs_a_library_and_a_zone(): void {
		define( 'CUEFLAG_BUNNY_API_KEY', self::KEY );
		$this->assertSame( '7', Credentials::from_config()->library );
		foreach ( array( 'bunny_library' => 'library', 'bunny_zone' => 'zone' ) as $setting => $problem ) {
			$was                        = $this->settings;
			$this->settings[ $setting ] = '';
			Credentials::reset();
			$this->assertNull( Credentials::from_config() );
			$this->assertSame( $problem, Credentials::problem() );
			$this->settings = $was;
		}
	}

	public function test_nothing_set_up_is_no_problem_and_asks_nothing(): void {
		$this->assertNull( Credentials::from_config() );
		$this->assertSame( '', Credentials::problem() );
		$this->assertNull( Client::cached( self::VIDEO ) );
		$this->assertSame( 'cueflag_bunny_not_configured:503', $this->code( Routes::browse( $this->request() ) ) );
		$this->assertSame( array( array(), array() ), array( $this->asked, $this->events ) );
	}

	public function test_nothing_that_prints_the_credentials_shows_the_key(): void {
		$c    = new Credentials( '7', self::KEY );
		$seen = print_r( $c, true ) . var_export( $c, true ) . json_encode( $c ) . $c->environment() . $c->key_id();
		$this->assertFalse( str_contains( $seen, substr( self::KEY, 0, 10 ) ), 'the key was printed' );
	}

	// ---- lookups -------------------------------------------------------------------------------------

	public function test_a_lookup_keeps_only_the_fields_cueflag_uses_and_is_cached(): void {
		$this->connect();
		$this->answers = array( array( 200, self::video() ) );
		$expected      = array(
			'id' => self::VIDEO, 'title' => 'Lesson one', 'length' => 61, 'status' => 'ready', 'progress' => 100, 'created_at' => 1796119200,
			'captions' => array( 'fr' ), 'chapters' => array( array( 'time' => 0, 'title' => 'Start' ) ),
		);
		$expected['created_at'] = strtotime( '2026-12-01T10:00:00Z' );
		$this->assertSame( $expected, Client::lookup( self::VIDEO ) );
		$this->assertSame( $expected, Client::lookup( self::VIDEO ) );
		$this->assertSame( $expected, Client::known( 'bunny:vz-1/' . self::VIDEO ) );
		$this->assertCount( 1, $this->asked );
		$this->assertSame( 'GET ' . self::API . '/' . self::VIDEO, $this->asked[0][0] );
		$this->assertSame( array( 0, self::KEY ), array( $this->asked[0][2]['redirection'], $this->asked[0][2]['headers']['AccessKey'] ) );
		$this->assertFalse( str_contains( serialize( $this->store ), self::KEY ), 'the cache holds the key' );
	}

	public function test_a_page_render_never_asks_and_schedules_one_lookup(): void {
		$this->connect();
		$media = 'bunny:vz-1/' . self::VIDEO;
		$this->assertFalse( Client::pending( 'bunny:vz-2/' . self::VIDEO ) );
		$this->assertNull( Client::known( $media ) );
		$this->assertTrue( Client::pending( $media ) );
		$this->assertNull( Client::known( $media ) );
		$this->assertNull( Client::known( 'bunny:vz-2/' . self::VIDEO ) ); // another library
		$this->assertSame( array(), $this->asked );
		$this->assertCount( 1, $this->events );
		$this->assertSame( array( Client::HOOK, array( self::VIDEO ) ), array_slice( $this->events[0], 1 ) );
		$this->answers = array( array( 200, self::video() ) );
		Client::scheduled( self::VIDEO );
		$this->assertFalse( Client::pending( $media ) );
		Client::scheduled( '../7' );
		$this->assertCount( 1, $this->asked );
	}

	/** @return array<string, array{0: int, 1: string}> */
	public static function failures(): array {
		return array( '401' => array( 401, 'unauthorized' ), '404' => array( 404, 'not_found' ), '429' => array( 429, 'rate_limited' ), '500' => array( 500, 'unavailable' ), '302' => array( 302, 'bad_response' ), 'not JSON' => array( 200, 'bad_response' ) );
	}

	#[DataProvider( 'failures' )]
	public function test_a_failure_is_a_fixed_code_and_waits( int $status, string $code ): void {
		$this->connect();
		$this->answers = array( array( $status, 'Bunny said something secret' ) );
		$response      = Routes::lookup( $this->request( array(), array( 'id' => self::VIDEO ) ) );
		$this->assertStringStartsWith( 'cueflag_bunny_' . $code . ':', $this->code( $response ) );
		$this->assertStringNotContainsString( 'secret', (string) json_encode( $response->get_data() ) );
		Client::lookup( self::VIDEO );
		$this->assertCount( 1, $this->asked );
	}

	public function test_a_last_good_answer_outlives_a_failure_but_not_a_deletion(): void {
		$this->connect();
		$this->answers = array( array( 200, self::video() ), array( 500, '' ), array( 404, '' ) );
		$video         = Client::lookup( self::VIDEO );
		Client::forget( self::VIDEO );
		$this->assertSame( $video, Client::lookup( self::VIDEO ) );
		Client::forget( self::VIDEO );
		$this->assertNull( Client::lookup( self::VIDEO ) );
		$this->assertNull( Client::cached( self::VIDEO ) );
	}

	public function test_a_lesson_never_needs_a_second_the_video_does_not_have(): void {
		$this->connect();
		$this->answers = array( array( 200, self::video( array( 'length' => 61 ) ) ) );
		Client::lookup( self::VIDEO );
		$this->assertSame( 600, Client::progress_duration( null, 'bunny:vz-1/' . self::VIDEO ) );
		$this->assertNull( Client::progress_duration( null, 'mux:abc' ) );
		$this->assertSame( 90, Client::progress_duration( 90, 'mux:abc' ) );
	}

	public function test_captions_are_asked_for_in_the_languages_the_library_lists(): void {
		$this->connect();
		$this->answers = array( array( 200, self::video() ) );
		Client::lookup( self::VIDEO );
		$names       = array();
		Fetch::$fake = static function ( string $url ) use ( &$names ): array {
			$names[] = basename( $url );
			return array( 'ok' => true, 'status' => 200, 'body' => "WEBVTT\n\n00:00.000 --> 00:02.000\nBonjour\n", 'error' => '' );
		};
		$this->assertSame( 'fr', ( new BunnyStream() )->cues( 'bunny:vz-1/' . self::VIDEO, 'en_US' )['language'] );
		$this->assertSame( array( 'fr.vtt' ), $names ); // not en-US, en, en-auto first
	}

	// ---- the list ------------------------------------------------------------------------------------

	public function test_the_list_is_searched_paged_trimmed_and_cached(): void {
		$this->connect();
		$this->answers = array( array( 200, array( 'totalItems' => 120, 'items' => array( self::video(), array( 'guid' => 'x' ), 'y' ) ) ) );
		$r             = Routes::browse( $this->request( array( 'page' => '2', 'search' => ' a&b ' ) ) );
		$this->assertSame( 'GET ' . self::API . '?page=2&itemsPerPage=50&orderBy=date&search=a%26b', $this->asked[0][0] );
		$data = $r->get_data();
		$this->assertTrue( $data['more'] );
		$this->assertCount( 1, $data['items'] );
		$this->assertSame( array( 'id', 'address', 'title', 'duration', 'status', 'progress', 'created_at', 'captions', 'chapters' ), array_keys( $data['items'][0] ) );
		$this->assertSame( 'https://vz-1.b-cdn.net/' . self::VIDEO . '/playlist.m3u8', $data['items'][0]['address'] );
		Routes::browse( $this->request( array( 'page' => 2, 'search' => 'a&b' ) ) );
		$this->assertCount( 1, $this->asked );
	}

	public function test_who_may_browse_look_up_and_upload(): void {
		Functions\when( 'register_rest_route' )->alias( function ( $ns, $route, $args ) use ( &$routes ) {
			$routes[ $route ] = $args;
			return true;
		} );
		Routes::register();
		$ask = fn( string $route, int $i = -1 ) => ( $i < 0 ? $routes[ $route ] : $routes[ $route ][ $i ] )['permission_callback']( $this->request( array( 'post' => 3 ) ) );
		$all = fn() => array_map( fn( $r ) => true === $r ? 'yes' : $r->get_error_code(), array( $ask( Routes::VIDEOS ), $ask( Routes::VIDEO ), $ask( Routes::UPLOADS ), $ask( Routes::UPLOAD, 0 ), $ask( Routes::UPLOAD, 1 ) ) );
		$this->assertSame( array( 'yes', 'yes', 'yes', 'yes', 'yes' ), $all() );
		$this->caps['edit_others_posts'] = false; // an Author
		$this->assertSame( array( 'cueflag_forbidden', 'yes', 'cueflag_forbidden', 'yes', 'yes' ), $all() );
		$this->caps = array(); // a subscriber
		$this->assertSame( array_fill( 0, 5, 'cueflag_forbidden' ), $all() );
		$this->user = 0;
		$this->assertSame( array_fill( 0, 5, 'cueflag_login' ), $all() );
	}

	public function test_a_site_that_narrowed_the_mux_picker_narrows_bunny_s_too(): void {
		Filters\expectApplied( 'cueflag_can_browse_mux' )->andReturn( false );
		$this->assertFalse( Routes::can_browse() );
	}

	public function test_lookups_are_limited_per_user_when_they_ask_bunny(): void {
		$this->connect();
		for ( $i = 0; $i < 30; $i++ ) {
			$this->answers[] = array( 404, '' );
			Routes::lookup( $this->request( array(), array( 'id' => sprintf( 'eb1c4f77-0cda-46be-b47d-%012d', $i ) ) ) );
		}
		$r = Routes::lookup( $this->request( array(), array( 'id' => self::VIDEO ) ) );
		$this->assertSame( 'cueflag_bunny_slow_down:429', $this->code( $r ) );
		$this->assertCount( 30, $this->asked );
	}

	// ---- uploads -------------------------------------------------------------------------------------

	private function begin( string $captions = '' ): array|\WP_Error {
		$this->answers[] = array( 200, array( 'guid' => self::VIDEO ) );
		return Uploads::start( array( 'post' => 3 ), 1000, " <b>My</b>\n talk ", $captions );
	}

	public function test_an_upload_makes_a_video_and_signs_for_that_one_only(): void {
		$this->connect();
		$made = $this->begin();
		$this->assertSame( array( 'POST ' . self::API, array( 'title' => 'My talk' ) ), array_slice( $this->asked[0], 0, 2 ) );
		$this->assertSame( hash( 'sha256', '7' . self::KEY . $made['expires'] . self::VIDEO ), $made['signature'] );
		$this->assertSame( array( 'id', 'address', 'endpoint', 'library', 'signature', 'expires' ), array_keys( $made ) );
		$this->assertFalse( str_contains( serialize( array( $made, $this->store ) ), self::KEY ), 'the key left' );
		$this->assertFalse( str_contains( serialize( $this->store ), $made['signature'] ), 'the signature was kept' );
		$this->assertSame( array( Uploads::TIDY_HOOK ), array_column( $this->events, 1 ) );
	}

	public function test_an_abandoned_upload_leaves_no_empty_video(): void {
		$this->connect();
		$this->begin();
		$this->user = 0; // cron
		foreach ( array( 1, 3, 4, 5, 6 ) as $status ) { // its file arrived
			$this->answers = array( array( 200, self::video( array( 'status' => $status ) ) ) );
			Uploads::tidy( self::VIDEO );
		}
		$this->answers = array( array( 500, '' ) );
		$this->events  = array();
		Uploads::tidy( self::VIDEO );
		$this->assertSame( array( Uploads::TIDY_HOOK ), array_column( $this->events, 1 ), 'no answer: again later' );
		Uploads::tidy( str_replace( 'eb1c', 'eb1d', self::VIDEO ) ); // not one Cueflag made: not even asked about
		Uploads::tidy( array() );
		$this->assertCount( 7, $this->asked );
		$this->assertStringNotContainsString( 'DELETE', implode( ' ', array_column( $this->asked, 0 ) ) );
		$this->answers = array( array( 200, self::video( array( 'status' => 0 ) ) ), array( 200, '' ) );
		Uploads::tidy( self::VIDEO );
		$this->assertSame( 'DELETE ' . self::API . '/' . self::VIDEO, end( $this->asked )[0] );
		Uploads::tidy( self::VIDEO );
		$this->assertCount( 9, $this->asked );
	}

	public function test_an_upload_that_is_not_allowed_makes_nothing(): void {
		$this->connect();
		$this->assertSame( 'too_large', Uploads::start( array( 'post' => 3 ), PHP_INT_MAX, 'x', '' )->get_error_code() );
		$this->assertSame( 'rejected', Uploads::start( array( 'post' => 3 ), 5, 'x', 'en-US' )->get_error_code() );
		$this->caps['edit_post'] = false;
		$this->assertSame( 'not_allowed', Uploads::start( array( 'post' => 3 ), 5, 'x', '' )->get_error_code() );
		$this->assertSame( array(), $this->asked );
	}

	public function test_a_read_only_key_is_found_out_once(): void {
		$this->connect();
		$this->answers = array( array( 403, '' ) );
		$this->assertSame( 'read_only', Uploads::start( array( 'post' => 3 ), 5, 'x', '' )->get_error_code() );
		$this->assertTrue( Client::read_only() );
		$this->assertSame( 'read_only', Uploads::start( array( 'post' => 3 ), 5, 'x', '' )->get_error_code() );
		$this->assertCount( 1, $this->asked );
	}

	public function test_only_who_started_it_may_follow_or_cancel_an_upload(): void {
		$this->connect();
		$this->begin();
		$this->user = 6;
		$this->assertSame( 'not_found', Uploads::status( self::VIDEO )->get_error_code() );
		$this->assertSame( 'not_found', Uploads::cancel( self::VIDEO )->get_error_code() );
		$this->user = 5;
		$this->assertSame( 'not_found', Uploads::cancel( str_replace( 'eb1c', 'eb1d', self::VIDEO ) )->get_error_code() ); // not one Cueflag started
		$this->assertCount( 1, $this->asked );
	}

	public function test_cancel_deletes_only_a_video_whose_file_never_arrived(): void {
		$this->connect();
		$this->begin();
		foreach ( array( 1, 2, 3, 4, 5, 6, 7, 8, null ) as $status ) {
			$this->answers = array( array( 200, self::video( array( 'status' => $status ) ) ) );
			$this->assertSame( 'too_late', Uploads::cancel( self::VIDEO )->get_error_code(), (string) $status );
		}
		$this->answers = array( array( 500, '' ) );
		$this->assertSame( 'unavailable', Uploads::cancel( self::VIDEO )->get_error_code() );
		$this->assertStringNotContainsString( 'DELETE', implode( ' ', array_column( $this->asked, 0 ) ) );
		$this->answers = array( array( 200, self::video( array( 'status' => 0 ) ) ), array( 200, '' ) );
		$this->assertTrue( Uploads::cancel( self::VIDEO ) );
		$this->assertSame( array(), $this->events, 'the cleanup was left scheduled' );
		$this->assertSame( 'DELETE ' . self::API . '/' . self::VIDEO, end( $this->asked )[0] );
		$this->assertSame( 'not_found', Uploads::status( self::VIDEO )->get_error_code() );
	}

	public function test_captions_are_asked_for_once_when_the_video_is_ready(): void {
		$this->connect();
		$this->begin( 'en' );
		$this->assertSame( array( Uploads::HOOK, array( self::VIDEO, 0 ) ), array_slice( $this->events[0], 1 ) );
		$this->answers = array( array( 200, self::video( array( 'status' => 3, 'encodeProgress' => 40 ) ) ), array( 200, self::video() ), array( 200, array( 'success' => true ) ), array( 200, self::video() ) );
		$this->assertSame( array( 'processing', 40 ), array_slice( array_values( Uploads::status( self::VIDEO ) ), 0, 2 ) );
		$this->assertSame( 'ready', Uploads::status( self::VIDEO )['status'] );
		$this->assertSame( 'ready', Uploads::status( self::VIDEO )['status'] );
		Uploads::scheduled( self::VIDEO, 0 );
		$sent = array_values( array_filter( $this->asked, static fn( $a ) => str_ends_with( $a[0], '/transcribe' ) ) );
		$this->assertCount( 1, $sent );
		$this->assertSame( array( 'targetLanguages' => array( 'en' ), 'sourceLanguage' => 'en', 'generateTitle' => false, 'generateDescription' => false, 'generateChapters' => false, 'generateMoments' => false ), $sent[0][1] );
	}

	public function test_captions_are_asked_for_in_the_background_when_the_editor_is_closed(): void {
		$this->connect();
		$this->begin( 'de' );
		$this->user    = 0; // cron
		$this->answers = array( array( 200, self::video( array( 'status' => 2 ) ) ) );
		Uploads::scheduled( self::VIDEO, 0 );
		$this->assertSame( array( self::VIDEO, 1 ), $this->events[2][2] );
		$this->answers = array( array( 200, self::video() ), array( 429, '' ) ); // busy: nothing was charged, so once more
		Uploads::scheduled( self::VIDEO, 1 );
		$this->assertSame( array( self::VIDEO, 2 ), $this->events[3][2] );
		$this->store = array_filter( $this->store, static fn( $k ) => ! str_ends_with( $k, '__hold' ), ARRAY_FILTER_USE_KEY );
		$this->answers = array( array( 200, self::video() ), array( 500, '' ) ); // may have been done: never twice
		Uploads::scheduled( self::VIDEO, 2 );
		Uploads::scheduled( self::VIDEO, 3 );
		$this->assertCount( 4, $this->events );
	}

	/** The open editor's poll and the cron check both see the video ready: one request, whichever cache holds the claim. */
	#[DataProvider( 'caches' )]
	public function test_two_checks_at_once_ask_for_captions_once( bool $object_cache ): void {
		$claims = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( $object_cache );
		Functions\when( 'wp_cache_add' )->alias( static function ( $k ) use ( &$claims ) {
			$new          = ! isset( $claims[ $k ] );
			$claims[ $k ] = true;
			return $new;
		} );
		$this->connect();
		$this->begin( 'en' );
		$ready   = array( 200, self::video() );
		$between = function ( $answer ) { // the other check runs from start to end while this one waits for Bunny
			Uploads::scheduled( self::VIDEO, 0 );
			return $answer;
		};
		$this->answers = array( static fn() => $between( $ready ), $ready, array( 200, array( 'success' => true ) ), array( 200, array( 'success' => true ) ) );
		Uploads::status( self::VIDEO );
		$this->assertCount( 1, array_filter( $this->asked, static fn( $a ) => str_ends_with( $a[0], '/transcribe' ) ) );

		$this->store[ Uploads::OWNER_PREFIX . self::VIDEO ]['captions'] = 'en'; // read before the other one's change
		$this->answers = array( $ready );
		Uploads::status( self::VIDEO );
		$this->assertCount( 1, array_filter( $this->asked, static fn( $a ) => str_ends_with( $a[0], '/transcribe' ) ), 'the claim did not hold' );
	}

	/** @return array<string, array{0: bool}> */
	public static function caches(): array {
		return array( 'database' => array( false ), 'object cache' => array( true ) );
	}

	public function test_captions_bunny_refuses_are_said_to_be_refused(): void {
		$this->connect();
		$this->begin( 'zz' );
		$this->answers = array( array( 200, self::video( array( 'status' => 3 ) ) ), array( 200, self::video() ), array( 400, '' ), array( 200, self::video() ) );
		$this->assertSame( '', Uploads::status( self::VIDEO )['captions'] );
		$this->assertSame( 'refused', Uploads::status( self::VIDEO )['captions'] );
		$this->assertSame( 'refused', Uploads::status( self::VIDEO )['captions'] );
		$this->assertCount( 1, array_filter( $this->asked, static fn( $a ) => str_ends_with( $a[0], '/transcribe' ) ) );
	}

	public function test_captions_bunny_never_confirms_are_not_asked_for_again(): void {
		$this->connect();
		$this->begin( 'en' );
		$this->answers = array( array( 200, self::video() ), array( 503, '' ), array( 200, self::video() ) );
		$this->assertSame( 'unsure', Uploads::status( self::VIDEO )['captions'] );
		$this->assertSame( 'unsure', Uploads::status( self::VIDEO )['captions'] );
		$this->assertCount( 1, array_filter( $this->asked, static fn( $a ) => str_ends_with( $a[0], '/transcribe' ) ) );
	}

	/** "No captions" from before Bunny made them must not hide them once they exist. */
	public function test_new_captions_are_found_after_none_was_remembered(): void {
		$this->connect();
		$fetched = array();
		$there   = false;
		Fetch::$fake = static function ( string $url ) use ( &$fetched, &$there ): array {
			$fetched[] = basename( $url );
			return $there && str_ends_with( $url, '/en-auto.vtt' )
				? array( 'ok' => true, 'status' => 200, 'body' => "WEBVTT\n\n00:01.000 --> 00:02.000\nHello\n", 'error' => '' )
				: array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		};
		$media = 'bunny:vz-1/' . self::VIDEO;
		$this->begin( 'en' );
		$none          = self::video( array( 'captions' => array() ) );
		$this->answers = array( array( 200, $none ), array( 200, array( 'success' => true ) ) );
		Uploads::status( self::VIDEO );
		$this->assertSame( array( 'error', 'pending' ), array_slice( array_values( array_diff_key( Captions::for_media( $media ), array( 'provider' => 0 ) ) ), 0, 2 ), 'being made: not "none"' );
		$this->assertContains( 'en-auto.vtt', $fetched, 'an empty list was believed' );
		$this->assertSame( 'unknown', Captions::offer_state( $media ) );
		$this->store = array_filter( $this->store, static fn( $v, $k ) => ! str_ends_with( $k, '_asked' ) && ! str_starts_with( $k, 'cueflag_cc_' ), ARRAY_FILTER_USE_BOTH ); // hours later
		$this->assertSame( 'none', Captions::for_media( $media )['status'] );

		$there         = true;
		$this->answers = array( array( 200, $none ), array( 200, self::video( array( 'captions' => array( array( 'srclang' => 'en', 'label' => 'English' ) ) ) ) ) );
		Client::lookup( self::VIDEO, true );
		$this->assertSame( 'none', Captions::for_media( $media )['status'] ); // Bunny still has none: the cache stands
		Client::lookup( self::VIDEO, true );
		$this->assertSame( 'ok', Captions::for_media( $media )['status'] );
	}

	/** A page without the title or chapters stays out of page caches until Bunny has answered, and no longer. */
	public function test_pending_is_until_the_first_answer(): void {
		$this->connect();
		$media = 'bunny:vz-1/' . self::VIDEO;
		Functions\when( 'wp_next_scheduled' )->justReturn( time() - 900 ); // cron is late, and _q has expired
		$this->assertTrue( Client::pending( $media ) );
		$this->assertFalse( Client::pending( 'bunny:vz-other/' . self::VIDEO ) );
		$this->answers = array( array( 401, '' ) );
		Client::scheduled( self::VIDEO );
		$this->assertFalse( Client::pending( $media ), 'an answer, if a refusal' );
	}

	// ---- Settings: Check -----------------------------------------------------------------------------

	public function test_the_check_says_when_the_token_key_cannot_be_used(): void {
		Filters\expectApplied( 'cueflag_bunny_signer' )->andThrow( new \RuntimeException( 'x' ) );
		Fetch::$fake = static fn(): array => array( 'ok' => true, 'status' => 200, 'body' => '#EXTM3U', 'error' => '' ); // an open library
		$this->assertStringContainsString( '&bunny_broken_key', $this->check( 'https://vz-1.b-cdn.net/' . self::VIDEO . '/playlist.m3u8' ) );
	}

	/** @return array<string, array{0: bool, 1: int, 2: int, 3: string}> a token key?, the plain address's status, the signed one's, the verdict */
	public static function verdicts(): array {
		return array(
			'private'        => array( true, 403, 200, 'private' ),
			'wrong key'      => array( true, 403, 403, 'bad_key' ),
			'not private'    => array( true, 200, 404, 'open' ),
			'public'         => array( false, 200, 0, 'public' ),
			'no key yet'     => array( false, 403, 0, 'needs_key' ),
			'no such video'  => array( true, 404, 0, 'missing' ),
			'no answer'      => array( true, 0, 0, 'no_answer' ),
		);
	}

	private function check( string $link ): string {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['video']            = $link;
		$this->caps['manage_options'] = true;
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $url ) => $url . '&' . $v );
		$to = '';
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) use ( &$to ) {
			$to = $url;
			return true;
		} );
		Admin::$stop = static function (): void {};
		Admin::check_bunny();
		return $to;
	}

	#[DataProvider( 'verdicts' )]
	public function test_check_says_what_bunny_does( bool $key, int $plain, int $signed, string $verdict ): void {
		if ( $key ) {
			Filters\expectApplied( 'cueflag_bunny_signer' )->andReturn( new Signer( 'fake-bunny-token-key-0123456789ab' ) );
		}
		Fetch::$fake = static function ( string $url ) use ( $plain, $signed ): array {
			$status = str_contains( $url, 'bcdn_token=' ) ? $signed : $plain;
			return array( 'ok' => 200 === $status, 'status' => $status, 'body' => '', 'error' => '' );
		};
		$this->assertStringEndsWith( '&bunny_' . $verdict . '#cueflag-bunny-check', $this->check( 'https://vz-1.b-cdn.net/' . self::VIDEO . '/playlist.m3u8' ) );
	}

	public function test_check_needs_a_video_of_this_zone_or_the_library(): void {
		Fetch::$fake = static fn() => self::fail( 'asked' );
		$this->assertStringContainsString( '&bunny_no_video#', $this->check( '' ) );
		foreach ( array( 'https://vz-2.b-cdn.net/' . self::VIDEO . '/playlist.m3u8', 'https://example.com/a.mp4', 'SiHX00', 'http://127.0.0.1/' ) as $link ) {
			$this->assertStringContainsString( '&bunny_not_ours#', $this->check( $link ), $link );
		}
		$this->connect();
		Credentials::reset();
		$this->answers = array( array( 401, '' ) );
		$this->assertStringContainsString( '&bunny_api_failed#', $this->check( '' ) );
		$this->answers = array( array( 200, array( 'totalItems' => 1, 'items' => array( self::video( array( 'status' => 2 ) ) ) ) ) );
		$this->assertStringContainsString( '&bunny_empty#', $this->check( '' ) );
	}
}
