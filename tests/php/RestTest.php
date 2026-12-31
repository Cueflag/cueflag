<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Access;
use Cueflag\Fetch;
use Cueflag\Ref;
use Cueflag\Resource;
use Cueflag\Mux\Signer;
use Cueflag\Rest;
use Cueflag\Tokens;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class RestTest extends TestCase {
	use ThrowawayKey;
	use FakeMuxCache;

	/** @var array<string, array> */
	private array $routes = array();
	/** @var array<string, mixed> */
	private array $store = array();
	private int $user = 0;
	/** @var list<array{0: int, 1: string, 2: int}> */
	private array $asked = array();
	private string $role = 'editor';

	protected function setUp(): void {
		parent::setUp();
		$this->routes = array();
		$this->store  = array();
		$this->user   = 0;
		$this->asked  = array();
		$this->role   = 'editor';
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->store[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->store[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/uploads' ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $k ) ) );
		// Access: post 10 is published, by user 3 (an Editor, who still can't read a private attachment here).
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_keys' === $name ? $default : 1 );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'get_post' )->alias( static fn( $id ) => 10 === $id ? (object) array( 'ID' => 10, 'post_status' => 'publish' ) : null );
		Functions\when( 'get_post_field' )->alias( static fn( $field, $id ) => 10 === $id && 'post_author' === $field ? 3 : '' );
		Functions\when( 'get_post_modified_time' )->alias( static fn( $f, $gmt, $id ) => 10 === $id ? 1796000000 : false );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_post_publicly_viewable' )->alias( static fn( $p ) => 'publish' === $p->post_status );
		Functions\when( 'user_can' )->alias(
			function ( $uid, $cap, $id = null ) {
				if ( null === $id ) { // a role's capability
					return 3 === $uid && self::role_has( $this->role, $cap );
				}
				$this->asked[] = array( $uid, $cap, $id );
				return false;
			}
		);
		Functions\when( 'rest_convert_error_to_response' )->alias(
			static fn( \WP_Error $e ) => new \WP_REST_Response(
				array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message(), 'data' => $e->get_error_data() ),
				(int) ( $e->get_error_data()['status'] ?? 500 )
			)
		);
	}

	private function transcript_fixture(): void {
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ), 'error' => '' );
	}

	private function hls_fixtures(): void {
		$dir         = dirname( __DIR__ ) . '/fixtures/hls/';
		Fetch::$fake = static function ( $url ) use ( $dir ) {
			$file = str_contains( $url, 'stream.mux.com' ) ? 'master.m3u8' : ( str_contains( $url, 'subtitles.m3u8' ) ? 'subtitles.m3u8' : ( str_contains( $url, '/0.vtt' ) ? '0.vtt' : ( str_contains( $url, '/1.vtt' ) ? '1.vtt' : null ) ) );
			return $file ? array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( $dir . $file ), 'error' => '' ) : array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		};
	}

	private function offline(): void {
		Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
	}

	private function ref( string $transcript = '', string $media = 'mux:abc' ): string {
		$ref = Access::mint( new Resource( 10, $media, $transcript, '' ) );
		$this->assertIsString( $ref );
		return $ref;
	}

	private function request( string $purpose, string $ref, array $query = array(), string $method = 'GET' ): \WP_REST_Request {
		$request = new \WP_REST_Request( $method, '/cueflag/v1/' . $purpose . '/' . $ref );
		$request->set_url_params( array( 'ref' => $ref ) );
		$request->set_query_params( $query );
		return $request;
	}

	private function code( mixed $r ): string {
		if ( $r instanceof \WP_REST_Response ) {
			return $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok';
		}
		return $r instanceof \WP_Error ? $r->get_error_code() . ':' . $r->get_error_data()['status'] : 'ok';
	}

	public function test_three_get_routes_whose_validators_take_three_arguments(): void {
		Rest::register();
		// And the progress routes (Progress\Routes, ProgressRoutesTest) and the Mux picker's
		// (Mux\PickerRoutes, PickerRoutesTest), the Captions panel's (Mux\TrackRoutes, TrackRoutesTest),
		// the video upload's (Mux\UploadRoutes, UploadRoutesTest) and the editor's transcript chapters
		// (TranscriptChaptersTest) and custom fields (FieldListTest), on the same namespace.
		$this->assertSame(
			array( 'cueflag/v1/transcript/' . Rest::REF, 'cueflag/v1/cues/' . Rest::REF, 'cueflag/v1/token/' . Rest::REF, 'cueflag/v1/progress/' . Rest::REF, 'cueflag/v1' . \Cueflag\Mux\PickerRoutes::ASSETS, 'cueflag/v1' . \Cueflag\Mux\PickerRoutes::PLAYBACK, 'cueflag/v1' . \Cueflag\Mux\TrackRoutes::TRACKS, 'cueflag/v1' . \Cueflag\Mux\TrackRoutes::TRACK, 'cueflag/v1' . \Cueflag\Mux\UploadRoutes::UPLOADS, 'cueflag/v1' . \Cueflag\Mux\UploadRoutes::UPLOAD, 'cueflag/v1' . \Cueflag\Bunny\Routes::VIDEOS, 'cueflag/v1' . \Cueflag\Bunny\Routes::VIDEO, 'cueflag/v1' . \Cueflag\Bunny\Routes::UPLOADS, 'cueflag/v1' . \Cueflag\Bunny\Routes::UPLOAD, 'cueflag/v1' . \Cueflag\TranscriptChapters::ROUTE, 'cueflag/v1' . \Cueflag\FieldList::ROUTE ),
			array_keys( $this->routes )
		);
		$this->assertSame( array( Rest::class, 'token' ), $this->routes[ 'cueflag/v1/token/' . Rest::REF ]['callback'] );
		foreach ( array_slice( $this->routes, 0, 3 ) as $args ) {
			$this->assertSame( 'GET', $args['methods'] );
			$this->assertArrayNotHasKey( 'allow_batch', $args ); // /batch/v1 refuses routes that don't opt in
			$validate = $args['args']['ref']['validate_callback'];
			$this->assertTrue( $validate( str_repeat( 'a', 40 ), new \WP_REST_Request(), 'ref' ) ); // WordPress's three arguments
			$this->assertTrue( $validate( str_repeat( 'a', Ref::MAX_LENGTH ), new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( str_repeat( 'a', Ref::MAX_LENGTH + 1 ), new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( 'short', new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( str_repeat( 'a', 40 ) . "\n", new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( str_repeat( 'a', 39 ) . '+', new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( array( str_repeat( 'a', 40 ) ), new \WP_REST_Request(), 'ref' ) );
			$this->assertIsCallable( $args['permission_callback'] );
			$this->assertNotSame( '__return_true', $args['permission_callback'] );
		}
	}

	public function test_the_route_regex_refuses_an_overlong_reference_before_any_work(): void {
		// WordPress matches routes as @^{route}$@i.
		$match = static fn( string $ref ): bool => 1 === preg_match( '@^/cueflag/v1/cues/' . Rest::REF . '$@i', '/cueflag/v1/cues/' . $ref );
		$this->assertTrue( $match( str_repeat( 'A', Ref::MAX_LENGTH ) ) );
		$this->assertFalse( $match( str_repeat( 'A', Ref::MAX_LENGTH + 1 ) ) );
		$this->assertFalse( $match( str_repeat( 'A', 39 ) ) );
		$this->assertFalse( $match( str_repeat( 'A', 50 ) . '%2F' ) );
		$this->assertFalse( $match( str_repeat( 'A', 50 ) . '/x' ) );
	}

	public function test_permission_callback_refuses_a_bad_reference(): void {
		Rest::register();
		$result = $this->routes[ 'cueflag/v1/cues/' . Rest::REF ]['permission_callback']( $this->request( 'cues', str_repeat( 'A', 60 ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( $result ) );
	}

	public function test_permission_callback_allows_a_good_reference(): void {
		Rest::register();
		$this->assertTrue( $this->routes[ 'cueflag/v1/cues/' . Rest::REF ]['permission_callback']( $this->request( 'cues', $this->ref() ) ) );
		$this->assertTrue( $this->routes[ 'cueflag/v1/transcript/' . Rest::REF ]['permission_callback']( $this->request( 'transcript', $this->ref() ) ) );
	}

	public function test_the_reference_comes_from_the_path_only(): void {
		// WordPress gives a GET's query string precedence over the route's own parameters.
		$good = $this->ref();
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Rest::authorize( $this->request( 'cues', str_repeat( 'A', 60 ), array( 'ref' => $good ) ), 'cues' ) ) );
		$this->assertTrue( Rest::authorize( $this->request( 'cues', $good, array( 'ref' => str_repeat( 'A', 60 ) ) ), 'cues' ) );
	}

	public function test_the_policy_runs_once_per_request(): void {
		// Dispatch asks permission_callback, rest_send_allow_header asks it again, and the callback needs the Resource.
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturnFirstArg();
		$this->offline();
		$request = $this->request( 'cues', $this->ref( '', '' ) );
		$this->assertTrue( Rest::authorize( $request, 'cues' ) );
		$this->assertTrue( Rest::authorize( $request, 'cues' ) );
		$this->assertSame( 'cueflag_no_cues:404', $this->code( Rest::cues( $request ) ) );
	}

	public function test_a_denial_is_remembered_for_the_request_too(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( false );
		$request = $this->request( 'cues', $this->ref() );
		$this->assertSame( 'cueflag_denied:403', $this->code( Rest::authorize( $request, 'cues' ) ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( Rest::cues( $request ) ) );
	}

	public function test_a_reference_is_authorized_for_its_own_purpose_only(): void {
		$seen = array();
		Filters\expectApplied( 'cueflag_can_view' )->twice()->andReturnUsing(
			static function ( $allowed, $r, $uid, $purpose ) use ( &$seen ) {
				$seen[] = $purpose;
				return 'cues' === $purpose;
			}
		);
		$request = $this->request( 'cues', $this->ref() );
		$this->assertTrue( Rest::authorize( $request, 'cues' ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( Rest::authorize( $request, 'transcript' ) ) );
		$this->assertSame( array( 'cues', 'transcript' ), $seen );
	}

	public function test_jsonp_is_refused_before_any_work(): void {
		// A <script> tag on another site could read a JSONP response: never ours.
		Filters\expectApplied( 'cueflag_can_view' )->never();
		$request = $this->request( 'cues', $this->ref(), array( '_jsonp' => 'cb' ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( Rest::authorize( $request, 'cues' ) ) );
		$response = Rest::cues( $request );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( $response ) );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_every_response_is_private_and_noindex(): void {
		$this->transcript_fixture();
		$ok = Rest::cues( $this->request( 'cues', $this->ref( 'u:https://media.example.com/t.json' ) ) );
		$this->assertSame( 200, $ok->get_status() );
		foreach ( array( $ok, Rest::cues( $this->request( 'cues', str_repeat( 'A', 60 ) ) ), Rest::transcript( $this->request( 'transcript', str_repeat( 'A', 60 ) ) ) ) as $response ) {
			$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
			$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
			$this->assertArrayNotHasKey( 'Retry-After', $response->get_headers() );
		}
	}

	public function test_busy_says_when_to_retry(): void {
		Functions\when( 'get_transient' )->alias( static fn( $k ) => str_ends_with( $k, '_lock' ) ? 1 : false );
		$response = Rest::cues( $this->request( 'cues', $this->ref() ) );
		$this->assertSame( 'cueflag_busy:503', $this->code( $response ) );
		$this->assertSame( '5', $response->get_headers()['Retry-After'] );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
	}

	public function test_post_dispatch_covers_errors_raised_before_our_callbacks(): void {
		// rest_no_route (an overlong reference), rest_invalid_param, a permission error: all ours by route.
		foreach ( array( '/cueflag/v1/cues/' . str_repeat( 'A', 3000 ), '/CUEFLAG/v1/transcript/x', '/cueflag/v1' ) as $route ) {
			$response = Rest::post_dispatch( new \WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 ), null, new \WP_REST_Request( 'GET', $route ) );
			$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'], $route );
			$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
		}
		$other = Rest::post_dispatch( new \WP_REST_Response( array(), 200 ), null, new \WP_REST_Request( 'GET', '/cueflag/v10/x' ) );
		$this->assertSame( array(), $other->get_headers() );
		$other = Rest::post_dispatch( new \WP_REST_Response( array(), 200 ), null, new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( array(), $other->get_headers() );
	}

	public function test_a_stale_nonce_keeps_wordpress_answer_with_our_headers(): void {
		// An expired X-WP-Nonce: WordPress says 403 rest_cookie_invalid_nonce, and the client reloads for a fresh one.
		$nonce    = new \WP_REST_Response( array( 'code' => 'rest_cookie_invalid_nonce', 'message' => 'Cookie check failed', 'data' => array( 'status' => 403 ) ), 403 );
		$response = Rest::post_dispatch( $nonce, null, new \WP_REST_Request( 'GET', '/cueflag/v1/cues/' . str_repeat( 'A', 60 ) ) );
		$this->assertSame( 'rest_cookie_invalid_nonce:403', $this->code( $response ) );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
		// Someone else's route keeps WordPress's answer.
		$this->assertSame( $nonce, Rest::post_dispatch( $nonce, null, new \WP_REST_Request( 'GET', '/wp/v2/posts' ) ) );
	}

	public function test_serving_resends_the_headers_and_drops_foreign_cors(): void {
		// rest_pre_serve_request runs after _envelope has replaced the response (and its headers),
		// and after rest_send_cors_headers() has echoed any Origin with credentials.
		$server = new class() {
			public array $sent    = array();
			public array $removed = array();
			public function send_header( $k, $v ) { $this->sent[ $k ] = $v; }
			public function remove_header( $k ) { $this->removed[] = $k; }
		};
		Functions\when( 'get_http_origin' )->justReturn( 'https://evil.example' );
		Functions\when( 'is_allowed_http_origin' )->alias( static fn( $o ) => 'https://site.test' === $o );
		$served = Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/cueflag/v1/cues/x' ), $server );
		$this->assertFalse( $served );
		$this->assertSame( array( 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex' ), $server->sent );
		$this->assertSame( array( 'Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials', 'Access-Control-Allow-Methods' ), $server->removed );

		// This site's own origins (http or https) keep WordPress's CORS answer.
		$server->removed = array();
		Functions\when( 'get_http_origin' )->justReturn( 'https://site.test' );
		Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/cueflag/v1/cues/x' ), $server );
		$this->assertSame( array(), $server->removed );

		// Other routes are left alone.
		$server->sent = array();
		Functions\when( 'get_http_origin' )->justReturn( 'https://evil.example' );
		$this->assertTrue( Rest::pre_serve( true, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/wp/v2/posts' ), $server ) );
		$this->assertSame( array(), $server->sent );
		$this->assertSame( array(), $server->removed );
	}

	public function test_serving_encodes_floats_by_their_shortest_form(): void {
		// A host's serialize_precision = 17 (an old php.ini) prints 12.3 as 12.300000000000001; the
		// progress routes promise one decimal. Our responses are encoded after pre_serve().
		$server = new class() {
			public function send_header( $k, $v ) {}
			public function remove_header( $k ) {}
		};
		Functions\when( 'get_http_origin' )->justReturn( '' );
		$was = ini_get( 'serialize_precision' );
		try {
			ini_set( 'serialize_precision', '17' );
			Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/wp/v2/posts' ), $server );
			$this->assertSame( '17', ini_get( 'serialize_precision' ) ); // someone else's route: untouched
			Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/cueflag/v1/progress/x' ), $server );
			$this->assertSame( '-1', ini_get( 'serialize_precision' ) );
			$this->assertSame( '{"position":12.3}', json_encode( array( 'position' => round( 123 / 10, 1 ) ) ) );
		} finally {
			ini_set( 'serialize_precision', (string) $was );
		}
	}

	public function test_register_hooks_the_response_filters(): void {
		Rest::register();
		$this->assertNotFalse( has_filter( 'rest_post_dispatch', array( Rest::class, 'post_dispatch' ) ) );
		$this->assertNotFalse( has_filter( 'rest_pre_serve_request', array( Rest::class, 'pre_serve' ) ) );
	}

	public function test_register_tracks_the_routes_being_served(): void {
		Rest::register();
		$this->assertSame( PHP_INT_MIN, has_filter( 'rest_request_before_callbacks', array( Rest::class, 'enter' ) ) );
		$this->assertSame( PHP_INT_MAX, has_filter( 'rest_request_after_callbacks', array( Rest::class, 'leave' ) ) );
	}

	public function test_serving_follows_nested_requests_and_returns_responses_unchanged(): void {
		$renderer = '#^/wp/v2/block-renderer(?:/|$)#i';
		$posts    = '#^/wp/v2/posts/#i';
		$outer    = new \WP_REST_Request( 'POST', '/wp/v2/Block-Renderer/cueflag/player' );
		$inner    = new \WP_REST_Request( 'GET', '/wp/v2/posts/10' );
		$this->assertFalse( Rest::serving( $renderer ) );
		$error = new \WP_Error( 'nope' );
		$this->assertSame( $error, Rest::enter( $error, array(), $outer ) );
		$this->assertTrue( Rest::serving( $renderer ) );
		Rest::enter( null, array(), $inner ); // one it dispatched
		$this->assertTrue( Rest::serving( $renderer ) );
		$this->assertTrue( Rest::serving( $posts ) );
		$this->assertSame( 'r', Rest::leave( 'r', array(), $inner ) );
		$this->assertFalse( Rest::serving( $posts ) );
		$this->assertTrue( Rest::serving( $renderer ) );
		Rest::leave( null, array(), $outer );
		$this->assertFalse( Rest::serving( $renderer ) );
	}

	public function test_leave_ends_its_own_request_and_ignores_others(): void {
		$renderer = '#^/wp/v2/block-renderer(?:/|$)#i';
		$outer    = new \WP_REST_Request( 'POST', '/wp/v2/block-renderer/cueflag/player' );
		$inner    = new \WP_REST_Request( 'GET', '/wp/v2/posts/10' );
		Rest::enter( null, array(), $outer );
		// A request never entered, or no request at all, pops nothing.
		Rest::leave( null, array(), new \WP_REST_Request( 'GET', '/wp/v2/block-renderer/cueflag/player' ) );
		Rest::leave( null );
		$this->assertTrue( Rest::serving( $renderer ) );
		// An inner request that never reached its after-callbacks (its callback threw) ends with its outer one.
		Rest::enter( null, array(), $inner );
		Rest::leave( null, array(), $outer );
		$this->assertFalse( Rest::serving( $renderer ) );
		$this->assertFalse( Rest::serving( '#^/wp/v2/posts/#i' ) );
		// Leaving an inner request keeps its outer one.
		Rest::enter( null, array(), $outer );
		Rest::enter( null, array(), $inner );
		Rest::leave( null, array(), $inner );
		$this->assertTrue( Rest::serving( $renderer ) );
	}

	public function test_jsonp_is_off_for_our_routes(): void {
		// serve_request() asks before it builds the request, so the route comes from the query var;
		// its plain JSON 400 is sent before any filter that could add our headers.
		Rest::register();
		$this->assertNotFalse( has_filter( 'rest_jsonp_enabled', array( Rest::class, 'jsonp_enabled' ) ) );
		$server = new class() {
			public array $sent = array();
			public function send_header( $k, $v ) { $this->sent[ $k ] = $v; }
		};
		Functions\when( 'rest_get_server' )->justReturn( $server );
		$was = $GLOBALS['wp'] ?? null;
		try {
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/Cueflag/v1/cues/x' ) );
			$this->assertFalse( Rest::jsonp_enabled( true ) );
			$this->assertSame( array( 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex' ), $server->sent );
			$server->sent  = array();
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/wp/v2/posts' ) );
			$this->assertTrue( Rest::jsonp_enabled( true ) );
			$this->assertFalse( Rest::jsonp_enabled( false ) );
			unset( $GLOBALS['wp'] );
			$this->assertTrue( Rest::jsonp_enabled( true ) );
			$this->assertSame( array(), $server->sent );
		} finally {
			$GLOBALS['wp'] = $was;
		}
	}

	public function test_cues_prefer_a_transcript_file(): void {
		$this->transcript_fixture();
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/t.json', '' ) );
		$this->assertSame( array( 'transcript', 'json', false ), array( $p['source'], $p['from'], $p['truncated'] ) );
		$this->assertSame( array( 0.0, 4.766, 'Welcome, everybody — it’s “Hot Seats” day.' ), $p['cues'][0] );
	}

	public function test_cues_fall_back_to_captions_and_say_so(): void {
		$this->hls_fixtures();
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/gone.json', '' ) );
		$this->assertSame( array( 'captions', 'mux-hls' ), array( $p['source'], $p['from'] ) );
		$this->assertCount( 4, $p['cues'] );
		$this->assertCount( 3, $p['cues'][0] ); // start, end, text: nothing else leaves the server
	}

	public function test_a_captions_transcript_searches_the_captions(): void {
		$this->hls_fixtures();
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', 'captions', '' ) );
		$this->assertSame( array( 'captions', 'mux-hls' ), array( $p['source'], $p['from'] ) );
	}

	public function test_a_transcript_being_fetched_is_busy_not_a_fallback(): void {
		$this->offline();
		Functions\when( 'get_transient' )->alias( static fn( $k ) => str_starts_with( $k, 'cueflag_doc_' ) && str_ends_with( $k, '_lock' ) ? 1 : false );
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/t.json', '' ) );
		$this->assertSame( 'cueflag_busy:503', $this->code( $p ) );
	}

	public function test_nothing_to_search_and_busy(): void {
		$none = Rest::cues_payload( new Resource( 10, '', '', '' ) );
		$this->assertSame( 'cueflag_no_cues:404', $this->code( $none ) );
		Functions\when( 'get_transient' )->alias( static fn( $k ) => str_ends_with( $k, '_lock' ) ? 1 : false );
		$busy = Rest::cues_payload( new Resource( 10, 'mux:abc', '', '' ) );
		$this->assertSame( 'cueflag_busy:503', $this->code( $busy ) );
	}

	public function test_none_and_error_look_the_same_and_name_nothing(): void {
		// A provider that found no captions, and one that failed: one answer, which names no source.
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 500, 'body' => '', 'error' => 'http_500' );
		$none        = Rest::cues_payload( new Resource( 10, 'vimeo:1', 'u:https://media.example.com/secret/t.json?token=abc', '' ) ); // no provider: none
		$error       = Rest::cues_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/secret/t.json?token=abc', '' ) );
		$this->assertEquals( $none, $error );
		$this->assertSame( 'cueflag_no_cues:404', $this->code( $error ) );
		$this->assertStringNotContainsString( 'media.example.com', serialize( $error ) );
		$this->assertStringNotContainsString( 'http_500', serialize( $error ) );
		$t = Rest::transcript_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/secret/t.json?token=abc', '' ) );
		$this->assertSame( 'cueflag_no_transcript:404', $this->code( $t ) );
		$this->assertStringNotContainsString( 'media.example.com', serialize( $t ) );
	}

	public function test_a_transcript_needs_a_source(): void {
		$this->offline();
		$this->assertSame( 'cueflag_no_transcript:404', $this->code( Rest::transcript_payload( new Resource( 10, 'mux:abc', '', '' ) ) ) );
		Functions\when( 'get_transient' )->alias( static fn( $k ) => str_ends_with( $k, '_lock' ) ? 1 : false );
		$this->assertSame( 'cueflag_busy:503', $this->code( Rest::transcript_payload( new Resource( 10, 'mux:abc', 'u:https://media.example.com/t.json', '' ) ) ) );
		$this->assertSame( 'cueflag_busy:503', $this->code( Rest::transcript_payload( new Resource( 10, 'mux:abc', 'captions', '' ) ) ) );
	}

	public function test_an_author_cannot_serve_an_attachment_they_could_not_read(): void {
		// Attachment 7: a transcript on another user's draft. Post 10's author (3) is a plain Author.
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => 7 === $id ? 'attachment' : 'post' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => 7 === $id ? 'application/json' : false );
		Functions\when( 'get_post_status' )->justReturn( 'draft' ); // the attachment inherits its parent's
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 20 );
		Functions\when( 'get_attached_file' )->justReturn( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		$this->offline();
		$this->assertSame( 'cueflag_no_transcript:404', $this->code( Rest::transcript_payload( new Resource( 10, '', 'a:7', '' ) ) ) );
		$this->assertSame( 'cueflag_no_cues:404', $this->code( Rest::cues_payload( new Resource( 10, '', 'a:7', '' ) ) ) );
		$this->assertSame( 'cueflag_no_cues:404', $this->code( Rest::cues_payload( new Resource( 10, '', '', 'a:7' ) ) ) );
		$this->assertSame( array( array( 3, 'read_post', 7 ), array( 3, 'read_post', 7 ), array( 3, 'read_post', 7 ) ), $this->asked );
	}

	/** The fixtures behind a signed playback ID: the bare master is 403, a tokened one is served. */
	private function signed_hls_fixtures( array &$asked ): void {
		$this->hls_fixtures();
		$inner       = Fetch::$fake;
		Fetch::$fake = static function ( $url, $max = 0 ) use ( &$asked, $inner ) {
			$asked[] = $url;
			return str_contains( $url, 'stream.mux.com' ) && ! str_contains( $url, '?token=' )
				? array( 'ok' => false, 'status' => 403, 'body' => '', 'error' => 'http_403' )
				: $inner( $url, $max );
		};
	}

	public function test_a_signed_video_s_cues_come_from_its_signed_captions(): void {
		$this->with_signer();
		$asked = array();
		$this->signed_hls_fixtures( $asked );
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', 'captions', '', false, true ) );
		$this->assertSame( array( 'captions', 'mux-hls' ), array( $p['source'], $p['from'] ) );
		$this->assertCount( 4, $p['cues'] );
		$this->assertStringContainsString( '?token=', $asked[1] );
		$this->assertStringNotContainsString( 'token', (string) json_encode( $p ) );
		$this->assertStringNotContainsString( 'eyJ', (string) json_encode( $p ) );
		$t = Rest::transcript_payload( new Resource( 10, 'mux:abc', 'captions', '', false, true ) );
		$this->assertSame( 'captions', $t['source'] );
	}

	public function test_an_unsigned_resource_never_gets_a_signed_video_s_captions(): void {
		// The same 403ing ID, not marked signed: no token, and no cues from the signed namespace.
		Filters\expectApplied( 'cueflag_signer' )->never();
		$asked = array();
		$this->signed_hls_fixtures( $asked );
		$this->assertSame( 'cueflag_no_cues', Rest::cues_payload( new Resource( 10, 'mux:abc', 'captions', '' ) )->get_error_code() );
		$this->assertSame( 'cueflag_no_transcript', Rest::transcript_payload( new Resource( 10, 'mux:abc', 'captions', '' ) )->get_error_code() );
		$this->assertSame( array( 'https://stream.mux.com/abc.m3u8' ), $asked ); // once: the failure is remembered
	}

	public function test_a_signed_video_without_a_signer_has_no_cues_and_fetches_nothing(): void {
		$this->offline();
		$this->assertSame( 'cueflag_no_cues', Rest::cues_payload( new Resource( 10, 'mux:abc', 'captions', '', false, true ) )->get_error_code() );
		$this->assertSame( 'cueflag_no_transcript', Rest::transcript_payload( new Resource( 10, 'mux:abc', 'captions', '', false, true ) )->get_error_code() );
	}

	public function test_cues_are_capped(): void {
		$cues = array();
		for ( $i = 0; $i < Rest::MAX_CUES + 5; $i++ ) {
			$cues[] = array( $i + 0.12345, $i + 0.5, 'x', 'voice' );
		}
		Functions\when( 'get_transient' )->alias( static fn( $k ) => str_ends_with( $k, '_s' ) || str_contains( $k, '_cg_' ) ? false : ( str_starts_with( $k, 'cueflag_cc_' ) ? array( 'provider' => 'mux-hls', 'status' => 'ok', 'language' => 'en', 'cues' => $cues ) : false ) );
		$p = Rest::cues_payload( new Resource( 10, 'mux:abc', '', '' ) );
		$this->assertCount( Rest::MAX_CUES, $p['cues'] );
		$this->assertTrue( $p['truncated'] );
		$this->assertSame( array( 0.123, 0.5, 'x' ), $p['cues'][0] );
	}

	public function test_transcript_payload_is_escaped_html(): void {
		$this->transcript_fixture();
		$p = Rest::transcript_payload( new Resource( 10, '', 'u:https://media.example.com/t.json', '' ) );
		$this->assertSame( array( 'json', 3 ), array( $p['source'], $p['paragraphs'] ) );
		$this->assertStringContainsString( 'News &amp; &lt;Notes&gt;', $p['html'] );
		$this->assertStringContainsString( '&#091;gallery&#093;', $p['html'] );
		$this->assertStringNotContainsString( '<Notes>', $p['html'] );
	}

	// ---- The token route (Phase 4, Task 6) ----------------------------------------------------

	private const KID = 'RestTestKid01';
	private const PID = 'SiHX00Vwg02X';

	/** The site's signer is a throwaway one, supplied the way a secrets manager would. */
	private function with_signer(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( self::KID, Signer::parse_key( self::throwaway()[0] ) ) );
	}

	/** An integration that allows signed media for playback only; anything else keeps core's default. */
	private function allow_signed(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static fn( $allowed, $r, $uid, $purpose ) => $r->signed && 'playback' === $purpose ? true : $allowed
		);
	}

	/** A reference to post 10's signed video, minted for $user. */
	private function signed_ref( int $user = 0, string $scope = '', bool $live = false, bool $signed = true ): string {
		$was        = $this->user;
		$this->user = $user;
		$ref        = Access::mint( new Resource( 10, 'mux:' . self::PID, '', '', false, $signed, $scope, $live ) );
		$this->user = $was;
		$this->assertIsString( $ref );
		return $ref;
	}

	/** A token's payload, after checking its signature against the throwaway public key. */
	private function jwt( string $token ): array {
		$parts = explode( '.', $token );
		$this->assertCount( 3, $parts );
		$unb64 = static fn( string $p ): string => (string) base64_decode( strtr( $p, '-_', '+/' ), true );
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], $unb64( $parts[2] ), self::throwaway()[1], OPENSSL_ALGO_SHA256 ) );
		$this->assertSame( self::KID, json_decode( $unb64( $parts[0] ), true )['kid'] );
		return json_decode( $unb64( $parts[1] ), true );
	}

	/** A response is private, noindex, and its body holds no token. */
	private function assert_private_and_tokenless( \WP_REST_Response $response ): void {
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
		$body = (string) json_encode( $response->get_data() );
		$this->assertStringNotContainsString( 'eyJ', $body ); // no JWT, nor any part of one
		$this->assertStringNotContainsString( 'token=', $body );
	}

	/** Runs $fn with PHP's error log sent to a temporary file, and returns what was logged. */
	private static function logged( callable $fn ): string {
		$log = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$fn();
			return (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
	}

	public function test_the_token_route_authorizes_for_playback(): void {
		Rest::register();
		$seen = array();
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturnUsing(
			static function ( $allowed, $r, $uid, $purpose ) use ( &$seen ) {
				$seen[] = $purpose;
				return true;
			}
		);
		$this->assertTrue( $this->routes[ 'cueflag/v1/token/' . Rest::REF ]['permission_callback']( $this->request( 'token', $this->signed_ref() ) ) );
		$this->assertSame( array( 'playback' ), $seen );
	}

	public function test_the_token_route_gives_access_errors_unchanged_and_private(): void {
		$this->with_signer();
		$this->allow_signed();
		$member = $this->signed_ref( 7 );

		// Logged out, or no X-WP-Nonce: REST runs as user 0.
		$this->user = 0;
		$response   = Rest::token( $this->request( 'token', $member ) );
		$this->assertSame( 'cueflag_login:401', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );

		// Another member.
		$this->user = 8;
		$response   = Rest::token( $this->request( 'token', $member ) );
		$this->assertSame( 'cueflag_wrong_user:403', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );

		// Expired.
		$this->user = 7;
		$expired    = Ref::seal( array( 'p' => 10, 'm' => 'mux:' . self::PID, 't' => '', 'c' => '', 'u' => 7, 'x' => time() - 1, 'r' => 1796000000, 'g' => 0, 's' => 1 ) );
		$response   = Rest::token( $this->request( 'token', $expired ) );
		$this->assertSame( 'cueflag_expired:410', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );

		// Not a reference at all.
		$response = Rest::token( $this->request( 'token', str_repeat( 'A', 60 ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );

		// The member's own reference works, until the post is edited.
		$this->assertSame( 'ok', $this->code( Rest::token( $this->request( 'token', $member ) ) ) );
		Functions\when( 'get_post_modified_time' )->justReturn( 1796000999 );
		$response = Rest::token( $this->request( 'token', $member ) );
		$this->assertSame( 'cueflag_stale:410', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	/** A member's unsigned reference (s = 0, 12 h) to mux:abc on post 10, minted as user $user. */
	private function member_ref( int $user = 7, string $transcript = '' ): string {
		$was        = $this->user;
		$this->user = $user;
		$ref        = $this->ref( $transcript );
		$this->user = $was;
		return $ref;
	}

	public function test_an_unsigned_reference_whose_id_is_now_cached_signed_gets_the_signed_rules(): void {
		$this->fake_mux_cache();
		$this->transcript_fixture();
		// An integration that keeps signed media to itself: it must see the cached answer.
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static fn( $allowed, $r ) => $r->signed ? false : $allowed );
		$ref = $this->member_ref( 7, 'u:https://media.example.com/t.json' ); // s = 0, handed out before detection
		$this->assertSame( 0, Ref::open( $ref )['s'] );
		$this->user = 7;
		$this->assertSame( 'ok', $this->code( Rest::transcript( $this->request( 'transcript', $ref ) ) ) );
		$this->put_mux( 'abc', array( 'policy' => 'signed' ) );
		foreach ( array( 'transcript', 'cues', 'token' ) as $purpose ) {
			$this->assertSame( 'cueflag_denied:403', $this->code( Rest::{$purpose}( $this->request( $purpose, $ref ) ) ), $purpose );
		}
		$this->put_mux( 'abc', array( 'policy' => 'drm' ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( Rest::transcript( $this->request( 'transcript', $ref ) ) ), 'drm' );
		$this->put_mux( 'abc', array( 'policy' => 'public' ) );
		$this->assertSame( 'ok', $this->code( Rest::transcript( $this->request( 'transcript', $ref ) ) ), 'public stays open' );
	}

	public function test_an_unsigned_reference_whose_id_is_now_cached_signed_gets_tokens_with_no_integration(): void {
		$this->fake_mux_cache();
		$this->with_signer();
		$ref        = $this->member_ref(); // s = 0, 12 h: as long as a signed one
		$this->user = 7;
		$this->assertSame( 'cueflag_not_signed:404', $this->code( Rest::token( $this->request( 'token', $ref ) ) ) );
		$this->put_mux( 'abc', array( 'policy' => 'signed' ) );
		$this->assertSame( 200, Rest::token( $this->request( 'token', $ref ) )->get_status() ); // signed now: it is signed
	}

	public function test_a_visitor_s_unsigned_reference_that_never_expires_is_stale_once_its_id_is_cached_signed(): void {
		// Review M1: a visitor's s = 0 reference on a post has no expiry. Upgraded to signed it would
		// fetch tokens for ever, so every route answers 410 and the client offers a reload, which
		// renders the signed player with a reference that expires in 12 h.
		$this->fake_mux_cache();
		$this->with_signer();
		$this->transcript_fixture();
		$ref = $this->ref( 'u:https://media.example.com/t.json' );
		$this->assertSame( array( 0, 0, 0 ), array( Ref::open( $ref )['u'], Ref::open( $ref )['s'], Ref::open( $ref )['x'] ) );
		$this->assertSame( 'ok', $this->code( Rest::transcript( $this->request( 'transcript', $ref ) ) ) );
		foreach ( array( 'signed', 'drm' ) as $policy ) {
			$this->put_mux( 'abc', array( 'policy' => $policy ) );
			foreach ( array( 'transcript', 'cues', 'token' ) as $purpose ) {
				$response = Rest::{$purpose}( $this->request( $purpose, $ref ) );
				$this->assertSame( 'cueflag_stale:410', $this->code( $response ), "$policy $purpose" );
				$this->assert_private_and_tokenless( $response );
			}
		}
		$this->put_mux( 'abc', array( 'policy' => 'public' ) );
		$this->assertSame( 'ok', $this->code( Rest::transcript( $this->request( 'transcript', $ref ) ) ), 'public stays open' );
	}

	public function test_a_bunny_library_made_private_later_refuses_old_references_and_signs_new_ones(): void {
		$media = 'bunny:vz-1/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		$ref = $this->ref( '', $media ); // printed while the library was public: no expiry
		$this->assertSame( 'cueflag_not_signed:404', $this->code( Rest::token( $this->request( 'token', $ref ) ) ) );
		\Cueflag\Bunny\Signer::reset();
		Filters\expectApplied( 'cueflag_bunny_signer' )->andReturn( new \Cueflag\Bunny\Signer( 'fake-bunny-token-key-0123456789ab' ) );
		foreach ( array( 'cues', 'token' ) as $purpose ) {
			$response = Rest::{$purpose}( $this->request( $purpose, $ref ) );
			$this->assertSame( 'cueflag_stale:410', $this->code( $response ), $purpose );
			$this->assert_private_and_tokenless( $response );
		}
		$new      = Access::mint( new Resource( 10, $media, '', '', false, true ) );
		$response = Rest::token( $this->request( 'token', $new ) );
		$this->assertSame( 'ok', $this->code( $response ) ); // with no Mux signer on the site
		$this->assertStringStartsWith( 'bcdn_token=HS256-', $response->get_data()['video'] );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$head = Rest::token( $this->request( 'token', $new, array(), 'HEAD' ) );
		$this->assertSame( array( 'ok', array() ), array( $this->code( $head ), $head->get_data() ) );
	}

	public function test_a_visitor_s_postless_unsigned_reference_of_7_days_is_stale_once_its_id_is_cached_signed(): void {
		$this->fake_mux_cache();
		$this->with_signer();
		$ref = Access::mint( new Resource( 0, 'mux:abc', '', '' ) );
		$this->assertEqualsWithDelta( time() + Access::LOOSE_TTL, Ref::open( $ref )['x'], 5 );
		$this->put_mux( 'abc', array( 'policy' => 'signed' ) );
		$this->assertSame( 'cueflag_stale:410', $this->code( Rest::token( $this->request( 'token', $ref ) ) ) );
		// A gated visitor's (3 h) is short enough: it gets the signed rules, and tokens.
		$gated = Access::mint( new Resource( 10, 'mux:abc', '', '', true ) );
		$this->assertSame( 200, Rest::token( $this->request( 'token', $gated ) )->get_status() );
	}

	public function test_signed_media_with_no_integration_gets_tokens(): void {
		// Owner, 2026-12-16: "if it's a signed playback id, it should sign it". Visitor and member alike.
		$this->with_signer();
		foreach ( array( 0, 7 ) as $uid ) {
			$ref        = $this->signed_ref( $uid );
			$this->user = $uid;
			$response   = Rest::token( $this->request( 'token', $ref ) );
			$this->assertSame( 200, $response->get_status(), "user $uid" );
			$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
			$data = $response->get_data();
			$this->assertSame( array( 'sub' => self::PID, 'aud' => 'v', 'exp' => $data['exp'] ), $this->jwt( $data['video'] ) );
		}
	}

	public function test_a_post_by_an_author_below_the_minimum_role_gets_no_tokens_words_or_search(): void {
		$this->fake_mux_cache();
		$this->with_signer();
		$this->offline();
		$signed   = $this->signed_ref();
		$unsigned = Access::mint( new Resource( 10, 'mux:abc', '', '', true ) ); // handed out before Mux's answer was known
		$this->put_mux( 'abc', array( 'policy' => 'signed' ) );
		$this->role = 'author';
		foreach ( array( $signed, $unsigned ) as $ref ) {
			foreach ( array( 'token', 'cues', 'transcript' ) as $route ) {
				$response = Rest::{$route}( $this->request( $route, $ref ) );
				$this->assertSame( 'cueflag_denied:403', $this->code( $response ), $route );
				$this->assert_private_and_tokenless( $response );
			}
		}
	}

	public function test_a_callback_that_refuses_signed_media_gets_no_tokens(): void {
		$this->with_signer();
		Filters\expectApplied( 'cueflag_can_view' )->once()->with( true, \Mockery::type( Resource::class ), 0, 'playback' )->andReturn( false );
		$response = Rest::token( $this->request( 'token', $this->signed_ref() ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_a_scoped_signed_video_with_no_integration_gets_no_tokens(): void {
		// R1 still holds for scopes: only the owning integration's literal true opens one.
		$this->with_signer();
		$ref        = $this->signed_ref( 7, 'fc_lesson:12' );
		$this->user = 7;
		$response   = Rest::token( $this->request( 'token', $ref ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_an_integration_that_now_refuses_revokes_the_next_refresh(): void {
		$this->with_signer();
		$allowed = true;
		Filters\expectApplied( 'cueflag_can_view' )->twice()->andReturnUsing(
			static function ( $default, $r, $uid, $purpose ) use ( &$allowed ) {
				return $allowed;
			}
		);
		$ref = $this->signed_ref( 7 );
		$this->user = 7;
		$this->assertSame( 'ok', $this->code( Rest::token( $this->request( 'token', $ref ) ) ) );
		$allowed  = false; // the membership lapsed
		$response = Rest::token( $this->request( 'token', $ref ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_the_integration_sees_the_sealed_resource_and_the_viewer(): void {
		$this->with_signer();
		$seen = array();
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturnUsing(
			static function ( $allowed, $r, $uid, $purpose ) use ( &$seen ) {
				$seen = array( $allowed, $r, $uid, $purpose );
				return true;
			}
		);
		$ref        = $this->signed_ref( 7, 'fc_lesson:12', true );
		$this->user = 7;
		$response   = Rest::token( $this->request( 'token', $ref ) );
		$this->assertSame( 200, $response->get_status() );
		[ $default, $r, $uid, $purpose ] = $seen;
		$this->assertFalse( $default ); // scoped: only its integration's literal true allows
		$this->assertSame( array( 10, 'mux:' . self::PID, true, 'fc_lesson:12', true ), array( $r->post_id, $r->media, $r->signed, $r->scope, $r->live ) );
		$this->assertSame( array( 7, 'playback' ), array( $uid, $purpose ) );
		$this->assertSame( '', $response->get_data()['storyboard'] ); // live has none
	}

	public function test_an_unsigned_video_is_not_found_and_nothing_is_minted(): void {
		// The policy allows an unsigned video on a public post, so this check is what stops it.
		Filters\expectApplied( 'cueflag_signer' )->never();
		Filters\expectApplied( 'cueflag_token_ttl' )->never();
		$response = Rest::token( $this->request( 'token', $this->signed_ref( 0, '', false, false ) ) );
		$this->assertSame( 'cueflag_not_signed:404', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_no_signer_is_a_server_error_never_an_unsigned_url(): void {
		$this->allow_signed();
		$response = Rest::token( $this->request( 'token', $this->signed_ref() ) );
		$this->assertSame( 'cueflag_no_signer:500', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
		$this->assertStringNotContainsString( 'mux.com', (string) json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( self::PID, (string) json_encode( $response->get_data() ) );
	}

	public function test_a_signer_filter_that_throws_is_no_signer_logged_once_by_class(): void {
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'vault said: key ' . self::PID . ' at /secret/path' );
			}
		);
		$ref = $this->signed_ref();
		$log = self::logged(
			function () use ( $ref ): void {
				foreach ( array( 1, 2 ) as $call ) {
					$response = Rest::token( $this->request( 'token', $ref ) );
					$this->assertSame( 'cueflag_no_signer:500', $this->code( $response ), (string) $call );
					$this->assert_private_and_tokenless( $response );
					$this->assertStringNotContainsString( 'vault', (string) json_encode( $response->get_data() ) );
				}
			}
		);
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (RuntimeException)' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'vault', $log );
		$this->assertStringNotContainsString( self::PID, $log );
	}

	public function test_a_ttl_filter_that_throws_is_no_tokens_logged_once_by_class(): void {
		$this->with_signer();
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_token_ttl' )->andReturnUsing(
			static function () {
				throw new \DomainException( 'plan lookup failed for ' . self::PID );
			}
		);
		$ref = $this->signed_ref();
		$log = self::logged(
			function () use ( $ref ): void {
				foreach ( array( 1, 2 ) as $call ) {
					$response = Rest::token( $this->request( 'token', $ref ) );
					$this->assertSame( 'cueflag_no_signer:500', $this->code( $response ), (string) $call );
					$this->assert_private_and_tokenless( $response );
				}
			}
		);
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (DomainException)' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'plan lookup', $log );
		$this->assertStringNotContainsString( self::PID, $log );
	}

	public function test_an_allowed_viewer_gets_one_token_per_audience(): void {
		$this->with_signer();
		$this->allow_signed();
		$ref        = $this->signed_ref( 7 );
		$this->user = 7;
		$before     = time();
		$response   = Rest::token( $this->request( 'token', $ref ) );
		$after      = time();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
		$data = $response->get_data();
		$this->assertSame( array( 'video', 'thumbnail', 'storyboard', 'exp', 'ttl' ), array_keys( $data ) );
		$this->assertSame( Tokens::VOD_TTL, $data['ttl'] );
		$this->assertGreaterThanOrEqual( $before + $data['ttl'], $data['exp'] );
		$this->assertLessThanOrEqual( $after + $data['ttl'], $data['exp'] );
		foreach ( array( 'video' => 'v', 'thumbnail' => 't', 'storyboard' => 's' ) as $key => $aud ) {
			$this->assertSame( array( 'sub' => self::PID, 'aud' => $aud, 'exp' => $data['exp'] ), $this->jwt( $data[ $key ] ), $key );
		}
	}

	public function test_every_call_mints_afresh_and_nothing_is_cached(): void {
		$this->with_signer();
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_token_ttl' )->twice()->andReturn( 600, 900 );
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'wp_cache_set' )->never();
		Functions\expect( 'wp_cache_add' )->never();
		$ref   = $this->signed_ref();
		$first = Rest::token( $this->request( 'token', $ref ) )->get_data();
		$again = Rest::token( $this->request( 'token', $ref ) )->get_data();
		$this->assertSame( array( 600, 900 ), array( $first['ttl'], $again['ttl'] ) );
		$this->assertGreaterThan( $first['exp'], $again['exp'] );
		$this->assertNotSame( $first['video'], $again['video'] );
		$this->assertSame( $again['exp'], $this->jwt( $again['video'] )['exp'] );
	}

	public function test_the_token_route_refuses_jsonp(): void {
		Filters\expectApplied( 'cueflag_can_view' )->never();
		Filters\expectApplied( 'cueflag_signer' )->never();
		$request = $this->request( 'token', $this->signed_ref(), array( '_jsonp' => 'cb' ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( Rest::authorize( $request, 'playback' ) ) );
		$response = Rest::token( $request );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_the_token_route_reads_the_reference_from_the_path_only(): void {
		$this->with_signer();
		$this->allow_signed();
		$good = $this->signed_ref();
		$bad  = $this->request( 'token', str_repeat( 'A', 60 ), array( 'ref' => $good ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Rest::authorize( $bad, 'playback' ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Rest::token( $bad ) ) );
		$this->assertTrue( Rest::authorize( $this->request( 'token', $good, array( 'ref' => str_repeat( 'A', 60 ) ) ), 'playback' ) );
	}

	public function test_the_token_policy_runs_once_per_request(): void {
		// Dispatch asks permission_callback, rest_send_allow_header asks it again, and the callback needs the Resource.
		$this->with_signer();
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( true );
		$request = $this->request( 'token', $this->signed_ref() );
		$this->assertTrue( Rest::authorize( $request, 'playback' ) );
		$this->assertTrue( Rest::authorize( $request, 'playback' ) );
		$this->assertSame( 200, Rest::token( $request )->get_status() );
	}

	public function test_a_reference_allowed_for_search_is_not_allowed_tokens(): void {
		// The same reference, asked for another purpose, runs the policy again for that purpose.
		$this->with_signer();
		Filters\expectApplied( 'cueflag_can_view' )->twice()->andReturnUsing(
			static fn( $allowed, $r, $uid, $purpose ) => 'cues' === $purpose
		);
		$request = $this->request( 'token', $this->signed_ref() );
		$this->assertTrue( Rest::authorize( $request, 'cues' ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( Rest::token( $request ) ) );
	}

	public function test_head_runs_the_policy_but_mints_nothing(): void {
		// WordPress answers HEAD with the GET handler and sends no body: nothing to sign for.
		Filters\expectApplied( 'cueflag_can_view' )->twice()->andReturnUsing(
			static fn( $allowed, $r, $uid, $purpose ) => $r->signed && 'playback' === $purpose ? true : $allowed
		);
		$this->with_signer(); // asked whether there is one (as GET would answer 500 without), never used
		Filters\expectApplied( 'cueflag_token_ttl' )->never();
		$response = Rest::token( $this->request( 'token', $this->signed_ref(), array(), 'HEAD' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
		$this->assert_private_and_tokenless( $response );
		$this->assertSame( 'cueflag_not_signed:404', $this->code( Rest::token( $this->request( 'token', $this->signed_ref( 0, '', false, false ), array(), 'HEAD' ) ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Rest::token( $this->request( 'token', str_repeat( 'A', 60 ), array(), 'HEAD' ) ) ) );
	}

	public function test_head_without_a_signer_is_no_signer_like_get(): void {
		// The same 500 as GET, so a HEAD can't tell "allowed" from "can't be served"; still nothing minted.
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_token_ttl' )->never();
		$response = Rest::token( $this->request( 'token', $this->signed_ref(), array(), 'HEAD' ) );
		$this->assertSame( 'cueflag_no_signer:500', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	public function test_head_with_a_throwing_signer_callback_is_no_signer(): void {
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'secret detail' );
			}
		);
		$log = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$response = Rest::token( $this->request( 'token', $this->signed_ref(), array(), 'HEAD' ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			$logged = (string) file_get_contents( $log );
			unlink( $log );
		}
		$this->assertSame( 'cueflag_no_signer:500', $this->code( $response ) );
		$this->assertStringNotContainsString( 'secret detail', $logged );
	}

	public function test_head_is_refused_like_get(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( false );
		Filters\expectApplied( 'cueflag_signer' )->never();
		$response = Rest::token( $this->request( 'token', $this->signed_ref(), array(), 'HEAD' ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $response ) );
		$this->assert_private_and_tokenless( $response );
	}

	// ---- Page caches (LiteSpeed caches visitors' REST GETs and honours only DONOTCACHEPAGE) -----

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_token_answer_is_kept_out_of_page_caches(): void {
		$this->with_signer();
		$this->allow_signed();
		$ref = $this->signed_ref(); // a visitor's: minting it defines nothing
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 200, Rest::token( $this->request( 'token', $ref ) )->get_status() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_token_error_is_kept_out_of_page_caches(): void {
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Rest::token( $this->request( 'token', str_repeat( 'A', 60 ) ) ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_transcript_answer_is_kept_out_of_page_caches(): void {
		$this->transcript_fixture();
		$this->assertSame( 200, Rest::transcript( $this->request( 'transcript', $this->ref( 'u:https://media.example.com/t.json' ) ) )->get_status() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_cues_answer_is_kept_out_of_page_caches(): void {
		$this->transcript_fixture();
		$this->assertSame( 200, Rest::cues( $this->request( 'cues', $this->ref( 'u:https://media.example.com/t.json' ) ) )->get_status() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wordpress_s_own_errors_on_our_routes_are_kept_out_of_page_caches(): void {
		// rest_no_route, rest_invalid_param, a permission error: post_dispatch() is all that sees them.
		Rest::post_dispatch( new \WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 ), null, new \WP_REST_Request( 'GET', '/cueflag/v1/token/' . str_repeat( 'A', 3000 ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_serving_our_response_keeps_it_out_of_page_caches(): void {
		$server = new class() {
			public function send_header( $k, $v ) {}
			public function remove_header( $k ) {}
		};
		Functions\when( 'get_http_origin' )->justReturn( '' );
		Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', '/cueflag/v1/token/x' ), $server );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_jsonp_refusal_is_kept_out_of_page_caches(): void {
		// WordPress sends that 400 before any response filter runs.
		$server = new class() {
			public function send_header( $k, $v ) {}
		};
		Functions\when( 'rest_get_server' )->justReturn( $server );
		$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => '/cueflag/v1/token/x' ) );
		$this->assertFalse( Rest::jsonp_enabled( true ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_other_routes_stay_cacheable(): void {
		$server = new class() {
			public function send_header( $k, $v ) {}
			public function remove_header( $k ) {}
		};
		Functions\when( 'rest_get_server' )->justReturn( $server );
		Functions\when( 'get_http_origin' )->justReturn( '' );
		foreach ( array( '/wp/v2/posts', '/cueflag/v10/token/x' ) as $route ) {
			Rest::post_dispatch( new \WP_REST_Response( array(), 200 ), null, new \WP_REST_Request( 'GET', $route ) );
			Rest::pre_serve( false, new \WP_REST_Response( array() ), new \WP_REST_Request( 'GET', $route ), $server );
			$GLOBALS['wp'] = (object) array( 'query_vars' => array( 'rest_route' => $route ) );
			$this->assertTrue( Rest::jsonp_enabled( true ) );
		}
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}
}
