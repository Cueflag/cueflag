<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use Cueflag\Mux\Signer;
use Cueflag\Mux\Uploads;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mux\Uploads (upload plan Task 3): a direct upload started, followed and cancelled, against a fake
 * Mux (Brain Monkey stands in for wp_remote_request()) and a fake transient store. No network: no
 * test calls api.mux.com, and the credentials and signing key are throwaways.
 */
final class UploadsTest extends TestCase {
	use ThrowawayKey;

	private const TOKEN      = 'cueflagtestid0001';
	private const SECRET     = 'fakeSecret+for/cueflag=tests0123456789';
	private const UPLOAD     = 'Up00abcDEF789';
	private const UPLOAD_URL = 'https://storage.googleapis.com/video-storage-gcp-us-east1-vop1-uploads/Up00abcDEF789?Expires=1765843200&Signature=s3cr3t%2Bsig';
	private const ASSET      = 'As00xyz789';
	private const PB         = 'Pb00signed123';
	private const PB2        = 'Pb00public456';
	private const USER       = 7;
	private const EDITOR     = array( 'edit_posts', 'upload_files', 'edit_post:10', 'edit_others_posts' );
	private const MUX_SAYS   = '{"error":{"type":"invalid_parameters","messages":["Mux says no: secret detail"]}}';
	private const GB         = 1073741824;

	/** @var array<string, array{value: mixed, ttl: int}> */
	private array $transients = array();
	/** @var list<array{0: string, 1: string, 2: ?array}> method, path, body */
	private array $calls = array();
	private array $caps = self::EDITOR;
	private int $user = self::USER;
	/** The fake Mux's upload, as GET /uploads/{id} answers it. */
	private array $upload = array();
	/** The fake Mux's asset: its status and playback IDs. */
	private string $asset_status = 'preparing';
	private array $playback_ids = array();
	/** @var array<string, int> "METHOD" or "METHOD path" => the HTTP status to fail with */
	private array $fail = array();
	private ?Credentials $credentials = null;
	private string $log = '';
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->transients   = array();
		$this->calls        = array();
		$this->caps         = self::EDITOR;
		$this->user         = self::USER;
		$this->fail         = array();
		$this->asset_status = 'preparing';
		$this->playback_ids = array( array( 'id' => self::PB, 'policy' => 'signed' ), array( 'id' => self::PB2, 'policy' => 'public' ) );
		$this->upload       = array(
			'id'          => self::UPLOAD,
			'url'         => self::UPLOAD_URL,
			'timeout'     => 21600,
			'status'      => 'waiting',
			'cors_origin' => 'https://site.test',
		);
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
		Functions\when( 'wp_remote_request' )->alias( fn( $url, $args = array() ) => $this->mux_answer( $url, $args ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		Credentials::reset();
		$this->credentials = new Credentials( self::TOKEN, self::SECRET );
		// One expectation, answering whatever credentials the test last chose.
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( fn() => $this->credentials );

		// Who's asking (UploadPolicy), and the site.
		Functions\when( 'current_user_can' )->alias( fn( $cap, ...$args ) => in_array( $args ? $cap . ':' . $args[0] : $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://admin.site.test/wp-admin/' . $path );
		Functions\when( 'get_option' )->justReturn( array() ); // Settings: the defaults
		// WordPress's wp_strip_all_tags(), as far as these tests go: tags out (a lone < stays).
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );

		$this->log     = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$this->was_log = (string) ini_set( 'error_log', $this->log );
		$this->write_access( 'yes' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		if ( is_file( $this->log ) ) {
			unlink( $this->log );
		}
		parent::tearDown();
	}

	private function mux_answer( string $url, array $args ): array|\WP_Error {
		$method = $args['method'] ?? 'GET';
		$this->assertStringStartsWith( 'https://api.mux.com/', $url );
		$path          = substr( $url, strlen( 'https://api.mux.com' ) );
		$body          = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$this->calls[] = array( $method, $path, $body );
		$fail          = $this->fail[ $method . ' ' . $path ] ?? $this->fail[ $method ] ?? null;
		if ( 0 === $fail ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		if ( null !== $fail ) {
			return self::raw( $fail, self::MUX_SAYS );
		}
		if ( 'POST' === $method && '/video/v1/uploads' === $path ) {
			return self::json( 201, array( 'data' => array( 'new_asset_settings' => $body['new_asset_settings'] ?? null ) + $this->upload ) );
		}
		if ( 'GET' === $method && '/video/v1/uploads/' . self::UPLOAD === $path ) {
			return self::json( 200, array( 'data' => $this->upload ) );
		}
		if ( 'PUT' === $method && '/video/v1/uploads/' . self::UPLOAD . '/cancel' === $path ) {
			return 'waiting' === $this->upload['status'] ? self::json( 200, array( 'data' => array( 'status' => 'cancelled' ) + $this->upload ) ) : self::raw( 403, '{"error":{"messages":["Cancellation no longer possible"]}}' );
		}
		if ( 'GET' === $method && '/video/v1/assets/' . self::ASSET === $path ) {
			return self::json(
				200,
				array(
					'data' => array(
						'id'           => self::ASSET,
						'status'       => $this->asset_status,
						'passthrough'  => 'cueflag:upload:7',
						'playback_ids' => $this->playback_ids,
						'tracks'       => array(),
					),
				)
			);
		}
		return self::raw( 404, '{"error":{"messages":["Not found"]}}' );
	}

	private static function json( int $status, array $data ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => (string) json_encode( $data ), 'headers' => array() );
	}

	private static function raw( int $status, string $body = '' ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => array() );
	}

	private static function env(): string {
		return substr( hash( 'sha256', 'cueflag-mux|' . self::TOKEN ), 0, 12 );
	}

	private function write_access( string $access ): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__write' ] = array( 'value' => $access, 'ttl' => 3600 );
	}

	private static function key( string $id = self::UPLOAD ): string {
		return 'cueflag_mux__upload_' . $id;
	}

	/** A request as the editor sends it: nothing optional on. */
	private static function request( array $over = array() ): array {
		return $over + array(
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

	/** The body sent to POST /uploads (the one request made after the write check). */
	private function sent_upload(): array {
		$posts = array_values( array_filter( $this->calls, static fn( $c ) => 'POST' === $c[0] && '/video/v1/uploads' === $c[1] ) );
		$this->assertCount( 1, $posts );
		return $posts[0][2];
	}

	/** An upload this user started, remembered as start() does. */
	private function remember( array $over = array(), string $id = self::UPLOAD ): void {
		$this->transients[ self::key( $id ) ] = array(
			'value' => $over + array(
				'post'    => 10,
				'id'      => $id,
				'user'    => self::USER,
				'created' => time() - 100,
				'until'   => time() - 100 + 28800,
			),
			'ttl'   => 28800,
		);
	}

	private function signer(): Signer {
		return new Signer( 'Kid0test', openssl_pkey_get_private( self::throwaway()[0] ) );
	}

	private function assert_refused( array|\WP_Error|true $r, string $code ): void {
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( $code, $r->get_error_code() );
		$this->assertSame( Uploads::message( $code ), $r->get_error_message() );
		$this->assertStringNotContainsString( 'Mux says', serialize( $r ) );
		$this->assertStringNotContainsString( 'storage.googleapis', serialize( $r ) );
	}

	/** No trace of the upload's URL anywhere but start()'s answer, and only fixed log lines. */
	private function assert_url_kept_nowhere(): void {
		$stored = serialize( $this->transients ) . (string) file_get_contents( $this->log );
		foreach ( array( self::UPLOAD_URL, 'storage.googleapis', 'Signature', 's3cr3t' ) as $never ) {
			$this->assertFalse( str_contains( $stored, $never ), 'kept ' . $never );
		}
		$this->assertSame( 1, preg_match( '/^(\[[^\]]+\] Cueflag: the Mux API answered [a-z_]+ \(HTTP \d+\)\.\n)*$/D', (string) file_get_contents( $this->log ) ) );
	}

	// start()

	public function test_start_asks_mux_for_an_upload_and_remembers_whose_it_is(): void {
		$r = Uploads::start( array( 'post' => 10 ), self::request() );
		$this->assertSame( array( 'id' => self::UPLOAD, 'url' => self::UPLOAD_URL, 'timeout' => 21600 ), $r );
		$this->assertSame( array( array( 'POST', '/video/v1/uploads' ) ), array_map( static fn( $c ) => array( $c[0], $c[1] ), $this->calls ) );
		$this->assertSame(
			array(
				'cors_origin'        => 'https://site.test',
				'timeout'            => 21600,
				'new_asset_settings' => array(
					'playback_policies' => array( 'public' ),
					'video_quality'     => 'basic',
					'meta'              => array( 'title' => 'Lesson 7' ),
					'passthrough'       => 'cueflag:upload:7',
				),
			),
			$this->sent_upload()
		);
		$row = $this->transients[ self::key() ];
		$this->assertSame( 21600 + 7200, $row['ttl'] );
		$this->assertSame( array( 'id', 'user', 'created', 'until', 'post' ), array_keys( $row['value'] ) );
		$this->assertSame( $row['value']['created'] + 21600 + 7200, $row['value']['until'] );
		$this->assertSame( 10, $row['value']['post'] );
		$this->assertSame( self::UPLOAD, $row['value']['id'] );
		$this->assertSame( self::USER, $row['value']['user'] );
		$this->assertEqualsWithDelta( time(), $row['value']['created'], 2 );
		$this->assert_url_kept_nowhere();
		$this->assertSame( '', (string) file_get_contents( $this->log ) );
	}

	public function test_the_row_lasts_mux_s_timeout_plus_two_hours(): void {
		$this->upload['timeout'] = 3600; // Mux's answer, not the one asked for
		Uploads::start( array( 'post' => 10 ), self::request() );
		$row = $this->transients[ self::key() ];
		$this->assertSame( 3600 + 7200, $row['ttl'] );
		$this->assertSame( $row['value']['created'] + 3600 + 7200, $row['value']['until'] );
	}

	public function test_an_upload_that_cant_be_remembered_is_cancelled_and_its_url_never_given(): void {
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				if ( str_starts_with( $k, 'cueflag_mux__upload_' ) ) {
					return false; // the options table refused the row
				}
				$this->transients[ $k ] = array( 'value' => $v, 'ttl' => $ttl );
				return true;
			}
		);
		$r = Uploads::start( array( 'post' => 10 ), self::request() );
		$this->assert_refused( $r, 'not_kept' );
		$this->assertSame( 'Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.', $r->get_error_message() );
		$this->assertSame(
			array( array( 'POST', '/video/v1/uploads' ), array( 'PUT', '/video/v1/uploads/' . self::UPLOAD . '/cancel' ) ),
			array_map( static fn( $c ) => array( $c[0], $c[1] ), $this->calls )
		);
		$this->assertArrayNotHasKey( self::key(), $this->transients );
		// Even when the cancel fails, the URL isn't handed out.
		$this->calls = array();
		$this->fail  = array( 'PUT' => 500 );
		$r           = Uploads::start( array( 'post' => 10 ), self::request() );
		$this->assert_refused( $r, 'not_kept' );
		$this->assertCount( 2, $this->calls );
		$this->assert_url_kept_nowhere();
	}

	public function test_the_local_checks_come_before_the_write_check(): void {
		$this->write_access( 'unknown' ); // the write check would ask Mux (a POST)
		$refusals = array(
			'bad_origin'     => array( 'origin' => 'https://evil.test' ),
			'too_large'      => array( 'size' => 10 * self::GB + 1 ),
			'no_signing_key' => array( 'policy' => 'signed' ),
			'too_long'       => array( 'title' => str_repeat( 'a', 513 ) ),
			'bad_upload'     => array( 'creator_id' => array( 'x' ) ),
		);
		foreach ( $refusals as $code => $over ) {
			$this->assertSame( $code, Uploads::start( array( 'post' => 10 ), self::request( $over ) )->get_error_code() );
		}
		$this->assertSame( array(), $this->calls, 'no probe for a request refused here' );
		// A read-only token is refused after them, before the upload is asked for.
		$this->write_access( 'no' );
		$this->assertSame( 'bad_origin', Uploads::start( array( 'post' => 10 ), self::request( $refusals['bad_origin'] ) )->get_error_code() );
		$this->assertSame( 'read_only', Uploads::start( array( 'post' => 10 ), self::request() )->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_max_bytes_is_the_setting_in_bytes(): void {
		$this->assertSame( 10 * self::GB, Uploads::max_bytes() ); // the default
		Functions\when( 'get_option' )->justReturn( array( 'upload_max_gb' => 25 ) );
		$this->assertSame( 25 * self::GB, Uploads::max_bytes() );
	}

	public function test_max_bytes_is_clamped_to_1_to_1000_gb_and_falls_back_to_10(): void {
		foreach ( array( 0 => 1, -3 => 1, 1 => 1, 1000 => 1000, 1001 => 1000, 5000 => 1000 ) as $gb => $expected ) {
			Functions\when( 'get_option' )->justReturn( array( 'upload_max_gb' => $gb ) );
			$this->assertSame( $expected * self::GB, Uploads::max_bytes(), "$gb GB" );
		}
		foreach ( array( 'abc', '', array( 5 ), null, true ) as $bad ) {
			Functions\when( 'get_option' )->justReturn( array( 'upload_max_gb' => $bad ) );
			$this->assertSame( 10 * self::GB, Uploads::max_bytes(), var_export( $bad, true ) );
		}
		// start() holds to it.
		Functions\when( 'get_option' )->justReturn( array( 'upload_max_gb' => 5000 ) );
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request( array( 'size' => 1000 * self::GB ) ) )['id'] );
		$this->assertSame( 'too_large', Uploads::start( array( 'post' => 10 ), self::request( array( 'size' => 1000 * self::GB + 1 ) ) )->get_error_code() );
	}

	public function test_start_in_a_lesson_remembers_the_lesson(): void {
		require_once __DIR__ . '/stubs/fluent-community.php';
		$course = new \FluentCommunity\Modules\Course\Model\Course( 7, created_by: 9 );
		\FluentCommunity\Modules\Course\Model\Course::$rows[7]        = $course;
		\FluentCommunity\Modules\Course\Model\CourseLesson::$rows[21] = new \FluentCommunity\Modules\Course\Model\CourseLesson( 21, 7, '', course: $course );
		\FluentCommunity\App\Services\Helper::$user                    = new \FluentCommunity\App\Models\User( self::USER, array( 'read' => true, 'course_creator' => true, 'course_admin' => true ) );
		try {
			$this->assertSame( self::UPLOAD, Uploads::start( array( 'lesson' => 21 ), self::request() )['id'] );
			$row = $this->transients[ self::key() ]['value'];
			$this->assertSame( 21, $row['lesson'] );
			$this->assertArrayNotHasKey( 'post', $row );
		} finally {
			\FluentCommunity\App\Services\Helper::reset();
			\FluentCommunity\Modules\Course\Model\Course::reset();
			\FluentCommunity\Modules\Course\Model\CourseLesson::reset();
		}
	}

	public function test_start_sends_every_option_the_editor_chose(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( $this->signer() );
		Uploads::start(
			array( 'post' => 10 ),
			self::request(
				array(
					'origin'      => 'https://admin.site.test',
					'title'       => "  Week 1:\n<b>Welcome</b>  ",
					'creator_id'  => 'author-7',
					'external_id' => 'course-3/lesson-12',
					'policy'      => 'signed',
					'quality'     => 'plus',
					'mp4'         => true,
					'captions'    => 'auto',
				)
			)
		);
		$this->assertSame(
			array(
				'cors_origin'        => 'https://admin.site.test',
				'timeout'            => 21600,
				'new_asset_settings' => array(
					'playback_policies' => array( 'signed' ),
					'video_quality'     => 'plus',
					'static_renditions' => array( array( 'resolution' => 'highest' ) ),
					'inputs'            => array( array( 'generated_subtitles' => array( array( 'language_code' => 'auto' ) ) ) ),
					'meta'              => array( 'title' => 'Week 1: Welcome', 'creator_id' => 'author-7', 'external_id' => 'course-3/lesson-12' ),
					'passthrough'       => 'cueflag:upload:7',
				),
			),
			$this->sent_upload()
		);
	}

	public function test_start_leaves_out_blank_and_missing_text_and_no_captions(): void {
		foreach ( array( array( 'title' => " \n " ), array( 'title' => null, 'captions' => null ) ) as $over ) {
			$this->calls = array();
			$request     = self::request( $over );
			if ( array_key_exists( 'title', $over ) && null === $over['title'] ) {
				unset( $request['title'], $request['creator_id'], $request['external_id'], $request['captions'] );
			}
			Uploads::start( array( 'post' => 10 ), $request );
			$sent = $this->sent_upload()['new_asset_settings'];
			$this->assertArrayNotHasKey( 'meta', $sent );
			$this->assertArrayNotHasKey( 'inputs', $sent );
		}
		// A language from Mux's list.
		$this->calls = array();
		Uploads::start( array( 'post' => 10 ), self::request( array( 'captions' => 'pt' ) ) );
		$this->assertSame( array( array( 'generated_subtitles' => array( array( 'language_code' => 'pt' ) ) ) ), $this->sent_upload()['new_asset_settings']['inputs'] );
	}

	/** @return array<string, array{0: array}> */
	public static function not_allowed(): array {
		return array(
			'no post'         => array( array() ),
			'post 0'          => array( array( 'post' => 0 ) ),
			'post as text'    => array( array( 'post' => '10' ) ),
			'post and lesson' => array( array( 'post' => 10, 'lesson' => 21 ) ),
			'another post'    => array( array( 'post' => 11 ) ),
			'a lesson, no FC' => array( array( 'lesson' => 21 ) ),
		);
	}

	#[DataProvider( 'not_allowed' )]
	public function test_start_runs_the_upload_policy_itself( array $where ): void {
		$this->write_access( 'unknown' ); // even the write check would ask Mux
		$this->assert_refused( Uploads::start( $where, self::request() ), 'not_allowed' );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'cueflag_mux_' . self::env() . '__write' ), array_keys( $this->transients ) );
	}

	public function test_start_refuses_someone_who_cant_upload_files_or_isnt_allowed_by_the_filter(): void {
		$this->caps = array( 'edit_posts', 'edit_post:10', 'edit_others_posts' );
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request() ), 'not_allowed' );
		$this->caps = array( 'edit_posts', 'upload_files', 'edit_post:10' ); // an author
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request() ), 'not_allowed' );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_read_only_token_is_refused_before_anything_is_sent(): void {
		$this->write_access( 'no' );
		$r = Uploads::start( array( 'post' => 10 ), self::request() );
		$this->assert_refused( $r, 'read_only' );
		$this->assertSame( Client::message( 'read_only' ), $r->get_error_message() );
		$this->assertSame( array(), $this->calls );
		$this->assertArrayNotHasKey( self::key(), $this->transients );
	}

	public function test_an_unknown_write_access_is_asked_once_and_an_unknown_answer_goes_on(): void {
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__write' ] );
		// The probe's made-up asset: Mux's 404 means the token may write.
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request() )['id'] );
		$this->assertSame( array( 'POST', 'POST' ), array_column( $this->calls, 0 ) );
		$this->assertStringEndsWith( '/tracks', $this->calls[0][1] );
		$this->assertSame( 'yes', $this->transients[ 'cueflag_mux_' . self::env() . '__write' ]['value'] );
		// The probe gets no answer: unknown, so on to Mux, which decides.
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__write' ] );
		$this->calls = array();
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) {
				if ( str_ends_with( $url, '/tracks' ) ) {
					$this->calls[] = array( 'POST', 'probe', null );
					return new \WP_Error( 'http_request_failed', 'cURL error 28' );
				}
				return $this->mux_answer( $url, $args );
			}
		);
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request() )['id'] );
		$this->assertSame( 'unknown', $this->transients[ 'cueflag_mux_' . self::env() . '__write' ]['value'] );
		$this->assertSame( array( 'probe', '/video/v1/uploads' ), array_column( $this->calls, 1 ) );
	}

	public function test_a_read_only_token_mux_refuses_is_read_only(): void {
		$this->write_access( 'unknown' );
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) {
				if ( str_ends_with( $url, '/tracks' ) ) {
					return new \WP_Error( 'http_request_failed', 'cURL error 28' );
				}
				return $this->mux_answer( $url, $args );
			}
		);
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__write' ] );
		$this->fail = array( 'POST /video/v1/uploads' => 403 );
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request() ), 'read_only' );
		$this->assertSame( 'no', Client::known_write_access() );
		$this->assertArrayNotHasKey( self::key(), $this->transients );
	}

	/** @return array<string, array{0: mixed, 1: ?string}> the origin asked, and the cors_origin sent (null: bad_origin) */
	public static function origins(): array {
		return array(
			'home'                 => array( 'https://site.test', 'https://site.test' ),
			'admin'                => array( 'https://admin.site.test', 'https://admin.site.test' ),
			'upper case'           => array( 'HTTPS://Site.TEST', 'https://site.test' ),
			'default port'         => array( 'https://site.test:443', 'https://site.test' ),
			'admin, default port'  => array( 'https://ADMIN.site.test:443', 'https://admin.site.test' ),
			'trailing slash'       => array( 'https://site.test/', null ),
			'a path'               => array( 'https://site.test/wp-admin', null ),
			'a query'              => array( 'https://site.test?x=1', null ),
			'a fragment'           => array( 'https://site.test#x', null ),
			'user'                 => array( 'https://me@site.test', null ),
			'http'                 => array( 'http://site.test', null ),
			'http on 443'          => array( 'http://site.test:443', null ),
			'another port'         => array( 'https://site.test:8443', null ),
			'port 0'               => array( 'https://site.test:0', null ),
			'another host'         => array( 'https://evil.test', null ),
			'a subdomain'          => array( 'https://www.site.test', null ),
			'a lookalike'          => array( 'https://site.test.evil.test', null ),
			'no scheme'            => array( 'site.test', null ),
			'space'                => array( ' https://site.test', null ),
			'newline'              => array( "https://site.test\n", null ),
			'opaque'               => array( 'null', null ),
			'empty'                => array( '', null ),
			'null'                 => array( null, null ),
			'array'                => array( array( 'https://site.test' ), null ),
			'wildcard'             => array( '*', null ),
			'javascript'           => array( 'javascript://site.test', null ),
			'trailing dot'         => array( 'https://site.test.', null ),
			'unicode idn'          => array( 'https://sité.test', null ),
			'punycode of another'  => array( 'https://xn--sit-bma.test', null ),
		);
	}

	#[DataProvider( 'origins' )]
	public function test_the_origin_must_be_the_site_s_own( mixed $origin, ?string $sent ): void {
		$r = Uploads::start( array( 'post' => 10 ), self::request( array( 'origin' => $origin ) ) );
		if ( null === $sent ) {
			$this->assert_refused( $r, 'bad_origin' );
			$this->assertSame( array(), $this->calls );
			$this->assertArrayNotHasKey( self::key(), $this->transients );
			return;
		}
		$this->assertSame( self::UPLOAD, $r['id'] );
		$this->assertSame( $sent, $this->sent_upload()['cors_origin'] );
	}

	public function test_an_origin_with_a_port_matches_a_site_on_that_port(): void {
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'http://Local.test:8080/blog' . $path );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'http://local.test/wp-admin/' . $path );
		foreach ( array( 'http://local.test:8080' => 'http://local.test:8080', 'http://local.test' => 'http://local.test', 'http://local.test:80' => 'http://local.test', 'https://local.test' => null, 'http://local.test:8081' => null, 'http://local.test:8080/blog' => null ) as $origin => $sent ) {
			$this->calls = array();
			$r           = Uploads::start( array( 'post' => 10 ), self::request( array( 'origin' => $origin ) ) );
			if ( null === $sent ) {
				$this->assert_refused( $r, 'bad_origin' );
				continue;
			}
			$this->assertSame( $sent, $this->sent_upload()['cors_origin'], $origin );
		}
		// An IPv6 site.
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://[::1]:8443' . $path );
		$this->calls = array();
		Uploads::start( array( 'post' => 10 ), self::request( array( 'origin' => 'https://[::1]:8443' ) ) );
		$this->assertSame( 'https://[::1]:8443', $this->sent_upload()['cors_origin'] );
		// Only as written: a non-canonical form of the same address isn't the browser's origin.
		foreach ( array( 'https://[0:0::1]:8443', 'https://[0000::1]:8443', 'https://[::0001]:8443' ) as $origin ) {
			$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request( array( 'origin' => $origin ) ) ), 'bad_origin' );
		}
	}

	public function test_the_size_must_be_within_the_largest_upload(): void {
		$limit = 10 * self::GB; // the default, until the setting exists (Task 5)
		foreach ( array( $limit, 1 ) as $size ) {
			$this->calls = array();
			$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request( array( 'size' => $size ) ) )['id'] );
		}
		unset( $this->transients[ self::key() ] );
		foreach ( array( $limit + 1, 0, -1, PHP_INT_MAX, '1000', 1.5, (float) $limit, null, true, array( 1 ) ) as $size ) {
			$this->calls = array();
			$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request( array( 'size' => $size ) ) ), 'too_large' );
			$this->assertSame( array(), $this->calls, var_export( $size, true ) );
		}
		$request = self::request();
		unset( $request['size'] );
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), $request ), 'too_large' );
		$this->assertArrayNotHasKey( self::key(), $this->transients );
	}

	public function test_signed_playback_needs_a_signing_key(): void {
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request( array( 'policy' => 'signed' ) ) ), 'no_signing_key' );
		$this->assertSame( array(), $this->calls );
		// Public needs none.
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request() )['id'] );
		// With one, signed goes.
		Signer::reset();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( $this->signer() );
		$this->calls = array();
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request( array( 'policy' => 'signed' ) ) )['id'] );
		$this->assertSame( array( 'signed' ), $this->sent_upload()['new_asset_settings']['playback_policies'] );
	}

	/** @return array<string, array{0: string, 1: int}> */
	public static function text_limits(): array {
		return array(
			'title'       => array( 'title', 512 ),
			'creator_id'  => array( 'creator_id', 128 ),
			'external_id' => array( 'external_id', 128 ),
		);
	}

	#[DataProvider( 'text_limits' )]
	public function test_text_over_mux_s_limit_is_refused_not_cut( string $field, int $max ): void {
		// At the limit, in code points (é is two bytes): sent whole.
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request( array( $field => str_repeat( 'é', $max ) ) ) )['id'] );
		$this->assertSame( str_repeat( 'é', $max ), $this->sent_upload()['new_asset_settings']['meta'][ $field ] );
		// Counted after cleaning: tags and folded whitespace don't count.
		$this->calls = array();
		$this->assertSame( self::UPLOAD, Uploads::start( array( 'post' => 10 ), self::request( array( $field => '<b>' . str_repeat( 'a', $max ) . "</b>\n" ) ) )['id'] );
		$this->assertSame( str_repeat( 'a', $max ), $this->sent_upload()['new_asset_settings']['meta'][ $field ] );
		// One over: refused, with the field's name.
		$this->calls = array();
		unset( $this->transients[ self::key() ] );
		$r = Uploads::start( array( 'post' => 10 ), self::request( array( $field => str_repeat( 'é', $max + 1 ) ) ) );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'too_long', $r->get_error_code() );
		$this->assertSame( Uploads::message( 'too_long' ), $r->get_error_message() );
		$this->assertSame( array( 'field' => $field ), $r->get_error_data() );
		$this->assertSame( array(), $this->calls );
		$this->assertArrayNotHasKey( self::key(), $this->transients );
	}

	public function test_text_is_plain_text_a_lone_less_than_stays(): void {
		Uploads::start( array( 'post' => 10 ), self::request( array( 'title' => "  a < b &amp; c > d\n\t e  ", 'creator_id' => '<i>x</i>  y' ) ) );
		$meta = $this->sent_upload()['new_asset_settings']['meta'];
		$this->assertSame( 'a < b &amp; c > d e', $meta['title'] );
		$this->assertSame( 'x y', $meta['creator_id'] );
		// A blank field is left out.
		$this->calls = array();
		Uploads::start( array( 'post' => 10 ), self::request( array( 'title' => 'a < b', 'external_id' => " \n " ) ) );
		$meta = $this->sent_upload()['new_asset_settings']['meta'];
		$this->assertSame( 'a < b', $meta['title'] );
		$this->assertArrayNotHasKey( 'external_id', $meta );
	}

	public function test_text_that_isnt_text_is_bad_upload(): void {
		foreach ( array( 'title', 'creator_id', 'external_id' ) as $field ) {
			foreach ( array( array( 'x' ), 12, true ) as $value ) {
				$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request( array( $field => $value ) ) ), 'bad_upload' );
			}
		}
		$this->assertSame( array(), $this->calls );
	}

	public function test_options_client_cant_send_are_bad_upload_without_asking_mux(): void {
		foreach ( array( array( 'policy' => 'drm' ), array( 'policy' => null ), array( 'quality' => 'premium' ), array( 'mp4' => 'yes' ), array( 'captions' => 'xx' ), array( 'captions' => 'en-US' ) ) as $over ) {
			$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request( $over ) ), 'bad_upload' );
		}
		$this->assertSame( array(), $this->calls );
		$this->assertArrayNotHasKey( self::key(), $this->transients );
	}

	public function test_a_failed_create_is_client_s_code_and_nothing_is_remembered(): void {
		foreach ( array( 422 => 'rejected', 401 => 'unauthorized', 429 => 'rate_limited', 500 => 'unavailable', 404 => 'bad_response', 0 => 'unavailable' ) as $status => $code ) {
			Client::reset();
			unset( $this->transients[ 'cueflag_mux_' . self::env() . '__hold_post' ] );
			$this->fail = array( 'POST /video/v1/uploads' => $status );
			$r          = Uploads::start( array( 'post' => 10 ), self::request() );
			$this->assert_refused( $r, $code );
			$this->assertSame( Client::message( $code ), $r->get_error_message() );
			$this->assertArrayNotHasKey( self::key(), $this->transients );
		}
		$this->assert_url_kept_nowhere();
	}

	public function test_an_unconfigured_api_is_not_configured(): void {
		Credentials::reset();
		$this->credentials = null;
		$this->assert_refused( Uploads::start( array( 'post' => 10 ), self::request() ), 'not_configured' );
		$this->assertSame( array(), $this->calls );
	}

	// status()

	/** @return array<string, array{0: array, 1: array}> Mux's upload, and the answer */
	public static function upload_states(): array {
		return array(
			'waiting'              => array( array( 'status' => 'waiting' ), array( 'status' => 'waiting' ) ),
			'cancelled'            => array( array( 'status' => 'cancelled' ), array( 'status' => 'cancelled' ) ),
			'timed_out'            => array( array( 'status' => 'timed_out' ), array( 'status' => 'timed_out' ) ),
			'errored'              => array( array( 'status' => 'errored', 'error' => array( 'type' => 'invalid_input', 'message' => 'Mux says no: secret detail' ) ), array( 'status' => 'errored', 'error_type' => 'invalid_input' ) ),
			'errored without type' => array( array( 'status' => 'errored' ), array( 'status' => 'errored', 'error_type' => null ) ),
			'waiting, odd keys'    => array( array( 'status' => 'waiting', 'asset_id' => self::ASSET, 'error' => array( 'type' => 'x' ) ), array( 'status' => 'waiting' ) ),
		);
	}

	#[DataProvider( 'upload_states' )]
	public function test_status_answers_the_upload_s_state_from_an_allow_list( array $upload, array $expected ): void {
		$this->remember();
		$this->upload = $upload + $this->upload;
		$this->assertSame( $expected, Uploads::status( self::UPLOAD ) );
		$this->assertSame( array( array( 'GET', '/video/v1/uploads/' . self::UPLOAD ) ), array_map( static fn( $c ) => array( $c[0], $c[1] ), $this->calls ) );
		$this->assert_url_kept_nowhere();
	}

	public function test_status_follows_the_asset_and_answers_its_first_public_or_signed_playback_id(): void {
		$this->remember();
		$this->upload = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$this->playback_ids = array( array( 'id' => 'Pb00drm', 'policy' => 'drm' ), array( 'id' => self::PB2, 'policy' => 'public' ), array( 'id' => self::PB, 'policy' => 'signed' ) );
		$this->assertSame(
			array( 'status' => 'asset_created', 'asset_status' => 'preparing', 'playback_id' => self::PB2, 'policy' => 'public' ),
			Uploads::status( self::UPLOAD )
		);
		$this->assertSame( array( '/video/v1/uploads/' . self::UPLOAD, '/video/v1/assets/' . self::ASSET ), array_column( $this->calls, 1 ) );
		// Read afresh each time, past Client's 20 s hold.
		Uploads::status( self::UPLOAD );
		$this->assertCount( 4, $this->calls );
		// Errored.
		$this->asset_status = 'errored';
		$this->assertSame( 'errored', Uploads::status( self::UPLOAD )['asset_status'] );
		// No playback ID it can play.
		$this->playback_ids = array( array( 'id' => 'Pb00drm', 'policy' => 'drm' ) );
		$this->assertSame(
			array( 'status' => 'asset_created', 'asset_status' => 'errored', 'playback_id' => null, 'policy' => null ),
			Uploads::status( self::UPLOAD )
		);
		// The asset deleted at Mux: bad_response, not the upload's not_found.
		$this->fail = array( 'GET /video/v1/assets/' . self::ASSET => 404 );
		$r          = Uploads::status( self::UPLOAD );
		$this->assert_refused( $r, 'bad_response' );
		$this->assertSame( Client::message( 'bad_response' ), $r->get_error_message() );
		$this->fail = array();
		// A status Mux doesn't list.
		$this->asset_status = 'deleted';
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'bad_response' );
		$this->assert_url_kept_nowhere();
	}

	public function test_the_first_ready_drops_the_cached_lookups_once(): void {
		$this->remember();
		$this->upload = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$lookups      = array();
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			$key       = 'cueflag_mux_' . self::env() . '_' . $pb;
			$lookups[] = $key;
			foreach ( array( '', '_good', '_q' ) as $suffix ) {
				$this->transients[ $key . $suffix ] = array( 'value' => array( 'id' => $pb, 'data' => array( 'status' => 'preparing' ) ), 'ttl' => 43200 );
			}
		}
		$others = $this->transients;
		// Preparing: nothing dropped.
		Uploads::status( self::UPLOAD );
		foreach ( $lookups as $key ) {
			$this->assertArrayHasKey( $key, $this->transients );
		}
		$this->assertArrayNotHasKey( 'forgot', $this->transients[ self::key() ]['value'] );
		// Ready: every playback ID's lookup dropped, and the flag kept for the rest of the row's life.
		$this->asset_status = 'ready';
		$this->assertSame(
			array( 'status' => 'asset_created', 'asset_status' => 'ready', 'playback_id' => self::PB, 'policy' => 'signed' ),
			Uploads::status( self::UPLOAD )
		);
		foreach ( $lookups as $key ) {
			foreach ( array( '', '_good', '_q' ) as $suffix ) {
				$this->assertArrayNotHasKey( $key . $suffix, $this->transients );
			}
		}
		$row = $this->transients[ self::key() ];
		$this->assertTrue( $row['value']['forgot'] );
		$this->assertSame( self::USER, $row['value']['user'] );
		$this->assertSame( 10, $row['value']['post'] );
		$this->assertEqualsWithDelta( 28800 - 100, $row['ttl'], 2 );
		// Ready again: a lookup cached since then stays.
		$this->transients[ $lookups[0] ] = $others[ $lookups[0] ];
		Uploads::status( self::UPLOAD );
		$this->assertArrayHasKey( $lookups[0], $this->transients );
		$this->assert_url_kept_nowhere();
	}

	public function test_the_forgot_re_save_keeps_the_row_s_own_until(): void {
		// A row from an upload Mux gave a timeout of 3600: it lasts 3600 + 7200, not KEEP.
		$created = time() - 100;
		$until   = $created + 3600 + 7200;
		$this->remember( array( 'created' => $created, 'until' => $until ) );
		$this->upload       = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$this->asset_status = 'ready';
		Uploads::status( self::UPLOAD );
		$row = $this->transients[ self::key() ];
		$this->assertTrue( $row['value']['forgot'] );
		$this->assertSame( $until, $row['value']['until'] );
		$this->assertSame( $created, $row['value']['created'] );
		$this->assertEqualsWithDelta( 3600 + 7200 - 100, $row['ttl'], 2 );
		$this->assertNotEqualsWithDelta( Uploads::KEEP - 100, $row['ttl'], 2 );
	}

	public function test_status_answers_only_the_user_who_started_it(): void {
		// Another user's.
		$this->remember( array( 'user' => 8 ) );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
		// One Cueflag didn't start, or has forgotten.
		unset( $this->transients[ self::key() ] );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
		// A row another ID wrote (option names compare without case).
		$this->remember( array( 'id' => 'UP00ABCDEF789' ) );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
		// A row that can't be read.
		foreach ( array( 'x', array( 'id' => self::UPLOAD, 'user' => '7', 'created' => 1 ), array( 'id' => self::UPLOAD, 'user' => self::USER ) ) as $row ) {
			$this->transients[ self::key() ] = array( 'value' => $row, 'ttl' => 1 );
			$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
		}
		// A visitor, even for a row saying user 0.
		$this->user = 0;
		$this->remember( array( 'user' => 0 ) );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
		// An ID that can't be one.
		$this->user = self::USER;
		foreach ( array( '', 'a/b', '../x', str_repeat( 'a', 129 ) ) as $bad ) {
			$this->assert_refused( Uploads::status( $bad ), 'not_found' );
		}
		$this->assertSame( array(), $this->calls );
		// The same message as an upload Mux doesn't have: nothing tells them apart.
		$this->remember();
		$this->fail = array( 'GET' => 404 );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'not_found' );
	}

	public function test_status_failures_are_client_s_codes(): void {
		$this->remember();
		foreach ( array( 429 => 'rate_limited', 500 => 'unavailable', 401 => 'unauthorized', 403 => 'forbidden' ) as $status => $code ) {
			Client::reset();
			unset( $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] );
			$this->fail = array( 'GET' => $status );
			$this->assert_refused( Uploads::status( self::UPLOAD ), $code );
		}
		// The asset's read failing.
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] );
		$this->upload = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$this->fail   = array( 'GET /video/v1/assets/' . self::ASSET => 500 );
		$this->assert_refused( Uploads::status( self::UPLOAD ), 'unavailable' );
		$this->assert_url_kept_nowhere();
	}

	// cancel()

	public function test_cancel_cancels_the_user_s_own_upload(): void {
		$this->remember();
		$this->assertTrue( Uploads::cancel( self::UPLOAD ) );
		$this->assertSame( array( array( 'PUT', '/video/v1/uploads/' . self::UPLOAD . '/cancel' ) ), array_map( static fn( $c ) => array( $c[0], $c[1] ), $this->calls ) );
		$this->assertArrayHasKey( self::key(), $this->transients, 'still followed: status() answers cancelled' );
		// Mux no longer has it: done.
		$this->fail = array( 'PUT' => 404 );
		$this->assertTrue( Uploads::cancel( self::UPLOAD ) );
	}

	public function test_cancel_too_late_comes_back_as_it_is(): void {
		$this->remember();
		$this->upload = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$r            = Uploads::cancel( self::UPLOAD );
		$this->assert_refused( $r, 'too_late' );
		$this->assertSame( Client::message( 'too_late' ), $r->get_error_message() );
		$this->assertSame( 'yes', Client::known_write_access(), 'nothing learned about the token' );
		$this->assertSame( '', (string) file_get_contents( $this->log ) );
	}

	public function test_cancel_answers_only_the_user_who_started_it(): void {
		$this->remember( array( 'user' => 8 ) );
		$this->assert_refused( Uploads::cancel( self::UPLOAD ), 'not_found' );
		unset( $this->transients[ self::key() ] );
		$this->assert_refused( Uploads::cancel( self::UPLOAD ), 'not_found' );
		$this->assert_refused( Uploads::cancel( 'a/b' ), 'not_found' );
		$this->assertSame( array(), $this->calls );
		// Its other failures are Client's codes.
		$this->remember();
		$this->fail = array( 'PUT' => 500 );
		$this->assert_refused( Uploads::cancel( self::UPLOAD ), 'unavailable' );
	}

	// Together

	public function test_the_url_is_answered_by_start_only(): void {
		$started = Uploads::start( array( 'post' => 10 ), self::request() );
		$this->assertSame( self::UPLOAD_URL, $started['url'] );
		$answers = array( Uploads::status( self::UPLOAD ) );
		$this->upload = array( 'status' => 'asset_created', 'asset_id' => self::ASSET ) + $this->upload;
		$answers[]    = Uploads::status( self::UPLOAD );
		$answers[]    = Uploads::cancel( self::UPLOAD );
		$this->assertStringNotContainsString( 'storage.googleapis', serialize( $answers ) );
		$this->assertStringNotContainsString( 'Mux says', serialize( $answers ) );
		$this->assert_url_kept_nowhere();
	}

	public function test_each_code_has_a_fixed_message(): void {
		foreach ( Uploads::ERRORS as $code ) {
			$this->assertNotSame( Client::message( 'bad_response' ), Uploads::message( $code ), $code );
			$this->assertNotContains( $code, Client::ERRORS, 'Uploads\' own' );
		}
		$this->assertNotSame( Client::message( 'not_found' ), Uploads::message( 'not_found' ), 'an upload, not a video' );
		foreach ( array( 'read_only', 'too_late', 'bad_upload', 'rate_limited' ) as $code ) {
			$this->assertSame( Client::message( $code ), Uploads::message( $code ) );
		}
	}
}
