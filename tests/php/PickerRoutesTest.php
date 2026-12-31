<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use Cueflag\Mux\PickerRoutes;
use Cueflag\Rest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The block editor's Mux picker routes (plan Task 9, Q2): GET /mux/assets (browse, editors) and
 * GET /mux/playback/{id} (one typed ID, anyone who edits posts). Fake HTTP (wp_remote_request counts
 * every request) and FakeMuxCache's fake transients and credentials: no test calls api.mux.com.
 */
final class PickerRoutesTest extends TestCase {
	use FakeMuxCache;

	private const BROWSE = 'cueflag/v1' . PickerRoutes::ASSETS;
	private const LOOKUP = 'cueflag/v1' . PickerRoutes::PLAYBACK;
	private const PB     = 'Pb00abcDEF123';

	/** Roles as capabilities: what current_user_can() answers. */
	private const ROLES = array(
		'subscriber'    => array( 'read' ),
		'contributor'   => array( 'read', 'edit_posts' ),
		'author'        => array( 'read', 'edit_posts', 'publish_posts' ),
		'editor'        => array( 'read', 'edit_posts', 'publish_posts', 'edit_others_posts' ),
		'administrator' => array( 'read', 'edit_posts', 'publish_posts', 'edit_others_posts', 'manage_options' ),
	);

	/** @var array<string, array> */
	private array $routes = array();
	private int $user = 5;
	/** @var list<string> */
	private array $caps = array();
	/** @var list<string> every URL requested */
	private array $http = array();
	/** @var callable(string): array */
	private $answer;
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->routes = array();
		$this->http   = array();
		$this->as( 'editor' );
		$this->fake_mux_cache();
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->mux_transients[ $k ] );
				return true;
			}
		);
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->user > 0 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $this->user > 0 && in_array( $cap, $this->caps, true ) );
		Functions\when( 'rest_convert_error_to_response' )->alias(
			static fn( \WP_Error $e ) => new \WP_REST_Response(
				array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message(), 'data' => $e->get_error_data() ),
				(int) ( $e->get_error_data()['status'] ?? 500 )
			)
		);
		$this->answer = fn( string $url ) => $this->mux_answer( $url );
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url ) {
				$this->http[] = $url;
				return ( $this->answer )( $url );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
		Rest::register();
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		parent::tearDown();
	}

	private function as( string $role, int $id = 5 ): void {
		$this->user = 'visitor' === $role ? 0 : $id;
		$this->caps = self::ROLES[ $role ] ?? array();
	}

	private function no_credentials(): void {
		$this->mux_credentials = null;
		Credentials::reset();
	}

	// ---- fake Mux ----------------------------------------------------------------------------------

	private static function json( int $status, array $data, array $headers = array() ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => (string) json_encode( $data ), 'headers' => $headers );
	}

	/** A healthy Mux: any playback ID is a signed asset; the asset list is one page with extras. */
	private function mux_answer( string $url ): array {
		if ( 1 === preg_match( '#/video/v1/playback-ids/([A-Za-z0-9]+)$#', $url ) ) {
			return self::json( 200, array( 'data' => array( 'id' => 'x', 'policy' => 'signed', 'object' => array( 'type' => 'asset', 'id' => 'As00xyz789' ) ) ) );
		}
		if ( str_contains( $url, '/video/v1/assets/' ) ) {
			return self::json( 200, array( 'data' => array( 'id' => 'As00xyz789', 'status' => 'ready', 'duration' => 754.321, 'meta' => array( 'title' => 'Lesson <7>' ), 'passthrough' => 'private', 'tracks' => array() ) ) );
		}
		if ( str_contains( $url, '/video/v1/assets?' ) ) {
			return self::json(
				200,
				array(
					'data'        => array(
						array(
							'id'           => 'As00one',
							'status'       => 'ready',
							'duration'     => 12.34,
							'created_at'   => '1796000000',
							'meta'         => array( 'title' => 'One', 'creator_id' => 'c' ),
							'passthrough'  => 'secret note',
							'tracks'       => array( array( 'type' => 'video' ) ),
							'master'       => array( 'url' => 'https://master.mux.com/x' ),
							'playback_ids' => array( array( 'id' => 'PbOne', 'policy' => 'signed', 'extra' => 'no' ) ),
						),
					),
					'next_cursor' => 'abc+/=',
					'environment' => 'prod',
				)
			);
		}
		throw new \LogicException( 'unexpected request' );
	}

	// ---- dispatch ----------------------------------------------------------------------------------

	private function browse_request( ?string $cursor = null ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/cueflag/v1/mux/assets' );
		if ( null !== $cursor ) {
			$request->set_query_params( array( 'cursor' => $cursor ) );
		}
		return $request;
	}

	private function lookup_request( string $id = self::PB ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/cueflag/v1/mux/playback/' . $id );
		$request->set_url_params( array( 'id' => $id ) );
		return $request;
	}

	/**
	 * As WordPress's WP_REST_Server::dispatch(): each arg's validate_callback for any non-null
	 * value (has_valid_params(), 400 rest_invalid_param), then its sanitize_callback, BEFORE the
	 * permission_callback; then the callback; our post_dispatch.
	 */
	private function dispatch( string $route, \WP_REST_Request $request ): \WP_REST_Response {
		$endpoint = $this->routes[ $route ];
		$invalid  = array();
		foreach ( $endpoint['args'] ?? array() as $key => $arg ) {
			$value = $request->get_param( $key );
			if ( null !== $value && isset( $arg['validate_callback'] ) ) {
				$valid = $arg['validate_callback']( $value, $request, $key );
				if ( false === $valid || $valid instanceof \WP_Error ) {
					$invalid[] = $key;
				}
			}
		}
		if ( $invalid ) {
			$response = rest_convert_error_to_response( new \WP_Error( 'rest_invalid_param', 'Invalid parameter(s): ' . implode( ', ', $invalid ), array( 'status' => 400 ) ) );
			return Rest::post_dispatch( $response, null, $request );
		}
		foreach ( $endpoint['args'] ?? array() as $key => $arg ) {
			$value = $request->get_param( $key );
			if ( null !== $value && isset( $arg['sanitize_callback'] ) ) {
				$request[ $key ] = $arg['sanitize_callback']( $value, $request, $key );
			}
		}
		$allowed  = $endpoint['permission_callback']( $request );
		$response = $allowed instanceof \WP_Error ? rest_convert_error_to_response( $allowed ) : $endpoint['callback']( $request );
		return Rest::post_dispatch( $response, null, $request );
	}

	private function browse( ?string $cursor = null ): \WP_REST_Response {
		return $this->dispatch( self::BROWSE, $this->browse_request( $cursor ) );
	}

	private function lookup( string $id = self::PB ): \WP_REST_Response {
		return $this->dispatch( self::LOOKUP, $this->lookup_request( $id ) );
	}

	private function code( \WP_REST_Response $r ): string {
		return $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok';
	}

	// ---- registration ------------------------------------------------------------------------------

	public function test_two_get_routes_on_the_namespace_without_batching(): void {
		$this->assertArrayHasKey( self::BROWSE, $this->routes );
		$this->assertArrayHasKey( self::LOOKUP, $this->routes );
		foreach ( array( self::BROWSE, self::LOOKUP ) as $route ) {
			$this->assertSame( 'GET', $this->routes[ $route ]['methods'] );
			$this->assertArrayNotHasKey( 'allow_batch', $this->routes[ $route ] );
		}
		$this->assertSame( array( PickerRoutes::class, 'permit_browse' ), $this->routes[ self::BROWSE ]['permission_callback'] );
		$this->assertSame( array( PickerRoutes::class, 'permit_lookup' ), $this->routes[ self::LOOKUP ]['permission_callback'] );
	}

	public function test_the_playback_id_is_validated(): void {
		$this->assertSame( 1, preg_match( '@^/' . self::LOOKUP . '$@i', '/cueflag/v1/mux/playback/' . self::PB ) );
		$this->assertSame( 0, preg_match( '@^/' . self::LOOKUP . '$@i', '/cueflag/v1/mux/playback/ab-c' ) );
		$this->assertSame( 0, preg_match( '@^/' . self::LOOKUP . '$@i', '/cueflag/v1/mux/playback/' . str_repeat( 'a', 129 ) ) );
		$validate = $this->routes[ self::LOOKUP ]['args']['id']['validate_callback'];
		$this->assertTrue( $validate( self::PB, new \WP_REST_Request(), 'id' ) ); // WordPress's three arguments
		$this->assertTrue( $validate( str_repeat( 'a', 128 ), new \WP_REST_Request(), 'id' ) );
		$this->assertFalse( $validate( str_repeat( 'a', 129 ), new \WP_REST_Request(), 'id' ) );
		$this->assertFalse( $validate( 'ab_c', new \WP_REST_Request(), 'id' ) );
		$this->assertFalse( $validate( array( 'abc' ), new \WP_REST_Request(), 'id' ) );
	}

	public function test_the_cursor_is_optional_and_validated_as_the_client_validates_it(): void {
		$arg = $this->routes[ self::BROWSE ]['args']['cursor'];
		$this->assertFalse( $arg['required'] ?? false );
		$validate = $arg['validate_callback'];
		$this->assertTrue( $validate( '', new \WP_REST_Request(), 'cursor' ) ); // ?cursor= is the first page
		$this->assertTrue( $validate( 'eyJhIjoxfQ==', new \WP_REST_Request(), 'cursor' ) );
		$this->assertTrue( $validate( 'a+b/c_d-e=', new \WP_REST_Request(), 'cursor' ) ); // base64 and base64url
		$this->assertTrue( $validate( str_repeat( 'a', 512 ), new \WP_REST_Request(), 'cursor' ) );
		$this->assertFalse( $validate( str_repeat( 'a', 513 ), new \WP_REST_Request(), 'cursor' ) );
		$this->assertFalse( $validate( 'a b', new \WP_REST_Request(), 'cursor' ) );
		$this->assertFalse( $validate( "a\n", new \WP_REST_Request(), 'cursor' ) );
		$this->assertFalse( $validate( 'a&limit=1', new \WP_REST_Request(), 'cursor' ) );
		$this->assertFalse( $validate( array( 'a' ), new \WP_REST_Request(), 'cursor' ) );
	}

	public function test_an_empty_cursor_is_the_first_page(): void {
		$r = $this->browse( '' );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertCount( 1, $r->get_data()['items'] );
		$this->assertSame( array( 'https://api.mux.com/video/v1/assets?limit=100' ), $this->http );
	}

	public function test_a_bad_cursor_is_wordpress_s_400_before_the_permission_check(): void {
		// A raw "+" in a query string arrives as a space.
		$this->assertSame( 'rest_invalid_param:400', $this->code( $this->browse( 'abc def' ) ) );
		$request = $this->browse_request();
		$request->set_query_params( array( 'cursor' => array( 'a' ) ) );
		$this->assertSame( 'rest_invalid_param:400', $this->code( $this->dispatch( self::BROWSE, $request ) ) );
		$this->as( 'visitor' );
		$this->assertSame( 'rest_invalid_param:400', $this->code( $this->browse( 'a b' ) ) );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->browse( 'abc' ) ) );
		$this->assertSame( array(), $this->http );
	}

	public function test_the_callback_checks_the_cursor_again_if_validation_is_bypassed(): void {
		// Defence in depth: called directly, as a filter that rewrote the request could.
		foreach ( array( 'a b', array( 'a' ) ) as $cursor ) {
			$request = $this->browse_request();
			$request->set_query_params( array( 'cursor' => $cursor ) );
			$this->assertSame( 'cueflag_mux_bad_cursor:400', $this->code( PickerRoutes::browse( $request ) ) );
		}
		$this->assertSame( array(), $this->http );
	}

	// ---- who may -----------------------------------------------------------------------------------

	/** @return array<string, array{0: string, 1: string, 2: string}> role, browse, lookup */
	public static function roles(): array {
		return array(
			'visitor'       => array( 'visitor', 'cueflag_login:401', 'cueflag_login:401' ),
			'subscriber'    => array( 'subscriber', 'cueflag_forbidden:403', 'cueflag_forbidden:403' ),
			'contributor'   => array( 'contributor', 'cueflag_forbidden:403', 'ok' ),
			'author'        => array( 'author', 'cueflag_forbidden:403', 'ok' ),
			'editor'        => array( 'editor', 'ok', 'ok' ),
			'administrator' => array( 'administrator', 'ok', 'ok' ),
		);
	}

	#[DataProvider( 'roles' )]
	public function test_browsing_needs_editors_and_lookup_needs_edit_posts( string $role, string $browse, string $lookup ): void {
		$this->as( $role );
		$this->assertSame( $browse, $this->code( $this->browse() ) );
		$this->assertSame( $lookup, $this->code( $this->lookup() ) );
		if ( 'ok' !== $browse && 'ok' !== $lookup ) {
			$this->assertSame( array(), $this->http, 'a refused request asks Mux nothing' );
		}
	}

	public function test_the_filter_can_narrow_browsing_for_an_editor(): void {
		$seen = array();
		Filters\expectApplied( 'cueflag_can_browse_mux' )->andReturnUsing(
			static function ( $allowed, $user ) use ( &$seen ) {
				$seen[] = array( $allowed, $user );
				return false;
			}
		);
		$this->as( 'editor', 42 );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->browse() ) );
		$this->assertSame( array( true, 42 ), $seen[0] ); // the default and the user
		$this->assertSame( 'ok', $this->code( $this->lookup() ) ); // lookup isn't browsing
	}

	public function test_the_filter_can_widen_browsing_to_an_author(): void {
		Filters\expectApplied( 'cueflag_can_browse_mux' )->andReturn( true );
		$this->as( 'author' );
		$this->assertSame( 'ok', $this->code( $this->browse() ) );
	}

	public function test_the_filter_cannot_widen_browsing_past_edit_posts(): void {
		Filters\expectApplied( 'cueflag_can_browse_mux' )->andReturn( true );
		$this->as( 'subscriber' );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->browse() ) );
	}

	/** @return array<string, array{0: mixed}> */
	public static function truthy(): array {
		return array( 'one' => array( 1 ), 'string' => array( 'yes' ), 'string 1' => array( '1' ), 'array' => array( array( true ) ) );
	}

	#[DataProvider( 'truthy' )]
	public function test_the_filter_needs_a_literal_true( mixed $answer ): void {
		Filters\expectApplied( 'cueflag_can_browse_mux' )->andReturn( $answer );
		$this->as( 'author' );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->browse() ) );
		$this->as( 'editor' );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->browse() ) );
	}

	public function test_can_browse_is_the_route_s_rule_for_the_current_user(): void {
		$this->as( 'editor' );
		$this->assertTrue( PickerRoutes::can_browse() );
		$this->as( 'author' );
		$this->assertFalse( PickerRoutes::can_browse() );
		$this->as( 'visitor' );
		$this->assertFalse( PickerRoutes::can_browse() );
	}

	public function test_jsonp_is_refused_on_both(): void {
		$request = $this->browse_request();
		$request->set_query_params( array( '_jsonp' => 'cb' ) );
		$this->assertSame( 400, $this->dispatch( self::BROWSE, $request )->get_status() );
		$request = $this->lookup_request();
		$request->set_query_params( array( '_jsonp' => 'cb' ) );
		$this->assertSame( 400, $this->dispatch( self::LOOKUP, $request )->get_status() );
		$this->assertSame( array(), $this->http );
	}

	// ---- no API ------------------------------------------------------------------------------------

	public function test_no_credentials_is_503_on_both_and_asks_nothing(): void {
		$this->no_credentials();
		$this->as( 'administrator' );
		$browse = $this->browse();
		$lookup = $this->lookup();
		$this->assertSame( 'cueflag_mux_off:503', $this->code( $browse ) );
		$this->assertSame( 'cueflag_mux_off:503', $this->code( $lookup ) );
		$this->assertSame( array(), $this->http );
	}

	public function test_a_visitor_without_credentials_still_gets_401_first(): void {
		$this->no_credentials();
		$this->as( 'visitor' );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->browse() ) );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->lookup() ) );
	}

	// ---- answers -----------------------------------------------------------------------------------

	public function test_browse_answers_only_the_allow_list(): void {
		$r = $this->browse();
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( array( 'items', 'next' ), array_keys( $data ) );
		$this->assertSame( 'abc+/=', $data['next'] );
		$this->assertCount( 1, $data['items'] );
		$this->assertSame(
			array(
				'asset_id'     => 'As00one',
				'title'        => 'One',
				'duration'     => 12.3,
				'status'       => 'ready',
				'created_at'   => 1796000000,
				'playback_ids' => array( array( 'id' => 'PbOne', 'policy' => 'signed' ) ),
			),
			$data['items'][0]
		);
		$json = (string) json_encode( $data );
		foreach ( array( 'secret note', 'master', 'tracks', 'creator', 'prod', 'extra', 'passthrough' ) as $leak ) {
			$this->assertStringNotContainsString( $leak, $json );
		}
	}

	public function test_browse_trims_a_cached_page_with_extra_keys_too(): void {
		$env = $this->mux_credentials->environment();
		$this->mux_transients[ 'cueflag_mux_' . $env . '__assets_' . md5( '' ) ] = array(
			'items'       => array(
				array(
					'asset_id'     => 'As00two',
					'title'        => 'Two',
					'duration'     => null,
					'status'       => 'preparing',
					'created_at'   => 5,
					'playback_ids' => array( array( 'id' => 'PbTwo', 'policy' => 'public', 'token' => 'x' ), 'junk' ),
					'passthrough'  => 'leak',
					'url'          => 'https://stream.mux.com/PbTwo.m3u8',
				),
				'junk',
				array( 'asset_id' => 'bad id!', 'title' => 'x', 'status' => 'ready' ),
			),
			'next'        => '',
			'environment' => 'leak',
			'hint'        => 'leak',
		);
		$data = $this->browse()->get_data();
		$this->assertSame( array(), $this->http, 'a cached page asks Mux nothing' );
		$this->assertSame( array( 'items', 'next' ), array_keys( $data ) );
		$this->assertSame(
			array(
				array(
					'asset_id'     => 'As00two',
					'title'        => 'Two',
					'duration'     => null,
					'status'       => 'preparing',
					'created_at'   => 5,
					'playback_ids' => array( array( 'id' => 'PbTwo', 'policy' => 'public' ) ),
				),
			),
			$data['items']
		);
		$this->assertStringNotContainsString( 'leak', (string) json_encode( $data ) );
	}

	public function test_a_cached_page_s_unusable_next_cursor_ends_the_list(): void {
		$key = 'cueflag_mux_' . $this->mux_credentials->environment() . '__assets_' . md5( '' );
		foreach ( array( 'a b', 'a&limit=1', str_repeat( 'a', 513 ), 42, array( 'a' ) ) as $next ) {
			$this->mux_transients[ $key ] = array( 'items' => array(), 'next' => $next );
			$this->assertSame( array( 'items' => array(), 'next' => '' ), $this->browse()->get_data() );
		}
		$this->assertSame( array(), $this->http );
	}

	public function test_lookup_answers_only_the_allow_list_with_seconds(): void {
		$this->as( 'author' );
		$r = $this->lookup();
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame(
			array( 'policy' => 'signed', 'type' => 'asset', 'title' => 'Lesson <7>', 'duration' => 754.3, 'status' => 'ready' ),
			$r->get_data()
		);
		$this->assertCount( 2, $this->http ); // the playback ID, then its asset
	}

	public function test_lookup_trims_a_cached_answer_with_extra_keys(): void {
		$this->put_mux( self::PB, array( 'duration_ds' => 6000, 'passthrough' => 'leak', 'environment' => 'leak' ) );
		$data = $this->lookup()->get_data();
		$this->assertSame( array(), $this->http );
		$this->assertSame( array( 'policy' => 'signed', 'type' => 'asset', 'title' => 'T', 'duration' => 600.0, 'status' => 'ready' ), $data );
	}

	public function test_a_live_stream_has_no_duration(): void {
		$this->put_mux( self::PB, array( 'type' => 'live_stream', 'asset_id' => null, 'duration_ds' => null, 'title' => '', 'status' => '' ) );
		$this->assertSame( array( 'policy' => 'signed', 'type' => 'live_stream', 'title' => '', 'duration' => null, 'status' => '' ), $this->lookup()->get_data() );
	}

	public function test_answers_carry_the_namespace_s_headers(): void {
		foreach ( array( $this->browse(), $this->lookup() ) as $r ) {
			$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
			$this->assertSame( 'noindex', $r->get_headers()['X-Robots-Tag'] ?? null );
		}
		$this->as( 'visitor' );
		$this->assertSame( 'private, no-store', $this->browse()->get_headers()['Cache-Control'] ?? null );
	}

	// ---- Mux's failures ----------------------------------------------------------------------------

	public function test_a_mux_401_is_the_token_was_refused_with_no_detail(): void {
		$this->answer = static fn() => self::json( 401, array( 'error' => array( 'type' => 'unauthorized', 'messages' => array( 'Token cueflagfaketoken01 detail' ) ) ), array( 'www-authenticate' => 'Basic realm=mux' ) );
		foreach ( array( $this->browse(), $this->lookup() ) as $r ) {
			$this->assertSame( 'cueflag_mux_unauthorized:502', $this->code( $r ) );
			$this->assertSame( 'The Mux API token was refused.', $r->get_data()['message'] );
			$this->assertSame( array( 'status' => 502 ), $r->get_data()['data'] );
			$json = (string) json_encode( $r->get_data() ) . json_encode( $r->get_headers() );
			foreach ( array( 'detail', 'cueflagfaketoken01', 'n01', 'realm', 'Basic' ) as $leak ) {
				$this->assertStringNotContainsString( $leak, $json );
			}
		}
	}

	/** @return array<string, array{0: int, 1: string, 2: string}> Mux's status, browse, lookup */
	public static function failures(): array {
		return array(
			'403' => array( 403, 'cueflag_mux_forbidden:502', 'cueflag_mux_forbidden:502' ),
			'404' => array( 404, 'cueflag_mux_bad_response:502', 'cueflag_mux_not_found:404' ),
			'500' => array( 500, 'cueflag_mux_unavailable:504', 'cueflag_mux_unavailable:504' ),
			'302' => array( 302, 'cueflag_mux_bad_response:502', 'cueflag_mux_bad_response:502' ),
			'429' => array( 429, 'cueflag_mux_rate_limited:503', 'cueflag_mux_rate_limited:503' ),
		);
	}

	#[DataProvider( 'failures' )]
	public function test_mux_failures_map_to_fixed_codes( int $status, string $browse, string $lookup ): void {
		$this->answer = static fn() => self::json( $status, array( 'error' => array( 'messages' => array( 'upstream words' ) ) ) );
		$b = $this->browse();
		Client::reset();
		$this->mux_transients = array(); // the 429's hold would otherwise answer the lookup
		$l = $this->lookup();
		$this->assertSame( $browse, $this->code( $b ) );
		$this->assertSame( $lookup, $this->code( $l ) );
		foreach ( array( $b, $l ) as $r ) {
			$this->assertStringNotContainsString( 'upstream', (string) json_encode( $r->get_data() ) );
		}
	}

	public function test_mux_s_rate_limit_says_when_to_retry(): void {
		$this->answer = static fn() => self::json( 429, array(), array( 'retry-after' => '7' ) );
		$r = $this->lookup();
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $r ) );
		$this->assertSame( (string) PickerRoutes::MUX_RETRY, $r->get_headers()['Retry-After'] ?? null );
		// The environment is on hold: a fresh ID asks nothing and gets the same.
		$http = count( $this->http );
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $this->lookup( 'Pb00other' ) ) );
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $this->browse() ) );
		$this->assertCount( $http, $this->http );
	}

	public function test_a_cached_not_found_is_404_without_a_request(): void {
		$this->put_mux_error( self::PB, 'not_found' );
		$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $this->lookup() ) );
		$this->assertSame( array(), $this->http );
	}

	// ---- per-user limits ---------------------------------------------------------------------------

	public function test_lookups_that_ask_mux_are_limited_per_user(): void {
		$this->as( 'author', 11 );
		for ( $i = 0; $i < PickerRoutes::LOOKUPS; $i++ ) {
			$this->assertSame( 'ok', $this->code( $this->lookup( 'Pb' . $i ) ), "lookup $i" );
		}
		$http = count( $this->http );
		$r    = $this->lookup( 'PbOneTooMany' );
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $r ) );
		$this->assertCount( $http, $this->http, 'over the limit asks Mux nothing' );
		$retry = (int) ( $r->get_headers()['Retry-After'] ?? 0 );
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( PickerRoutes::WINDOW, $retry );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
		// A cached ID still answers: it asks Mux nothing.
		$this->assertSame( 'ok', $this->code( $this->lookup( 'Pb3' ) ) );
		// Another user has a budget of their own.
		$this->as( 'author', 12 );
		$this->assertSame( 'ok', $this->code( $this->lookup( 'PbOneTooMany' ) ) );
	}

	public function test_cached_lookups_do_not_count(): void {
		$this->as( 'author', 11 );
		$this->put_mux( self::PB );
		for ( $i = 0; $i < PickerRoutes::LOOKUPS + 5; $i++ ) {
			$this->assertSame( 'ok', $this->code( $this->lookup() ) );
		}
		$this->put_mux_error( 'Pb00gone', 'not_found' );
		for ( $i = 0; $i < PickerRoutes::LOOKUPS + 5; $i++ ) {
			$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $this->lookup( 'Pb00gone' ) ) );
		}
		$this->assertSame( array(), $this->http );
		$this->assertSame( 'ok', $this->code( $this->lookup( 'Pb00fresh' ) ) ); // the budget is untouched
	}

	public function test_a_cache_check_schedules_nothing(): void {
		$this->lookup();
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_the_window_ends(): void {
		$this->as( 'author', 11 );
		for ( $i = 0; $i < PickerRoutes::LOOKUPS; $i++ ) {
			$this->lookup( 'Pb' . $i );
		}
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $this->lookup( 'PbNext' ) ) );
		foreach ( $this->mux_transients as $key => $value ) {
			if ( str_starts_with( $key, 'cueflag_mux__user_' ) ) {
				$this->mux_transients[ $key ]['until'] = time() - 1; // as if the window had passed
			}
		}
		$this->assertSame( 'ok', $this->code( $this->lookup( 'PbNext' ) ) );
	}

	public function test_the_limit_is_kept_in_a_cueflag_mux_transient_uninstall_removes(): void {
		$this->as( 'author', 11 );
		$this->lookup();
		$keys = array_values( array_filter( array_keys( $this->mux_transients ), static fn( $k ) => str_contains( $k, '__user_' ) ) );
		$this->assertSame( array( 'cueflag_mux__user_lookup_11' ), $keys );
	}

	public function test_page_fetches_are_limited_per_user_and_cached_pages_do_not_count(): void {
		$this->as( 'editor', 21 );
		for ( $i = 0; $i < PickerRoutes::PAGES; $i++ ) {
			$this->assertSame( 'ok', $this->code( $this->browse( 'c' . $i ) ), "page $i" );
		}
		$http = count( $this->http );
		$r    = $this->browse( 'cNext' );
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $r ) );
		$this->assertNotNull( $r->get_headers()['Retry-After'] ?? null );
		$this->assertCount( $http, $this->http );
		$this->assertSame( 'ok', $this->code( $this->browse( 'c0' ) ) ); // cached
		$this->assertSame( 'ok', $this->code( $this->lookup( 'Pb00x' ) ) ); // a separate budget
	}
}
