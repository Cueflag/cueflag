<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Access;
use Cueflag\Progress\Routes;
use Cueflag\Progress\Store;
use Cueflag\Ref;
use Cueflag\Resource;
use Cueflag\Rest;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ProgressRoutesTest extends TestCase {
	use FakeMuxCache;

	private const ROUTE = 'cueflag/v1/progress/' . Rest::REF;

	/** @var array<string, array> */
	private array $routes = array();
	private int $user = 7;
	private bool $ready = true;
	private FakeProgressDb $db;
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->routes = array();
		$this->user   = 7;
		$this->ready  = true;
		Store::reset_cache();
		$this->db        = new FakeProgressDb();
		$GLOBALS['wpdb'] = $this->db;
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => match ( $name ) {
			'cueflag_db_version'   => $this->ready ? '2' : '1',
			'cueflag_ref_rotation' => 1,
			default                => $default,
		} );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->user > 0 );
		// Access: post 10 is published.
		Functions\when( 'get_post' )->alias( static fn( $id ) => 10 === $id ? (object) array( 'ID' => 10, 'post_status' => 'publish' ) : null );
		Functions\when( 'get_post_modified_time' )->alias( static fn( $f, $gmt, $id ) => 10 === $id ? 1796000000 : false );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_post_publicly_viewable' )->alias( static fn( $p ) => 'publish' === $p->post_status );
		Functions\when( 'get_post_field' )->alias( static fn( $field, $id ) => 10 === $id && 'post_author' === $field ? 3 : '' ); // an Editor
		Functions\when( 'user_can' )->alias( static fn( $uid, $cap, $id = null ) => null === $id && 3 === $uid && self::role_has( 'editor', $cap ) );
		Functions\when( 'rest_convert_error_to_response' )->alias(
			static fn( \WP_Error $e ) => new \WP_REST_Response(
				array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message(), 'data' => $e->get_error_data() ),
				(int) ( $e->get_error_data()['status'] ?? 500 )
			)
		);
		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
		Rest::register();
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		unset( $GLOBALS['wpdb'] );
		Store::reset_cache();
		parent::tearDown();
	}

	public function test_a_member_whose_history_is_off_saves_and_reads_nothing(): void {
		$this->db->put( 7, 'mux:abc123', array( 'version' => 1 ) );
		$was = $this->db->rows;
		Functions\when( 'get_user_meta' )->alias( static fn( $u, $k ) => 7 === $u && 'cueflag_history' === $k ? 'off' : '' );
		$ref = $this->ref(); // a page opened before it was turned off
		$this->db->log = array();
		$this->assertSame( 'cueflag_history_off:403', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
		$this->assertSame( 'cueflag_history_off:403', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 1, 'position' => 5, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( 'cueflag_history_off:403', $this->code( $this->dispatch( $this->request( 'an-expired-one' ) ) ) ); // so the page forgets what it noted
		$this->assertSame( $was, $this->db->rows );
		$this->assertSame( array(), $this->db->log );
	}

	private function ref( string $media = 'mux:abc123', string $scope = '', bool $live = false ): string {
		$ref = Access::mint( new Resource( 10, $media, '', '', false, false, $scope, $live ) );
		$this->assertIsString( $ref );
		return $ref;
	}

	private function request( string $ref, string $method = 'GET', ?string $body = null, string $type = 'application/json' ): \WP_REST_Request {
		$request = new \WP_REST_Request( $method, '/cueflag/v1/progress/' . $ref );
		$request->set_url_params( array( 'ref' => $ref ) );
		if ( null !== $body ) {
			$request->set_body( $body );
			$request->set_header( 'Content-Type', $type );
			$request->set_header( 'Content-Length', (string) strlen( $body ) );
		}
		return $request;
	}

	private function post( string $ref, array|string $report ): \WP_REST_Request {
		return $this->request( $ref, 'POST', is_string( $report ) ? $report : json_encode( $report ) );
	}

	/** As WordPress dispatches: the endpoint for the method, its permission_callback, then its callback; our post_dispatch. */
	private function dispatch( \WP_REST_Request $request ): \WP_REST_Response {
		$endpoint = null;
		foreach ( $this->routes[ self::ROUTE ] as $candidate ) {
			if ( $candidate['methods'] === $request->get_method() ) {
				$endpoint = $candidate;
			}
		}
		$this->assertNotNull( $endpoint, 'no endpoint for ' . $request->get_method() );
		$allowed  = $endpoint['permission_callback']( $request );
		$response = $allowed instanceof \WP_Error ? rest_convert_error_to_response( $allowed ) : $endpoint['callback']( $request );
		return Rest::post_dispatch( $response, null, $request );
	}

	private function code( \WP_REST_Response $r ): string {
		return $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok';
	}

	// ---- registration ------------------------------------------------------------------------------

	public function test_get_and_post_on_one_route_with_the_reference_validator(): void {
		$this->assertArrayHasKey( self::ROUTE, $this->routes );
		$endpoints = $this->routes[ self::ROUTE ];
		$this->assertSame( array( 'GET', 'POST' ), array_column( $endpoints, 'methods' ) );
		foreach ( $endpoints as $args ) {
			$this->assertArrayNotHasKey( 'allow_batch', $args );
			$this->assertSame( array( Routes::class, 'permit' ), $args['permission_callback'] );
			$validate = $args['args']['ref']['validate_callback'];
			$this->assertTrue( $validate( str_repeat( 'a', 40 ), new \WP_REST_Request(), 'ref' ) );
			$this->assertFalse( $validate( 'short', new \WP_REST_Request(), 'ref' ) );
		}
		$this->assertSame( array( Routes::class, 'read' ), $endpoints[0]['callback'] );
		$this->assertSame( array( Routes::class, 'write' ), $endpoints[1]['callback'] );
	}

	public function test_progress_is_an_access_purpose(): void {
		$this->assertContains( 'progress', Access::PURPOSES );
	}

	// ---- who may ---------------------------------------------------------------------------------

	public function test_a_visitor_gets_401_even_with_a_visitor_s_reference(): void {
		$this->user = 0;
		$ref        = $this->ref();
		$this->assertSame( 'cueflag_login:401', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0 ) ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_another_member_s_reference_is_403(): void {
		$ref        = $this->ref();
		$this->user = 8;
		$this->assertSame( 'cueflag_wrong_user:403', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_an_expired_reference_is_410(): void {
		$ref = Ref::seal( array( 'p' => 10, 'm' => 'mux:abc123', 't' => '', 'c' => '', 'u' => 7, 'x' => time() - 1, 'r' => 1796000000, 'g' => 0 ) );
		$this->assertSame( 'cueflag_expired:410', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
	}

	public function test_a_lesson_reference_asks_the_integration_with_purpose_progress(): void {
		$asked = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static function ( $allowed, $r, $uid, $purpose ) use ( &$asked ) {
				$asked[] = array( $allowed, $r->scope, $uid, $purpose );
				return true;
			}
		);
		$ref = $this->ref( 'mux:abc123', 'fc_lesson:21' );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		// A scoped resource starts at false: only FluentCommunity's literal true opens it.
		$this->assertSame( array( false, 'fc_lesson:21', 7, 'progress' ), $asked[0] );
		$this->assertCount( 1, $asked, 'the policy runs once per request' );
	}

	public function test_a_refused_can_view_writes_nothing(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		$ref = $this->ref();
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_an_unsigned_reference_whose_id_is_now_cached_signed_gets_the_signed_rules(): void {
		$this->fake_mux_cache();
		$ref = $this->ref(); // s = 0
		$this->assertSame( 0, Ref::open( $ref )['s'] );
		$this->put_mux( 'abc123', array( 'policy' => 'signed' ) );
		// A callback that refuses signed media sees it as signed, whatever the reference says.
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static fn( $allowed, $r ) => $r->signed ? false : $allowed );
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_a_signed_video_off_any_lesson_saves_progress_with_no_integration(): void {
		// Owner, 2026-12-16: signed media starts at true, as public media does.
		$ref = Access::mint( new Resource( 10, 'mux:abc123', '', '', false, true ) ); // s = 1, no scope
		$this->assertSame( 1, Ref::open( $ref )['s'] );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
	}

	public function test_a_signed_video_a_callback_refuses_writes_nothing(): void {
		$ref = Access::mint( new Resource( 10, 'mux:abc123', '', '', false, true ) );
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static fn( $allowed, $r, $uid, $purpose ) => $r->signed && 'progress' === $purpose ? false : $allowed );
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->post( $ref, array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) ) ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( $this->dispatch( $this->request( $ref ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_live_and_media_less_references_have_no_progress(): void {
		$this->assertSame( 'cueflag_no_progress:404', $this->code( $this->dispatch( $this->request( $this->ref( 'mux:abc123', '', true ) ) ) ) );
		$this->assertSame( 'cueflag_no_progress:404', $this->code( $this->dispatch( $this->request( $this->ref( '' ) ) ) ) );
		$this->assertSame( 'cueflag_no_progress:404', $this->code( $this->dispatch( $this->request( $this->ref( 'mux:' . str_repeat( 'a', 129 ) ) ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_progress_is_off_until_the_table_is_ready(): void {
		$this->ready = false;
		$this->assertSame( 'cueflag_progress_off:503', $this->code( $this->dispatch( $this->request( $this->ref() ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	// ---- the body ----------------------------------------------------------------------------------

	public function test_a_body_over_16_kib_is_refused_before_any_database_call(): void {
		$ref = $this->ref();
		$big = json_encode( array( 'base' => 0, 'pad' => str_repeat( 'x', Routes::MAX_BODY ) ) );
		$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $this->post( $ref, $big ) ) ) );
		// The declared length alone is enough…
		$request = $this->post( $ref, array( 'base' => 0 ) );
		$request->set_header( 'Content-Length', (string) ( Routes::MAX_BODY + 1 ) );
		$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $request ) ) );
		// …and so is the body that was read, whatever the header says.
		$request = $this->post( $ref, $big );
		$request->set_header( 'Content-Length', '10' );
		$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $request ) ) );
		$this->assertSame( array(), $this->db->log );
		// Exactly the cap is fine.
		$ok = json_encode( array( 'base' => 0, 'pad' => '' ) );
		$ok = json_encode( array( 'base' => 0, 'pad' => str_repeat( 'x', Routes::MAX_BODY - strlen( $ok ) ) ) );
		$this->assertSame( Routes::MAX_BODY, strlen( $ok ) );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $this->post( $ref, $ok ) ) ) );
	}

	public function test_a_beacon_s_form_body_is_read(): void {
		// navigator.sendBeacon( url, new URLSearchParams( { _wpnonce, data } ) )
		$data    = json_encode( array( 'base' => 0, 'position' => 12.3, 'duration' => 600, 'ranges' => array( array( 0, 12.3 ) ), 'ended' => false ) );
		$body    = http_build_query( array( '_wpnonce' => 'n0nce', 'data' => $data ) );
		$request = $this->request( $this->ref(), 'POST', $body, 'application/x-www-form-urlencoded;charset=UTF-8' );
		$request->set_body_params( array( '_wpnonce' => 'n0nce', 'data' => $data ) ); // WordPress: wp_unslash( $_POST )
		$response = $this->dispatch( $request );
		$this->assertSame( 'ok', $this->code( $response ) );
		$this->assertSame( array( 'version' => 1, 'position' => 12.3, 'duration' => 600.0, 'watched' => 12.3, 'completed' => false, 'ranges' => array( array( 0.0, 12.3 ) ) ), $response->get_data() );
		$this->assertSame( '[[0,123]]', $this->db->row( 7, 'mux:abc123' )['ranges'] );
	}

	public function test_a_form_body_without_json_data_is_400(): void {
		foreach ( array( array(), array( 'data' => array( 'base' => 0 ) ), array( 'data' => '{nope' ), array( 'data' => '' ) ) as $params ) {
			$request = $this->request( $this->ref(), 'POST', http_build_query( $params ), 'application/x-www-form-urlencoded' );
			$request->set_body_params( $params );
			$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $request ) ), json_encode( $params ) );
		}
		$this->assertSame( array(), $this->db->log );
	}

	public function test_other_content_types_are_400(): void {
		foreach ( array( 'text/plain', 'multipart/form-data; boundary=x', '' ) as $type ) {
			$request = $this->request( $this->ref(), 'POST', '{"base":0}', $type );
			$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $request ) ), $type );
		}
	}

	public function test_fields_of_the_wrong_type_are_400(): void {
		$bad = array(
			'not an object' => array( 0, 1 ),
			'empty'         => array(),
			'no base'       => array( 'position' => 1 ),
			'string base'   => array( 'base' => '1' ),
			'float base'    => array( 'base' => 1.5 ),
			'negative base' => array( 'base' => -1 ),
			'string pos'    => array( 'base' => 0, 'position' => '12' ),
			'negative pos'  => array( 'base' => 0, 'position' => -1 ),
			'bool duration' => array( 'base' => 0, 'duration' => true ),
			'string ranges' => array( 'base' => 0, 'ranges' => 'x' ),
			'backwards'     => array( 'base' => 0, 'ranges' => array( array( 5, 1 ) ) ),
			'past 12 h'     => array( 'base' => 0, 'ranges' => array( array( 0, 43202 ) ) ),
			'string ended'  => array( 'base' => 0, 'ended' => 'yes' ),
		);
		$ref = $this->ref();
		foreach ( $bad as $why => $report ) {
			$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $this->post( $ref, $report ) ) ), $why );
		}
		$this->assertSame( 'cueflag_bad_progress:400', $this->code( $this->dispatch( $this->post( $ref, '[[[[[[[[1]]]]]]]]' ) ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_null_ranges_mean_none(): void {
		$response = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'position' => 30, 'ranges' => null ) ) );
		$this->assertSame( 'ok', $this->code( $response ) );
		$this->assertSame( array(), $response->get_data()['ranges'] );
		$this->assertSame( 30.0, $response->get_data()['position'] );
	}

	public function test_anything_the_store_throws_is_a_fixed_500(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function __call( $name, $args ) {
				throw new \TypeError( 'SELECT * FROM wp_cueflag_progress broke' );
			}
		};
		foreach ( array( $this->post( $this->ref(), array( 'base' => 0, 'position' => 3 ) ), $this->request( $this->ref() ) ) as $request ) {
			$response = $this->dispatch( $request );
			$this->assertSame( 'cueflag_progress_error:500', $this->code( $response ) );
			$this->assertStringNotContainsString( 'SELECT', json_encode( $response->get_data() ) );
		}
	}

	public function test_null_position_and_duration_mean_none_and_missing_ranges_mean_none(): void {
		$response = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'position' => 30, 'duration' => null ) ) );
		$this->assertSame( 'ok', $this->code( $response ) );
		$this->assertSame( 30.0, $response->get_data()['position'] );
		$this->assertSame( 0.0, $response->get_data()['duration'] );
		$this->assertSame( array(), $response->get_data()['ranges'] );
	}

	// ---- what's saved --------------------------------------------------------------------------------

	public function test_an_ended_report_saves_position_zero(): void {
		$ref = $this->ref();
		$this->dispatch( $this->post( $ref, array( 'base' => 0, 'position' => 120, 'duration' => 600, 'ranges' => array( array( 0, 20 ) ) ) ) );
		$response = $this->dispatch( $this->post( $ref, array( 'base' => 1, 'position' => 590, 'duration' => 600, 'ended' => true ) ) );
		$this->assertSame( 0.0, $response->get_data()['position'] );
		$this->assertSame( '0', $this->db->row( 7, 'mux:abc123' )['position_ds'] );
	}

	public function test_completed_watched_and_user_in_the_body_are_ignored(): void {
		$response = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'duration' => 10, 'ranges' => array( array( 0, 1 ) ), 'completed' => true, 'watched' => 10, 'user_id' => 8, 'version' => 99, 'media' => 'mux:other' ) ) );
		$this->assertSame( array( 'version' => 1, 'position' => 0.0, 'duration' => 10.0, 'watched' => 1.0, 'completed' => false, 'ranges' => array( array( 0.0, 1.0 ) ) ), $response->get_data() );
		$this->assertSame( array( '7|mux:abc123' ), array_keys( $this->db->rows ) );
	}

	public function test_get_answers_the_stored_row_or_a_blank_one(): void {
		$ref      = $this->ref();
		$response = $this->dispatch( $this->request( $ref ) );
		$this->assertSame( array( 'version' => 0, 'position' => 0.0, 'duration' => 0.0, 'watched' => 0.0, 'completed' => false, 'ranges' => array() ), $response->get_data() );
		$this->assertSame( array(), $this->db->rows ); // a read writes nothing
		$this->dispatch( $this->post( $ref, array( 'base' => 0, 'position' => 2.25, 'duration' => 600, 'ranges' => array( array( 0, 2.25 ) ) ) ) );
		$this->assertSame( array( 'version' => 1, 'position' => 2.3, 'duration' => 600.0, 'watched' => 2.3, 'completed' => false, 'ranges' => array( array( 0.0, 2.3 ) ) ), $this->dispatch( $this->request( $ref ) )->get_data() );
	}

	public function test_mux_s_duration_comes_through_the_seam(): void {
		Filters\expectApplied( 'cueflag_progress_mux_duration' )->andReturnUsing(
			function ( $ds, $key, $resource ) {
				$this->assertNull( $ds );
				$this->assertSame( 'mux:abc123', $key );
				$this->assertInstanceOf( Resource::class, $resource );
				return 6000;
			}
		);
		$response = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'duration' => 1, 'ranges' => array( array( 0, 5 ) ) ) ) );
		$this->assertSame( 600.0, $response->get_data()['duration'] );
		$this->assertSame( 'mux', $this->db->row( 7, 'mux:abc123' )['duration_from'] );
	}

	public function test_the_route_uses_mux_s_duration_from_the_cache(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'abc123', array( 'policy' => 'public', 'duration_ds' => 6000 ) );
		Filters\expectApplied( 'cueflag_progress_mux_duration' )->andReturnUsing( array( \Cueflag\Mux\Client::class, 'progress_duration' ) );
		$response = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'duration' => 1, 'ranges' => array( array( 0, 5 ) ) ) ) );
		$this->assertSame( 600.0, $response->get_data()['duration'] );
		$this->assertSame( 'mux', $this->db->row( 7, 'mux:abc123' )['duration_from'] );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_a_cache_miss_leaves_the_client_s_duration_and_schedules_a_lookup(): void {
		$this->fake_mux_cache();
		Filters\expectApplied( 'cueflag_progress_mux_duration' )->andReturnUsing( array( \Cueflag\Mux\Client::class, 'progress_duration' ) );
		$this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'duration' => 300, 'ranges' => array( array( 0, 5 ) ) ) ) );
		$this->assertSame( 'client', $this->db->row( 7, 'mux:abc123' )['duration_from'] );
		$this->assertSame( array( array( 'cueflag_mux_lookup', array( 'abc123' ) ) ), $this->mux_scheduled );
	}

	public function test_a_mux_duration_that_is_not_a_plausible_int_is_ignored(): void {
		Filters\expectApplied( 'cueflag_progress_mux_duration' )->andReturn( '6000' );
		$this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'duration' => 300, 'ranges' => array( array( 0, 5 ) ) ) ) );
		$this->assertSame( 'client', $this->db->row( 7, 'mux:abc123' )['duration_from'] );
	}

	// ---- failures and headers --------------------------------------------------------------------------

	public function test_a_row_that_stays_locked_is_503_busy_with_retry_after(): void {
		$this->db->fail = array( '/FOR UPDATE$/' => 'Lock wait timeout exceeded; try restarting transaction' );
		$response       = $this->dispatch( $this->post( $this->ref(), array( 'base' => 0, 'ranges' => array( array( 0, 5 ) ) ) ) );
		$this->assertSame( 'cueflag_busy:503', $this->code( $response ) );
		$this->assertSame( (string) Rest::RETRY_AFTER, $response->get_headers()['Retry-After'] );
	}

	public function test_a_database_error_is_a_fixed_500(): void {
		$this->db->fail = array( '/./' => "You have an error in your SQL syntax near 'wp_cueflag_progress'" );
		foreach ( array( $this->post( $this->ref(), array( 'base' => 0, 'position' => 3 ) ), $this->request( $this->ref() ) ) as $request ) {
			$response = $this->dispatch( $request );
			$this->assertSame( 'cueflag_progress_error:500', $this->code( $response ) );
			$this->assertStringNotContainsString( 'SQL', json_encode( $response->get_data() ) );
			$this->assertStringNotContainsString( 'wp_cueflag', json_encode( $response->get_data() ) );
		}
	}

	public function test_every_response_is_no_store_and_noindex(): void {
		$ref       = $this->ref();
		$responses = array(
			$this->dispatch( $this->request( $ref ) ),
			$this->dispatch( $this->post( $ref, array( 'base' => 0, 'position' => 3 ) ) ),
			$this->dispatch( $this->post( $ref, array( 'base' => 'x' ) ) ),
			$this->dispatch( $this->request( str_repeat( 'A', 60 ) ) ),
		);
		$this->user  = 0;
		$responses[] = $this->dispatch( $this->request( $ref ) );
		foreach ( $responses as $response ) {
			$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] ?? null, $this->code( $response ) );
			$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] ?? null, $this->code( $response ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_progress_response_defines_donotcachepage(): void {
		$this->dispatch( $this->request( $this->ref() ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}
}
