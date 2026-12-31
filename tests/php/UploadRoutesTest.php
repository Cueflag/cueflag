<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use Cueflag\Mux\PickerRoutes;
use Cueflag\Mux\Signer;
use Cueflag\Mux\UploadRoutes;
use Cueflag\Mux\Uploads;
use Cueflag\Rest;
use FluentCommunity\App\Models\User;
use FluentCommunity\App\Services\Helper;
use FluentCommunity\Modules\Course\Model\Course;
use FluentCommunity\Modules\Course\Model\CourseLesson;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The editor's upload routes (upload plan Task 4): POST /mux/uploads, GET and DELETE
 * /mux/uploads/{upload_id}. Dispatched as WordPress does (validation, then permission, then the
 * callback, then Rest's headers), against a fake Mux (wp_remote_request) and a fake transient
 * store. No test calls api.mux.com; the credentials and signing key are throwaways.
 */
final class UploadRoutesTest extends TestCase {
	use ThrowawayKey;

	private const UPLOADS    = 'cueflag/v1' . UploadRoutes::UPLOADS;
	private const UPLOAD     = 'cueflag/v1' . UploadRoutes::UPLOAD;
	private const TOKEN      = 'cueflagtestid0003';
	private const SECRET     = 'fakeSecret+for/cueflag=tests0123456789';
	private const ID         = 'Up00abcDEF789';
	private const UPLOAD_URL = 'https://storage.googleapis.com/video-storage-gcp-us-east1-vop1-uploads/Up00abcDEF789?Expires=1765843200&Signature=s3cr3t%2Bsig';
	private const ASSET      = 'As00xyz789';
	private const PB         = 'Pb00signed123';
	private const POST       = 10;
	private const LESSON     = 21;
	private const GB         = 1073741824;
	/** What Mux says when it refuses: never in an answer. */
	private const MUX_SAYS = '{"error":{"type":"invalid_parameters","messages":["Mux says no: secret detail"]}}';

	/** Roles as capabilities: what current_user_can() answers ("edit_post:10" is edit_post on post 10). */
	private const ROLES = array(
		'subscriber'      => array( 'read' ),
		'author'          => array( 'read', 'edit_posts', 'upload_files', 'publish_posts', 'edit_post:10' ),
		'editor'          => array( 'read', 'edit_posts', 'upload_files', 'publish_posts', 'edit_others_posts', 'edit_post:10' ),
		// An editor a site has taken upload_files from.
		'editor_no_files' => array( 'read', 'edit_posts', 'publish_posts', 'edit_others_posts', 'edit_post:10' ),
	);

	/** @var array<string, array> route => its endpoints */
	private array $routes = array();
	private int $user = 5;
	/** @var list<string> */
	private array $caps = array();
	/** @var array<string, mixed> */
	private array $transients = array();
	/** @var list<array{0: string, 1: string, 2: ?array}> method, path, body */
	private array $calls = array();
	/** The fake Mux's upload, as GET /uploads/{id} answers it. */
	private array $upload = array();
	private string $asset_status = 'preparing';
	/** @var array<string, array> "METHOD" or "METHOD path" => the answer to give instead */
	private array $fail = array();
	private string $was_log = '';
	private bool $fc = false;
	/** @var callable(bool): void turns the site's Mux credentials on or off */
	private $credentials_on;

	protected function setUp(): void {
		parent::setUp();
		$this->routes       = array();
		$this->transients   = array();
		$this->calls        = array();
		$this->fail         = array();
		$this->fc           = false;
		$this->asset_status = 'preparing';
		$this->upload       = array(
			'id'          => self::ID,
			'url'         => self::UPLOAD_URL,
			'timeout'     => 21600,
			'status'      => 'waiting',
			'cors_origin' => 'https://site.test',
		);
		$this->as( 'editor' );

		// REST.
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->user > 0 );
		Functions\when( 'current_user_can' )->alias( fn( $cap, ...$args ) => $this->user > 0 && in_array( $args ? $cap . ':' . $args[0] : $cap, $this->caps, true ) );
		Functions\when( 'rest_convert_error_to_response' )->alias(
			static fn( \WP_Error $e ) => new \WP_REST_Response(
				array( 'code' => $e->get_error_code(), 'message' => $e->get_error_message(), 'data' => $e->get_error_data() ),
				(int) ( $e->get_error_data()['status'] ?? 500 )
			)
		);

		// The site.
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'get_option' )->justReturn( array() ); // Settings: the defaults
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );

		// Transients.
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ] );
				return true;
			}
		);

		// The fake Mux.
		Functions\when( 'wp_remote_request' )->alias( fn( $url, $args = array() ) => $this->mux_answer( $url, $args ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		Credentials::reset();
		$credentials          = new Credentials( self::TOKEN, self::SECRET );
		$on                   = true;
		$this->credentials_on = static function ( bool $state ) use ( &$on ): void {
			$on = $state;
			Credentials::reset();
		};
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( static function () use ( &$on, $credentials ) {
			return $on ? $credentials : null;
		} );
		$this->write_access( 'yes' );

		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
		Rest::register();
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		if ( $this->fc ) {
			Helper::reset();
			Course::reset();
			CourseLesson::reset();
		}
		parent::tearDown();
	}

	private function as( string $role, int $id = 5 ): void {
		$this->user = 'visitor' === $role ? 0 : $id;
		$this->caps = self::ROLES[ $role ] ?? array();
	}

	/** FC's fakes: lesson 21 in course 7 (made by user 9), the current user 5 holding $permissions. */
	private function fc( array $permissions ): void {
		require_once __DIR__ . '/stubs/fluent-community.php';
		$this->fc               = true;
		$course                 = new Course( 7, created_by: 9 );
		Course::$rows[7]        = $course;
		CourseLesson::$rows[21] = new CourseLesson( 21, 7, '', course: $course );
		Helper::$user           = new User( 5, $permissions );
	}

	// ---- fake Mux ----------------------------------------------------------------------------------

	private static function json( int $status, array $data, array $headers = array() ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => (string) json_encode( $data ), 'headers' => $headers );
	}

	private static function raw( int $status, string $body = '', array $headers = array() ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => $headers );
	}

	private function mux_answer( string $url, array $args ): array|\WP_Error {
		$method = $args['method'] ?? 'GET';
		$this->assertStringStartsWith( 'https://api.mux.com/', $url );
		$path          = substr( $url, strlen( 'https://api.mux.com' ) );
		$body          = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$this->calls[] = array( $method, $path, $body );
		$fail          = $this->fail[ $method . ' ' . $path ] ?? $this->fail[ $method ] ?? null;
		if ( null !== $fail ) {
			return $fail;
		}
		if ( 'POST' === $method && '/video/v1/uploads' === $path ) {
			return self::json( 201, array( 'data' => array( 'new_asset_settings' => $body['new_asset_settings'] ?? null ) + $this->upload ) );
		}
		if ( 'GET' === $method && '/video/v1/uploads/' . self::ID === $path ) {
			return self::json( 200, array( 'data' => $this->upload ) );
		}
		if ( 'PUT' === $method && '/video/v1/uploads/' . self::ID . '/cancel' === $path ) {
			return 'waiting' === $this->upload['status'] ? self::json( 200, array( 'data' => array( 'status' => 'cancelled' ) + $this->upload ) ) : self::raw( 403, '{"error":{"messages":["Cancellation no longer possible"]}}' );
		}
		if ( 'GET' === $method && '/video/v1/assets/' . self::ASSET === $path ) {
			return self::json(
				200,
				array(
					'data' => array(
						'id'           => self::ASSET,
						'status'       => $this->asset_status,
						'passthrough'  => 'cueflag:upload:5',
						'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ) ),
						'tracks'       => array(),
					),
				)
			);
		}
		return self::raw( 404, self::MUX_SAYS );
	}

	private static function env(): string {
		return substr( hash( 'sha256', 'cueflag-mux|' . self::TOKEN ), 0, 12 );
	}

	private function write_access( string $access ): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__write' ] = $access;
	}

	/** The requests of one method made so far (paths). */
	private function sent( string $method ): array {
		return array_values( array_map( static fn( $c ) => $c[1], array_filter( $this->calls, static fn( $c ) => $method === $c[0] ) ) );
	}

	/** An upload user $user started, remembered as Uploads::start() does. */
	private function remember( int $user = 5 ): void {
		$this->transients[ Uploads::OWNER_PREFIX . self::ID ] = array(
			'id'      => self::ID,
			'user'    => $user,
			'created' => time() - 100,
			'until'   => time() - 100 + Uploads::KEEP,
			'post'    => self::POST,
		);
	}

	/** A start request's body as the editor sends it. */
	private static function body( array $over = array() ): array {
		return $over + array(
			'post'        => self::POST,
			'origin'      => 'https://site.test',
			'size'        => 50 * 1048576,
			'title'       => 'Lesson 7',
			'creator_id'  => '',
			'external_id' => '',
			'policy'      => 'public',
			'quality'     => 'basic',
			'mp4'         => false,
			'captions'    => '',
		);
	}

	// ---- dispatch ----------------------------------------------------------------------------------

	private function start_request( array $body ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/cueflag/v1/mux/uploads' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) json_encode( $body ) );
		return $request;
	}

	private function status_request( string $id = self::ID ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/cueflag/v1/mux/uploads/' . $id );
		$request->set_url_params( array( 'upload_id' => $id ) );
		return $request;
	}

	/** As the editor sends it while the page unloads: no body, no content type, the nonce header only. */
	private function cancel_request( string $id = self::ID ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'DELETE', '/cueflag/v1/mux/uploads/' . $id );
		$request->set_url_params( array( 'upload_id' => $id ) );
		$request->set_header( 'X-WP-Nonce', 'abc123' );
		return $request;
	}

	/** The endpoint of $route for $method. */
	private function endpoint( string $route, string $method ): array {
		$endpoints = isset( $this->routes[ $route ]['methods'] ) ? array( $this->routes[ $route ] ) : $this->routes[ $route ];
		foreach ( $endpoints as $endpoint ) {
			if ( $method === $endpoint['methods'] ) {
				return $endpoint;
			}
		}
		$this->fail( "no $method on $route" );
	}

	/**
	 * As WordPress's WP_REST_Server: required args (400 rest_missing_callback_param), then each
	 * arg's validate_callback for any non-null value (400 rest_invalid_param), BEFORE the
	 * permission_callback; then the callback; then our post_dispatch.
	 */
	// Doesn't emulate sanitize_params() or rest_parse_request_arg: tests must not rely on sanitized values.
	private function dispatch( \WP_REST_Request $request ): \WP_REST_Response {
		$route    = 'POST' === $request->get_method() ? self::UPLOADS : self::UPLOAD;
		$endpoint = $this->endpoint( $route, $request->get_method() );
		$missing  = array();
		$invalid  = array();
		foreach ( $endpoint['args'] ?? array() as $key => $arg ) {
			if ( null === $request->get_param( $key ) && true === ( $arg['required'] ?? false ) ) {
				$missing[] = $key;
			}
		}
		if ( $missing ) {
			return Rest::post_dispatch( rest_convert_error_to_response( new \WP_Error( 'rest_missing_callback_param', 'Missing parameter(s): ' . implode( ', ', $missing ), array( 'status' => 400 ) ) ), null, $request );
		}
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
			return Rest::post_dispatch( rest_convert_error_to_response( new \WP_Error( 'rest_invalid_param', 'Invalid parameter(s): ' . implode( ', ', $invalid ), array( 'status' => 400 ) ) ), null, $request );
		}
		$allowed  = $endpoint['permission_callback']( $request );
		$response = $allowed instanceof \WP_Error ? rest_convert_error_to_response( $allowed ) : $endpoint['callback']( $request );
		return Rest::post_dispatch( $response, null, $request );
	}

	private function start( array $over = array() ): \WP_REST_Response {
		return $this->dispatch( $this->start_request( self::body( $over ) ) );
	}

	private function follow( string $id = self::ID ): \WP_REST_Response {
		return $this->dispatch( $this->status_request( $id ) );
	}

	private function cancel( string $id = self::ID ): \WP_REST_Response {
		return $this->dispatch( $this->cancel_request( $id ) );
	}

	private function code( \WP_REST_Response $r ): string {
		return $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok';
	}

	/** Nothing Mux said, nor the token, is in an answer; the URL only when $url. */
	private function assert_clean( \WP_REST_Response $r, bool $url = false ): void {
		$text = (string) json_encode( $r->get_data(), JSON_UNESCAPED_SLASHES ) . json_encode( $r->get_headers(), JSON_UNESCAPED_SLASHES );
		foreach ( array( 'Mux says', 'secret detail', 'invalid_parameters', 'Cancellation no longer', self::TOKEN, self::SECRET ) as $never ) {
			$this->assertStringNotContainsString( $never, $text );
		}
		foreach ( array( self::UPLOAD_URL, 's3cr3t', 'storage.googleapis.com' ) as $part ) {
			$url ? $this->assertStringContainsString( $part, $text ) : $this->assertStringNotContainsString( $part, $text );
		}
	}

	private function assert_private( \WP_REST_Response $r ): void {
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
		$this->assertSame( 'noindex', $r->get_headers()['X-Robots-Tag'] ?? null );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	// ---- registration ------------------------------------------------------------------------------

	public function test_three_routes_on_the_namespace_without_batching(): void {
		$this->assertSame( array( UploadRoutes::class, 'permit_start' ), $this->endpoint( self::UPLOADS, 'POST' )['permission_callback'] );
		$this->assertSame( array( UploadRoutes::class, 'start' ), $this->endpoint( self::UPLOADS, 'POST' )['callback'] );
		$this->assertSame( array( UploadRoutes::class, 'permit_follow' ), $this->endpoint( self::UPLOAD, 'GET' )['permission_callback'] );
		$this->assertSame( array( UploadRoutes::class, 'status' ), $this->endpoint( self::UPLOAD, 'GET' )['callback'] );
		$this->assertSame( array( UploadRoutes::class, 'permit_follow' ), $this->endpoint( self::UPLOAD, 'DELETE' )['permission_callback'] );
		$this->assertSame( array( UploadRoutes::class, 'cancel' ), $this->endpoint( self::UPLOAD, 'DELETE' )['callback'] );
		foreach ( array( array( self::UPLOADS, 'POST' ), array( self::UPLOAD, 'GET' ), array( self::UPLOAD, 'DELETE' ) ) as [ $route, $method ] ) {
			$this->assertArrayNotHasKey( 'allow_batch', $this->endpoint( $route, $method ) );
		}
		$this->assertSame( 1, preg_match( '@^/' . self::UPLOADS . '$@i', '/cueflag/v1/mux/uploads' ) );
		$this->assertSame( 1, preg_match( '@^/' . self::UPLOAD . '$@i', '/cueflag/v1/mux/uploads/' . self::ID ) );
		$this->assertSame( 0, preg_match( '@^/' . self::UPLOAD . '$@i', '/cueflag/v1/mux/uploads/a-b' ) );
		$this->assertSame( 0, preg_match( '@^/' . self::UPLOAD . '$@i', '/cueflag/v1/mux/uploads/' . str_repeat( 'a', 129 ) ) );
		// The DELETE takes nothing but the path.
		$this->assertSame( array( 'upload_id' ), array_keys( $this->endpoint( self::UPLOAD, 'DELETE' )['args'] ) );
	}

	// ---- validation --------------------------------------------------------------------------------

	private function validate( string $arg, mixed $value ): bool {
		$route = 'upload_id' === $arg ? self::UPLOAD : self::UPLOADS;
		$args  = $this->endpoint( $route, 'upload_id' === $arg ? 'GET' : 'POST' )['args'];
		return $args[ $arg ]['validate_callback']( $value, new \WP_REST_Request(), $arg ); // WordPress's three arguments
	}

	public function test_the_schema(): void {
		$args = $this->endpoint( self::UPLOADS, 'POST' )['args'];
		$this->assertSame( array( 'post', 'lesson', 'origin', 'size', 'title', 'creator_id', 'external_id', 'policy', 'quality', 'mp4', 'captions' ), array_keys( $args ) );
		foreach ( array( 'origin', 'size', 'policy', 'quality' ) as $required ) {
			$this->assertTrue( $args[ $required ]['required'], $required );
		}
		foreach ( array( 'post', 'lesson', 'title', 'creator_id', 'external_id', 'mp4', 'captions' ) as $optional ) {
			$this->assertFalse( $args[ $optional ]['required'], $optional );
		}
		$this->assertSame( 'integer', $args['size']['type'] );
		$this->assertSame( 'boolean', $args['mp4']['type'] );
		$this->assertSame( 255, $args['origin']['maxLength'] );
		$this->assertSame( 512, $args['title']['maxLength'] );
		$this->assertSame( 128, $args['creator_id']['maxLength'] );
		$this->assertSame( 128, $args['external_id']['maxLength'] );
		$this->assertSame( array( 'public', 'signed' ), $args['policy']['enum'] );
		$this->assertSame( array( 'basic', 'plus' ), $args['quality']['enum'] );
		$this->assertSame( array_merge( array( '' ), Client::UPLOAD_CAPTION_LANGUAGES ), $args['captions']['enum'] );
		$this->assertTrue( $this->endpoint( self::UPLOAD, 'GET' )['args']['upload_id']['required'] );
	}

	public function test_post_lesson_and_size_are_positive_integers(): void {
		foreach ( array( 'post', 'lesson', 'size' ) as $arg ) {
			foreach ( array( 1, 10, '10', '999999999999999999', PHP_INT_MAX ) as $good ) {
				$this->assertTrue( $this->validate( $arg, $good ), "$arg " . var_export( $good, true ) );
			}
			foreach ( array( 0, -1, '0', '-1', '010', '1e9', '1.5', 1.5, 10.0, '', 'abc', '1000000000000000000', true, array( 1 ) ) as $bad ) {
				$this->assertFalse( $this->validate( $arg, $bad ), "$arg " . var_export( $bad, true ) );
			}
		}
	}

	public function test_text_fields_are_strings_within_mux_s_limits_in_code_points(): void {
		foreach ( array( 'title' => 512, 'creator_id' => 128, 'external_id' => 128 ) as $field => $max ) {
			$this->assertTrue( $this->validate( $field, '' ) );
			$this->assertTrue( $this->validate( $field, str_repeat( "\u{00E9}", $max ) ), "$field at its limit (two bytes each)" );
			$this->assertFalse( $this->validate( $field, str_repeat( 'a', $max + 1 ) ), "$field over" );
			$this->assertFalse( $this->validate( $field, 12 ) );
			$this->assertFalse( $this->validate( $field, array( 'a' ) ) );
		}
		$this->assertTrue( $this->validate( 'origin', 'https://site.test' ) );
		$this->assertTrue( $this->validate( 'origin', 'https://' . str_repeat( 'a', 247 ) ) ); // 255
		$this->assertFalse( $this->validate( 'origin', 'https://' . str_repeat( 'a', 248 ) ) );
		$this->assertFalse( $this->validate( 'origin', '' ) );
		$this->assertFalse( $this->validate( 'origin', array( 'https://site.test' ) ) );
	}

	public function test_choices(): void {
		$this->assertTrue( $this->validate( 'policy', 'public' ) );
		$this->assertTrue( $this->validate( 'policy', 'signed' ) );
		foreach ( array( 'drm', 'Public', '', 1 ) as $bad ) {
			$this->assertFalse( $this->validate( 'policy', $bad ) );
		}
		$this->assertTrue( $this->validate( 'quality', 'basic' ) );
		$this->assertTrue( $this->validate( 'quality', 'plus' ) );
		foreach ( array( 'premium', 'Basic', '' ) as $bad ) {
			$this->assertFalse( $this->validate( 'quality', $bad ) );
		}
		$this->assertTrue( $this->validate( 'mp4', true ) );
		$this->assertTrue( $this->validate( 'mp4', false ) );
		foreach ( array( 'true', 1, 'yes' ) as $bad ) {
			$this->assertFalse( $this->validate( 'mp4', $bad ) );
		}
		$this->assertTrue( $this->validate( 'captions', '' ) );
		foreach ( Client::UPLOAD_CAPTION_LANGUAGES as $language ) {
			$this->assertTrue( $this->validate( 'captions', $language ) );
		}
		foreach ( array( 'EN', 'en-US', 'ja', 'xx', 0, false ) as $bad ) {
			$this->assertFalse( $this->validate( 'captions', $bad ) );
		}
		$this->assertTrue( $this->validate( 'upload_id', self::ID ) );
		$this->assertTrue( $this->validate( 'upload_id', str_repeat( 'a', 128 ) ) );
		foreach ( array( str_repeat( 'a', 129 ), 'ab_c', '', array( 'abc' ) ) as $bad ) {
			$this->assertFalse( $this->validate( 'upload_id', $bad ) );
		}
	}

	public function test_an_invalid_argument_is_refused_before_anything_else(): void {
		$this->as( 'visitor' );
		$r = $this->start( array( 'policy' => 'drm' ) );
		$this->assertSame( 'rest_invalid_param:400', $this->code( $r ) );
		$this->assert_private( $r );
		$body = self::body();
		unset( $body['origin'] );
		$this->assertSame( 'rest_missing_callback_param:400', $this->code( $this->dispatch( $this->start_request( $body ) ) ) );
		$this->assertSame( array(), $this->calls );
	}

	/** @return array<string, array{0: array}> */
	public static function wheres(): array {
		return array(
			'neither'         => array( array( 'post' => null ) ),
			'both'            => array( array( 'lesson' => self::LESSON ) ),
			'both as strings' => array( array( 'post' => '10', 'lesson' => '21' ) ),
		);
	}

	#[DataProvider( 'wheres' )]
	public function test_exactly_one_of_post_and_lesson( array $over ): void {
		$body = array_filter( self::body( $over ), static fn( $v ) => null !== $v );
		$r    = $this->dispatch( $this->start_request( $body ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( $r ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), array_filter( array_keys( $this->transients ), static fn( $k ) => str_contains( $k, '__user_' ) ) );
	}

	public function test_a_numeric_string_size_is_an_integer_not_too_large(): void {
		$r = $this->start( array( 'size' => '52428800', 'post' => '10' ) );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertSame( self::ID, $r->get_data()['id'] );
		// And over the limit as a string is too_large, as an integer would be.
		$this->assertSame( 'cueflag_mux_too_large:413', $this->code( $this->start( array( 'size' => (string) ( 10 * self::GB + 1 ) ) ) ) );
	}

	// ---- who ---------------------------------------------------------------------------------------

	public function test_a_visitor_is_asked_to_log_in(): void {
		$this->as( 'visitor' );
		foreach ( array( $this->start(), $this->follow(), $this->cancel() ) as $r ) {
			$this->assertSame( 'cueflag_login:401', $this->code( $r ) );
			$this->assert_private( $r );
		}
		$this->assertSame( array(), $this->calls );
	}

	public function test_an_author_can_t_start_by_default_but_may_follow(): void {
		$this->as( 'author' );
		$r = $this->start();
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $r ) );
		$this->assertSame( Uploads::message( 'not_allowed' ), $r->get_data()['message'] );
		$this->assertSame( array(), $this->calls );
		// Following needs upload_files alone; ownership is checked inside.
		$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $this->follow() ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_the_filter_may_allow_an_author(): void {
		$this->as( 'author' );
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->andReturn( true );
		$this->assertSame( 'ok', $this->code( $this->start() ) );
	}

	public function test_an_editor_without_upload_files_is_refused_everywhere(): void {
		$this->as( 'editor_no_files' );
		$this->remember();
		foreach ( array( $this->start(), $this->follow(), $this->cancel() ) as $r ) {
			$this->assertSame( 'cueflag_forbidden:403', $this->code( $r ) );
		}
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_subscriber_is_refused(): void {
		$this->as( 'subscriber' );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->start() ) );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->follow() ) );
	}

	public function test_a_post_the_user_can_t_edit_is_refused(): void {
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->start( array( 'post' => 11 ) ) ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_lesson_the_user_can_t_manage_is_refused(): void {
		$this->fc( array( 'read' => true, 'course_creator' => true ) ); // someone else's course
		$body = self::body( array( 'lesson' => self::LESSON ) );
		unset( $body['post'] );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->dispatch( $this->start_request( $body ) ) ) );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->dispatch( $this->start_request( array( 'lesson' => 22 ) + $body ) ) ), 'no such lesson' );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_course_admin_may_start_in_a_lesson(): void {
		$this->fc( array( 'read' => true, 'course_creator' => true, 'course_admin' => true ) );
		$body = self::body( array( 'lesson' => self::LESSON ) );
		unset( $body['post'] );
		$r = $this->dispatch( $this->start_request( $body ) );
		$this->assertSame( 'ok', $this->code( $r ) );
		$row = $this->transients[ Uploads::OWNER_PREFIX . self::ID ];
		$this->assertSame( self::LESSON, $row['lesson'] );
		$this->assertArrayNotHasKey( 'post', $row );
	}

	public function test_jsonp_is_refused(): void {
		$request = $this->status_request();
		$request->set_query_params( array( '_jsonp' => 'steal' ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( $this->dispatch( $request ) ) );
	}

	public function test_no_credentials_is_mux_off_asking_nothing(): void {
		( $this->credentials_on )( false );
		$this->remember();
		foreach ( array( $this->start(), $this->follow(), $this->cancel() ) as $r ) {
			$this->assertSame( 'cueflag_mux_off:503', $this->code( $r ) );
			$this->assertSame( 'The Mux API isn’t set up on this site.', $r->get_data()['message'] );
		}
		$this->assertSame( array(), $this->calls );
	}

	// ---- start -------------------------------------------------------------------------------------

	public function test_start_answers_the_id_url_and_timeout_privately(): void {
		$r = $this->start( array( 'title' => 'Lesson <b>7</b>', 'creator_id' => 'c-1', 'policy' => 'public', 'quality' => 'plus', 'mp4' => true, 'captions' => 'fr' ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'id' => self::ID, 'url' => self::UPLOAD_URL, 'timeout' => 21600 ), $r->get_data() );
		$this->assert_private( $r );
		$this->assert_clean( $r, true );
		$this->assertSame( array( '/video/v1/uploads' ), $this->sent( 'POST' ) );
		$sent = $this->calls[0][2];
		$this->assertSame( 'https://site.test', $sent['cors_origin'] );
		$this->assertSame( Uploads::TIMEOUT, $sent['timeout'] );
		$this->assertSame( array( 'public' ), $sent['new_asset_settings']['playback_policies'] );
		$this->assertSame( 'plus', $sent['new_asset_settings']['video_quality'] );
		$this->assertSame( array( array( 'resolution' => 'highest' ) ), $sent['new_asset_settings']['static_renditions'] );
		$this->assertSame( 'fr', $sent['new_asset_settings']['inputs'][0]['generated_subtitles'][0]['language_code'] );
		$this->assertSame( 'Lesson 7', $sent['new_asset_settings']['meta']['title'] );
		$this->assertSame( 'c-1', $sent['new_asset_settings']['meta']['creator_id'] );
		$this->assertSame( 'cueflag:upload:5', $sent['new_asset_settings']['passthrough'] );
		// Remembered without its URL.
		$this->assertStringNotContainsString( 's3cr3t', (string) json_encode( $this->transients ) );
	}

	public function test_start_with_only_what_s_required(): void {
		$r = $this->dispatch(
			$this->start_request(
				array(
					'post'    => self::POST,
					'origin'  => 'https://site.test',
					'size'    => 1,
					'policy'  => 'public',
					'quality' => 'basic',
				)
			)
		);
		$this->assertSame( 'ok', $this->code( $r ) );
		$sent = $this->calls[0][2]['new_asset_settings'];
		$this->assertArrayNotHasKey( 'meta', $sent );
		$this->assertArrayNotHasKey( 'static_renditions', $sent );
		$this->assertArrayNotHasKey( 'inputs', $sent );
	}

	/** @return array<string, array{0: array, 1: string}> */
	public static function start_refusals(): array {
		return array(
			'another site'             => array( array( 'origin' => 'https://evil.test' ), 'cueflag_mux_bad_origin:400' ),
			'an origin with a path'    => array( array( 'origin' => 'https://site.test/' ), 'cueflag_mux_bad_origin:400' ),
			'one byte over the limit'  => array( array( 'size' => 10 * self::GB + 1 ), 'cueflag_mux_too_large:413' ),
			'signed without a key'     => array( array( 'policy' => 'signed' ), 'cueflag_mux_no_signing_key:400' ),
		);
	}

	#[DataProvider( 'start_refusals' )]
	public function test_start_s_refusals_are_fixed_codes_asking_mux_nothing( array $over, string $code ): void {
		$r = $this->start( $over );
		$this->assertSame( $code, $this->code( $r ) );
		$this->assertSame( array(), $this->calls );
		$this->assert_private( $r );
		$this->assert_clean( $r );
		$this->assertArrayNotHasKey( Uploads::OWNER_PREFIX . self::ID, $this->transients );
	}

	public function test_exactly_the_limit_is_allowed(): void {
		$this->assertSame( 'ok', $this->code( $this->start( array( 'size' => 10 * self::GB ) ) ) );
	}

	public function test_signed_with_a_signing_key_goes(): void {
		Signer::reset();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( 'Kid0test', openssl_pkey_get_private( self::throwaway()[0] ) ) );
		$this->assertSame( 'ok', $this->code( $this->start( array( 'policy' => 'signed' ) ) ) );
		$this->assertSame( array( 'signed' ), $this->calls[0][2]['new_asset_settings']['playback_policies'] );
	}

	public function test_too_long_names_its_field(): void {
		// Cleaning never lengthens text, so the schema's limit already catches it; a cleaner that did
		// (stubbed) shows the code's mapping and the field's name.
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => str_replace( '<', '&lt;', (string) $s ) );
		$r = $this->start( array( 'creator_id' => str_repeat( '<', 128 ) ) );
		$this->assertSame( 'cueflag_mux_too_long:400', $this->code( $r ) );
		$this->assertSame( array( 'status' => 400, 'field' => 'creator_id' ), $r->get_data()['data'] );
		$this->assertSame( Uploads::message( 'too_long' ), $r->get_data()['message'] );
		$this->assertSame( array(), $this->calls );
	}

	public function test_an_upload_that_can_t_be_kept_is_503_not_kept_and_cancelled(): void {
		Functions\when( 'set_transient' )->justReturn( false );
		$r = $this->start();
		$this->assertSame( 'cueflag_mux_not_kept:503', $this->code( $r ) );
		$this->assertSame( Uploads::message( 'not_kept' ), $r->get_data()['message'] );
		$this->assertSame( 'Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.', $r->get_data()['message'] );
		$this->assert_private( $r );
		$this->assert_clean( $r );
		$this->assertContains( 'PUT', array_map( static fn( $c ) => $c[0], $this->calls ) );
	}

	public function test_a_read_only_token_is_refused(): void {
		$this->write_access( 'no' );
		$r = $this->start();
		$this->assertSame( 'cueflag_mux_read_only:403', $this->code( $r ) );
		$this->assertSame( Client::message( 'read_only' ), $r->get_data()['message'] );
		$this->assertSame( array(), $this->calls );
	}

	/** @return array<string, array{0: array|\WP_Error, 1: string}> */
	public static function mux_failures(): array {
		return array(
			'401'          => array( self::raw( 401, self::MUX_SAYS ), 'cueflag_mux_unauthorized:502' ),
			'403'          => array( self::raw( 403, self::MUX_SAYS ), 'cueflag_mux_read_only:403' ),
			'400'          => array( self::raw( 400, self::MUX_SAYS ), 'cueflag_mux_rejected:422' ),
			'500'          => array( self::raw( 500, self::MUX_SAYS ), 'cueflag_mux_unavailable:504' ),
			'no answer'    => array( new \WP_Error( 'http_request_failed', 'cURL error 28: secret detail' ), 'cueflag_mux_unavailable:504' ),
			'unreadable'   => array( self::raw( 201, 'Mux says no: secret detail' ), 'cueflag_mux_bad_response:502' ),
		);
	}

	#[DataProvider( 'mux_failures' )]
	public function test_mux_s_failures_on_start_are_fixed_codes( array|\WP_Error $answer, string $code ): void {
		$this->fail['POST'] = $answer;
		$r                  = $this->start();
		$this->assertSame( $code, $this->code( $r ) );
		$this->assert_clean( $r );
		$this->assertArrayNotHasKey( 'Retry-After', $r->get_headers() );
	}

	public function test_mux_s_rate_limit_is_503_with_retry_after(): void {
		$this->fail['POST'] = self::raw( 429, self::MUX_SAYS, array( 'retry-after' => '1' ) );
		$r                  = $this->start();
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $r ) );
		$this->assertSame( (string) UploadRoutes::MUX_RETRY, $r->get_headers()['Retry-After'] );
		$this->assert_clean( $r );
		// Following it, too.
		$this->remember();
		$this->fail['GET'] = self::raw( 429, self::MUX_SAYS );
		$r                 = $this->follow();
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $r ) );
		$this->assertSame( '60', $r->get_headers()['Retry-After'] );
	}

	// ---- status ------------------------------------------------------------------------------------

	/** @return array<string, array{0: array, 1: string, 2: array}> */
	public static function states(): array {
		return array(
			'waiting'   => array( array( 'status' => 'waiting' ), 'preparing', array( 'status' => 'waiting' ) ),
			'cancelled' => array( array( 'status' => 'cancelled' ), 'preparing', array( 'status' => 'cancelled' ) ),
			'timed out' => array( array( 'status' => 'timed_out' ), 'preparing', array( 'status' => 'timed_out' ) ),
			'errored'   => array( array( 'status' => 'errored', 'error' => array( 'type' => 'invalid_input', 'message' => 'Mux says no: secret detail' ) ), 'preparing', array( 'status' => 'errored', 'error_type' => 'invalid_input' ) ),
			'preparing' => array( array( 'status' => 'asset_created', 'asset_id' => self::ASSET ), 'preparing', array( 'status' => 'asset_created', 'asset_status' => 'preparing', 'playback_id' => self::PB, 'policy' => 'signed' ) ),
			'ready'     => array( array( 'status' => 'asset_created', 'asset_id' => self::ASSET ), 'ready', array( 'status' => 'asset_created', 'asset_status' => 'ready', 'playback_id' => self::PB, 'policy' => 'signed' ) ),
			'asset err' => array( array( 'status' => 'asset_created', 'asset_id' => self::ASSET ), 'errored', array( 'status' => 'asset_created', 'asset_status' => 'errored', 'playback_id' => self::PB, 'policy' => 'signed' ) ),
		);
	}

	#[DataProvider( 'states' )]
	public function test_status_answers_the_upload_s_state( array $upload, string $asset, array $expected ): void {
		$this->remember();
		$this->upload       = $upload + $this->upload;
		$this->asset_status = $asset;
		$r                  = $this->follow();
		$this->assertSame( $expected, $r->get_data() );
		$this->assert_private( $r );
		$this->assert_clean( $r );
	}

	public function test_status_of_another_user_s_upload_is_not_found_asking_nothing(): void {
		$this->remember( 8 );
		$r = $this->follow();
		$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $r ) );
		$this->assertSame( Uploads::message( 'not_found' ), $r->get_data()['message'] );
		$this->assertSame( array(), $this->calls );
		// The same as one that doesn't exist.
		$this->assertSame( $r->get_data(), $this->follow( 'Up00nothing' )->get_data() );
	}

	public function test_the_id_comes_from_the_path_only(): void {
		$this->remember();
		$request = $this->status_request( 'Up00nothing' );
		$request->set_query_params( array( 'upload_id' => self::ID ) );
		$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $this->dispatch( $request ) ) );
		$this->assertSame( array(), $this->calls );
	}

	// ---- cancel ------------------------------------------------------------------------------------

	public function test_cancel_works_with_no_body(): void {
		$this->remember();
		$request = $this->cancel_request();
		$this->assertSame( '', $request->get_body() );
		$this->assertNull( $request->get_content_type() );
		$r = $this->dispatch( $request );
		$this->assertSame( array( 'cancelled' => true, 'id' => self::ID ), $r->get_data() );
		$this->assertSame( array( '/video/v1/uploads/' . self::ID . '/cancel' ), $this->sent( 'PUT' ) );
		$this->assert_private( $r );
		$this->assert_clean( $r );
	}

	public function test_cancel_too_late_is_409(): void {
		$this->remember();
		$this->upload['status'] = 'asset_created';
		$r                      = $this->cancel();
		$this->assertSame( 'cueflag_mux_too_late:409', $this->code( $r ) );
		$this->assertSame( Client::message( 'too_late' ), $r->get_data()['message'] );
		$this->assert_clean( $r );
	}

	public function test_cancel_of_another_user_s_upload_is_not_found_asking_nothing(): void {
		$this->remember( 8 );
		$this->assertSame( 'cueflag_mux_not_found:404', $this->code( $this->cancel() ) );
		$this->assertSame( array(), $this->calls );
	}

	// ---- the URL -----------------------------------------------------------------------------------

	public function test_the_url_is_in_the_start_answer_only(): void {
		$started = $this->start();
		$this->assert_clean( $started, true );
		$this->upload['status'] = 'asset_created';
		$this->upload['asset_id'] = self::ASSET;
		$this->assert_clean( $this->follow() );
		$this->upload['status'] = 'waiting';
		unset( $this->upload['asset_id'] );
		$this->assert_clean( $this->follow() );
		$this->assert_clean( $this->cancel() );
		$this->assertStringNotContainsString( 's3cr3t', (string) json_encode( $this->transients ) );
	}

	// ---- limits ------------------------------------------------------------------------------------

	/** @return array<string, array{0: string, 1: int, 2: string}> */
	public static function limits(): array {
		return array(
			'starts'  => array( 'start', UploadRoutes::STARTS, 'upload_start' ),
			'reads'   => array( 'follow', UploadRoutes::READS, 'upload_status' ),
			'cancels' => array( 'cancel', UploadRoutes::CANCELS, 'upload_cancel' ),
		);
	}

	#[DataProvider( 'limits' )]
	public function test_each_kind_has_its_own_per_user_limit( string $call, int $max, string $kind ): void {
		$this->remember();
		for ( $i = 0; $i < $max; $i++ ) {
			$this->assertNotSame( 'cueflag_mux_slow_down:429', $this->code( $this->$call() ), "request $i" );
		}
		$this->calls = array();
		$r           = $this->$call();
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $r ) );
		$retry = (int) $r->get_headers()['Retry-After'];
		$this->assertGreaterThan( 0, $retry );
		$this->assertLessThanOrEqual( PickerRoutes::WINDOW, $retry );
		$this->assert_private( $r );
		$this->assertSame( array(), $this->calls );
		$this->assertArrayHasKey( 'cueflag_mux__user_' . $kind . '_5', $this->transients );
		// Another user has a budget of their own.
		$this->as( 'editor', 6 );
		$this->assertNotSame( 'cueflag_mux_slow_down:429', $this->code( $this->$call() ) );
	}

	public function test_the_limits(): void {
		$this->assertSame( 6, UploadRoutes::STARTS );
		$this->assertSame( 240, UploadRoutes::READS );
		$this->assertSame( 20, UploadRoutes::CANCELS );
	}

	public function test_an_invalid_param_request_spends_no_budget(): void {
		$this->remember();
		foreach ( array( $this->start( array( 'policy' => 'drm' ) ), $this->dispatch( $this->status_request( 'ab_c' ) ), $this->dispatch( $this->cancel_request( 'ab_c' ) ) ) as $r ) {
			$this->assertSame( 'rest_invalid_param:400', $this->code( $r ) );
		}
		$this->assertSame( array(), array_filter( array_keys( $this->transients ), static fn( $k ) => str_starts_with( $k, 'cueflag_mux__user_' ) ) );
	}

	public function test_a_rate_limited_cancel_carries_retry_after(): void {
		$this->remember();
		for ( $i = 0; $i < UploadRoutes::CANCELS; $i++ ) {
			$this->cancel();
		}
		$r = $this->cancel();
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $r ) );
		$this->assertArrayHasKey( 'Retry-After', $r->get_headers() );
		$this->assertGreaterThan( 0, (int) $r->get_headers()['Retry-After'] );
		$this->assertLessThanOrEqual( PickerRoutes::WINDOW, (int) $r->get_headers()['Retry-After'] );
	}

	public function test_a_refused_request_spends_nothing(): void {
		$this->as( 'author' );
		for ( $i = 0; $i < UploadRoutes::STARTS + 2; $i++ ) {
			$this->start();
		}
		$this->assertArrayNotHasKey( 'cueflag_mux__user_upload_start_5', $this->transients );
	}
}
