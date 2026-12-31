<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Fetch;
use Cueflag\Rest;
use Cueflag\TranscriptChapters;

/**
 * GET /cueflag/v1/transcript-chapters/{id}: the block editor's chapters from a picked transcript
 * file. Real files in a temporary uploads folder, read through Sources; no network.
 */
final class TranscriptChaptersTest extends TestCase {
	private string $root    = '';
	private string $uploads = '';
	private int $user       = 5;
	/** @var list<string> */
	private array $caps = array( 'read', 'edit_posts' );
	/** @var list<array{0: int, 1: string, 2: int}> */
	private array $asked = array();
	/** @var array<string, array> */
	private array $routes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->root    = sys_get_temp_dir() . '/cueflag-tc-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';
		mkdir( $this->uploads . '/2026/12', 0777, true );
		copy( dirname( __DIR__ ) . '/fixtures/transcript/training.json', $this->uploads . '/2026/12/t.json' );
		copy( dirname( __DIR__ ) . '/fixtures/transcript/notes.vtt', $this->uploads . '/2026/12/n.vtt' );
		file_put_contents( $this->uploads . '/2026/12/bare.json', '{"paragraphs":[{"text":"No chapters here."}]}' );
		file_put_contents( $this->uploads . '/2026/12/broken.json', '{"paragraphs":' );
		Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
		$cache = array();
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => $this->uploads, 'baseurl' => 'http://site.test/wp-content/uploads' ) );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'wp_cache_get' )->alias( static function ( $k, $g = '' ) use ( &$cache ) {
			return $cache[ $g . ':' . $k ] ?? false;
		} );
		Functions\when( 'wp_cache_set' )->alias( static function ( $k, $v, $g = '' ) use ( &$cache ) {
			$cache[ $g . ':' . $k ] = $v;
			return true;
		} );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => 13 === $id ? 'trash' : 'publish' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'is_post_status_viewable' )->alias( static fn( $status ) => 'publish' === $status );
		Functions\when( 'site_url' )->justReturn( 'http://site.test' );
		Functions\when( 'content_url' )->justReturn( 'http://site.test/wp-content' );
		$files = array( 7 => 't.json', 8 => 'n.vtt', 9 => 'bare.json', 10 => 'broken.json', 12 => 't.json', 13 => 't.json', 14 => 't.json' );
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => isset( $files[ $id ] ) ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => 8 === $id ? 'text/vtt' : ( 14 === $id ? 'image/png' : ( isset( $files[ $id ] ) ? 'application/json' : false ) ) );
		Functions\when( 'get_attached_file' )->alias( fn( $id ) => isset( $files[ $id ] ) ? $this->uploads . '/2026/12/' . $files[ $id ] : false );
		Functions\when( 'user_can' )->alias(
			function ( $user, $cap, $id ) {
				$this->asked[] = array( $user, $cap, $id );
				return 12 !== $id; // 12: someone else's draft's file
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
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Fetch::$fake = null;
		foreach ( (array) glob( $this->uploads . '/2026/12/*' ) as $f ) {
			unlink( $f );
		}
		rmdir( $this->uploads . '/2026/12' );
		rmdir( $this->uploads . '/2026' );
		rmdir( $this->uploads );
		rmdir( $this->root );
		parent::tearDown();
	}

	private function request( string $id, array $query = array() ): \WP_REST_Request {
		$r = new \WP_REST_Request( 'GET', '/cueflag/v1/transcript-chapters/' . $id );
		$r->set_url_params( array( 'id' => $id ) );
		$r->set_query_params( $query );
		return $r;
	}

	private function get( string $id ): \WP_REST_Response {
		return TranscriptChapters::answer( $this->request( $id ) );
	}

	public function test_registered_on_the_namespace_as_a_get(): void {
		TranscriptChapters::register();
		$route = $this->routes[ Rest::NS . TranscriptChapters::ROUTE ] ?? null;
		$this->assertNotNull( $route );
		$this->assertSame( 'GET', $route['methods'] );
		$this->assertSame( array( TranscriptChapters::class, 'permit' ), $route['permission_callback'] );
		$this->assertSame( 1, preg_match( '#^' . TranscriptChapters::ROUTE . '$#', '/transcript-chapters/7' ) );
		$this->assertSame( 0, preg_match( '#^' . TranscriptChapters::ROUTE . '$#', '/transcript-chapters/07' ) );
	}

	public function test_a_json_file_answers_its_chapters_as_lines(): void {
		$r = $this->get( '7' );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'chapters' => "0:00 Introduction\n0:15 News &", 'count' => 2 ), $r->get_data() );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
		$this->assertSame( array( 5, 'read_post', 7 ), $this->asked[0] ); // the current user must be able to open it
	}

	public function test_a_file_without_chapters_answers_none(): void {
		$this->assertSame( array( 'chapters' => '', 'count' => 0 ), $this->get( '8' )->get_data() ); // a .vtt
		$this->assertSame( array( 'chapters' => '', 'count' => 0 ), $this->get( '9' )->get_data() );
	}

	public function test_every_failure_is_the_same_404(): void {
		foreach ( array( '10', '12', '13', '14', '42' ) as $id ) { // broken, unreadable to this user, trashed, an image, no attachment
			$r = $this->get( $id );
			$this->assertSame( 404, $r->get_status(), $id );
			$this->assertSame( 'cueflag_no_file', $r->get_data()['code'], $id );
		}
	}

	public function test_the_id_comes_from_the_path_only(): void {
		$r = new \WP_REST_Request( 'GET', '/cueflag/v1/transcript-chapters/7' );
		$r->set_query_params( array( 'id' => '7' ) );
		$this->assertSame( 400, TranscriptChapters::answer( $r )->get_status() );
		$this->assertSame( 400, $this->get( '0' )->get_status() );
	}

	public function test_who_may_ask(): void {
		$this->assertTrue( TranscriptChapters::permit( $this->request( '7' ) ) );
		$this->assertSame( 'cueflag_bad_request', TranscriptChapters::permit( $this->request( '7', array( '_jsonp' => 'x' ) ) )->get_error_code() );
		$this->caps = array( 'read' );
		$this->assertSame( 403, TranscriptChapters::permit( $this->request( '7' ) )->get_error_data()['status'] );
		$this->user = 0;
		$this->assertSame( 401, TranscriptChapters::permit( $this->request( '7' ) )->get_error_data()['status'] );
	}
}
