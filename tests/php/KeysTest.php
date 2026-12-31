<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Admin;
use Cueflag\Bunny;
use Cueflag\Fetch;
use Cueflag\KeyForms;
use Cueflag\Keys;
use Cueflag\Mux;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** Keys saved from the settings page: the encrypted store, the classes that read it, and the forms. Every key is made up. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class KeysTest extends TestCase {
	private const ID     = '11111111-2222-4333-8444-55555555abcd';
	private const SECRET = 'MadeUpSecret/For+Tests0123456789abcdefghijklmnopqrstuvwxyzABCDEF012345678';
	private const BUNNY  = 'aaaaaaaa-bbbb-cccc-ddddddddddddd-eeee-ffff';
	private const KEY    = 'Test-only-AUTH_KEY-0123456789-abcdefghijklmnopqrstuvwxyz';
	private const SALT   = 'Test-only-AUTH_SALT-0123456789-abcdefghijklmnopqrstuvwxyz';

	/** @var array<string, mixed> */
	private array $options = array();
	/** @var array<string, mixed> option => what update_option() was told about autoloading */
	private array $autoload = array();
	/** @var array<string, mixed> */
	private array $transients = array();
	private int $blog = 1;
	/** @var array<string, array<callable>> */
	private array $added = array();
	private string $log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->log = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		ini_set( 'error_log', $this->log );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias( function ( $name, $value, $autoload = null ) {
			$this->options[ $name ]  = $value;
			$this->autoload[ $name ] = $autoload;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( function ( $name ) {
			unset( $this->options[ $name ] );
			return true;
		} );
		Functions\when( 'get_transient' )->alias( fn( $name ) => $this->transients[ $name ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $name, $value ) {
			$this->transients[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function ( $name ) {
			unset( $this->transients[ $name ] );
			return true;
		} );
		Functions\when( 'get_current_blog_id' )->alias( fn() => $this->blog );
		Functions\when( 'wp_unslash' )->alias( 'stripslashes' );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://site.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $url ) => $url . '&' . $k . '=' . $v );
	}

	/** Lets the four keys' filters run, as WordPress would: Brain Monkey only records them. */
	private function real_filters(): void {
		foreach ( array( 'cueflag_mux_credentials', 'cueflag_signer', 'cueflag_bunny_credentials', 'cueflag_bunny_signer' ) as $name ) {
			$this->added[ $name ] = array();
			Filters\expectAdded( $name )->zeroOrMoreTimes()->whenHappen( function ( $callback ) use ( $name ) {
				$this->added[ $name ][] = $callback;
			} );
			Filters\expectRemoved( $name )->zeroOrMoreTimes()->whenHappen( function ( $callback ) use ( $name ) {
				$this->added[ $name ] = array_filter( $this->added[ $name ], static fn( $c ) => $c !== $callback );
			} );
			Filters\expectApplied( $name )->zeroOrMoreTimes()->andReturnUsing( fn( $value ) => array_reduce( $this->added[ $name ], static fn( $v, $c ) => $c( $v ), $value ) );
		}
	}

	protected function tearDown(): void {
		unlink( $this->log );
		parent::tearDown();
	}

	private static function salts(): void {
		define( 'AUTH_KEY', self::KEY );
		define( 'AUTH_SALT', self::SALT );
	}

	private static function pem(): string {
		$key = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		openssl_pkey_export( $key, $pem );
		return $pem;
	}

	/** Nothing that was stored, logged or printed holds any of these. */
	private function assert_nowhere( string $text, string ...$secrets ): void {
		foreach ( $secrets as $secret ) {
			foreach ( array( $secret, base64_encode( $secret ), substr( $secret, 0, 20 ), rawurlencode( $secret ) ) as $form ) {
				$this->assertFalse( str_contains( $text, $form ), 'a key shows' );
			}
		}
	}

	private static function flush(): void {
		Mux\Credentials::reset();
		Mux\Signer::reset();
		Bunny\Credentials::reset();
		Bunny\Signer::reset();
	}

	// The store.

	public function test_what_is_saved_comes_back_encrypted_and_never_autoloaded(): void {
		self::salts();
		$parts = array( 'id' => self::ID, 'secret' => self::SECRET );
		$this->assertTrue( Keys::save( Keys::MUX_TOKEN, $parts ) );
		$this->assertSame( $parts, Keys::read( Keys::MUX_TOKEN, $locked ) );
		$this->assertFalse( $locked );
		$this->assertSame( 'abcd', Keys::hint( Keys::MUX_TOKEN ) );
		$this->assertFalse( $this->autoload[ Keys::OPTION ] );
		$this->assertSame( array( Keys::OPTION ), array_keys( $this->options ), 'never in cueflag_settings' );
		$this->assert_nowhere( (string) json_encode( $this->options, JSON_UNESCAPED_SLASHES ), self::ID, self::SECRET );
		$first = $this->options[ Keys::OPTION ];
		Keys::save( Keys::MUX_TOKEN, $parts );
		$this->assertNotSame( $first, $this->options[ Keys::OPTION ], 'a new nonce every time' );
		Keys::remove( Keys::MUX_TOKEN );
		$this->assertSame( array(), $this->options );
		$this->assertNull( Keys::read( Keys::MUX_TOKEN, $locked ) );
		$this->assertFalse( $locked );
	}

	public function test_only_the_known_services_and_parts_are_saved(): void {
		self::salts();
		$this->assertFalse( Keys::save( 'other', array( 'secret' => 'x' ) ) );
		$this->assertFalse( Keys::save( Keys::MUX_TOKEN, array( 'secret' => 'x' ) ) );
		$this->assertFalse( Keys::save( Keys::BUNNY_API, array( 'secret' => 'x', 'more' => 'y' ) ) );
		$this->assertSame( array(), $this->options );
	}

	/** @return iterable<string, array{?string, ?string}> */
	public static function bad_salts(): iterable {
		yield 'none' => array( null, null );
		yield 'one missing' => array( self::KEY, null );
		yield 'the sample file’s' => array( 'put your unique phrase here', 'put your unique phrase here' );
		yield 'short' => array( 'short', self::SALT );
		yield 'the same twice' => array( self::KEY, self::KEY );
	}

	#[DataProvider( 'bad_salts' )]
	public function test_without_security_keys_of_its_own_nothing_is_saved( ?string $key, ?string $salt ): void {
		if ( null !== $key ) {
			define( 'AUTH_KEY', $key );
		}
		if ( null !== $salt ) {
			define( 'AUTH_SALT', $salt );
		}
		$this->assertSame( 'salts', Keys::unavailable() );
		$this->assertFalse( Keys::save( Keys::BUNNY_API, array( 'secret' => self::BUNNY ) ) );
		$this->assertSame( array(), $this->options );
	}

	public function test_a_box_opens_only_in_its_own_place_and_unchanged(): void {
		self::salts();
		Keys::save( Keys::BUNNY_API, array( 'secret' => self::BUNNY ) );
		$box = $this->options[ Keys::OPTION ][ Keys::BUNNY_API ];
		// Another service's place.
		$this->options[ Keys::OPTION ][ Keys::BUNNY_TOKEN ] = $box;
		$this->assertNull( Keys::read( Keys::BUNNY_TOKEN, $locked ) );
		$this->assertTrue( $locked );
		// Another site of the network.
		$this->blog = 2;
		$this->assertNull( Keys::read( Keys::BUNNY_API, $locked ) );
		$this->assertTrue( $locked );
		$this->blog = 1;
		$this->assertNotNull( Keys::read( Keys::BUNNY_API ) );
		// Changed, cut short, or not a box at all.
		$raw     = (string) base64_decode( substr( $box, 3 ), true );
		$raw[30] = chr( ord( $raw[30] ) ^ 1 );
		foreach ( array( 'v1:' . base64_encode( $raw ), substr( $box, 0, 20 ), 'v2:' . substr( $box, 3 ), 'v1:', 'plain' ) as $bad ) {
			$this->options[ Keys::OPTION ][ Keys::BUNNY_API ] = $bad;
			$this->assertNull( Keys::read( Keys::BUNNY_API, $locked ), $bad );
			$this->assertTrue( $locked, $bad );
			$this->assertSame( '', Keys::hint( Keys::BUNNY_API ) );
		}
		foreach ( array( '', array( 'x' ), 5 ) as $damaged ) {
			$this->options[ Keys::OPTION ] = array( Keys::BUNNY_API => $damaged );
			$this->assertNull( Keys::read( Keys::BUNNY_API, $locked ) );
			$this->assertTrue( $locked, 'damaged, not "nothing saved"' );
		}
		foreach ( array( 'text', '', 5 ) as $damaged ) {
			$this->options[ Keys::OPTION ] = $damaged;
			$this->assertNull( Keys::read( Keys::BUNNY_TOKEN, $locked ) );
			$this->assertTrue( $locked, 'the whole option damaged' );
		}
		foreach ( array( array(), false ) as $other ) {
			$this->options[ Keys::OPTION ] = $other;
			$this->assertNull( Keys::read( Keys::BUNNY_API, $locked ) );
			$this->assertFalse( $locked );
		}
		$this->assertSame( 1, substr_count( (string) file_get_contents( $this->log ), 'a key saved in Settings can’t be read' ), 'logged once an hour' );
	}

	// The classes that read it.

	public function test_the_four_classes_read_a_saved_key(): void {
		self::salts();
		$pem = self::pem();
		$this->options['cueflag_settings'] = array( 'bunny_library' => '12345', 'bunny_zone' => 'vz-abc-123' );
		Keys::save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => self::SECRET ) );
		Keys::save( Keys::MUX_SIGNING, array( 'id' => 'KID0123456789abcdefWXYZ', 'secret' => base64_encode( $pem ) ) );
		Keys::save( Keys::BUNNY_API, array( 'secret' => self::BUNNY ) );
		Keys::save( Keys::BUNNY_TOKEN, array( 'secret' => self::BUNNY ) );
		$this->assertSame( 'saved', Mux\Credentials::origin() );
		$this->assertSame( 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), Mux\Credentials::from_config()?->authorization() );
		$this->assertSame( 'saved', Mux\Signer::origin() );
		$this->assertSame( 'KID0123456789abcdefWXYZ', Mux\Signer::from_config()?->kid() );
		$this->assertNotNull( Bunny\Credentials::from_config() );
		$this->assertSame( '', Bunny\Credentials::problem() );
		$this->assertSame( 'saved', Bunny\Signer::origin() );
		// Another site of the network has its own, or none.
		$this->blog    = 2;
		$this->options = array();
		$this->assertNull( Mux\Credentials::from_config() );
		$this->assertNull( Mux\Signer::from_config() );
		$this->assertNull( Bunny\Credentials::from_config() );
		$this->assertNull( Bunny\Signer::from_config() );
	}

	public function test_wp_config_wins_even_when_what_it_has_is_unusable(): void {
		self::salts();
		$this->options['cueflag_settings'] = array( 'bunny_library' => '12345', 'bunny_zone' => 'vz-abc-123' );
		Keys::save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => self::SECRET ) );
		Keys::save( Keys::MUX_SIGNING, array( 'id' => 'KID0123456789abcdefWXYZ', 'secret' => base64_encode( self::pem() ) ) );
		Keys::save( Keys::BUNNY_API, array( 'secret' => self::BUNNY ) );
		Keys::save( Keys::BUNNY_TOKEN, array( 'secret' => self::BUNNY ) );
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID ); // the secret forgotten
		define( 'CUEFLAG_MUX_SIGNING_KEY', 'not a key' );
		define( 'CUEFLAG_BUNNY_API_KEY', '' );
		define( 'CUEFLAG_BUNNY_TOKEN_KEY', '' );
		self::flush();
		$this->assertNull( Mux\Credentials::from_config() );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_SECRET', Mux\Credentials::problem() );
		$this->assertNull( Mux\Signer::from_config() );
		$this->assertNotSame( '', Mux\Signer::problem() );
		$this->assertNull( Bunny\Credentials::from_config() );
		$this->assertSame( 'key', Bunny\Credentials::problem() );
		$this->assertNull( Bunny\Signer::from_config() );
		foreach ( array_keys( Keys::PARTS ) as $service ) {
			$this->assertTrue( KeyForms::in_config( $service ) );
			$html = $this->shown( $service );
			$this->assertStringContainsString( 'wp-config.php comes first', $html );
			$this->assertStringContainsString( 'value="cueflag_remove_key"', $html );
			$this->assertStringNotContainsString( 'value="cueflag_save_key"', $html );
		}
	}

	public function test_a_locked_key_says_so_and_a_private_bunny_library_stays_private(): void {
		self::salts();
		$this->options['cueflag_settings'] = array( 'bunny_library' => '12345', 'bunny_zone' => 'vz-abc-123' );
		$this->options[ Keys::OPTION ]     = array_fill_keys( array_keys( Keys::PARTS ), 'v1:' . base64_encode( str_repeat( 'x', 90 ) ) );
		$this->assertNull( Mux\Credentials::from_config() );
		$this->assertSame( Keys::LOCKED, Mux\Credentials::problem() );
		$this->assertNull( Mux\Signer::from_config() );
		$this->assertSame( Keys::LOCKED, Mux\Signer::problem() );
		$this->assertNull( Bunny\Credentials::from_config() );
		$this->assertSame( Keys::LOCKED, Bunny\Credentials::problem() );
		$this->assertNull( Bunny\Signer::from_config() );
		$this->assertTrue( Bunny\Signer::problem() );
		$this->assertFalse( Bunny\Signer::failed() );
		$this->assertTrue( Bunny\Signer::is_private( 'bunny:vz-abc-123/11111111-2222-4333-8444-555555555555' ), 'fail closed' );
		$this->assertStringContainsString( 'can’t be read any more', $this->shown( Keys::MUX_TOKEN ) );
		$this->assertStringContainsString( '<details open>', $this->shown( Keys::MUX_TOKEN ) );
	}

	// The forms.

	private function shown( string $service, mixed $notice = null ): string {
		ob_start();
		KeyForms::show( $service, $notice );
		return (string) ob_get_clean();
	}

	/** Posts to a handler; the notice it went back with, or what stopped it. */
	private function post( string $handler, array $post, bool $can = true, bool $nonce = true, string $method = 'POST' ): string {
		self::flush();
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST                     = array_map( static fn( $v ) => is_array( $v ) ? array_map( static fn( $x ) => is_string( $x ) ? addslashes( $x ) : $x, $v ) : $v, $post );
		$_REQUEST                  = $_POST;
		$action                    = array( 'save' => KeyForms::SAVE, 'remove' => KeyForms::REMOVE, 'test' => KeyForms::TEST )[ $handler ];
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $can && 'manage_options' === $cap );
		Functions\when( 'check_admin_referer' )->alias( static function ( $given ) use ( $nonce, $action, $post ) {
			if ( ! $nonce || $action . '_' . $post['service'] !== $given ) {
				throw new \RuntimeException( 'died: nonce' );
			}
			return 1;
		} );
		Functions\when( 'wp_die' )->alias( static function ( $m = '', $t = '', $args = array() ) {
			throw new \RuntimeException( 'died: ' . ( $args['response'] ?? 0 ) );
		} );
		$to = '';
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) use ( &$to ) {
			$to = $url;
			return true;
		} );
		KeyForms::$stop = static function (): void {
			throw new \RuntimeException( 'exit' );
		};
		try {
			KeyForms::$handler();
		} catch ( \RuntimeException $e ) {
			if ( 'exit' !== $e->getMessage() ) {
				return $e->getMessage();
			}
		} finally {
			KeyForms::$stop = null;
		}
		$this->assert_nowhere( $to, self::SECRET, self::BUNNY, self::ID );
		return preg_match( '/cueflag_notice=key_' . $post['service'] . '_(\w+)#cueflag-key-' . $post['service'] . '-result$/', $to, $m ) ? $m[1] : $to;
	}

	private function mux_answers( int $status, string $body = '{}' ): void {
		Functions\when( 'wp_remote_request' )->justReturn( array( 'status' => $status, 'body' => $body ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['status'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
	}

	/** @return iterable<string, array{int, string}> */
	public static function mux_words(): iterable {
		yield 'read and write' => array( 404, 'read_write' );
		yield 'read only' => array( 403, 'read_only' );
		yield 'refused' => array( 401, 'refused' );
		yield 'down' => array( 500, 'kept_unsure' );
	}

	#[DataProvider( 'mux_words' )]
	public function test_a_mux_token_is_saved_and_tried_at_once( int $status, string $word ): void {
		self::salts();
		$this->real_filters();
		$this->mux_answers( $status );
		$old = array( 'id' => self::ID, 'secret' => 'TheSecretThatWorks0123456789abcdefghijklmnopqrstuvwxyzABCDEF0123456789' );
		Keys::save( Keys::MUX_TOKEN, $old );
		$this->assertSame( $word, $this->post( 'save', array( 'service' => Keys::MUX_TOKEN, 'cueflag_key' => array( 'id' => ' ' . self::ID . "\n", 'secret' => self::SECRET ) ) ) );
		$this->assertSame( in_array( $word, array( 'refused', 'kept_unsure' ), true ) ? $old : array( 'id' => self::ID, 'secret' => self::SECRET ), Keys::read( Keys::MUX_TOKEN ), 'only a token that works replaces one that is there' );
		$this->assertSame( array(), $this->added['cueflag_mux_credentials'], 'no filter stays behind' );
		$this->assertArrayNotHasKey( 'cueflag_key', $_POST );
		$this->assertArrayNotHasKey( 'cueflag_key', $_REQUEST );
		$this->assert_nowhere( (string) file_get_contents( $this->log ), self::SECRET, self::ID );
		$html = $this->shown( Keys::MUX_TOKEN, 'key_mux_token_' . $word );
		$this->assertStringContainsString( 'id="cueflag-key-mux_token-result"', $html );
		$this->assertStringContainsString( 'ending in abcd', $html );
		$this->assert_nowhere( $html, self::SECRET, self::ID );
		$this->assertSame( 'removed', $this->post( 'remove', array( 'service' => Keys::MUX_TOKEN ) ) );
		$this->assertFalse( Keys::saved( Keys::MUX_TOKEN ) );
	}

	public function test_what_isn_t_a_key_is_refused_and_leaves_the_saved_one(): void {
		self::salts();
		Keys::save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => self::SECRET ) );
		$before = $this->options;
		$save   = fn( string $service, mixed $key ) => $this->post( 'save', array( 'service' => $service, 'cueflag_key' => $key ) );
		$this->assertSame( 'bad_id', $save( Keys::MUX_TOKEN, array( 'id' => 'x y', 'secret' => self::SECRET ) ) );
		$this->assertSame( 'bad_id', $save( Keys::MUX_TOKEN, array( 'secret' => self::SECRET ) ) );
		$this->assertSame( 'bad_secret', $save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => "a\nb" ) ) );
		$this->assertSame( 'bad_secret', $save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => array( 'x' ) ) ) );
		$this->assertSame( 'bad_id', $save( Keys::MUX_TOKEN, 'text' ) );
		$this->assertSame( 'bad_secret', $save( Keys::MUX_SIGNING, array( 'id' => 'KID0123456789abcdefWXYZ', 'secret' => 'bm90IGEga2V5' ) ) );
		$this->assertSame( 'bad_secret', $save( Keys::BUNNY_API, array( 'secret' => 'with a space' ) ) );
		$this->assertSame( 'bad_secret', $save( Keys::BUNNY_TOKEN, array( 'secret' => str_repeat( 'a', 20000 ) ) ) );
		$this->assertSame( $before, $this->options );
	}

	public function test_only_an_administrator_s_own_post_does_anything(): void {
		self::salts();
		$post = array( 'service' => Keys::BUNNY_API, 'cueflag_key' => array( 'secret' => self::BUNNY ) );
		foreach ( array( 'save', 'remove', 'test' ) as $handler ) {
			$this->assertSame( 'died: 405', $this->post( $handler, $post, true, true, 'GET' ) );
			$this->assertSame( 'died: 403', $this->post( $handler, $post, false ) );
			$this->assertSame( 'died: nonce', $this->post( $handler, $post, true, false ) );
			if ( 'save' === $handler ) {
				$this->assertArrayNotHasKey( 'cueflag_key', $_POST, 'cleared, though the form was refused' );
			}
			$this->assertSame( 'died: 400', $this->post( $handler, array( 'service' => 'other' ) ) );
			$this->assertSame( 'died: 400', $this->post( $handler, array( 'service' => array( 'mux_token' ) ) ) );
		}
		$this->assertSame( array(), $this->options );
		// A key in wp-config.php: nothing to save here.
		define( 'CUEFLAG_BUNNY_API_KEY', self::BUNNY );
		$this->assertSame( 'failed', $this->post( 'save', $post ) );
		$this->assertSame( array(), $this->options );
	}

	/** @return iterable<string, array{int, string}> */
	public static function play_words(): iterable {
		yield 'plays' => array( 200, 'plays' );
		yield 'forbidden' => array( 403, 'wrong' );
		yield 'bad request' => array( 400, 'no_answer' );
		yield 'down' => array( 503, 'no_answer' );
	}

	#[DataProvider( 'play_words' )]
	public function test_a_signing_key_is_tried_on_a_signed_video( int $status, string $word ): void {
		self::salts();
		$this->real_filters();
		$this->mux_answers( 200, (string) json_encode( array( 'data' => array(
			array( 'id' => 'assetPublic00000000001', 'status' => 'ready', 'playback_ids' => array( array( 'id' => 'publicPlayback0000001', 'policy' => 'public' ) ) ),
			array( 'id' => 'assetSigned00000000001', 'status' => 'ready', 'playback_ids' => array( array( 'id' => 'signedPlayback0000001', 'policy' => 'signed' ) ) ),
		) ) ) );
		$asked          = array();
		Fetch::$resolver = static fn() => array( '93.184.215.14' );
		Fetch::$fake     = static function ( string $url ) use ( &$asked, $status ) {
			$asked[] = $url;
			return array( 'ok' => 200 === $status, 'status' => $status, 'body' => '', 'error' => '' );
		};
		$key = array( 'service' => Keys::MUX_SIGNING, 'cueflag_key' => array( 'id' => 'KID0123456789abcdefWXYZ', 'secret' => self::pem() ) );
		$this->assertSame( 'untried', $this->post( 'save', $key ), 'no Mux token yet: nothing to try it with' );
		$this->assertSame( 'no_token', $this->post( 'test', array( 'service' => Keys::MUX_SIGNING ) ) );
		Keys::save( Keys::MUX_TOKEN, array( 'id' => self::ID, 'secret' => self::SECRET ) );
		$this->assertSame( $word, $this->post( 'test', array( 'service' => Keys::MUX_SIGNING ) ) );
		$this->assertCount( 1, $asked );
		$this->assertStringStartsWith( 'https://stream.mux.com/signedPlayback0000001.m3u8?token=', $asked[0] );
		// Another key, saved over it: kept out when Mux refuses it.
		$old = $this->options[ Keys::OPTION ][ Keys::MUX_SIGNING ];
		$key['cueflag_key'] = array( 'id' => 'AnotherKid0123456789', 'secret' => self::pem() );
		$kept = array( 'wrong' => 'kept', 'no_answer' => 'kept_unsure' )[ $word ] ?? $word;
		$this->assertSame( $kept, $this->post( 'save', $key ) );
		$this->assertStringContainsString( '"kid":"AnotherKid0123456789"', (string) base64_decode( strtr( explode( '.', explode( 'token=', $asked[1] )[1] )[0], '-_', '+/' ) ), 'the new key was tried, not the saved one' );
		$this->assertSame( $kept !== $word, $old === $this->options[ Keys::OPTION ][ Keys::MUX_SIGNING ] );
		// With nothing to lose, it is saved, and the answer says what is wrong.
		Keys::remove( Keys::MUX_SIGNING );
		$this->assertSame( array( 'wrong' => 'saved_wrong', 'no_answer' => 'saved_unsure' )[ $word ] ?? $word, $this->post( 'save', $key ) );
		$this->assertTrue( Keys::saved( Keys::MUX_SIGNING ) );
	}

	public function test_a_key_from_a_plugin_comes_first_and_the_page_says_so(): void {
		self::salts();
		Keys::save( Keys::BUNNY_TOKEN, array( 'secret' => self::BUNNY ) );
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( new Mux\Credentials( self::ID, self::SECRET ) );
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Mux\Signer( 'KID0123456789abcdefWXYZ', Mux\Signer::parse_key( self::pem() ) ) );
		Filters\expectApplied( 'cueflag_bunny_credentials' )->andReturn( new Bunny\Credentials( '12345', self::BUNNY ) );
		Filters\expectApplied( 'cueflag_bunny_signer' )->andReturn( new Bunny\Signer( self::BUNNY ) );
		foreach ( array_keys( Keys::PARTS ) as $service ) {
			$html = $this->shown( $service );
			$this->assertStringContainsString( 'A plugin on this site supplies this key', $html );
			$this->assertStringNotContainsString( 'value="cueflag_save_key"', $html );
			$this->assertSame( Keys::BUNNY_TOKEN === $service, str_contains( $html, 'value="cueflag_remove_key"' ) );
		}
		$this->assertSame( 'failed', $this->post( 'save', array( 'service' => Keys::BUNNY_API, 'cueflag_key' => array( 'secret' => self::BUNNY ) ) ) );
	}

	public function test_a_plugin_s_callback_that_fails_still_keeps_the_forms_away(): void {
		self::salts();
		foreach ( array( 'cueflag_mux_credentials', 'cueflag_signer', 'cueflag_bunny_credentials', 'cueflag_bunny_signer' ) as $name ) {
			Filters\expectApplied( $name )->andReturnUsing( static fn() => throw new \RuntimeException( 'x' ) );
		}
		foreach ( array_keys( Keys::PARTS ) as $service ) {
			$this->assertStringNotContainsString( 'value="cueflag_save_key"', $this->shown( $service ), $service );
		}
	}

	public function test_a_signer_whose_filter_throws_on_one_site_isnt_another_s(): void {
		self::salts();
		Keys::save( Keys::MUX_SIGNING, array( 'id' => 'KID0123456789abcdefWXYZ', 'secret' => self::pem() ) );
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing( function ( $signer ) {
			if ( 2 === $this->blog ) {
				throw new \RuntimeException( 'x' );
			}
			return $signer;
		} );
		$this->assertNotNull( \Cueflag\Tokens::signer() );
		$this->blog = 2;
		$this->assertNull( \Cueflag\Tokens::signer() );
		$this->assertNull( \Cueflag\Tokens::signer(), 'nor on the second call' );
		$this->assertStringContainsString( 'A plugin on this site supplies this key', $this->shown( Keys::MUX_SIGNING ), 'a callback that throws is still the one' );
	}

	public function test_with_the_mux_token_locked_a_video_of_unknown_policy_is_not_page_cached(): void {
		self::salts();
		$this->assertFalse( \Cueflag\Resolver::resolve( array( 'playback_id' => 'abc123' ) )->pending );
		$this->options[ Keys::OPTION ] = array( Keys::MUX_TOKEN => 'v1:damaged' );
		self::flush();
		$this->assertTrue( \Cueflag\Resolver::resolve( array( 'playback_id' => 'abc123' ) )->pending );
	}

	public function test_a_bunny_key_is_tried_once_the_library_is_known(): void {
		self::salts();
		$this->real_filters();
		$post = array( 'service' => Keys::BUNNY_API, 'cueflag_key' => array( 'secret' => self::BUNNY ) );
		$this->assertSame( 'incomplete', $this->post( 'save', $post ) );
		$this->options['cueflag_settings'] = array( 'bunny_library' => '12345', 'bunny_zone' => 'vz-abc-123' );
		$this->mux_answers( 200, '{"items":[],"totalItems":0}' );
		$this->assertSame( 'browses', $this->post( 'save', $post ) );
		$this->mux_answers( 401 );
		$this->assertSame( 'refused', $this->post( 'save', $post ), 'not the page the key before had seen' );
		$this->assertSame( 'saved', $this->post( 'save', array( 'service' => Keys::BUNNY_TOKEN, 'cueflag_key' => array( 'secret' => self::BUNNY ) ) ) );
	}

	public function test_the_forms_hold_no_value_and_say_what_they_are_for(): void {
		self::salts();
		foreach ( Keys::PARTS as $service => $parts ) {
			$html = $this->shown( $service );
			$this->assertSame( count( $parts ), substr_count( $html, 'name="cueflag_key[' ) );
			$this->assertSame( 0, preg_match( '/<(?:input|textarea)[^>]*name="cueflag_key\[[^>]*value=/', $html ) );
			$this->assertStringContainsString( 'value="nonce-cueflag_save_key_' . $service . '"', $html );
			$this->assertStringNotContainsString( 'cueflag_remove_key', $html, 'nothing to remove yet' );
			$this->assertStringNotContainsString( 'https, so', $html );
			$this->assertSame( substr_count( $html, '<form ' ), substr_count( $html, '</form>' ) );
			$this->assertSame( substr_count( $html, '<details' ), substr_count( $html, '</details>' ) );
		}
		Functions\when( 'is_ssl' )->justReturn( false );
		$this->assertStringContainsString( 'This page isn’t on https', $this->shown( Keys::MUX_TOKEN ) );
	}

	public function test_an_answer_is_one_of_the_fixed_ones(): void {
		self::salts();
		foreach ( array( 'key_mux_token_<b>', 'key_bunny_api_saved', 'key_mux_token_', array( 'x' ), 'saved' ) as $notice ) {
			$this->assertStringNotContainsString( '-result"', $this->shown( Keys::MUX_TOKEN, $notice ) );
		}
	}

	public function test_no_form_is_inside_another_on_any_tab(): void {
		self::salts();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'settings_fields' )->justReturn( null );
		Functions\when( 'submit_button' )->justReturn( null );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		foreach ( array( 'mux', 'sources' ) as $tab ) {
			$_GET['tab'] = $tab;
			ob_start();
			Admin::page();
			$html = (string) ob_get_clean();
			preg_match_all( '#<(/?)form\b#', $html, $m );
			$this->assertGreaterThan( 4, count( $m[1] ) );
			foreach ( $m[1] as $i => $slash ) {
				$this->assertSame( 0 === $i % 2 ? '' : '/', $slash, "$tab: form tag $i" );
			}
		}
	}
}
