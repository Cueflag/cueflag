<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Fetch;
use Cueflag\Mux\Client;
use Cueflag\Mux\Credentials;
use Cueflag\Mux\TrackPolicy;
use Cueflag\Mux\Tracks;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mux\Tracks (captions plan Task 3): a video's caption tracks listed, added and deleted, against a
 * fake Mux that keeps an asset's tracks (Brain Monkey stands in for wp_remote_request()), a fake
 * transient store, and real captions files in a temporary uploads folder (as in TrackPolicyTest).
 * No network: no test calls api.mux.com.
 */
final class TracksTest extends TestCase {
	private const TOKEN  = 'cueflagtestid0001';
	private const SECRET = 'fakeSecret+for/cueflag=tests0123456789';
	private const PB     = 'Pb00abcDEF123';
	private const PB2    = 'Pb00public456';
	private const ASSET  = 'As00xyz789';
	private const OTHER  = 'As00other';
	private const POST   = 10;
	private const VTT    = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nHello\n";
	private const SRT    = "1\n00:00:01,000 --> 00:00:02,500\nHola\n";
	private const EDITOR = array( 'edit_posts', 'upload_files', 'edit_post:10', 'edit_others_posts' );
	/** What Mux says when it refuses: never in an answer or the log. */
	private const MUX_SAYS = '{"error":{"type":"invalid_parameters","messages":["Mux says no: secret detail"]}}';

	/** @var array<string, array{value: mixed, ttl: int}> */
	private array $transients = array();
	/** @var list<array{0: string, 1: string, 2: ?array}> method, path, body */
	private array $calls = array();
	/** @var array<string, list<array>> the fake Mux's raw tracks, by asset */
	private array $mux = array();
	private string $asset_status = 'ready';
	private bool $live = false;
	/** @var array<string, int> "METHOD" or "METHOD path" => the HTTP status to fail with */
	private array $fail = array();
	private int $next = 0;
	private array $caps = self::EDITOR;
	/** @var array<int, array{file: string, mime: string}> the attachments */
	private array $attachments = array();
	private string $root;
	private string $uploads;
	private string $log = '';
	private string $was_log = '';
	/** The options table, as far as the lock's statements go. */
	private object $db;
	/** The clock Tracks reads (Tracks::$clock), and how far each request to Mux moves it. */
	private float $now = 1000.0;
	private float $tick = 0.0;
	/** @var list<array{0: int, 1: string, 2: array}> the fake cron: timestamp, hook, args */
	private array $cron = array();
	/** @var array<string, int> how often each transient was written */
	private array $writes = array();
	/** @var list<array{0: string, 1: string}> the object cache's local copies dropped (key, group) */
	private array $dropped = array();
	/** The request's own copies of transients, as WordPress keeps option rows it has read: on when true. */
	private bool $local_cache = false;
	/** @var array<string, mixed> those copies */
	private array $local = array();
	/** @var array|false the "doesn't exist" notes of the options cache */
	private array|false $notoptions = false;
	/** @var list<array{0: string, 1: mixed, 2: string}> what was set in the object cache */
	private array $cache_set = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		$this->calls      = array();
		$this->fail       = array();
		$this->next       = 0;
		$this->caps       = self::EDITOR;
		$this->live       = false;
		$this->mux        = array(
			self::ASSET => self::base_tracks(),
			self::OTHER => array( self::text( 'Tx00foreign', 'en', 'English', array( 'text_source' => 'uploaded' ) ) ),
		);
		$this->asset_status = 'ready';

		// The transient store.
		$this->local_cache = false;
		$this->local       = array();
		$this->notoptions  = false;
		$this->cache_set   = array();
		Functions\when( 'get_transient' )->alias(
			function ( $k ) {
				if ( $this->local_cache && array_key_exists( $k, $this->local ) ) {
					return $this->local[ $k ];
				}
				$v = array_key_exists( $k, $this->transients ) ? $this->transients[ $k ]['value'] : false;
				if ( $this->local_cache ) {
					$this->local[ $k ] = $v;
				}
				return $v;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$this->transients[ $k ] = array( 'value' => $v, 'ttl' => $ttl );
				$this->local[ $k ]      = $v;
				$this->writes[ $k ]     = ( $this->writes[ $k ] ?? 0 ) + 1;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ], $this->local[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		// The fake cron.
		$this->cron    = array();
		$this->writes  = array();
		$this->dropped = array();
		Functions\when( 'wp_next_scheduled' )->alias(
			function ( $hook, $args = array() ) {
				foreach ( $this->cron as $event ) {
					if ( $hook === $event[1] && $args === $event[2] ) {
						return $event[0];
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args = array() ) {
				$this->cron[] = array( $ts, $hook, $args );
				return true;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( $hook, $args = array() ) {
				$before     = count( $this->cron );
				$this->cron = array_values( array_filter( $this->cron, static fn( $e ) => ! ( $hook === $e[1] && $args === $e[2] ) ) );
				return $before - count( $this->cron );
			}
		);
		// The local copies of options the pending row is read past (Tracks::check()).
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group = '' ) {
				$this->dropped[] = array( $key, $group );
				if ( 'options' === $group && str_starts_with( $key, '_transient_' ) && ! str_starts_with( $key, '_transient_timeout_' ) ) {
					unset( $this->local[ substr( $key, 11 ) ] );
				}
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => 'notoptions' === $key && 'options' === $group ? $this->notoptions : false );
		Functions\when( 'wp_cache_set' )->alias(
			function ( $key, $value, $group = '' ) {
				$this->cache_set[] = array( $key, $value, $group );
				return true;
			}
		);
		// Captions::flush()'s keys.
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );

		// The fake Mux.
		Functions\when( 'wp_remote_request' )->alias( fn( $url, $args = array() ) => $this->mux_answer( $url, $args ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => is_array( $r ) ? ( $r['headers'][ strtolower( $h ) ] ?? '' ) : '' );
		Credentials::reset();
		$credentials = new Credentials( self::TOKEN, self::SECRET );
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( static fn() => $credentials );

		// The captions files, as in TrackPolicyTest.
		$this->root    = sys_get_temp_dir() . '/cueflag-tracks3-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		$this->uploads = $this->root . '/uploads';
		mkdir( $this->uploads . '/2026/12', 0777, true );
		$this->attachments = array();
		$this->put( 20, 'lesson.en.vtt', self::VTT, 'text/vtt' );
		$this->put( 21, 'lesson_es.srt', self::SRT, 'text/plain' );
		$this->put( 22, 'lesson.fr.vtt', self::VTT . "\n00:00:03.000 --> 00:00:04.000\nBonjour\n", 'text/vtt' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => $this->uploads, 'baseurl' => 'https://site.example.com/wp-content/uploads' ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_post_type' )->alias( fn( $id ) => isset( $this->attachments[ $id ] ) ? 'attachment' : 'page' );
		Functions\when( 'get_post_mime_type' )->alias( fn( $id ) => $this->attachments[ $id ]['mime'] ?? false );
		Functions\when( 'get_attached_file' )->alias( fn( $id ) => $this->attachments[ $id ]['file'] ?? false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'is_post_status_viewable' )->alias( static fn( $status ) => 'publish' === $status );
		Functions\when( 'user_can' )->alias( fn( $user, $cap, $id ) => 5 === $user && 'read_post' === $cap && isset( $this->attachments[ $id ] ) );
		Functions\when( 'wp_get_attachment_url' )->alias( fn( $id ) => isset( $this->attachments[ $id ] ) ? 'https://site.example.com/wp-content/uploads/2026/12/' . basename( $this->attachments[ $id ]['file'] ) : false );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Fetch::$resolver = static fn( string $host ) => array( '93.184.215.14' );
		Functions\when( 'wp_basename' )->alias( static fn( $path ) => basename( $path ) );
		Functions\when( 'current_user_can' )->alias( fn( $cap, ...$args ) => in_array( $args ? $cap . ':' . $args[0] : $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$this->log     = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$this->was_log = (string) ini_set( 'error_log', $this->log );

		$this->now       = 1000.0;
		$this->tick      = 0.0;
		Tracks::$clock   = fn() => $this->now;
		$this->db        = self::fake_options();
		$GLOBALS['wpdb'] = $this->db;
	}

	/** Just enough of $wpdb for the lock: INSERT IGNORE, a SELECT of one value, and a compare-and-delete. */
	private static function fake_options(): object {
		return new class() {
			public string $options = 'wp_options';
			/** @var array<string, string> option_name => option_value */
			public array $rows = array();
			/** @var null|callable(): void runs before an insert (a racing request) */
			public $before_insert = null;

			public function prepare( string $query, ...$args ): string {
				$i = 0;
				return (string) preg_replace_callback( '/%s/', static function () use ( $args, &$i ) {
					return "'" . addslashes( (string) $args[ $i++ ] ) . "'";
				}, $query );
			}

			public function query( string $q ): int {
				if ( preg_match( "/^INSERT IGNORE INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '([^']*)', 'off'\\)$/D", $q, $m ) ) {
					if ( $this->before_insert ) {
						( $this->before_insert )();
					}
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

	private static function lock_key(): string {
		return 'cueflag_mux_lock_' . substr( md5( self::ASSET ), 0, 24 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		ini_set( 'error_log', $this->was_log );
		if ( is_file( $this->log ) ) {
			unlink( $this->log );
		}
		$this->remove( $this->root );
		parent::tearDown();
	}

	private function remove( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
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

	/** The asset's tracks as Mux lists them: a video track, and four text tracks of four kinds. */
	private static function base_tracks(): array {
		return array(
			array( 'id' => 'Vi00video', 'type' => 'video', 'max_width' => 1920, 'status' => 'ready' ),
			self::text( 'Tx00gen', 'en', 'English (generated)', array( 'text_source' => 'generated_vod', 'closed_captions' => true ) ),
			self::text( 'Tx00es', 'es', "Espa\u{00F1}ol", array( 'passthrough' => 'cueflag:21:0123456789ab' ) ),
			self::text( 'Tx00fr', 'fr', 'French', array( 'passthrough' => 'their note: client 42', 'status' => 'errored', 'error' => array( 'type' => 'download_failed', 'messages' => array( 'https://private.test/secret.vtt could not be downloaded.' ) ) ) ),
			self::text( 'Tx00de', 'de', 'Deutsch', array( 'text_source' => 'embedded', 'status' => 'preparing' ) ),
		);
	}

	private static function json( int $status, array $data ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => (string) json_encode( $data ), 'headers' => array() );
	}

	private static function raw( int $status, string $body = '' ): array {
		return array( 'response' => array( 'code' => $status ), 'body' => $body, 'headers' => array() );
	}

	/** The fake Mux: a playback ID, an asset and its tracks, adding and deleting. */
	private function mux_answer( string $url, array $args ): array|\WP_Error {
		$method = $args['method'] ?? 'GET';
		$this->assertStringStartsWith( 'https://api.mux.com/', $url );
		$path          = substr( $url, strlen( 'https://api.mux.com' ) );
		$body          = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$this->calls[] = array( $method, $path, $body );
		$this->now    += $this->tick;
		$fail          = $this->fail[ $method . ' ' . $path ] ?? $this->fail[ $method ] ?? null;
		if ( 0 === $fail ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ); // sent, no answer
		}
		if ( null !== $fail ) {
			return self::raw( $fail, self::MUX_SAYS );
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
						'status'       => $this->asset_status,
						'duration'     => 120.5,
						'passthrough'  => 'private note',
						'playback_ids' => array( array( 'id' => self::PB, 'policy' => 'signed' ), array( 'id' => self::PB2, 'policy' => 'public' ) ),
						'tracks'       => $this->mux[ $m[1] ],
					),
				)
			);
		}
		if ( 'POST' === $method && preg_match( '#^/video/v1/assets/(\w+)/tracks$#D', $path, $m ) && isset( $this->mux[ $m[1] ] ) ) {
			$id                   = 'Tx00new' . ( ++$this->next );
			$this->mux[ $m[1] ][] = array( 'id' => $id, 'type' => 'text', 'text_source' => 'uploaded', 'status' => 'preparing' ) + array_intersect_key( $body, array_flip( array( 'text_type', 'language_code', 'name', 'closed_captions', 'passthrough' ) ) );
			return self::json( 201, array( 'data' => array( 'id' => $id, 'type' => 'text', 'status' => 'preparing', 'passthrough' => $body['passthrough'] ?? '' ) ) );
		}
		if ( 'DELETE' === $method && preg_match( '#^/video/v1/assets/(\w+)/tracks/(\w+)$#D', $path, $m ) && isset( $this->mux[ $m[1] ] ) ) {
			$this->mux[ $m[1] ] = array_values( array_filter( $this->mux[ $m[1] ], static fn( $t ) => $t['id'] !== $m[2] ) );
			return self::raw( 204 );
		}
		return self::raw( 404, '{"error":{"messages":["Not found"]}}' );
	}

	private static function env(): string {
		return substr( hash( 'sha256', 'cueflag-mux|' . self::TOKEN ), 0, 12 );
	}

	private function write_access( string $access ): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__write' ] = array( 'value' => $access, 'ttl' => 3600 );
	}

	/** The requests of one method made so far (paths). */
	private function sent( string $method ): array {
		return array_values( array_map( static fn( $c ) => $c[1], array_filter( $this->calls, static fn( $c ) => $method === $c[0] ) ) );
	}

	private function deletes(): array {
		return $this->sent( 'DELETE' );
	}

	private function posts(): array {
		return $this->sent( 'POST' );
	}

	private function ids( string $asset = self::ASSET ): array {
		return array_column( array_filter( $this->mux[ $asset ], static fn( $t ) => 'text' === $t['type'] ), 'id' );
	}

	private function pending_key( string $asset = self::ASSET ): string {
		return 'cueflag_mux_' . self::env() . '__checks_' . substr( md5( $asset ), 0, 24 );
	}

	/** The captions cache generations flush() advanced, by playback ID. */
	private function flushed(): array {
		$out = array();
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			if ( isset( $this->transients[ 'cueflag_cg_' . substr( md5( 'mux:' . $pb ), 0, 24 ) ] ) ) {
				$out[] = $pb;
			}
		}
		return $out;
	}

	private static function file( int $attachment = 20, array $over = array() ): array {
		return $over + array(
			'attachment' => $attachment,
			'language'   => 'it',
			'name'       => 'Italiano',
			'sdh'        => false,
			'replace'    => array(),
			'keep_both'  => false,
		);
	}

	private function add( array ...$files ): array|\WP_Error {
		return Tracks::add( self::POST, self::PB, $files );
	}

	/** Nothing Mux said, nor any file's text, reaches an answer or the log. */
	private function assert_clean( mixed $answer ): void {
		$text = serialize( $answer ) . (string) file_get_contents( $this->log );
		foreach ( array( 'Mux says', 'secret detail', 'invalid_parameters', 'their note', 'client 42', 'private note', 'Hello', 'Hola' ) as $never ) {
			$this->assertFalse( str_contains( $text, $never ), 'holds ' . $never );
		}
	}

	// list()

	/** Sent under the plugin's old name, before 0.11.0: still its own, not somebody else's. A name that only starts the same isn't. */
	public function test_a_track_sent_under_the_old_name_is_still_our_own(): void {
		$this->mux[ self::ASSET ] = array(
			self::text( 'Tx00old', 'es', 'Spanish', array( 'passthrough' => 'cuemark:21:0123456789ab' ) ),
			self::text( 'Tx00near', 'fr', 'French', array( 'passthrough' => 'cuemarks:21:0123456789ab' ) ),
		);
		$tracks = Tracks::list( self::PB )['tracks'];
		$this->assertSame( array( 'cueflag', 'other' ), array_column( $tracks, 'origin' ) );
		$this->assertSame( 'cuemark:21:0123456789ab', $tracks[0]['passthrough'] );
	}

	public function test_list_answers_the_text_tracks_with_their_origin_and_whether_one_can_be_added(): void {
		$this->write_access( 'yes' );
		$list = Tracks::list( self::PB );
		$this->assertSame(
			array(
				'tracks'  => array(
					array( 'id' => 'Tx00gen', 'name' => 'English (generated)', 'language_code' => 'en', 'closed_captions' => true, 'status' => 'ready', 'origin' => 'generated' ),
					array( 'id' => 'Tx00es', 'name' => "Espa\u{00F1}ol", 'language_code' => 'es', 'closed_captions' => false, 'status' => 'ready', 'origin' => 'cueflag', 'passthrough' => 'cueflag:21:0123456789ab' ),
					array( 'id' => 'Tx00fr', 'name' => 'French', 'language_code' => 'fr', 'closed_captions' => false, 'status' => 'errored', 'origin' => 'other', 'problem' => 'download_failed' ),
					array( 'id' => 'Tx00de', 'name' => 'Deutsch', 'language_code' => 'de', 'closed_captions' => false, 'status' => 'preparing', 'origin' => 'embedded' ),
				),
				'can_add' => true,
				'live'    => false,
				'write'   => 'yes',
			),
			$list
		);
		// The lookup (the playback ID, then its asset), then the asset's tracks.
		$this->assertSame( array( '/video/v1/playback-ids/' . self::PB, '/video/v1/assets/' . self::ASSET, '/video/v1/assets/' . self::ASSET ), $this->sent( 'GET' ) );
		$this->assertSame( array(), $this->posts(), 'write access was known: no probe' );
		$this->assert_clean( $list );
		// A list right after costs nothing (Client holds it 20 s, and the lookup 12 hours).
		$this->calls = array();
		Tracks::list( self::PB );
		$this->assertSame( array(), $this->calls );
	}

	public function test_list_asks_whether_the_token_may_write_when_nobody_knows(): void {
		$this->assertSame( 'yes', Tracks::list( self::PB )['write'] );
		$this->assertCount( 1, $this->posts(), 'the probe' );
		$this->assertStringNotContainsString( self::ASSET, $this->posts()[0] );
		$this->write_access( 'no' );
		$this->assertSame( 'no', Tracks::list( self::PB )['write'] );
	}

	public function test_list_of_an_asset_that_isnt_ready_or_a_live_stream_cant_add(): void {
		$this->write_access( 'yes' );
		$this->asset_status = 'preparing';
		$list               = Tracks::list( self::PB );
		$this->assertFalse( $list['can_add'] );
		$this->assertCount( 4, $list['tracks'] );

		Client::reset();
		$this->transients = array();
		$this->write_access( 'yes' );
		$this->live  = true;
		$this->calls = array();
		$this->assertSame( array( 'tracks' => array(), 'can_add' => false, 'live' => true, 'write' => 'yes' ), Tracks::list( self::PB ) );
		$this->assertSame( array( '/video/v1/playback-ids/' . self::PB ), $this->sent( 'GET' ), 'a live stream has no asset to ask about' );
	}

	public function test_list_failures_are_fixed_codes(): void {
		foreach ( array( '', 'a/b', str_repeat( 'a', 129 ) ) as $bad ) {
			$r = Tracks::list( $bad );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( 'not_found', $r->get_error_code() );
		}
		$this->assertSame( array(), $this->calls );
		$this->fail = array( 'GET' => 404 );
		$this->assertSame( 'not_found', Tracks::list( self::PB )->get_error_code() );
		$this->fail = array( 'GET' => 401 );
		$r          = Tracks::list( 'Pb00another' );
		$this->assertSame( 'unauthorized', $r->get_error_code() );
		$this->assertSame( Client::message( 'unauthorized' ), $r->get_error_message() );
		// The lookup works, the asset read fails.
		$this->fail = array( 'GET /video/v1/assets/' . self::ASSET => 500 );
		$r          = Tracks::list( 'Pb00third' );
		$this->assertSame( 'unavailable', $r->get_error_code() );
		$this->assert_clean( $r );
	}

	// add()

	public function test_add_sends_the_file_with_cueflags_mark_and_records_it_for_the_checks(): void {
		$r = $this->add( self::file( 20, array( 'sdh' => true ) ) );
		$this->assertSame(
			array(
				'results' => array(
					array(
						'attachment' => 20,
						'ok'         => true,
						'code'       => 'added',
						'message'    => Tracks::message( 'added' ),
						'track'      => array( 'id' => 'Tx00new1', 'status' => 'preparing' ),
						'deleted'    => array(),
					),
				),
			),
			$r
		);
		$post = array_values( array_filter( $this->calls, static fn( $c ) => 'POST' === $c[0] ) );
		$this->assertSame( '/video/v1/assets/' . self::ASSET . '/tracks', $post[0][1] );
		$this->assertSame(
			array(
				'url'             => 'https://site.example.com/wp-content/uploads/2026/12/lesson.en.vtt',
				'type'            => 'text',
				'text_type'       => 'subtitles',
				'language_code'   => 'it',
				'name'            => 'Italiano',
				'closed_captions' => true,
				'passthrough'     => 'cueflag:20:' . substr( sha1( self::VTT ), 0, 12 ),
			),
			$post[0][2]
		);
		$this->assertSame( 1, preg_match( Client::PASSTHROUGH, $post[0][2]['passthrough'] ) );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array( 'id' => self::ASSET, 'tracks' => array( 'Tx00new1' ) ), $this->transients[ $this->pending_key() ]['value'] );
		$this->assertSame( HOUR_IN_SECONDS, $this->transients[ $this->pending_key() ]['ttl'] );
		$this->assertSame( array(), $this->flushed(), 'nothing changes in playback until the track is ready (Task 4 flushes then)' );
		$this->assertSame( array(), $this->db->rows, 'the lock is let go' );
	}

	public function test_the_pending_list_grows_and_is_kept_per_asset(): void {
		$this->transients[ $this->pending_key() ] = array( 'value' => array( 'id' => self::ASSET, 'tracks' => array( 'Tx00old', '../bad' ) ), 'ttl' => 60 );
		$this->add( self::file( 20 ), self::file( 22, array( 'language' => 'fr', 'name' => 'Français', 'keep_both' => true ) ) );
		$this->assertSame( array( 'Tx00old', 'Tx00new1', 'Tx00new2' ), $this->transients[ $this->pending_key() ]['value']['tracks'] );
		// Asset IDs that differ only in case have their own rows; a row that names another asset starts afresh.
		$this->assertNotSame( $this->pending_key(), $this->pending_key( strtolower( self::ASSET ) ) );
		$this->transients[ $this->pending_key() ] = array( 'value' => array( 'id' => strtolower( self::ASSET ), 'tracks' => array( 'Tx00x' ) ), 'ttl' => 60 );
		$this->add( self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) ) );
		$this->assertSame( array( 'id' => self::ASSET, 'tracks' => array( 'Tx00new3' ) ), $this->transients[ $this->pending_key() ]['value'] );
	}

	public function test_a_user_who_cant_edit_is_refused_before_anything_is_asked(): void {
		foreach ( array( array( 'edit_posts', 'upload_files', 'edit_post:10' ), array( 'edit_posts', 'edit_post:10', 'edit_others_posts' ), array( 'upload_files', 'edit_others_posts' ) ) as $caps ) {
			$this->caps = $caps;
			$r          = $this->add( self::file() );
			$this->assertSame( 'not_allowed', $r->get_error_code() );
			$this->assertSame( Tracks::message( 'not_allowed' ), $r->get_error_message() );
			$this->assertSame( 'not_allowed', Tracks::delete( self::POST, self::PB, 'Tx00gen' )->get_error_code() );
		}
		$this->caps = self::EDITOR;
		$this->assertSame( 'not_allowed', Tracks::add( 11, self::PB, array( self::file() ) )->get_error_code(), 'a post they can\'t edit' );
		$this->assertSame( 'not_allowed', Tracks::add( 0, self::PB, array( self::file() ) )->get_error_code() );
		Filters\expectApplied( 'cueflag_can_edit_mux_captions' )->andReturn( 1 );
		$this->assertSame( 'not_allowed', $this->add( self::file() )->get_error_code(), 'only a literal true' );
		$this->assertSame( array(), $this->calls );
		$this->assertCount( 4, $this->ids() );
	}

	public static function bad_requests(): array {
		$eleven = array_fill( 0, 11, self::file() );
		return array(
			'no files'            => array( array() ),
			'eleven files'        => array( $eleven ),
			'not a list'          => array( array( 'a' => self::file() ) ),
			'not an array'        => array( array( 'x' ) ),
			'attachment 0'        => array( array( self::file( 0 ) ) ),
			'attachment a string' => array( array( self::file( 20, array( 'attachment' => '20' ) ) ) ),
			'no language'         => array( array( self::file( 20, array( 'language' => '' ) ) ) ),
			'a bad language'      => array( array( self::file( 20, array( 'language' => 'english' ) ) ) ),
			'no name'             => array( array( self::file( 20, array( 'name' => '  ' ) ) ) ),
			'a long name'         => array( array( self::file( 20, array( 'name' => str_repeat( 'n', 65 ) ) ) ) ),
			'a name with a bidi'  => array( array( self::file( 20, array( 'name' => "English\u{202E}" ) ) ) ),
			'a name with a tab'   => array( array( self::file( 20, array( 'name' => "Eng\tlish" ) ) ) ),
			'a name not UTF-8'    => array( array( self::file( 20, array( 'name' => "Fran\xE7ais" ) ) ) ),
			'sdh not a bool'      => array( array( self::file( 20, array( 'sdh' => 1 ) ) ) ),
			'keep_both a string'  => array( array( self::file( 20, array( 'keep_both' => 'true' ) ) ) ),
			'replace a string'    => array( array( self::file( 20, array( 'replace' => 'Tx00gen' ) ) ) ),
			'replace a bad ID'    => array( array( self::file( 20, array( 'replace' => array( '../Tx00gen' ) ) ) ) ),
			'replace six'         => array( array( self::file( 20, array( 'replace' => array( 'a1', 'a2', 'a3', 'a4', 'a5', 'a6' ) ) ) ) ),
			'replace not a list'  => array( array( self::file( 20, array( 'replace' => array( 2 => 'Tx00gen' ) ) ) ) ),
			'one good, one bad'   => array( array( self::file( 20, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ), self::file( 21, array( 'language' => 'EN!' ) ) ) ),
		);
	}

	#[DataProvider( 'bad_requests' )]
	public function test_a_request_that_cant_be_read_sends_and_deletes_nothing( array $files ): void {
		$r = Tracks::add( self::POST, self::PB, $files );
		$this->assertInstanceOf( \WP_Error::class, $r );
		$this->assertSame( 'bad_request', $r->get_error_code() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_name_is_trimmed_and_may_be_64_characters(): void {
		$name = str_repeat( "\u{00E9}", 64 );
		$r    = $this->add( self::file( 20, array( 'name' => '  ' . $name . ' ' ) ) );
		$this->assertTrue( $r['results'][0]['ok'] );
		$this->assertSame( $name, $this->calls[ count( $this->calls ) - 1 ][2]['name'] );
	}

	public function test_a_file_the_policy_refuses_is_reported_and_the_others_still_go(): void {
		$this->put( 23, 'notes.vtt', "WEBVTT\n\nno cues here\n", 'text/vtt' );
		$r = $this->add(
			self::file( 99, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ), // not an attachment: nothing deleted
			self::file( 20 ),
			self::file( 23, array( 'language' => 'nl', 'name' => 'Nederlands' ) ),
			self::file( 22, array( 'language' => 'fr', 'name' => 'Français', 'keep_both' => true ) )
		);
		$codes = array_column( $r['results'], 'code' );
		$this->assertSame( array( 'not_found', 'added', 'no_cues', 'added' ), $codes );
		$this->assertSame( array( 99, 20, 23, 22 ), array_column( $r['results'], 'attachment' ) );
		$this->assertSame( array( 'attachment' => 99, 'ok' => false, 'code' => 'not_found', 'message' => TrackPolicy::message( 'not_found' ) ), $r['results'][0] );
		$this->assertSame( TrackPolicy::message( 'no_cues' ), $r['results'][2]['message'] );
		$this->assertSame( array(), $this->deletes() );
		$this->assertCount( 2, $this->posts() );
		$this->assertContains( 'Tx00gen', $this->ids() );
	}

	public function test_a_file_its_user_cant_read_is_private_and_nothing_is_deleted(): void {
		Functions\when( 'user_can' )->justReturn( false );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'private', $r['results'][0]['code'] );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_track_in_that_language_is_a_conflict_and_nothing_is_sent(): void {
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English' ) ) );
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
			$r['results'][0]
		);
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array(), $this->deletes() );
		// The primary language decides, whatever its case or region.
		$this->assertSame( array( 'Tx00gen' ), array_column( $this->add( self::file( 20, array( 'language' => 'en-GB', 'name' => 'English (UK)' ) ) )['results'][0]['tracks'], 'id' ) );
		$this->mux[ self::ASSET ][] = self::text( 'Tx00us', 'EN-us', 'English (US)' );
		$this->assertSame( array( 'Tx00gen', 'Tx00us' ), array_column( $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'US' ) ) )['results'][0]['tracks'], 'id' ) );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_track_mux_lists_as_deleted_is_no_conflict_and_frees_its_name(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00gone', 'it', 'Italiano', array( 'status' => 'deleted' ) );
		$this->assertSame( 'added', $this->add( self::file( 20 ) )['results'][0]['code'] );
		$this->mux[ self::ASSET ][] = self::text( 'Tx00gone2', 'nl', 'Nederlands', array( 'status' => 'deleted' ) );
		$r                          = $this->add( self::file( 20, array( 'language' => 'nl', 'name' => 'Nederlands', 'replace' => array( 'Tx00gone2' ) ) ) );
		$this->assertSame( 'track_not_found', $r['results'][0]['code'], 'and it isn\'t deleted again' );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_a_conflict_answers_every_track_in_that_language_even_one_named_in_replace(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00en2', 'en', 'English', array( 'passthrough' => 'cueflag:20:aaaaaaaaaaaa', 'status' => 'preparing' ) );
		$r                          = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English (new)', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'conflict', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00gen', 'Tx00en2' ), array_column( $r['results'][0]['tracks'], 'id' ) );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_conflict_when_the_list_changed_since_the_dialog(): void {
		// The dialog saw no Italian track (and a list is held 20 s). Since then, someone added one.
		$this->write_access( 'yes' );
		Tracks::list( self::PB );
		$this->mux[ self::ASSET ][] = self::text( 'Tx00it', 'it', 'Italiano' );
		$r                          = $this->add( self::file( 20 ) );
		$this->assertSame( 'conflict', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00it' ), array_column( $r['results'][0]['tracks'], 'id' ) );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_replace_deletes_the_named_track_then_adds_the_new_one(): void {
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'added', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00gen' ), $r['results'][0]['deleted'] );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET . '/tracks/Tx00gen' ), $this->deletes() );
		// Deleted before the new one is sent: names must be unique, and "English" may be the old one's.
		$methods = array_column( $this->calls, 0 );
		$this->assertLessThan( array_search( 'POST', $methods, true ), array_search( 'DELETE', $methods, true ) );
		$this->assertSame( array( 'Tx00es', 'Tx00fr', 'Tx00de', 'Tx00new1' ), $this->ids() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed(), 'a deleted track: search and the transcript catch up' );
	}

	public function test_replace_two_tracks(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00en2', 'en', 'English (old)' );
		$r                          = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English (generated)', 'replace' => array( 'Tx00gen', 'Tx00en2' ) ) ) );
		$this->assertSame( 'added', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00gen', 'Tx00en2' ), $r['results'][0]['deleted'] );
		$this->assertCount( 2, $this->deletes() );
		$this->assertSame( array( 'Tx00es', 'Tx00fr', 'Tx00de', 'Tx00new1' ), $this->ids(), 'a replaced track\'s name is free again' );
	}

	public function test_keep_both_adds_beside_it_under_another_name(): void {
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English (2)', 'keep_both' => true ) ) );
		$this->assertSame( 'added', $r['results'][0]['code'] );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array( 'Tx00gen', 'Tx00es', 'Tx00fr', 'Tx00de', 'Tx00new1' ), $this->ids() );
		$this->assertSame( array(), $this->flushed() );
	}

	public function test_a_name_already_taken_sends_and_deletes_nothing(): void {
		foreach ( array( 'English (generated)', 'english (GENERATED)', 'French' ) as $name ) {
			$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => $name, 'keep_both' => true ) ) );
			$this->assertSame( array( 'attachment' => 20, 'ok' => false, 'code' => 'name_taken', 'message' => Tracks::message( 'name_taken' ) ), $r['results'][0], $name );
		}
		// Even with a track to replace: nothing is deleted when the name is taken by another.
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'Deutsch', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'name_taken', $r['results'][0]['code'] );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_two_files_of_one_request_see_each_other(): void {
		Client::lookup( self::PB );
		$this->calls = array();
		$r           = $this->add( self::file( 20 ), self::file( 22, array( 'name' => 'Italiano' ) ) );
		$this->assertSame( array( 'added', 'conflict' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( array( 'Tx00new1' ), array_column( $r['results'][1]['tracks'], 'id' ) );
		$r = $this->add( self::file( 20, array( 'language' => 'pt', 'name' => 'Português' ) ), self::file( 22, array( 'language' => 'pt', 'name' => 'Português', 'keep_both' => true ) ) );
		$this->assertSame( array( 'added', 'name_taken' ), array_column( $r['results'], 'code' ) );
		// Each file reads the tracks afresh: one GET of the asset each, none from the 20 s hold.
		$gets = array_filter( $this->sent( 'GET' ), static fn( $p ) => str_starts_with( $p, '/video/v1/assets/' ) );
		$this->assertCount( 4, $gets );
	}

	public function test_a_replace_id_from_another_asset_is_not_found_and_nothing_is_deleted(): void {
		foreach ( array( array( 'Tx00foreign' ), array( 'Tx00gen', 'Tx00foreign' ), array( 'Vi00video' ), array( 'Tx00nothere' ) ) as $replace ) {
			$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => $replace ) ) );
			$this->assertSame( array( 'attachment' => 20, 'ok' => false, 'code' => 'track_not_found', 'message' => Tracks::message( 'track_not_found' ) ), $r['results'][0], implode( ',', $replace ) );
		}
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array( 'Tx00foreign' ), $this->ids( self::OTHER ) );
	}

	public function test_a_replace_id_in_another_language_is_not_found_and_nothing_is_deleted(): void {
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen', 'Tx00es' ) ) ) );
		$this->assertSame( 'track_not_found', $r['results'][0]['code'] );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_a_replace_checked_against_a_fresh_list_not_the_held_one(): void {
		// The held list (20 s) still has the auto-captions; Mux deleted them since.
		Tracks::list( self::PB );
		$this->mux[ self::ASSET ] = array_values( array_filter( $this->mux[ self::ASSET ], static fn( $t ) => 'Tx00gen' !== $t['id'] ) );
		$r                        = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'track_not_found', $r['results'][0]['code'] );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_a_create_that_fails_after_a_delete_says_so_plainly(): void {
		$this->fail = array( 'POST' => 422 );
		$r          = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame(
			array(
				'attachment' => 20,
				'ok'         => false,
				'code'       => 'deleted_not_added',
				'message'    => 'The old English (generated) track was deleted, and Mux didn’t accept the new file.',
				'deleted'    => array( 'Tx00gen' ),
				'cause'      => 'rejected',
			),
			$r['results'][0]
		);
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
		$this->assertArrayNotHasKey( $this->pending_key(), $this->transients );
		$this->assert_clean( $r );
	}

	public function test_a_second_delete_that_fails_says_the_first_was_deleted_and_sends_nothing(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00en2', 'en', 'English (old)' );
		$this->fail                 = array( 'DELETE /video/v1/assets/' . self::ASSET . '/tracks/Tx00en2' => 500 );
		$r                          = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen', 'Tx00en2' ) ) ) );
		$this->assertSame( 'deleted_not_added', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00gen' ), $r['results'][0]['deleted'] );
		$this->assertSame( 'unavailable', $r['results'][0]['cause'] );
		$this->assertSame( 'The old English (generated) track was deleted, and Mux didn’t accept the new file.', $r['results'][0]['message'], 'no create was sent' );
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
	}

	public function test_a_first_delete_that_fails_is_its_own_code_and_nothing_is_sent(): void {
		$this->fail = array( 'DELETE' => 500 );
		$r          = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( array( 'attachment' => 20, 'ok' => false, 'code' => 'unavailable', 'message' => Client::message( 'unavailable' ) ), $r['results'][0] );
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed(), 'a DELETE went out: it may have worked' );
	}

	public function test_a_create_that_fails_without_a_delete_is_its_own_code(): void {
		$this->fail = array( 'POST' => 400 );
		$r          = $this->add( self::file( 20 ), self::file( 22, array( 'language' => 'fr', 'name' => 'Français 2', 'keep_both' => true ) ) );
		$this->assertSame( array( 'rejected', 'rejected' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( Client::message( 'rejected' ), $r['results'][0]['message'] );
		$this->assert_clean( $r );
	}

	public function test_a_held_lock_is_busy_and_asks_nothing(): void {
		$holder                             = ( time() + 100 ) . ':' . str_repeat( 'b', 32 ); // once: a second tick must not change it
		$this->db->rows[ self::lock_key() ] = $holder;
		Tracks::list( self::PB ); // the lookup, cached
		$this->calls = array();
		$r           = $this->add( self::file( 20, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'busy', $r->get_error_code() );
		$this->assertSame( Tracks::message( 'busy' ), $r->get_error_message() );
		$this->assertSame( 'busy', Tracks::delete( self::POST, self::PB, 'Tx00gen' )->get_error_code() );
		$this->assertSame( array(), $this->calls );
		$this->assertContains( 'Tx00gen', $this->ids() );
		$this->assertSame( array( self::lock_key() => $holder ), $this->db->rows, 'still the holder\'s' );
	}

	public function test_an_expired_lock_is_taken_over_once(): void {
		$this->db->rows[ self::lock_key() ] = ( time() - 1 ) . ':' . str_repeat( 'b', 32 );
		$this->assertSame( 'added', $this->add( self::file() )['results'][0]['code'] );
		$this->assertSame( array(), $this->db->rows );
		// Another request takes the expired row over first: this one is busy, and leaves theirs.
		$this->db->rows[ self::lock_key() ] = ( time() - 1 ) . ':' . str_repeat( 'b', 32 );
		$this->db->before_insert            = function () {
			$this->db->rows[ self::lock_key() ] ??= ( time() + 120 ) . ':' . str_repeat( 'c', 32 );
		};
		$this->assertSame( 'busy', $this->add( self::file() )->get_error_code() );
		$this->assertSame( array( self::lock_key() => ( time() + 120 ) . ':' . str_repeat( 'c', 32 ) ), $this->db->rows );
	}

	public function test_a_lock_taken_over_meanwhile_is_left_to_its_new_holder(): void {
		$theirs = ( time() + 120 ) . ':' . str_repeat( 'c', 32 );
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) use ( $theirs ) {
				if ( 'POST' === ( $args['method'] ?? '' ) ) {
					$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f]{32}$/D', $this->db->rows[ self::lock_key() ], 'a random token' );
					$this->db->rows[ self::lock_key() ] = $theirs; // ours expired, and another request took it
				}
				return $this->mux_answer( $url, $args );
			}
		);
		$this->assertSame( 'added', $this->add( self::file() )['results'][0]['code'] );
		$this->assertSame( array( self::lock_key() => $theirs ), $this->db->rows );
		// The same with an object cache: only the holder's token lets go.
		$cache = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value ) use ( &$cache ) {
				if ( isset( $cache[ $key ] ) ) {
					return false;
				}
				$cache[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias( static fn( $key ) => $cache[ $key ] ?? false );
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key ) use ( &$cache ) {
				unset( $cache[ $key ] );
				return true;
			}
		);
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) use ( &$cache ) {
				if ( 'POST' === ( $args['method'] ?? '' ) ) {
					$cache[ self::lock_key() ] = 'theirs';
				}
				return $this->mux_answer( $url, $args );
			}
		);
		$this->assertSame( 'added', $this->add( self::file( 22, array( 'language' => 'nl', 'name' => 'Nederlands' ) ) )['results'][0]['code'] );
		$this->assertSame( array( self::lock_key() => 'theirs' ), $cache );
	}

	public function test_with_a_persistent_object_cache_the_lock_is_an_atomic_add(): void {
		$held = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value, $group, $ttl ) use ( &$held ) {
				$this->assertSame( 'cueflag', $group );
				$this->assertSame( Tracks::LOCK_TTL, $ttl );
				if ( isset( $held[ $key ] ) ) {
					return false;
				}
				$held[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group ) use ( &$held ) {
				if ( 'transient' === $group ) {
					return false; // pend() refetching the pending row's copy
				}
				$this->assertSame( 'cueflag', $group );
				return $held[ $key ] ?? false;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key ) use ( &$held ) {
				unset( $held[ $key ] );
				return true;
			}
		);
		$this->assertSame( 'added', $this->add( self::file() )['results'][0]['code'] );
		$this->assertSame( array(), $held, 'let go' );
		$held[ self::lock_key() ] = 'theirs';
		$this->assertSame( 'busy', $this->add( self::file() )->get_error_code() );
		$this->assertSame( array( self::lock_key() => 'theirs' ), $held );
		$this->assertSame( array(), $this->db->rows, 'no options row' );
	}

	public function test_the_lock_is_let_go_when_something_throws(): void {
		$locked = null;
		Functions\when( 'get_post_type' )->alias(
			function () use ( &$locked ) {
				$locked = isset( $this->db->rows[ self::lock_key() ] );
				throw new \RuntimeException( 'boom' );
			}
		);
		try {
			$this->add( self::file() );
			$this->fail( 'expected the throw' );
		} catch ( \RuntimeException ) {
			$this->assertTrue( $locked, 'it threw under the lock' );
			$this->assertSame( array(), $this->db->rows );
		}
	}

	public function test_a_token_known_to_be_read_only_is_refused_before_anything_is_deleted(): void {
		$this->write_access( 'no' );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'read_only', $r->get_error_code() );
		$this->assertSame( Client::message( 'read_only' ), $r->get_error_message() );
		$this->assertSame( 'read_only', Tracks::delete( self::POST, self::PB, 'Tx00gen' )->get_error_code() );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_read_only_token_found_out_on_the_first_write_stops_the_rest(): void {
		$this->fail = array( 'DELETE' => 403, 'POST' => 403 );
		$r          = $this->add(
			self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ),
			self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) ),
			self::file( 22, array( 'language' => 'fr', 'name' => 'Français', 'keep_both' => true ) )
		);
		$this->assertSame( array( 'read_only', 'read_only', 'read_only' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( array( false, false, false ), array_column( $r['results'], 'ok' ) );
		$this->assertCount( 1, $this->deletes(), 'one refused delete, then nothing more is asked' );
		$this->assertSame( array(), $this->posts() );
		$this->assertContains( 'Tx00gen', $this->ids() );
		$this->assertSame( 'no', $this->transients[ 'cueflag_mux_' . self::env() . '__write' ]['value'] );
		$this->assert_clean( $r );
	}

	public function test_an_asset_that_isnt_ready_or_a_live_stream_cant_be_added_to(): void {
		$this->asset_status = 'preparing';
		$r                  = $this->add( self::file() );
		$this->assertSame( 'not_ready', $r->get_error_code() );
		$this->assertSame( Tracks::message( 'not_ready' ), $r->get_error_message() );
		$this->assertSame( array(), $this->posts() );

		Client::reset();
		$this->transients = array();
		$this->live       = true;
		$this->assertSame( 'live_stream', $this->add( self::file() )->get_error_code() );
		$this->assertSame( 'live_stream', Tracks::delete( self::POST, self::PB, 'Tx00gen' )->get_error_code() );
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_a_failed_read_of_the_tracks_is_its_code(): void {
		Client::lookup( self::PB ); // the playback ID's asset is known
		$this->calls = array();
		$this->fail  = array( 'GET /video/v1/assets/' . self::ASSET => 500 );
		$r          = $this->add( self::file( 20, array( 'language' => 'en', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'unavailable', $r->get_error_code() );
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->posts() );
		$this->assert_clean( $r );
	}

	public function test_a_later_files_failed_read_is_reported_for_that_file(): void {
		$this->add( self::file() ); // warm the lookup
		$this->calls = array();
		$reads       = 0;
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) use ( &$reads ) {
				if ( 'GET' === ( $args['method'] ?? 'GET' ) && str_contains( $url, '/assets/' ) && 2 === ++$reads ) {
					$this->calls[] = array( 'GET', 'failed', null );
					return self::raw( 500, self::MUX_SAYS );
				}
				return $this->mux_answer( $url, $args );
			}
		);
		$r = $this->add( self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) ), self::file( 22, array( 'language' => 'nl', 'name' => 'Nederlands', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( array( 'added', 'unavailable' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_answers_hold_only_allowed_keys(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00it', 'it', 'Italiano', array( 'url' => 'https://private.test/secret.vtt', 'passthrough' => 'their note' ) );
		$r                          = $this->add( self::file( 20 ) );
		$this->assertSame( array( 'attachment', 'ok', 'code', 'message', 'tracks' ), array_keys( $r['results'][0] ) );
		$this->assertSame( array( 'id', 'name', 'language_code', 'closed_captions', 'status', 'origin' ), array_keys( $r['results'][0]['tracks'][0] ) );
		$this->assertStringNotContainsString( 'private.test', serialize( $r ) );
		$this->assert_clean( $r );
	}

	// delete()

	public function test_delete_deletes_one_of_the_assets_text_tracks_and_flushes_its_captions(): void {
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00es' ) );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET . '/tracks/Tx00es' ), $this->deletes() );
		$this->assertSame( array( 'Tx00gen', 'Tx00fr', 'Tx00de' ), $this->ids() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed(), 'every playback ID of the asset' );
		$this->assertSame( array(), $this->posts() );
		$this->assertSame( array(), $this->db->rows, 'the lock is let go' );
		// Any of the asset's text tracks: Mux's own, embedded, failed.
		foreach ( array( 'Tx00gen', 'Tx00de', 'Tx00fr' ) as $id ) {
			$this->assertTrue( Tracks::delete( self::POST, self::PB, $id ) );
		}
		$this->assertSame( array(), $this->ids() );
	}

	public function test_delete_with_a_foreign_or_unknown_id_deletes_nothing(): void {
		foreach ( array( 'Tx00foreign', 'Vi00video', 'Tx00nothere', 'tx00gen' ) as $id ) {
			$r = Tracks::delete( self::POST, self::PB, $id );
			$this->assertInstanceOf( \WP_Error::class, $r );
			$this->assertSame( 'track_not_found', $r->get_error_code(), $id );
			$this->assertSame( Tracks::message( 'track_not_found' ), $r->get_error_message() );
		}
		foreach ( array( '', '../x', 'Tx00 gen', str_repeat( 'a', 129 ) ) as $bad ) {
			$this->assertSame( 'track_not_found', Tracks::delete( self::POST, self::PB, $bad )->get_error_code() );
		}
		$this->assertSame( array(), $this->deletes() );
		$this->assertSame( array(), $this->flushed() );
		$this->assertSame( array( 'Tx00foreign' ), $this->ids( self::OTHER ) );
	}

	public function test_delete_checks_a_fresh_list_not_the_held_one(): void {
		// The held list (20 s) has Tx00late; Mux no longer does: refused, nothing sent.
		Tracks::list( self::PB );
		$this->mux[ self::ASSET ] = array_values( array_filter( $this->mux[ self::ASSET ], static fn( $t ) => 'Tx00es' !== $t['id'] ) );
		$this->assertSame( 'track_not_found', Tracks::delete( self::POST, self::PB, 'Tx00es' )->get_error_code() );
		$this->assertSame( array(), $this->deletes() );
		// And a track added since the held list is found.
		$this->mux[ self::ASSET ][] = self::text( 'Tx00late', 'it', 'Italiano' );
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00late' ) );
	}

	public function test_delete_failures_are_fixed_codes(): void {
		$this->fail = array( 'DELETE' => 403 );
		$r          = Tracks::delete( self::POST, self::PB, 'Tx00es' );
		$this->assertSame( 'read_only', $r->get_error_code() );
		$this->assertSame( Client::message( 'read_only' ), $r->get_error_message() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed(), 'a DELETE went out: cleared whatever its answer' );
		$this->transients = array_filter( $this->transients, static fn( $k ) => ! str_ends_with( $k, '__write' ), ARRAY_FILTER_USE_KEY );
		$this->fail       = array( 'GET /video/v1/assets/' . self::ASSET => 500 );
		$this->assertSame( 'unavailable', Tracks::delete( self::POST, self::PB, 'Tx00es' )->get_error_code(), 'the fresh read failed' );
		$this->assertSame( 'not_found', Tracks::delete( self::POST, 'bad/id', 'Tx00es' )->get_error_code() );
		$this->assertCount( 1, $this->deletes() );
		$this->assert_clean( $r );
	}

	public function test_a_timed_out_delete_clears_the_captions_all_the_same(): void {
		$this->fail = array( 'DELETE' => 0 );
		$r          = Tracks::delete( self::POST, self::PB, 'Tx00es' );
		$this->assertSame( 'unavailable', $r->get_error_code() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
		$this->assert_clean( $r );
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			unset( $this->transients[ 'cueflag_cg_' . substr( md5( 'mux:' . $pb ), 0, 24 ) ] );
		}
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'unavailable', $r['results'][0]['code'] );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_deleted_track_leaves_the_pending_list(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00it', 'it', 'Italiano', array( 'status' => 'preparing' ) );
		$this->transients[ $this->pending_key() ] = array( 'value' => array( 'id' => self::ASSET, 'tracks' => array( 'Tx00it', 'Tx00es' ) ), 'ttl' => 60 );
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00es' ) );
		$this->assertSame( array( 'Tx00it' ), $this->pending_now() );
		// Replaced: the old one leaves, the new one joins.
		$this->add( self::file( 20, array( 'replace' => array( 'Tx00it' ) ) ) );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		// The last one gone: no row. A failed delete leaves the list as it was.
		$this->fail = array( 'DELETE' => 500 );
		Tracks::delete( self::POST, self::PB, 'Tx00new1' );
		$this->assertSame( array( 'Tx00new1' ), $this->transients[ $this->pending_key() ]['value']['tracks'] );
		$this->fail = array();
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00new1' ) );
		$this->assertSame( array(), $this->pending_now(), 'nothing pending, but the second flush waits' );
		$this->assertNotNull( $this->refresh_now() );
	}

	public function test_a_delete_schedules_the_same_second_flush_an_add_gets(): void {
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00es' ) );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed(), 'cleared at once' );
		$this->assertSame( array( self::PB, self::PB2 ), $this->refresh_now()['ids'] );
		$this->assertGreaterThanOrEqual( time() + Tracks::REFRESH_AFTER - 1, $this->refresh_now()['at'] );
		$this->assertLessThanOrEqual( time() + Tracks::REFRESH_AFTER, $this->refresh_now()['at'] );
		$this->assertSame( array( array( time() + Tracks::TRIES[1], array( self::ASSET, 1 ) ) ), $this->checks(), 'the chain of checks starts' );
		// When it falls due, the check clears the captions again, without asking Mux for tracks.
		$this->refresh_due();
		$this->assertTrue( Tracks::has_pending( self::ASSET ) );
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			unset( $this->transients[ 'cueflag_cg_' . substr( md5( 'mux:' . $pb ), 0, 24 ) ] );
		}
		Tracks::check( self::ASSET );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
		$this->assertNull( $this->refresh_now() );
		// A failed delete schedules nothing.
		$this->transients = array();
		$this->cron       = array();
		$this->fail       = array( 'DELETE' => 500 );
		Tracks::delete( self::POST, self::PB, 'Tx00gen' );
		$this->assertNull( $this->refresh_now() );
	}

	public function test_a_held_lock_is_waited_for_about_six_seconds_before_busy(): void {
		$this->db->rows[ self::lock_key() ] = ( time() + 100 ) . ':' . str_repeat( 'b', 32 );
		$slept                              = array();
		Tracks::$sleep                      = static function ( float $s ) use ( &$slept ): void {
			$slept[] = $s;
		};
		$this->assertSame( 'busy', Tracks::delete( self::POST, self::PB, 'Tx00es' )->get_error_code() );
		$this->assertSame( 6.0, array_sum( $slept ) );
		$this->assertSame( array(), $this->deletes() );
		// Freed during the wait: the delete goes ahead.
		$slept         = array();
		Tracks::$sleep = function ( float $s ) use ( &$slept ): void {
			$slept[] = $s;
			if ( 3 === count( $slept ) ) {
				$this->db->rows = array();
			}
		};
		$this->assertTrue( Tracks::delete( self::POST, self::PB, 'Tx00es' ) );
		$this->assertCount( 3, $slept );
		// And an add waits too.
		$this->db->rows[ self::lock_key() ] = ( time() + 100 ) . ':' . str_repeat( 'b', 32 );
		$slept2                             = array();
		Tracks::$sleep                      = static function ( float $s ) use ( &$slept2 ): void {
			$slept2[] = $s;
		};
		$this->assertSame( 'busy', $this->add( self::file() )->get_error_code() );
		$this->assertSame( 6.0, array_sum( $slept2 ) );
	}

	public function test_languages_match_on_their_primary_subtag(): void {
		$this->mux[ self::ASSET ][] = self::text( 'Tx00us', 'en-US', 'English (US)' );
		// An English file meets the en-US track too; an English file isn't Spanish.
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
		$this->assertSame( 'conflict', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00gen', 'Tx00us' ), array_column( $r['results'][0]['tracks'], 'id' ) );
		$r = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen', 'Tx00us' ) ) ) );
		$this->assertSame( 'added', $r['results'][0]['code'], 'an en-US track may be replaced by an en file' );
		$this->assertSame( array( 'Tx00gen', 'Tx00us' ), $r['results'][0]['deleted'] );
		$this->assertContains( 'Tx00es', $this->ids() );
		$this->assertSame( array( 'Tx00es' ), array_column( $this->add( self::file( 21, array( 'language' => 'es', 'name' => 'Spanish' ) ) )['results'][0]['tracks'], 'id' ) );
	}

	public function test_en_gb_beside_en_us_needs_keep_both(): void {
		$this->mux[ self::ASSET ] = array( self::text( 'Tx00us', 'en-US', 'English (US)' ) );
		$r                        = $this->add( self::file( 20, array( 'language' => 'en-GB', 'name' => 'English (UK)' ) ) );
		$this->assertSame( 'conflict', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00us' ), array_column( $r['results'][0]['tracks'], 'id' ) );
		$r = $this->add( self::file( 20, array( 'language' => 'en-GB', 'name' => 'English (UK)', 'keep_both' => true ) ) );
		$this->assertSame( 'added', $r['results'][0]['code'] );
		$this->assertSame( array( 'Tx00us', 'Tx00new1' ), $this->ids() );
	}

	public function test_an_errored_asset_has_its_own_code(): void {
		$this->asset_status = 'errored';
		$r                  = $this->add( self::file() );
		$this->assertSame( 'asset_errored', $r->get_error_code() );
		$this->assertSame( Tracks::message( 'asset_errored' ), $r->get_error_message() );
		$this->assertSame( array(), $this->posts() );
	}

	public function test_a_create_without_a_clear_answer_after_a_delete_is_unconfirmed(): void {
		foreach ( array( 500 => 'unavailable', 0 => 'unavailable', 302 => 'bad_response' ) as $status => $cause ) {
			$this->mux[ self::ASSET ] = self::base_tracks();
			$this->fail               = array( 'POST' => $status );
			$r                        = $this->add( self::file( 20, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ) );
			$this->assertSame(
				array(
					'attachment' => 20,
					'ok'         => false,
					'code'       => 'deleted_unconfirmed',
					'message'    => 'The old English (generated) track was deleted. Mux didn’t confirm the new file: refresh the list to check.',
					'deleted'    => array( 'Tx00gen' ),
					'cause'      => $cause,
				),
				$r['results'][0],
				(string) $status
			);
			$this->assert_clean( $r );
		}
	}

	public function test_a_rate_limit_on_a_create_stops_the_rest(): void {
		$this->fail = array( 'POST' => 429 );
		$r          = $this->add(
			self::file( 20 ),
			self::file( 22, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) )
		);
		$this->assertSame( array( 'rate_limited', 'rate_limited' ), array_column( $r['results'], 'code' ) );
		$this->assertCount( 1, $this->posts() );
		$this->assertSame( array(), $this->deletes(), 'nothing deleted for a file that couldn\'t be sent' );
	}

	public function test_a_rate_limit_on_a_delete_stops_the_rest(): void {
		$this->fail = array( 'DELETE' => 429 );
		$r          = $this->add(
			self::file( 20 ),
			self::file( 22, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ),
			self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) )
		);
		$this->assertSame( array( 'added', 'rate_limited', 'rate_limited' ), array_column( $r['results'], 'code' ) );
		$this->assertCount( 1, $this->posts() );
		$this->assertCount( 1, $this->deletes() );
		$gets = array_filter( $this->sent( 'GET' ), static fn( $p ) => str_starts_with( $p, '/video/v1/assets/' ) );
		$this->assertCount( 3, $gets, 'the lookup, the first read, the second file\'s read: none for the third' );
	}

	public function test_mux_not_answering_mid_add_stops_the_rest(): void {
		$this->fail = array( 'POST' => 0 ); // timed out: each more would cost another wait
		$r          = $this->add(
			self::file( 20 ),
			self::file( 22, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) )
		);
		$this->assertSame( array( 'unavailable', 'unavailable' ), array_column( $r['results'], 'code' ) );
		$this->assertCount( 1, $this->posts() );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_a_refused_token_mid_add_stops_the_rest(): void {
		$this->fail = array( 'POST' => 401 );
		$r          = $this->add(
			self::file( 20 ),
			self::file( 22, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ),
			self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) )
		);
		$this->assertSame( array( 'unauthorized', 'unauthorized', 'unauthorized' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( Client::message( 'unauthorized' ), $r['results'][2]['message'] );
		$this->assertCount( 1, $this->posts() );
		$this->assertSame( array(), $this->deletes() );
	}

	public function test_no_file_starts_after_the_budget_but_one_started_finishes(): void {
		Client::lookup( self::PB );
		$this->calls = array();
		$this->tick  = 5.0; // each request to Mux takes 5 s; the budget is 25
		$r           = $this->add(
			self::file( 20 ), // starts at 5 s (after the first read); sent by 10
			self::file( 22, array( 'language' => 'en', 'name' => 'English', 'replace' => array( 'Tx00gen' ) ) ), // starts at 10: read, delete, create by 25
			self::file( 21, array( 'language' => 'pt', 'name' => 'Português' ) ), // 25: not started
			self::file( 21, array( 'language' => 'nl', 'name' => 'Nederlands' ) )
		);
		$this->assertSame( array( 'added', 'added', 'not_tried', 'not_tried' ), array_column( $r['results'], 'code' ) );
		$this->assertSame( array( 'attachment' => 21, 'ok' => false, 'code' => 'not_tried', 'message' => Tracks::message( 'not_tried' ) ), $r['results'][2] );
		$this->assertSame( 'Not sent: try this file again.', Tracks::message( 'not_tried' ) );
		$this->assertCount( 2, $this->posts(), 'the create after a delete went, past the budget' );
		$this->assertSame( 25, Tracks::BUDGET );
		$this->assertSame( 1025.0, $this->now );
	}

	// check() and its cron chain (Task 4)

	private function set_status( string $id, string $status ): void {
		foreach ( $this->mux[ self::ASSET ] as $i => $track ) {
			if ( $id === $track['id'] ) {
				$this->mux[ self::ASSET ][ $i ]['status'] = $status;
			}
		}
	}

	private function forget( string $id ): void {
		$this->mux[ self::ASSET ] = array_values( array_filter( $this->mux[ self::ASSET ], static fn( $t ) => $id !== $t['id'] ) );
	}

	private function pend_ids( array $ids ): void {
		$this->transients[ $this->pending_key() ] = array( 'value' => array( 'id' => self::ASSET, 'tracks' => $ids ), 'ttl' => HOUR_IN_SECONDS );
	}

	/** The pending list as stored, or null when there is no row. */
	private function pending_now(): ?array {
		return $this->transients[ $this->pending_key() ]['value']['tracks'] ?? null;
	}

	/** The second flush waiting in the row, or null. */
	private function refresh_now(): ?array {
		return $this->transients[ $this->pending_key() ]['value']['refresh'] ?? null;
	}

	/** Moves the waiting second flush's time to now: as if REFRESH_AFTER had passed. */
	private function refresh_due(): void {
		$this->assertNotNull( $this->refresh_now() );
		$this->transients[ $this->pending_key() ]['value']['refresh']['at'] = time();
	}

	/** The scheduled checks: [timestamp, [asset, try]]. */
	private function checks(): array {
		return array_values( array_map( static fn( $e ) => array( $e[0], $e[2] ), array_filter( $this->cron, static fn( $e ) => Tracks::HOOK === $e[1] ) ) );
	}

	/** Runs the next scheduled check, as WordPress's cron does: the event leaves the schedule first. */
	private function run_next_check(): void {
		foreach ( $this->cron as $i => $event ) {
			if ( Tracks::HOOK === $event[1] ) {
				unset( $this->cron[ $i ] );
				$this->cron = array_values( $this->cron );
				Tracks::scheduled( ...$event[2] );
				return;
			}
		}
		$this->fail( 'no check scheduled' );
	}

	/** Asserts the one check scheduled: its arguments, and that it runs $delay seconds after $at. */
	private function assert_next_check( int $try, int $at, int $delay ): void {
		$checks = $this->checks();
		$this->assertSame( array( array( self::ASSET, $try ) ), array_column( $checks, 1 ) );
		$this->assertGreaterThanOrEqual( $at + $delay, $checks[0][0] );
		$this->assertLessThanOrEqual( time() + $delay, $checks[0][0] );
	}

	private function flushes( string $pb ): int {
		return $this->writes[ 'cueflag_cg_' . substr( md5( 'mux:' . $pb ), 0, 24 ) ] ?? 0;
	}

	private function hold_gets(): void {
		$this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] = array( 'value' => 1, 'ttl' => 30 );
	}

	public function test_has_pending_reads_the_row_only(): void {
		$this->assertFalse( Tracks::has_pending( self::ASSET ), 'no row' );
		foreach ( array( '', 'a/b', str_repeat( 'a', 129 ) ) as $bad ) {
			$this->assertFalse( Tracks::has_pending( $bad ) );
		}
		$this->pend_ids( array( 'Tx00x' ) );
		$this->assertTrue( Tracks::has_pending( self::ASSET ) );
		$this->assertFalse( Tracks::has_pending( strtolower( self::ASSET ) ), 'a row another asset wrote' );
		$this->pend_ids( array() );
		$this->assertFalse( Tracks::has_pending( self::ASSET ), 'an empty list' );
		$this->assertSame( array(), $this->calls, 'never asks Mux' );
		$this->assertSame( array(), $this->db->rows, 'takes no lock' );
		$this->assertSame( array(), $this->cron );
	}

	public function test_has_pending_counts_a_second_flush_only_once_it_is_due(): void {
		$this->transients[ $this->pending_key() ] = array(
			'value' => array( 'id' => self::ASSET, 'tracks' => array(), 'refresh' => array( 'at' => time() + 60, 'ids' => array( self::PB ) ) ),
			'ttl'   => HOUR_IN_SECONDS,
		);
		$this->assertFalse( Tracks::has_pending( self::ASSET ), 'not due: check() would do nothing' );
		$this->refresh_due();
		$this->assertTrue( Tracks::has_pending( self::ASSET ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_check_with_nothing_pending_asks_nothing(): void {
		$this->assertSame( array( 'state' => 'none', 'pending' => array(), 'done' => array(), 'refresh' => false ), Tracks::check( self::ASSET ) );
		foreach ( array( '', 'a/b', str_repeat( 'a', 129 ) ) as $bad ) {
			$this->assertSame( 'none', Tracks::check( $bad )['state'] );
		}
		$this->pend_ids( array( 'Tx00x' ) );
		$this->assertSame( 'none', Tracks::check( strtolower( self::ASSET ) )['state'], 'a row another asset wrote' );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->db->rows, 'the lock is let go' );
	}

	public function test_check_keeps_a_track_still_processing_and_flushes_nothing(): void {
		$this->add( self::file() );
		$this->calls  = array();
		$this->writes = array();
		$this->assertSame( array( 'state' => 'checked', 'pending' => array( 'Tx00new1' ), 'done' => array(), 'refresh' => false ), Tracks::check( self::ASSET ) );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET ), $this->sent( 'GET' ), 'one read of the tracks, past the 20 s hold the add left' );
		$this->assertSame( array( 'cueflag_mux_' . self::env() . '__tracks_' . self::ASSET ), array_keys( $this->writes ), 'only the list Client holds 20 s: the row is as it was, nothing flushed' );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_a_track_turned_ready_is_flushed_now_and_once_more_later(): void {
		$this->add( self::file(), self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ) );
		$this->set_status( 'Tx00new1', 'ready' );
		$this->set_status( 'Tx00new2', 'ready' );
		// What search had cached, signed and public, for both playback IDs.
		$old = array();
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			foreach ( array( false, true ) as $signed ) {
				$key                      = \Cueflag\Captions::cache_key( 'mux:' . $pb, $signed );
				$old[]                    = $key;
				$this->transients[ $key ] = array( 'value' => array( 'status' => 'none' ), 'ttl' => 60 );
			}
		}
		$at = time();
		$this->assertSame( array( 'state' => 'checked', 'pending' => array(), 'done' => array( 'Tx00new1' => 'ready', 'Tx00new2' => 'ready' ), 'refresh' => true ), Tracks::check( self::ASSET ) );
		$this->assertSame( 1, $this->flushes( self::PB ), 'one flush per playback ID, however many tracks turned ready' );
		$this->assertSame( 1, $this->flushes( self::PB2 ) );
		foreach ( $old as $key ) {
			$this->assertArrayNotHasKey( $key, $this->transients );
		}
		foreach ( array( self::PB, self::PB2 ) as $pb ) {
			// The generation moved: neither the signed nor the public key answers again.
			$this->assertNotContains( \Cueflag\Captions::cache_key( 'mux:' . $pb, false ), $old );
			$this->assertNotContains( \Cueflag\Captions::cache_key( 'mux:' . $pb, true ), $old );
		}
		// The row stays for the second flush: none pending, the playback IDs, and when.
		$this->assertSame( array(), $this->pending_now() );
		$this->assertSame( array( self::PB, self::PB2 ), $this->refresh_now()['ids'] );
		$this->assertGreaterThanOrEqual( $at + Tracks::REFRESH_AFTER, $this->refresh_now()['at'] );
		$this->assertLessThanOrEqual( time() + Tracks::REFRESH_AFTER, $this->refresh_now()['at'] );
		$this->assertLessThan( Tracks::TRIES[2] - Tracks::TRIES[1], Tracks::REFRESH_AFTER, 'the next try finds it due' );

		// Not due yet: nothing.
		$this->calls = array();
		$this->assertSame( array( 'state' => 'checked', 'pending' => array(), 'done' => array(), 'refresh' => true ), Tracks::check( self::ASSET ) );
		$this->assertSame( 1, $this->flushes( self::PB ) );

		// Due: the second flush, without asking Mux; then the row goes.
		$this->refresh_due();
		$this->assertSame( array( 'state' => 'checked', 'pending' => array(), 'done' => array(), 'refresh' => false ), Tracks::check( self::ASSET ) );
		$this->assertSame( 2, $this->flushes( self::PB ) );
		$this->assertSame( 2, $this->flushes( self::PB2 ) );
		$this->assertArrayNotHasKey( $this->pending_key(), $this->transients );
		$this->assertSame( 'none', Tracks::check( self::ASSET )['state'] );
		$this->assertSame( 2, $this->flushes( self::PB ), 'twice in all' );
		$this->assertSame( array(), $this->calls );
		$this->assert_clean( $this->transients );
	}

	public function test_a_flush_comes_before_the_row_is_written(): void {
		$this->add( self::file() );
		$this->set_status( 'Tx00new1', 'ready' );
		$order = array();
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) use ( &$order ) {
				$order[]                = str_starts_with( $k, 'cueflag_cg_' ) ? 'flush' : ( $this->pending_key() === $k ? 'row' : 'other' );
				$this->transients[ $k ] = array( 'value' => $v, 'ttl' => $ttl );
				return true;
			}
		);
		Tracks::check( self::ASSET );
		$this->assertSame( array( 'flush', 'flush', 'row' ), array_values( array_diff( $order, array( 'other' ) ) ) );
		// The second flush, too, before the row is deleted.
		$this->refresh_due();
		$order = array();
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) use ( &$order ) {
				$order[] = $this->pending_key() === $k ? 'row gone' : 'other';
				unset( $this->transients[ $k ] );
				return true;
			}
		);
		Tracks::check( self::ASSET );
		$this->assertSame( array( 'flush', 'flush', 'row gone' ), array_values( array_diff( $order, array( 'other' ) ) ) );
	}

	public static function failed_statuses(): array {
		return array( 'errored' => array( 'errored' ), 'skipped' => array( 'skipped' ) );
	}

	#[DataProvider( 'failed_statuses' )]
	public function test_a_track_that_failed_leaves_the_list_without_a_flush( string $status ): void {
		$this->add( self::file() );
		$this->set_status( 'Tx00new1', $status );
		$this->assertSame( array( 'state' => 'checked', 'pending' => array(), 'done' => array( 'Tx00new1' => $status ), 'refresh' => false ), Tracks::check( self::ASSET ) );
		$this->assertArrayNotHasKey( $this->pending_key(), $this->transients );
		$this->assertSame( array(), $this->flushed() );
	}

	public function test_a_track_deleted_or_missing_from_the_list_leaves_it_and_flushes(): void {
		$this->add( self::file(), self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ) );
		$this->set_status( 'Tx00new1', 'deleted' );
		$this->forget( 'Tx00new2' ); // deleted elsewhere, and Mux no longer lists it
		$this->assertSame( array( 'state' => 'checked', 'pending' => array(), 'done' => array( 'Tx00new1' => 'deleted', 'Tx00new2' => 'deleted' ), 'refresh' => true ), Tracks::check( self::ASSET ) );
		$this->assertSame( array(), $this->pending_now() );
		$this->assertSame( 1, $this->flushes( self::PB ) );
		$this->assertSame( 1, $this->flushes( self::PB2 ) );
	}

	public function test_check_keeps_the_tracks_still_processing_and_drops_the_rest(): void {
		$this->add( self::file(), self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ) );
		$this->set_status( 'Tx00new2', 'ready' );
		$this->assertSame( array( 'state' => 'checked', 'pending' => array( 'Tx00new1' ), 'done' => array( 'Tx00new2' => 'ready' ), 'refresh' => true ), Tracks::check( self::ASSET ) );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		$this->assertSame( HOUR_IN_SECONDS, $this->transients[ $this->pending_key() ]['ttl'] );
		$this->assertSame( array( self::PB, self::PB2 ), $this->flushed() );
		// A later add keeps the second flush waiting; a delete does too.
		$this->add( self::file( 21, array( 'language' => 'nl', 'name' => 'NL' ) ) );
		$this->assertSame( array( 'Tx00new1', 'Tx00new3' ), $this->pending_now() );
		$this->assertNotNull( $this->refresh_now() );
		Tracks::delete( self::POST, self::PB, 'Tx00new3' );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		$this->assertNotNull( $this->refresh_now() );
	}

	public function test_a_second_flush_due_is_made_even_when_the_read_is_held(): void {
		$this->add( self::file(), self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ) );
		$this->set_status( 'Tx00new2', 'ready' );
		Tracks::check( self::ASSET );
		$this->refresh_due();
		$this->hold_gets();
		$this->calls = array();
		$this->assertSame( array( 'state' => 'held', 'pending' => array( 'Tx00new1' ), 'done' => array(), 'refresh' => false, 'code' => 'rate_limited' ), Tracks::check( self::ASSET ) );
		$this->assertSame( 2, $this->flushes( self::PB ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		$this->assertNull( $this->refresh_now() );
	}

	public function test_check_under_a_held_lock_does_nothing(): void {
		$this->pend_ids( array( 'Tx00de' ) );
		$this->set_status( 'Tx00de', 'ready' );
		$this->db->rows[ self::lock_key() ] = ( time() + 100 ) . ':' . str_repeat( 'b', 32 );
		$this->assertSame( array( 'state' => 'busy', 'pending' => array(), 'done' => array(), 'refresh' => false ), Tracks::check( self::ASSET ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'Tx00de' ), $this->pending_now() );
		$this->assertSame( array(), $this->flushed() );
		$this->assertCount( 1, $this->db->rows, 'still the holder\'s' );
	}

	public function test_check_under_a_rate_limit_hold_asks_nothing_and_keeps_the_list(): void {
		$this->pend_ids( array( 'Tx00de' ) );
		$this->set_status( 'Tx00de', 'ready' );
		$this->hold_gets();
		$this->assertSame( array( 'state' => 'held', 'pending' => array( 'Tx00de' ), 'done' => array(), 'refresh' => false, 'code' => 'rate_limited' ), Tracks::check( self::ASSET ) );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'Tx00de' ), $this->pending_now() );
		$this->assertSame( array(), $this->flushed() );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_a_failed_read_keeps_the_list(): void {
		$this->pend_ids( array( 'Tx00de' ) );
		$this->fail = array( 'GET' => 503 );
		$r          = Tracks::check( self::ASSET );
		$this->assertSame( array( 'state' => 'failed', 'pending' => array( 'Tx00de' ), 'done' => array(), 'refresh' => false, 'code' => 'unavailable' ), $r );
		$this->assertSame( array( 'Tx00de' ), $this->pending_now() );
		$this->assert_clean( $r );
	}

	public function test_check_reads_the_tracks_past_the_held_list(): void {
		$this->pend_ids( array( 'Tx00de' ) );
		Tracks::list( self::PB ); // holds the list 20 s: Tx00de preparing
		$this->set_status( 'Tx00de', 'ready' );
		$this->assertSame( array( 'Tx00de' => 'ready' ), Tracks::check( self::ASSET )['done'] );
	}

	public function test_check_reads_the_pending_row_afresh_under_the_lock(): void {
		// This request read the row before (as a route asking "anything pending?" would), and kept its copy.
		$this->local_cache = true;
		$this->pend_ids( array( 'Tx00es' ) );
		$this->assertSame( array( 'Tx00es' ), get_transient( $this->pending_key() )['tracks'] );
		// Then another request's add finished, just before this check took the lock.
		$this->db->before_insert = function (): void {
			$this->db->before_insert = null;
			$this->pend_ids( array( 'Tx00de' ) );
			$this->set_status( 'Tx00de', 'ready' );
		};
		$this->assertSame( array( 'Tx00es' ), get_transient( $this->pending_key() )['tracks'], 'the stale copy is what a plain read gets' );
		$this->assertSame( array( 'Tx00de' => 'ready' ), Tracks::check( self::ASSET )['done'], 'the stored row, not the copy' );
		$key = $this->pending_key();
		$this->assertContains( array( '_transient_' . $key, 'options' ), $this->dropped );
		$this->assertContains( array( '_transient_timeout_' . $key, 'options' ), $this->dropped );
	}

	public function test_pend_and_unpend_read_the_row_afresh_too(): void {
		$this->local_cache = true;
		$this->pend_ids( array() );
		get_transient( $this->pending_key() ); // a stale copy: no tracks
		$this->pend_ids( array( 'Tx00de' ) );  // another request pended one
		$this->add( self::file() );
		$this->assertSame( array( 'Tx00de', 'Tx00new1' ), $this->pending_now(), 'kept, not overwritten from the stale copy' );
		get_transient( $this->pending_key() );
		$this->pend_ids( array( 'Tx00new1', 'Tx00es', 'Tx00de' ) ); // and again, behind this copy's back
		Tracks::delete( self::POST, self::PB, 'Tx00es' );
		$this->assertSame( array( 'Tx00new1', 'Tx00de' ), $this->pending_now() );
	}

	public function test_check_forgets_the_rows_does_not_exist_notes_and_keeps_the_others(): void {
		$key              = $this->pending_key();
		$this->notoptions = array(
			'_transient_' . $key         => true,
			'_transient_timeout_' . $key => true,
			'some_other_option'          => true,
		);
		Tracks::check( self::ASSET );
		$this->assertSame( array( array( 'notoptions', array( 'some_other_option' => true ), 'options' ) ), $this->cache_set );
		// Notes that don't name the row are left as they are.
		$this->cache_set  = array();
		$this->notoptions = array( 'some_other_option' => true );
		Tracks::check( self::ASSET );
		$this->assertSame( array(), $this->cache_set );
	}

	public function test_with_a_persistent_object_cache_check_refetches_the_row_under_the_lock(): void {
		$held    = array();
		$fetched = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value ) use ( &$held ) {
				if ( isset( $held[ $key ] ) ) {
					return false;
				}
				$held[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group, $force = false ) use ( &$held, &$fetched ) {
				if ( 'transient' === $group ) {
					$fetched[] = array( $key, $force, isset( $held[ self::lock_key() ] ) );
					return false;
				}
				return $held[ $key ] ?? false;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group ) use ( &$held ) {
				$this->assertSame( 'cueflag', $group, 'only the lock: the pending row is never deleted from the shared cache' );
				unset( $held[ $key ] );
				return true;
			}
		);
		$this->pend_ids( array( 'Tx00de' ) );
		$this->set_status( 'Tx00de', 'ready' );
		$this->assertSame( array( 'Tx00de' => 'ready' ), Tracks::check( self::ASSET )['done'] );
		$this->assertSame( array( array( $this->pending_key(), true, true ) ), $fetched, 'forced, while holding the lock' );
		$this->assertSame( array(), $held, 'let go' );
	}

	public function test_a_new_track_schedules_the_first_check_a_minute_on_and_restarts_the_chain(): void {
		$at = time();
		$this->add( self::file() );
		$this->assert_next_check( 1, $at, 60 );
		// A chain already under way (here at its last try) starts again: still one per asset.
		$this->cron = array( array( time() + 500, Tracks::HOOK, array( self::ASSET, 3 ) ), array( time() + 5, Tracks::HOOK, array( self::OTHER, 2 ) ) );
		$this->add( self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ), self::file( 21, array( 'language' => 'nl', 'name' => 'NL' ) ) );
		$this->assertSame( array( array( self::OTHER, 2 ), array( self::ASSET, 1 ) ), array_column( $this->checks(), 1 ) );
		// A file that wasn't added schedules nothing.
		$this->cron = array();
		$this->add( self::file( 20, array( 'language' => 'en' ) ) ); // a conflict
		$this->assertSame( array(), $this->checks() );
	}

	public function test_the_checks_run_at_1_5_and_15_minutes_then_stop(): void {
		$this->add( self::file() );
		$this->assertSame( array( array( self::ASSET, 1 ) ), array_column( $this->checks(), 1 ) );
		$at = time();
		$this->run_next_check();
		$this->assert_next_check( 2, $at, 240 ); // 5 minutes after the add
		$at = time();
		$this->run_next_check();
		$this->assert_next_check( 3, $at, 600 ); // 15 minutes after the add
		$this->run_next_check();
		$this->assertSame( array(), $this->checks(), 'three tries, then the editor\'s list is left to it' );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		$this->assertSame( array( 60, 300, 900 ), array_values( Tracks::TRIES ) );
	}

	public function test_the_chain_makes_the_second_flush_on_the_next_try_then_stops(): void {
		$this->add( self::file() );
		$this->set_status( 'Tx00new1', 'ready' );
		$this->run_next_check(); // try 1: ready, flushed
		$this->assertSame( 1, $this->flushes( self::PB ) );
		$this->assertSame( array( array( self::ASSET, 2 ) ), array_column( $this->checks(), 1 ), 'one more try, for the second flush' );
		$this->refresh_due(); // the cron ran four minutes on
		$this->calls = array();
		$this->run_next_check();
		$this->assertSame( 2, $this->flushes( self::PB ) );
		$this->assertSame( 2, $this->flushes( self::PB2 ) );
		$this->assertSame( array(), $this->calls, 'nothing else pending: Mux isn\'t asked' );
		$this->assertSame( array(), $this->checks() );
		$this->assertArrayNotHasKey( $this->pending_key(), $this->transients );
	}

	public function test_a_track_ready_on_the_last_try_gets_one_extra_run_for_its_second_flush(): void {
		$this->add( self::file() );
		$this->run_next_check();
		$this->run_next_check();
		$this->set_status( 'Tx00new1', 'ready' );
		$at = time();
		$this->run_next_check(); // try 3: ready, flushed
		$this->assertSame( 1, $this->flushes( self::PB ) );
		$this->assert_next_check( 3, $at, Tracks::REFRESH_LAST );
		$this->refresh_due();
		$this->run_next_check();
		$this->assertSame( 2, $this->flushes( self::PB ) );
		$this->assertSame( array(), $this->checks() );
	}

	public function test_a_try_that_finds_nothing_stops_the_chain(): void {
		// The editor's list checked first, and nothing is left.
		$this->cron = array( array( time(), Tracks::HOOK, array( self::ASSET, 1 ) ) );
		$this->run_next_check();
		$this->assertSame( array(), $this->checks() );
		$this->assertSame( array(), $this->calls );
	}

	public function test_a_busy_try_runs_again_as_the_same_try(): void {
		$this->add( self::file() );
		$this->db->rows[ self::lock_key() ] = ( time() + 100 ) . ':' . str_repeat( 'b', 32 );
		$this->calls                        = array();
		$at                                 = time();
		$this->run_next_check();
		$this->assert_next_check( 1, $at, Tracks::HELD_RETRY );
		$this->assertSame( array(), $this->calls );
		// On the last try too: it isn't spent.
		$this->cron = array( array( time(), Tracks::HOOK, array( self::ASSET, 3 ) ) );
		$at         = time();
		$this->run_next_check();
		$this->assert_next_check( 3, $at, Tracks::HELD_RETRY );
		// The lock let go, try 3 runs for real, and the chain ends.
		$this->db->rows = array();
		$this->run_next_check();
		$this->assertSame( array(), $this->checks() );
		$this->assertSame( array( '/video/v1/assets/' . self::ASSET ), $this->sent( 'GET' ) );
	}

	public function test_a_held_try_runs_again_as_the_same_try(): void {
		$this->add( self::file() );
		$this->run_next_check(); // try 1: still preparing
		$this->hold_gets();
		$this->calls = array();
		$at          = time();
		$this->run_next_check(); // try 2, held
		$this->assert_next_check( 2, $at, Tracks::HELD_RETRY );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array( 'Tx00new1' ), $this->pending_now() );
		// The hold over, try 2 runs for real.
		unset( $this->transients[ 'cueflag_mux_' . self::env() . '__hold' ] );
		$this->run_next_check();
		$this->assertSame( array( array( self::ASSET, 3 ) ), array_column( $this->checks(), 1 ) );
	}

	public function test_a_held_chain_ends_when_the_row_expires(): void {
		$this->add( self::file() );
		$this->calls = array();
		$this->hold_gets();
		$this->run_next_check();
		$this->run_next_check();
		$this->assertSame( array( array( self::ASSET, 1 ) ), array_column( $this->checks(), 1 ), 'held, again and again' );
		$this->assertSame( HOUR_IN_SECONDS, $this->transients[ $this->pending_key() ]['ttl'], 'a held check never writes the row: it expires an hour after the add' );
		unset( $this->transients[ $this->pending_key() ] ); // the hour has passed
		$this->run_next_check();
		$this->assertSame( array(), $this->checks() );
		$this->assertSame( array(), $this->calls, 'Mux never asked while held, nor once the row was gone' );
	}

	public function test_a_failed_try_spends_it(): void {
		$this->add( self::file() );
		$this->fail = array( 'GET' => 503 );
		$this->run_next_check();
		$this->assertSame( array( array( self::ASSET, 2 ) ), array_column( $this->checks(), 1 ) );
	}

	public function test_a_try_never_stacks_a_second_chain(): void {
		$this->add( self::file() );
		// An add restarted the chain while this try ran: its try 1 is already waiting.
		$this->cron = array( array( time() + 60, Tracks::HOOK, array( self::ASSET, 1 ) ) );
		Tracks::scheduled( self::ASSET, 1 );
		$this->assertSame( array( array( self::ASSET, 1 ) ), array_column( $this->checks(), 1 ) );
	}

	public function test_a_check_that_cant_be_scheduled_is_logged_once_in_fixed_words(): void {
		Functions\when( 'wp_schedule_single_event' )->justReturn( false );
		$this->add( self::file(), self::file( 22, array( 'language' => 'fr', 'name' => 'Fran2', 'keep_both' => true ) ) );
		Tracks::scheduled( self::ASSET, 1 );
		Functions\when( 'wp_schedule_single_event' )->alias( static fn() => throw new \RuntimeException( 'cron drop-in: ' . self::ASSET ) );
		$this->assertSame( 'added', $this->add( self::file( 21, array( 'language' => 'nl', 'name' => 'NL' ) ) )['results'][0]['code'], 'a throwing cron loses no add' );
		$log = (string) file_get_contents( $this->log );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: a captions track check could not be scheduled' ) );
		$this->assertStringNotContainsString( self::ASSET, $log );
		$this->assertStringNotContainsString( 'Tx00', $log );
		Tracks::reset(); // a new request logs it again
		Functions\when( 'wp_schedule_single_event' )->alias( static fn() => new \WP_Error( 'schedule_event_false', 'x' ) );
		Tracks::scheduled( self::ASSET, 1 );
		$this->assertSame( 2, substr_count( (string) file_get_contents( $this->log ), 'Cueflag: a captions track check could not be scheduled' ) );
	}

	public function test_the_cron_arguments_are_checked_again(): void {
		$this->pend_ids( array( 'Tx00de' ) );
		foreach ( array( array( null, 1 ), array( 'a/b', 1 ), array( 42, 1 ), array( self::ASSET, 0 ), array( self::ASSET, 4 ), array( self::ASSET, '1' ), array( self::ASSET, null ) ) as $args ) {
			Tracks::scheduled( ...$args );
		}
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->checks() );
	}

	public function test_no_page_render_path_runs_the_checks(): void {
		// check() asks Mux: only these files may run it, and none of them renders a page.
		$allowed = array(
			'includes/Mux/Tracks.php',
			'includes/Plugin.php', // the cron hook
			// GET /cueflag/v1/mux/tracks/{id}: a REST route the block editor's Captions panel
			// calls (logged in, edit_posts), only when Tracks::has_pending() says a check has
			// something to do. REST requests never render a page.
			'includes/Mux/TrackRoutes.php',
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
			if ( preg_match( '/Tracks::(?:check|scheduled)\b|Tracks::class\s*,\s*[\'"](?:check|scheduled)[\'"]/i', $src ) ) {
				$callers[] = substr( $file->getPathname(), strlen( CUEFLAG_DIR ) );
			}
		}
		$this->assertContains( 'includes/Plugin.php', $callers );
		$this->assertContains( 'includes/Mux/TrackRoutes.php', $callers );
		$this->assertSame( array(), array_diff( $callers, $allowed ) );
	}

	public function test_messages_are_fixed_and_cover_every_code(): void {
		foreach ( Tracks::ERRORS as $code ) {
			$this->assertNotSame( '', Tracks::message( $code ), $code );
			$this->assertNotSame( Client::message( 'bad_response' ), Tracks::message( $code ), $code );
		}
		$this->assertSame( Client::message( 'read_only' ), Tracks::message( 'read_only' ), 'Client\'s codes keep Client\'s words' );
		$this->assertSame( Client::message( 'bad_response' ), Tracks::message( 'no such code' ) );
	}
}
