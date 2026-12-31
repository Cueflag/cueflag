<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Fetch;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use Cueflag\Mux\PickerRoutes;
use Cueflag\Mux\TrackPolicy;
use Cueflag\Mux\TrackRoutes;
use Cueflag\Mux\Tracks;
use Cueflag\Rest;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The Captions panel's routes (captions plan Task 5; the owner's answer Q5): GET and POST
 * /mux/tracks/{playback_id}, DELETE /mux/tracks/{playback_id}/{track_id}. Dispatched as WordPress
 * does (validation, then permission, then the callback, then Rest's headers), against a fake Mux
 * that keeps an asset's tracks (wp_remote_request), a fake transient store and options table, and
 * real captions files in a temporary uploads folder. No test calls api.mux.com.
 */
final class TrackRoutesTest extends TestCase {
	private const TRACKS = 'cueflag/v1' . TrackRoutes::TRACKS;
	private const TRACK  = 'cueflag/v1' . TrackRoutes::TRACK;
	private const TOKEN  = 'cueflagtestid0002';
	private const SECRET = 'fakeSecret+for/cueflag=tests0123456789';
	private const PB     = 'Pb00abcDEF123';
	private const ASSET  = 'As00xyz789';
	private const OTHER  = 'As00other';
	private const POST   = 10;
	private const VTT    = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n";
	private const SRT    = "1\n00:00:01,000 --> 00:00:02,500\nHola\n";
	/** What Mux says when it refuses: never in an answer. */
	private const MUX_SAYS = '{"error":{"type":"invalid_parameters","messages":["Mux says no: secret detail"]}}';

	/** Roles as capabilities: what current_user_can() answers ("edit_post:10" is edit_post on post 10). */
	private const ROLES = array(
		'subscriber'  => array( 'read' ),
		'contributor' => array( 'read', 'edit_posts', 'edit_post:10' ),
		'author'      => array( 'read', 'edit_posts', 'upload_files', 'publish_posts', 'edit_post:10' ),
		'editor'      => array( 'read', 'edit_posts', 'upload_files', 'publish_posts', 'edit_others_posts', 'edit_post:10', 'edit_post:11' ),
	);

	/** @var array<string, array> route => its endpoints */
	private array $routes = array();
	private int $user = 5;
	/** @var list<string> */
	private array $caps = array();
	/** @var null|callable(mixed $allowed): mixed what cueflag_can_edit_mux_captions answers */
	private $edit_filter = null;
	/** @var array<string, mixed> */
	private array $transients = array();
	/** @var list<array{0: string, 1: string, 2: ?array}> method, path, body */
	private array $calls = array();
	/** @var array<string, list<array>> the fake Mux's raw tracks, by asset */
	private array $mux = array();
	private bool $live = false;
	private bool $read_only = false;
	/** @var array<string, array> "METHOD" or "METHOD path" => the answer to give instead */
	private array $fail = array();
	private int $next = 0;
	/** @var array<int, array{file: string, mime: string}> */
	private array $attachments = array();
	/** @var list<int> attachments the current user can't read_post */
	private array $unreadable = array();
	private string $root;
	private string $uploads;
	private string $was_log = '';
	private object $db;
	/** @var list<array{0: int, 1: string, 2: array}> the fake cron */
	private array $cron = array();

	protected function setUp(): void {
		parent::setUp();
		$this->routes      = array();
		$this->transients  = array();
		$this->calls       = array();
		$this->fail        = array();
		$this->next        = 0;
		$this->live        = false;
		$this->read_only   = false;
		$this->unreadable  = array();
		$this->cron        = array();
		$this->edit_filter = null;
		$this->as( 'editor' );
		$this->mux = array(
			self::ASSET => array(
				array( 'id' => 'Vi00video', 'type' => 'video', 'max_width' => 1920, 'status' => 'ready' ),
				self::text( 'Tx00gen', 'en', 'English (generated)', array( 'text_source' => 'generated_vod', 'closed_captions' => true ) ),
				self::text( 'Tx00es', 'es', "Espa\u{00F1}ol", array( 'passthrough' => 'cueflag:21:0123456789ab' ) ),
				self::text( 'Tx00fr', 'fr', 'French', array( 'passthrough' => 'their note: client 42', 'status' => 'errored', 'error' => array( 'type' => 'download_failed', 'messages' => array( 'https://private.test/secret.vtt could not be downloaded.' ) ) ) ),
			),
			self::OTHER => array( self::text( 'Tx00foreign', 'de', 'Deutsch' ) ),
		);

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
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->andReturnUsing( fn( $allowed ) => $this->edit_filter ? ( $this->edit_filter )( $allowed ) : $allowed );

		// Transients, the lock's options table, the cron, the captions cache's keys.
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
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args = array() ) {
				$this->cron[] = array( $ts, $hook, $args );
				return true;
			}
		);
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$this->db        = self::fake_options();
		$GLOBALS['wpdb'] = $this->db;

		// The fake Mux.
		Functions\when( 'wp_remote_request' )->alias( fn( $url, $args = array() ) => $this->mux_answer( $url, $args ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		Credentials::reset();
		$credentials = new Credentials( self::TOKEN, self::SECRET );
		$on          = true;
		$this->credentials_on = static function ( bool $state ) use ( &$on ): void {
			$on = $state;
			Credentials::reset();
		};
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( static function () use ( &$on, $credentials ) {
			return $on ? $credentials : null;
		} );

		// The captions files.
		$this->root    = sys_get_temp_dir() . '/cueflag-trackroutes-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';
		mkdir( $this->uploads . '/2026/12', 0777, true );
		$this->attachments = array();
		$this->put( 20, 'lesson.en.vtt', self::VTT, 'text/vtt' );
		$this->put( 21, 'lesson_es.srt', self::SRT, 'text/plain' );
		$this->put( 22, 'lesson.it.vtt', self::VTT, 'text/vtt' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => $this->uploads, 'baseurl' => 'https://site.example.com/wp-content/uploads' ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_post_type' )->alias( fn( $id ) => isset( $this->attachments[ $id ] ) ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( fn( $id ) => $this->attachments[ $id ]['mime'] ?? false );
		Functions\when( 'get_attached_file' )->alias( fn( $id ) => $this->attachments[ $id ]['file'] ?? false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'is_post_status_viewable' )->alias( static fn( $status ) => 'publish' === $status );
		Functions\when( 'user_can' )->alias( fn( $user, $cap, $id ) => $user === $this->user && 'read_post' === $cap && isset( $this->attachments[ $id ] ) && ! in_array( $id, $this->unreadable, true ) );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( $id ) => isset( $this->attachments[ $id ] ) ? 'https://site.example.com/wp-content/uploads/2026/12/' . basename( $this->attachments[ $id ]['file'] ) : false );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$resolver = static fn( string $host ) => array( '93.184.215.14' );
		Functions\when( 'wp_basename' )->alias( static fn( $path ) => basename( $path ) );

		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
		Rest::register();
	}

	/** @var callable(bool): void turns the site's Mux credentials on or off */
	private $credentials_on;

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		ini_set( 'error_log', $this->was_log );
		$this->remove( $this->root );
		parent::tearDown();
	}

	private function remove( string $path ): void {
		if ( is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( is_dir( $path ) ) {
			foreach ( (array) scandir( $path ) as $f ) {
				if ( '.' !== $f && '..' !== $f ) {
					$this->remove( $path . '/' . $f );
				}
			}
			rmdir( $path );
		}
	}

	private function put( int $id, string $name, string $body, string $mime ): void {
		$path = $this->uploads . '/2026/12/' . $name;
		file_put_contents( $path, $body );
		$this->attachments[ $id ] = array( 'file' => $path, 'mime' => $mime );
	}

	private function as( string $role, int $id = 5 ): void {
		$this->user = 'visitor' === $role ? 0 : $id;
		$this->caps = self::ROLES[ $role ] ?? array();
	}

	/** Just enough of $wpdb for Tracks' lock (as in TracksTest). */
	private static function fake_options(): object {
		return new class() {
			public string $options = 'wp_options';
			/** @var array<string, string> */
			public array $rows = array();
			/** How often a lock was asked for. */
			public int $locks = 0;

			public function prepare( string $query, ...$args ): string {
				$i = 0;
				return (string) preg_replace_callback( '/%s/', static function () use ( $args, &$i ) {
					return "'" . addslashes( (string) $args[ $i++ ] ) . "'";
				}, $query );
			}

			public function query( string $q ): int {
				if ( preg_match( "/^INSERT IGNORE INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '([^']*)', 'off'\\)$/D", $q, $m ) ) {
					++$this->locks;
					if ( isset( $this->rows[ $m[1] ] ) ) {
						return 0;
					}
					$this->rows[ $m[1] ] = $m[2];
					return 1;
				}
				if ( preg_match( "/^DELETE FROM wp_options WHERE option_name = '([^']*)' AND option_value = '([^']*)'$/D", $q, $m ) ) {
					if ( ( $this->rows[ $m[1] ] ?? null ) !== $m[2] ) {
						return 0;
					}
					unset( $this->rows[ $m[1] ] );
					return 1;
				}
				throw new \LogicException( 'unexpected query: ' . $q );
			}

			public function get_var( string $q ): ?string {
				if ( preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '([^']*)'$/D", $q, $m ) ) {
					return $this->rows[ $m[1] ] ?? null;
				}
				throw new \LogicException( 'unexpected query: ' . $q );
			}
		};
	}

	// ---- fake Mux ----------------------------------------------------------------------------------

	private static function text( string $id, string $language, string $name, array $over = array() ): array {
		return $over + array(
			'id'              => $id,
			'type'            => 'text',
			'text_type'       => 'subtitles',
			'text_source'     => 'uploaded',
			'language_code'   => $language,
			'name'            => $name,
			'closed_captions' => false,
			'status'          => 'ready',
		);
	}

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
		if ( 'GET' === $method && preg_match( '#^/video/v1/playback-ids/(\w+)$#D', $path, $m ) ) {
			return self::json( 200, array( 'data' => array( 'id' => $m[1], 'policy' => 'signed', 'object' => array( 'type' => $this->live ? 'live_stream' : 'asset', 'id' => $this->live ? 'Ls00live' : self::ASSET ) ) ) );
		}
		if ( 'GET' === $method && preg_match( '#^/video/v1/assets/(\w+)$#D', $path, $m ) && isset( $this->mux[ $m[1] ] ) ) {
			return self::json(
				200,
				array(
					'data' => array(
						'id'           => $m[1],
						'status'       => 'ready',
						'duration'     => 120.5,
						'passthrough'  => 'private note',
						'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ) ),
						'tracks'       => $this->mux[ $m[1] ],
					),
				)
			);
		}
		if ( 'POST' === $method && preg_match( '#^/video/v1/assets/(\w+)/tracks$#D', $path, $m ) ) {
			if ( $this->read_only ) {
				return self::raw( 403, self::MUX_SAYS );
			}
			if ( ! isset( $this->mux[ $m[1] ] ) ) {
				return self::raw( 404, self::MUX_SAYS ); // the probe's asset that can't exist
			}
			$id                   = 'Tx00new' . ( ++$this->next );
			$this->mux[ $m[1] ][] = array( 'id' => $id, 'type' => 'text', 'text_source' => 'uploaded', 'status' => 'preparing' ) + array_intersect_key( $body, array_flip( array( 'text_type', 'language_code', 'name', 'closed_captions', 'passthrough' ) ) );
			return self::json( 201, array( 'data' => array( 'id' => $id, 'type' => 'text', 'status' => 'preparing' ) ) );
		}
		if ( 'DELETE' === $method && preg_match( '#^/video/v1/assets/(\w+)/tracks/(\w+)$#D', $path, $m ) && isset( $this->mux[ $m[1] ] ) ) {
			if ( $this->read_only ) {
				return self::raw( 403, self::MUX_SAYS );
			}
			$this->mux[ $m[1] ] = array_values( array_filter( $this->mux[ $m[1] ], static fn( $t ) => $t['id'] !== $m[2] ) );
			return self::raw( 204 );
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

	private function ids( string $asset = self::ASSET ): array {
		return array_column( array_filter( $this->mux[ $asset ], static fn( $t ) => 'text' === $t['type'] ), 'id' );
	}

	private function pending_key(): string {
		return 'cueflag_mux_' . self::env() . '__checks_' . substr( md5( self::ASSET ), 0, 24 );
	}

	private function set_status( string $id, string $status ): void {
		foreach ( $this->mux[ self::ASSET ] as $i => $track ) {
			if ( $id === $track['id'] ) {
				$this->mux[ self::ASSET ][ $i ]['status'] = $status;
			}
		}
	}

	private static function file( int $attachment = 22, array $over = array() ): array {
		return $over + array(
			'attachment' => $attachment,
			'language'   => 'it',
			'name'       => 'Italiano',
			'sdh'        => false,
			'replace'    => array(),
			'keep_both'  => false,
		);
	}

	// ---- dispatch ----------------------------------------------------------------------------------

	private function list_request( string $pb = self::PB, mixed $post = null ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/cueflag/v1/mux/tracks/' . $pb );
		$request->set_url_params( array( 'playback_id' => $pb ) );
		if ( null !== $post ) {
			$request->set_query_params( array( 'post' => $post ) );
		}
		return $request;
	}

	private function add_request( array $body, string $pb = self::PB ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/cueflag/v1/mux/tracks/' . $pb );
		$request->set_url_params( array( 'playback_id' => $pb ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) json_encode( $body ) );
		return $request;
	}

	private function delete_request( string $track, mixed $post = self::POST, string $pb = self::PB ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'DELETE', '/cueflag/v1/mux/tracks/' . $pb . '/' . $track );
		$request->set_url_params( array( 'playback_id' => $pb, 'track_id' => $track ) );
		if ( null !== $post ) {
			$request->set_query_params( array( 'post' => $post ) );
		}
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
		$route    = 'DELETE' === $request->get_method() ? self::TRACK : self::TRACKS;
		$endpoint = $this->endpoint( $route, $request->get_method() );
		$missing  = array();
		$invalid  = array();
		foreach ( $endpoint['args'] ?? array() as $key => $arg ) {
			$value = $request->get_param( $key );
			if ( null === $value && true === ( $arg['required'] ?? false ) ) {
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

	private function list( mixed $post = null, string $pb = self::PB ): \WP_REST_Response {
		return $this->dispatch( $this->list_request( $pb, $post ) );
	}

	private function add( array ...$files ): \WP_REST_Response {
		return $this->dispatch( $this->add_request( array( 'post' => self::POST, 'files' => $files ) ) );
	}

	private function delete( string $track = 'Tx00gen', mixed $post = self::POST ): \WP_REST_Response {
		return $this->dispatch( $this->delete_request( $track, $post ) );
	}

	private function code( \WP_REST_Response $r ): string {
		return $r->is_error() ? $r->get_data()['code'] . ':' . $r->get_status() : 'ok';
	}

	/** Nothing Mux said, nor another system's passthrough, nor a file's text, is in an answer. */
	private function assert_clean( \WP_REST_Response $r ): void {
		$text = (string) json_encode( $r->get_data() ) . json_encode( $r->get_headers() );
		foreach ( array( 'Mux says', 'secret detail', 'invalid_parameters', 'their note', 'client 42', 'private note', 'Hello', 'Hola', self::ASSET, self::TOKEN ) as $never ) {
			$this->assertStringNotContainsString( $never, $text );
		}
	}

	// ---- registration ------------------------------------------------------------------------------

	public function test_three_routes_on_the_namespace_without_batching(): void {
		$this->assertSame( 'GET', $this->endpoint( self::TRACKS, 'GET' )['methods'] );
		$this->assertSame( array( TrackRoutes::class, 'permit_list' ), $this->endpoint( self::TRACKS, 'GET' )['permission_callback'] );
		$this->assertSame( array( TrackRoutes::class, 'list' ), $this->endpoint( self::TRACKS, 'GET' )['callback'] );
		$this->assertSame( array( TrackRoutes::class, 'permit_edit' ), $this->endpoint( self::TRACKS, 'POST' )['permission_callback'] );
		$this->assertSame( array( TrackRoutes::class, 'add' ), $this->endpoint( self::TRACKS, 'POST' )['callback'] );
		$this->assertSame( array( TrackRoutes::class, 'permit_edit' ), $this->endpoint( self::TRACK, 'DELETE' )['permission_callback'] );
		$this->assertSame( array( TrackRoutes::class, 'delete' ), $this->endpoint( self::TRACK, 'DELETE' )['callback'] );
		foreach ( array( array( self::TRACKS, 'GET' ), array( self::TRACKS, 'POST' ), array( self::TRACK, 'DELETE' ) ) as [ $route, $method ] ) {
			$this->assertArrayNotHasKey( 'allow_batch', $this->endpoint( $route, $method ) );
		}
		$this->assertSame( 1, preg_match( '@^/' . self::TRACKS . '$@i', '/cueflag/v1/mux/tracks/' . self::PB ) );
		$this->assertSame( 1, preg_match( '@^/' . self::TRACK . '$@i', '/cueflag/v1/mux/tracks/' . self::PB . '/Tx00gen' ) );
		$this->assertSame( 0, preg_match( '@^/' . self::TRACKS . '$@i', '/cueflag/v1/mux/tracks/a-b' ) );
		$this->assertSame( 0, preg_match( '@^/' . self::TRACK . '$@i', '/cueflag/v1/mux/tracks/' . self::PB . '/' . str_repeat( 'a', 129 ) ) );
	}

	// ---- validation --------------------------------------------------------------------------------

	private function validator( string $route, string $method, string $arg ): callable {
		return $this->endpoint( $route, $method )['args'][ $arg ]['validate_callback'];
	}

	public function test_ids_are_validated_by_the_client_s_pattern(): void {
		foreach ( array( array( self::TRACKS, 'GET', 'playback_id' ), array( self::TRACKS, 'POST', 'playback_id' ), array( self::TRACK, 'DELETE', 'playback_id' ), array( self::TRACK, 'DELETE', 'track_id' ) ) as [ $route, $method, $arg ] ) {
			$this->assertTrue( $this->endpoint( $route, $method )['args'][ $arg ]['required'] );
			$validate = $this->validator( $route, $method, $arg );
			$this->assertTrue( $validate( self::PB, new \WP_REST_Request(), $arg ) ); // WordPress's three arguments
			$this->assertTrue( $validate( str_repeat( 'a', 128 ), new \WP_REST_Request(), $arg ) );
			$this->assertFalse( $validate( str_repeat( 'a', 129 ), new \WP_REST_Request(), $arg ) );
			$this->assertFalse( $validate( 'ab_c', new \WP_REST_Request(), $arg ) );
			$this->assertFalse( $validate( '', new \WP_REST_Request(), $arg ) );
			$this->assertFalse( $validate( array( 'abc' ), new \WP_REST_Request(), $arg ) );
		}
	}

	/** @return array<string, array{0: mixed, 1: bool}> */
	public static function posts(): array {
		return array(
			'an integer'       => array( 10, true ),
			'digits'           => array( '10', true ), // a query string
			'the largest'      => array( str_repeat( '9', 18 ), true ),
			'zero'             => array( 0, false ),
			'negative'         => array( -1, false ),
			'a leading zero'   => array( '010', false ),
			'too long'         => array( str_repeat( '9', 19 ), false ),
			'a float'          => array( 1.5, false ),
			'a whole float'    => array( 10.0, false ),
			'words'            => array( 'ten', false ),
			'digits and words' => array( '10abc', false ),
			'a list'           => array( array( 10 ), false ),
			'true'             => array( true, false ),
		);
	}

	#[DataProvider( 'posts' )]
	public function test_post_is_a_positive_integer( mixed $post, bool $valid ): void {
		foreach ( array( array( self::TRACKS, 'GET' ), array( self::TRACKS, 'POST' ), array( self::TRACK, 'DELETE' ) ) as [ $route, $method ] ) {
			$this->assertSame( $valid, $this->validator( $route, $method, 'post' )( $post, new \WP_REST_Request(), 'post' ), $method );
		}
	}

	public function test_post_is_required_to_change_tracks_but_not_to_list_them(): void {
		$this->assertFalse( $this->endpoint( self::TRACKS, 'GET' )['args']['post']['required'] ?? false );
		$this->assertTrue( $this->endpoint( self::TRACKS, 'POST' )['args']['post']['required'] );
		$this->assertTrue( $this->endpoint( self::TRACKS, 'POST' )['args']['files']['required'] );
		$this->assertTrue( $this->endpoint( self::TRACK, 'DELETE' )['args']['post']['required'] );
		$this->assertSame( 'rest_missing_callback_param:400', $this->code( $this->delete( 'Tx00gen', null ) ) );
		$this->assertSame( 'rest_missing_callback_param:400', $this->code( $this->dispatch( $this->add_request( array( 'files' => array( self::file() ) ) ) ) ) );
		$this->assertSame( 'rest_missing_callback_param:400', $this->code( $this->dispatch( $this->add_request( array( 'post' => self::POST ) ) ) ) );
		$this->assertSame( array(), $this->calls );
	}

	/** @return array<string, array{0: mixed, 1: bool}> one file's changes, and whether it's valid */
	public static function files(): array {
		return array(
			'as the dialog sends it'     => array( array(), true ),
			'only the required'          => array( array( 'unset' => array( 'sdh', 'replace', 'keep_both' ) ), true ),
			'a region'                   => array( array( 'language' => 'pt-BR' ), true ),
			'a three-letter language'    => array( array( 'language' => 'fil' ), true ),
			'an area'                    => array( array( 'language' => 'es-419' ), true ),
			'a capital language'         => array( array( 'language' => 'EN' ), false ),
			'a language name'            => array( array( 'language' => 'english' ), false ),
			'an underscore'              => array( array( 'language' => 'pt_BR' ), false ),
			'no language'                => array( array( 'unset' => array( 'language' ) ), false ),
			'64 characters'              => array( array( 'name' => str_repeat( "\u{00E9}", 64 ) ), true ),
			'65 characters'              => array( array( 'name' => str_repeat( 'e', 65 ) ), false ),
			'64 and spaces round it'     => array( array( 'name' => '  ' . str_repeat( 'e', 64 ) . '  ' ), true ), // Tracks trims it
			'an empty name'              => array( array( 'name' => '' ), false ),
			'only spaces'                => array( array( 'name' => '   ' ), false ),
			'a control in the name'      => array( array( 'name' => "Eng\nlish" ), false ),
			'a bidi override'            => array( array( 'name' => "Eng\u{202E}lish" ), false ),
			'HTML is plain text'         => array( array( 'name' => '<b>English</b>' ), true ),
			'a name that is a number'    => array( array( 'name' => 7 ), false ),
			'no name'                    => array( array( 'unset' => array( 'name' ) ), false ),
			'sdh true'                   => array( array( 'sdh' => true ), true ),
			'sdh as a word'              => array( array( 'sdh' => 'yes' ), false ),
			'sdh as a number'            => array( array( 'sdh' => 1 ), false ),
			'keep_both as a string'      => array( array( 'keep_both' => 'true' ), false ),
			'five to replace'            => array( array( 'replace' => array( 'Tx1', 'Tx2', 'Tx3', 'Tx4', 'Tx5' ) ), true ),
			'six to replace'             => array( array( 'replace' => array( 'Tx1', 'Tx2', 'Tx3', 'Tx4', 'Tx5', 'Tx6' ) ), false ),
			'a bad ID to replace'        => array( array( 'replace' => array( 'Tx-1' ) ), false ),
			'replace as an object'       => array( array( 'replace' => array( 'a' => 'Tx1' ) ), false ),
			'an attachment as a string'  => array( array( 'attachment' => '22' ), false ),
			'attachment zero'            => array( array( 'attachment' => 0 ), false ),
			'no attachment'              => array( array( 'unset' => array( 'attachment' ) ), false ),
		);
	}

	#[DataProvider( 'files' )]
	public function test_each_file_is_validated_by_the_rules_tracks_applies( array $change, bool $valid ): void {
		$file = array_merge( self::file(), array_diff_key( $change, array( 'unset' => 1 ) ) );
		foreach ( $change['unset'] ?? array() as $key ) {
			unset( $file[ $key ] );
		}
		$validate = $this->validator( self::TRACKS, 'POST', 'files' );
		$this->assertSame( $valid, $validate( array( $file ), new \WP_REST_Request(), 'files' ) );
		// The same answer Tracks::add() would give: the route never contradicts it.
		$this->assertSame( $valid, null !== Tracks::files( array( $file ) ) );
		if ( ! $valid ) {
			$this->assertSame( 'rest_invalid_param:400', $this->code( $this->add( $file ) ) );
			$this->assertSame( array(), $this->calls, 'refused before anything is asked' );
		}
	}

	public function test_files_is_a_list_of_one_to_ten(): void {
		$validate = $this->validator( self::TRACKS, 'POST', 'files' );
		$this->assertTrue( $validate( array_fill( 0, Tracks::MAX_FILES, self::file() ), new \WP_REST_Request(), 'files' ) );
		$this->assertFalse( $validate( array_fill( 0, Tracks::MAX_FILES + 1, self::file() ), new \WP_REST_Request(), 'files' ) );
		$this->assertFalse( $validate( array(), new \WP_REST_Request(), 'files' ) );
		$this->assertFalse( $validate( array( 'a' => self::file() ), new \WP_REST_Request(), 'files' ) );
		$this->assertFalse( $validate( self::file(), new \WP_REST_Request(), 'files' ), 'one file, not in a list' );
		$this->assertFalse( $validate( 'files', new \WP_REST_Request(), 'files' ) );
		$this->assertFalse( $validate( array( 'file' ), new \WP_REST_Request(), 'files' ) );
		$this->assertSame( 10, Tracks::MAX_FILES );
		$this->assertSame( 5, Tracks::MAX_REPLACE );
	}

	public function test_a_bad_param_is_wordpress_s_400_before_the_permission_check(): void {
		$this->as( 'visitor' );
		$this->assertSame( 'rest_invalid_param:400', $this->code( $this->list( 'ten' ) ) );
		$this->assertSame( 'rest_invalid_param:400', $this->code( $this->delete( 'Tx00gen', 'ten' ) ) );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->list() ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_the_callbacks_check_their_input_again_if_validation_is_bypassed(): void {
		// Defence in depth: called directly, as a filter that rewrote the request could.
		$request = $this->list_request( 'ab_c' );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( TrackRoutes::list( $request ) ) );
		$request = $this->delete_request( 'Tx-1' );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( TrackRoutes::delete( $request ) ) );
		$request = $this->delete_request( 'Tx00gen', 'ten' );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( TrackRoutes::delete( $request ) ) );
		$request = $this->add_request( array( 'post' => self::POST, 'files' => 'x' ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( TrackRoutes::add( $request ) ) );
		$request = $this->add_request( array( 'post' => self::POST, 'files' => array( self::file( 22, array( 'sdh' => 'yes' ) ) ) ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( TrackRoutes::add( $request ) ) );
		$this->assertSame( array(), $this->sent( 'POST' ) );
		$this->assertSame( array(), $this->sent( 'DELETE' ) );
	}

	public function test_ids_come_from_the_path_only(): void {
		// For a GET, WordPress lets the query string override a route's URL parameters.
		$request = $this->list_request();
		$request->set_query_params( array( 'playback_id' => 'Pb00other' ) );
		$this->write_access( 'yes' );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $request ) ) );
		$this->assertContains( '/video/v1/playback-ids/' . self::PB, $this->sent( 'GET' ) );
		$this->assertNotContains( '/video/v1/playback-ids/Pb00other', $this->sent( 'GET' ) );
		$request = $this->delete_request( 'Tx00gen' );
		$request->set_query_params( array( 'post' => self::POST, 'track_id' => 'Tx00es' ) );
		$this->assertSame( 'ok', $this->code( $this->dispatch( $request ) ) );
		$this->assertSame( array( 'Tx00es', 'Tx00fr' ), $this->ids() );
	}

	// ---- who may ----------------------------------------------------------------------------------

	/** @return array<string, array{0: string, 1: string, 2: string}> role, list, add and delete */
	public static function roles(): array {
		return array(
			'visitor'     => array( 'visitor', 'cueflag_login:401', 'cueflag_login:401' ),
			'subscriber'  => array( 'subscriber', 'cueflag_forbidden:403', 'cueflag_forbidden:403' ),
			'contributor' => array( 'contributor', 'ok', 'cueflag_forbidden:403' ), // no upload_files
			'author'      => array( 'author', 'ok', 'cueflag_forbidden:403' ), // the filter's default is edit_others_posts
			'editor'      => array( 'editor', 'ok', 'ok' ),
		);
	}

	#[DataProvider( 'roles' )]
	public function test_listing_needs_edit_posts_and_changing_needs_can_edit( string $role, string $list, string $change ): void {
		$this->write_access( 'yes' );
		$this->as( $role );
		$this->assertSame( $list, $this->code( $this->list() ) );
		$this->assertSame( $change, $this->code( $this->add( self::file() ) ) );
		$this->assertSame( $change, $this->code( $this->delete() ) );
		// The permission callbacks themselves refuse (Tracks would too, but after the limit is spent).
		$this->assertSame( 'ok' === $list, true === TrackRoutes::permit_list( $this->list_request() ) );
		$this->assertSame( 'ok' === $change, true === TrackRoutes::permit_edit( $this->add_request( array( 'post' => self::POST, 'files' => array( self::file() ) ) ) ) );
		$this->assertSame( 'ok' === $change, true === TrackRoutes::permit_edit( $this->delete_request( 'Tx00gen' ) ) );
		if ( 'ok' !== $change ) {
			$this->assertSame( array(), $this->sent( 'POST' ) );
			$this->assertSame( array(), $this->sent( 'DELETE' ) );
		}
	}

	public function test_an_editor_who_cant_edit_this_post_cant_change_tracks(): void {
		$this->write_access( 'yes' );
		$r = $this->dispatch( $this->add_request( array( 'post' => 12, 'files' => array( self::file() ) ) ) );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $r ) );
		$this->assertSame( Tracks::message( 'not_allowed' ), $r->get_data()['message'] );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->delete( 'Tx00gen', 12 ) ) );
		$this->assertSame( 'ok', $this->code( $this->delete( 'Tx00gen', 11 ) ) );
		$this->assertSame( 'ok', $this->code( $this->list( 12 ) ), 'listing needs no post' );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET . '/tracks/Tx00gen' ), $this->sent( 'DELETE' ) );
		$this->assertSame( array(), $this->sent( 'POST' ) );
	}

	public function test_the_filter_can_narrow_and_widen_who_may_change_tracks(): void {
		$this->write_access( 'yes' );
		$this->edit_filter = static fn() => false;
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->delete() ) );
		$this->edit_filter = static fn() => 1; // only a literal true
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->delete() ) );
		$this->as( 'author' );
		$this->edit_filter = static fn() => true;
		$this->assertSame( 'ok', $this->code( $this->delete() ) );
		$this->as( 'contributor' );
		$this->assertSame( 'cueflag_forbidden:403', $this->code( $this->delete( 'Tx00es' ) ), 'never past upload_files' );
	}

	public function test_sending_a_file_needs_read_post_on_it(): void {
		$this->write_access( 'yes' );
		$this->unreadable = array( 22 );
		$r                = $this->add( self::file(), self::file( 20, array( 'language' => 'de', 'name' => 'Deutsch' ) ) );
		$this->assertSame( 'ok', $this->code( $r ) );
		$results = $r->get_data()['results'];
		$this->assertSame( array( 22, false, 'private' ), array( $results[0]['attachment'], $results[0]['ok'], $results[0]['code'] ) );
		$this->assertSame( TrackPolicy::message( 'private' ), $results[0]['message'] );
		$this->assertTrue( $results[1]['ok'], 'the other file still goes' );
		$posts = array_values( array_filter( $this->calls, static fn( $c ) => 'POST' === $c[0] ) );
		$this->assertCount( 1, $posts );
		$this->assertSame( 'cueflag:20:' . substr( sha1( self::VTT ), 0, 12 ), $posts[0][2]['passthrough'] );
	}

	public function test_jsonp_is_refused_on_every_route(): void {
		foreach ( array( $this->list_request(), $this->delete_request( 'Tx00gen' ) ) as $request ) {
			$request->set_query_params( array( '_jsonp' => 'cb', 'post' => self::POST ) );
			$this->assertSame( 'cueflag_bad_request:400', $this->code( $this->dispatch( $request ) ) );
		}
		$request = $this->add_request( array( 'post' => self::POST, 'files' => array( self::file() ) ) );
		$request->set_query_params( array( '_jsonp' => 'cb' ) );
		$this->assertSame( 'cueflag_bad_request:400', $this->code( $this->dispatch( $request ) ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_no_credentials_is_503_on_every_route_and_asks_nothing(): void {
		( $this->credentials_on )( false );
		foreach ( array( $this->list(), $this->add( self::file() ), $this->delete() ) as $r ) {
			$this->assertSame( 'cueflag_mux_off:503', $this->code( $r ) );
			$this->assertSame( 'The Mux API isn’t set up on this site.', $r->get_data()['message'] );
		}
		$this->assertSame( array(), $this->calls );
		$this->as( 'visitor' );
		$this->assertSame( 'cueflag_login:401', $this->code( $this->list() ), 'who comes first' );
	}

	// ---- GET: the list ----------------------------------------------------------------------------

	public function test_list_answers_the_allow_list(): void {
		$this->write_access( 'yes' );
		$r = $this->list( self::POST );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertSame(
			array(
				'tracks'   => array(
					array( 'id' => 'Tx00gen', 'name' => 'English (generated)', 'language_code' => 'en', 'closed_captions' => true, 'status' => 'ready', 'origin' => 'generated' ),
					array( 'id' => 'Tx00es', 'name' => "Espa\u{00F1}ol", 'language_code' => 'es', 'closed_captions' => false, 'status' => 'ready', 'origin' => 'cueflag', 'passthrough' => 'cueflag:21:0123456789ab' ),
					array( 'id' => 'Tx00fr', 'name' => 'French', 'language_code' => 'fr', 'closed_captions' => false, 'status' => 'errored', 'origin' => 'other', 'problem' => 'download_failed' ),
				),
				'can_add'  => true,
				'live'     => false,
				'write'    => 'yes',
				'can_edit' => true,
			),
			$r->get_data()
		);
		$this->assert_clean( $r );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
		$this->assertSame( 'noindex', $r->get_headers()['X-Robots-Tag'] ?? null );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_can_edit_says_whether_this_user_may_change_tracks_on_that_post(): void {
		$this->write_access( 'yes' );
		$this->assertFalse( $this->list()->get_data()['can_edit'], 'no post' );
		$this->assertFalse( $this->list( 12 )->get_data()['can_edit'], 'a post they can\'t edit' );
		$this->assertTrue( $this->list( '10' )->get_data()['can_edit'], 'from a query string' );
		$this->as( 'contributor' );
		$this->assertFalse( $this->list( self::POST )->get_data()['can_edit'] );
	}

	public function test_list_trims_whatever_tracks_returns(): void {
		\Patchwork\redefine(
			array( Tracks::class, 'list' ),
			static fn() => array(
				'tracks'  => array(
					array( 'id' => 'Tx00a', 'name' => 'A', 'language_code' => 'en', 'closed_captions' => false, 'status' => 'ready', 'origin' => 'other', 'passthrough' => 'their note', 'url' => 'https://secret.example/a.vtt', 'text_source' => 'uploaded' ),
					array( 'id' => 'Tx-bad', 'name' => 'B', 'language_code' => 'en', 'closed_captions' => false, 'status' => 'ready', 'origin' => 'other' ),
					array( 'id' => 'Tx00c', 'name' => array( 'x' ), 'language_code' => 'en', 'closed_captions' => 'yes', 'status' => 'Ready!', 'origin' => 'mystery' ),
					'not a track',
				),
				'can_add' => 'yes',
				'live'    => 1,
				'write'   => 'maybe',
				'asset'   => self::ASSET,
			)
		);
		$this->assertSame(
			array(
				'tracks'   => array(
					array( 'id' => 'Tx00a', 'name' => 'A', 'language_code' => 'en', 'closed_captions' => false, 'status' => 'ready', 'origin' => 'other' ),
					array( 'id' => 'Tx00c', 'name' => '', 'language_code' => 'en', 'closed_captions' => false, 'status' => '', 'origin' => 'other' ),
				),
				'can_add'  => false,
				'live'     => false,
				'write'    => 'unknown',
				'can_edit' => true,
			),
			$this->list( self::POST )->get_data()
		);
	}

	public function test_list_runs_the_checks_only_when_something_is_pending(): void {
		$this->write_access( 'yes' );
		$this->list();
		$this->calls = array();
		$this->list();
		$this->assertSame( array(), $this->calls, 'nothing pending: the held list, and no check' );
		$this->assertSame( 0, $this->db->locks, 'check() never ran: it would take the lock' );

		// An add leaves its track pending; each list then checks it afresh, past the 20 s hold.
		$this->add( self::file() );
		$this->calls = array();
		$r           = $this->list();
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET ), $this->sent( 'GET' ), 'one fresh read: the check\'s, which the list reuses' );
		$this->assertSame( 'preparing', array_column( $r->get_data()['tracks'], 'status', 'id' )['Tx00new1'] );
		$this->assertSame( array( 'Tx00new1' ), $this->transients[ $this->pending_key() ]['tracks'] );

		// Ready: the check takes it off the list and clears the cached captions; the list shows it.
		$this->set_status( 'Tx00new1', 'ready' );
		$this->calls = array();
		$r           = $this->list();
		$this->assertSame( 'ready', array_column( $r->get_data()['tracks'], 'status', 'id' )['Tx00new1'] );
		$this->assertSame( array(), $this->transients[ $this->pending_key() ]['tracks'] );
		$this->assertArrayHasKey( 'cueflag_cg_' . substr( md5( 'mux:' . self::PB ), 0, 24 ), $this->transients, 'flushed' );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET ), $this->sent( 'GET' ) );

		// Only the second flush waits, not yet due: no check, and nothing asked.
		$this->calls    = array();
		$this->db->locks = 0;
		$this->list();
		$this->assertSame( array(), $this->calls );
		$this->assertSame( 0, $this->db->locks );
		$this->assertSame( array(), $this->db->rows, 'no lock left behind' );
	}

	public function test_list_answers_while_an_edit_holds_the_lock(): void {
		$this->write_access( 'yes' );
		$this->add( self::file() );
		$this->db->rows[ 'cueflag_mux_lock_' . substr( md5( self::ASSET ), 0, 24 ) ] = ( time() + 60 ) . ':someone';
		$this->assertSame( 'ok', $this->code( $this->list() ), 'the check is skipped; the list still answers' );
		$this->assertSame( array( 'Tx00new1' ), $this->transients[ $this->pending_key() ]['tracks'] );
	}

	public function test_list_of_a_live_stream(): void {
		$this->write_access( 'yes' );
		$this->live = true;
		$this->assertSame( array( 'tracks' => array(), 'can_add' => false, 'live' => true, 'write' => 'yes', 'can_edit' => false ), $this->list()->get_data() );
	}

	public function test_list_asks_whether_the_token_may_write_when_nobody_knows(): void {
		$this->assertSame( 'yes', $this->list()->get_data()['write'] );
		$this->assertCount( 1, $this->sent( 'POST' ), 'the probe' );
		$this->read_only = true;
		$this->assertSame( 'yes', $this->list()->get_data()['write'], 'kept' );
		$this->assertCount( 1, $this->sent( 'POST' ) );
	}

	// ---- POST: add --------------------------------------------------------------------------------

	public function test_add_sends_the_file_and_answers_each_result(): void {
		$this->write_access( 'yes' );
		$r = $this->add( self::file( 22, array( 'sdh' => true ) ) );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'attachment' => 22,
						'ok'         => true,
						'code'       => 'added',
						'message'    => Tracks::message( 'added' ),
						'track'      => array( 'id' => 'Tx00new1', 'status' => 'preparing' ),
						'deleted'    => array(),
					),
				),
			),
			$r->get_data()
		);
		$post = array_values( array_filter( $this->calls, static fn( $c ) => 'POST' === $c[0] ) )[0];
		$this->assertSame( '/video/v1/assets/' . self::ASSET . '/tracks', $post[1] );
		$this->assertSame( array( 'it', 'Italiano', true ), array( $post[2]['language_code'], $post[2]['name'], $post[2]['closed_captions'] ) );
		$this->assertSame( 'https://site.example.com/wp-content/uploads/2026/12/lesson.it.vtt', $post[2]['url'] );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
	}

	public function test_add_answers_a_conflict_with_the_tracks_in_that_language(): void {
		$this->write_access( 'yes' );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English' ) ), self::file() );
		$this->assertSame(
			array(
				'attachment' => 20,
				'ok'         => false,
				'code'       => 'conflict',
				'message'    => Tracks::message( 'conflict' ),
				'tracks'     => array(
					array( 'id' => 'Tx00gen', 'name' => 'English (generated)', 'language_code' => 'en', 'closed_captions' => true, 'status' => 'ready', 'origin' => 'generated' ),
				),
			),
			$r->get_data()['results'][0]
		);
		$this->assertTrue( $r->get_data()['results'][1]['ok'], 'partial success' );
		$this->assert_clean( $r );
	}

	public function test_add_with_replace_deletes_then_adds(): void {
		$this->write_access( 'yes' );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( array( 'Tx00gen' ), $r->get_data()['results'][0]['deleted'] );
		$this->assertSame( array( 'Tx00es', 'Tx00fr', 'Tx00new1' ), $this->ids() );
	}

	public function test_a_create_that_fails_after_a_delete_says_so_in_fixed_words(): void {
		$this->write_access( 'yes' );
		$this->fail['POST /video/v1/assets/' . self::ASSET . '/tracks'] = self::raw( 422, self::MUX_SAYS );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame(
			array(
				'attachment' => 20,
				'ok'         => false,
				'code'       => 'deleted_not_added',
				'message'    => Tracks::message( 'deleted_not_added' ), // not the track's name from Mux's list
				'deleted'    => array( 'Tx00gen' ),
				'cause'      => 'rejected',
			),
			$r->get_data()['results'][0]
		);
		$this->assert_clean( $r );
	}

	public function test_add_results_are_rebuilt_from_the_allow_list(): void {
		$this->write_access( 'yes' );
		\Patchwork\redefine(
			array( Tracks::class, 'add' ),
			static fn() => array(
				'results' => array(
					array( 'attachment' => 22, 'ok' => true, 'code' => 'added', 'message' => 'Mux says no: secret detail', 'track' => array( 'id' => 'Tx00n', 'status' => 'preparing', 'url' => 'https://x' ), 'deleted' => array( 'Tx00a', 'bad id', 7 ), 'asset' => self::ASSET ),
					array( 'attachment' => '20', 'ok' => 'yes', 'code' => 'something Mux said', 'message' => 'invalid_parameters' ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'deleted_unconfirmed', 'message' => 'The old Hola track was deleted.', 'deleted' => array( 'Tx00b' ), 'cause' => 'their note' ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'not_found', 'message' => TrackPolicy::message( 'not_found' ) ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'type', 'message' => 'client 42' ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'conflict', 'message' => Tracks::message( 'conflict' ), 'tracks' => array( array( 'id' => 'Tx00g', 'name' => 'G', 'language_code' => 'en', 'closed_captions' => true, 'status' => 'ready', 'origin' => 'generated', 'text_source' => 'generated_vod' ) ) ),
					'not a result',
				),
				'asset'   => self::ASSET,
			)
		);
		$r = $this->add( self::file() );
		$this->assertSame(
			array(
				'results' => array(
					array( 'attachment' => 22, 'ok' => true, 'code' => 'added', 'message' => Tracks::message( 'added' ), 'track' => array( 'id' => 'Tx00n', 'status' => 'preparing' ), 'deleted' => array( 'Tx00a' ) ),
					array( 'attachment' => 0, 'ok' => false, 'code' => 'bad_response', 'message' => Client::message( 'bad_response' ) ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'deleted_unconfirmed', 'message' => Tracks::message( 'deleted_unconfirmed' ), 'deleted' => array( 'Tx00b' ), 'cause' => 'bad_response' ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'not_found', 'message' => TrackPolicy::message( 'not_found' ) ), // a file's not_found keeps its own words
					array( 'attachment' => 21, 'ok' => false, 'code' => 'type', 'message' => TrackPolicy::message( 'type' ) ),
					array( 'attachment' => 21, 'ok' => false, 'code' => 'conflict', 'message' => Tracks::message( 'conflict' ), 'tracks' => array( array( 'id' => 'Tx00g', 'name' => 'G', 'language_code' => 'en', 'closed_captions' => true, 'status' => 'ready', 'origin' => 'generated' ) ) ),
				),
			),
			$r->get_data()
		);
		$this->assert_clean( $r );
	}

	public function test_a_read_only_token_is_refused_whole_and_nothing_is_sent(): void {
		$this->write_access( 'no' );
		foreach ( array( $this->add( self::file() ), $this->delete() ) as $r ) {
			$this->assertSame( 'cueflag_mux_read_only:403', $this->code( $r ) );
			$this->assertSame( Client::message( 'read_only' ), $r->get_data()['message'] );
		}
		$this->assertSame( array(), $this->sent( 'POST' ) );
		$this->assertSame( array(), $this->sent( 'DELETE' ) );
	}

	public function test_a_held_lock_is_409_busy(): void {
		$this->write_access( 'yes' );
		$this->db->rows[ 'cueflag_mux_lock_' . substr( md5( self::ASSET ), 0, 24 ) ] = ( time() + 60 ) . ':someone';
		foreach ( array( $this->add( self::file() ), $this->delete() ) as $r ) {
			$this->assertSame( 'cueflag_mux_busy:409', $this->code( $r ) );
			$this->assertSame( Tracks::message( 'busy' ), $r->get_data()['message'] );
			$this->assertSame( '5', $r->get_headers()['Retry-After'] ?? null, 'a lock is held for moments' );
		}
		$this->assertSame( array(), $this->sent( 'POST' ) );
		$this->assertSame( array(), $this->sent( 'DELETE' ) );
	}

	public function test_a_live_stream_cant_take_captions_here(): void {
		$this->write_access( 'yes' );
		$this->live = true;
		foreach ( array( $this->add( self::file() ), $this->delete() ) as $r ) {
			$this->assertSame( 'cueflag_mux_live_stream:409', $this->code( $r ) );
		}
	}

	// ---- DELETE ------------------------------------------------------------------------------------

	public function test_delete_removes_one_of_this_video_s_tracks(): void {
		$this->write_access( 'yes' );
		$r = $this->delete( 'Tx00es' );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertSame( array( 'deleted' => true, 'id' => 'Tx00es' ), $r->get_data() );
		$this->assertSame( array( 'Tx00gen', 'Tx00fr' ), $this->ids() );
		$this->assertArrayHasKey( 'cueflag_cg_' . substr( md5( 'mux:' . self::PB ), 0, 24 ), $this->transients, 'the cached captions cleared' );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
	}

	public function test_delete_of_another_video_s_track_is_404_and_deletes_nothing(): void {
		$this->write_access( 'yes' );
		$r = $this->delete( 'Tx00foreign' );
		$this->assertSame( 'cueflag_mux_track_not_found:404', $this->code( $r ) );
		$this->assertSame( Tracks::message( 'track_not_found' ), $r->get_data()['message'] );
		$this->assertSame( array(), $this->sent( 'DELETE' ) );
		$this->assertSame( array( 'Tx00foreign' ), $this->ids( self::OTHER ) );
	}

	// ---- Mux's failures ----------------------------------------------------------------------------

	/** @return array<string, array{0: int, 1: string}> Mux's status for the asset's GET, and the route's answer */
	public static function failures(): array {
		return array(
			'401' => array( 401, 'cueflag_mux_unauthorized:502' ),
			'403' => array( 403, 'cueflag_mux_forbidden:502' ),
			'404' => array( 404, 'cueflag_mux_not_found:404' ),
			'500' => array( 500, 'cueflag_mux_unavailable:504' ),
			'302' => array( 302, 'cueflag_mux_bad_response:502' ),
		);
	}

	#[DataProvider( 'failures' )]
	public function test_mux_failures_map_to_fixed_codes( int $status, string $code ): void {
		$this->write_access( 'yes' );
		$this->fail['GET /video/v1/assets/' . self::ASSET] = self::raw( $status, self::MUX_SAYS );
		foreach ( array( $this->list(), $this->add( self::file() ), $this->delete() ) as $r ) {
			$this->assertSame( $code, $this->code( $r ) );
			$this->assert_clean( $r );
		}
		$this->assertSame( array(), $this->sent( 'DELETE' ) );
	}

	public function test_mux_s_rate_limit_says_when_to_retry(): void {
		$this->write_access( 'yes' );
		$this->fail['GET /video/v1/assets/' . self::ASSET] = self::raw( 429, '', array( 'retry-after' => '7' ) );
		$r = $this->list();
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $r ) );
		$this->assertSame( (string) TrackRoutes::MUX_RETRY, $r->get_headers()['Retry-After'] ?? null );
		$this->assertSame( Client::message( 'rate_limited' ), $r->get_data()['message'] );
		$calls = count( $this->calls );
		$this->assertSame( 'cueflag_mux_rate_limited:503', $this->code( $this->delete() ), 'the hold answers without asking' );
		$this->assertCount( $calls, $this->calls );
	}

	public function test_a_rate_limited_add_file_is_reported_in_its_result(): void {
		$this->write_access( 'yes' );
		$this->fail['POST /video/v1/assets/' . self::ASSET . '/tracks'] = self::raw( 429, '', array( 'retry-after' => '30' ) );
		$r = $this->add( self::file(), self::file( 20, array( 'language' => 'de', 'name' => 'Deutsch' ) ) );
		$this->assertSame( 'ok', $this->code( $r ) );
		$this->assertSame( array( 'rate_limited', 'rate_limited' ), array_column( $r->get_data()['results'], 'code' ) );
		$this->assertSame( Client::message( 'rate_limited' ), $r->get_data()['results'][0]['message'] );
		$this->assertSame( (string) TrackRoutes::MUX_RETRY, $r->get_headers()['Retry-After'] ?? null, 'the panel is told when to try again' );
	}

	public function test_a_file_that_failed_because_mux_was_rate_limiting_says_when_to_retry(): void {
		$this->write_access( 'yes' );
		\Patchwork\redefine(
			array( Tracks::class, 'add' ),
			static fn() => array(
				'results' => array(
					array( 'attachment' => 20, 'ok' => false, 'code' => 'deleted_not_added', 'message' => Tracks::message( 'deleted_not_added' ), 'deleted' => array( 'Tx00gen' ), 'cause' => 'rate_limited' ),
				),
				'asset'   => self::ASSET,
			)
		);
		$r = $this->add( self::file() );
		$this->assertSame( 'rate_limited', $r->get_data()['results'][0]['cause'] );
		$this->assertSame( (string) TrackRoutes::MUX_RETRY, $r->get_headers()['Retry-After'] ?? null );
	}

	public function test_an_add_that_wasn_t_rate_limited_has_no_retry_after(): void {
		$this->write_access( 'yes' );
		$r = $this->add( self::file() );
		$this->assertSame( 'added', $r->get_data()['results'][0]['code'] );
		$this->assertArrayNotHasKey( 'Retry-After', $r->get_headers() );
		$this->fail['POST /video/v1/assets/' . self::ASSET . '/tracks'] = self::raw( 422, self::MUX_SAYS );
		$r = $this->add( self::file( 20, array( 'language' => 'de', 'name' => 'Deutsch' ) ) );
		$this->assertSame( 'rejected', $r->get_data()['results'][0]['code'] );
		$this->assertArrayNotHasKey( 'Retry-After', $r->get_headers() );
	}

	// ---- per-user limits ---------------------------------------------------------------------------

	/** @return array<string, array{0: string, 1: int}> */
	public static function limits(): array {
		return array(
			'lists'   => array( 'list', 120 ),
			'adds'    => array( 'add', 10 ),
			'deletes' => array( 'delete', 20 ),
		);
	}

	private function call( string $kind ): \WP_REST_Response {
		return match ( $kind ) {
			'list'   => $this->list(),
			'add'    => $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English' ) ) ), // a conflict: nothing sent
			'delete' => $this->delete( 'Tx00foreign' ), // not this video's: nothing deleted
		};
	}

	#[DataProvider( 'limits' )]
	public function test_each_kind_is_limited_per_user( string $kind, int $max ): void {
		$this->write_access( 'yes' );
		$this->assertSame( $max, constant( TrackRoutes::class . '::' . strtoupper( $kind . 's' ) ) );
		for ( $i = 0; $i < $max; $i++ ) {
			$this->assertNotSame( 'cueflag_mux_slow_down:429', $this->code( $this->call( $kind ) ), "$kind $i" );
		}
		$calls = count( $this->calls );
		$r     = $this->call( $kind );
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $r ) );
		$this->assertCount( $calls, $this->calls, 'over the limit asks Mux nothing' );
		$retry = (int) ( $r->get_headers()['Retry-After'] ?? 0 );
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( PickerRoutes::WINDOW, $retry );
		$this->assertSame( 'private, no-store', $r->get_headers()['Cache-Control'] ?? null );
		$this->assertSame( 'Too many captions requests. Try again in a few minutes.', $r->get_data()['message'] );
		// The other kinds have budgets of their own, and so does another user.
		foreach ( array_diff( array( 'list', 'add', 'delete' ), array( $kind ) ) as $other ) {
			$this->assertNotSame( 'cueflag_mux_slow_down:429', $this->code( $this->call( $other ) ), $other );
		}
		$this->as( 'editor', 6 );
		$this->assertNotSame( 'cueflag_mux_slow_down:429', $this->code( $this->call( $kind ) ) );
	}

	public function test_the_window_ends(): void {
		$this->write_access( 'yes' );
		for ( $i = 0; $i < TrackRoutes::DELETES; $i++ ) {
			$this->delete( 'Tx00foreign' );
		}
		$this->assertSame( 'cueflag_mux_slow_down:429', $this->code( $this->delete( 'Tx00foreign' ) ) );
		$this->transients['cueflag_mux__user_track_delete_5']['until'] = time() - 1; // as if the window had passed
		$this->assertSame( 'cueflag_mux_track_not_found:404', $this->code( $this->delete( 'Tx00foreign' ) ) );
	}

	public function test_the_limits_are_kept_in_cueflag_mux_transients_uninstall_removes(): void {
		$this->write_access( 'yes' );
		$this->list();
		$this->add( self::file() );
		$this->delete();
		$keys = array_values( array_filter( array_keys( $this->transients ), static fn( $k ) => str_contains( $k, '__user_' ) ) );
		$this->assertSame( array( 'cueflag_mux__user_tracks_5', 'cueflag_mux__user_track_add_5', 'cueflag_mux__user_track_delete_5' ), $keys );
	}

	public function test_refusals_before_the_limit_dont_spend_it(): void {
		$this->as( 'contributor' );
		for ( $i = 0; $i < TrackRoutes::ADDS + 2; $i++ ) {
			$this->add( self::file() );
		}
		$this->assertArrayNotHasKey( 'cueflag_mux__user_track_add_5', $this->transients );
		$this->as( 'editor' );
		$this->write_access( 'yes' );
		$this->assertSame( 'ok', $this->code( $this->add( self::file() ) ) );
		$this->assertSame( 1, $this->transients['cueflag_mux__user_track_add_5']['n'] );
	}

	public function test_every_rest_code_has_its_own_message_in_the_editor(): void {
		$status = ( new \ReflectionClass( TrackRoutes::class ) )->getConstant( 'STATUS' );
		$codes  = array_merge( array_column( $status, 0 ), array( 'cueflag_login', 'cueflag_mux_slow_down' ) );
		$js     = (string) file_get_contents( dirname( __DIR__, 2 ) . '/cueflag/blocks/player/helpers.js' );
		$this->assertNotEmpty( $codes );
		foreach ( $codes as $code ) {
			$this->assertMatchesRegularExpression( '/^\s*' . preg_quote( $code, '/' ) . ':\s/m', $js, $code . ' needs its own message in helpers.js requestMessage()' );
		}
	}
}
