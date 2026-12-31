<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Bunny\Signer;
use Cueflag\Captions;
use Cueflag\Fetch;
use Cueflag\Resolver;
use Cueflag\Resource;
use Cueflag\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Private Bunny videos. Fake keys only. Assertions about a key use str_contains() with
 * assertFalse(), so a failure never prints it.
 */
final class BunnySignerTest extends TestCase {
	private const KEY   = 'fake-bunny-token-key-0123456789ab';
	private const VIDEO = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
	private const MEDIA = 'bunny:vz-1/' . self::VIDEO;
	private const URL   = 'https://vz-1.b-cdn.net/' . self::VIDEO . '/playlist.m3u8';

	/** @var array<string, mixed> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $k, $v ) {
			$this->transients[ $k ] = $v;
			return true;
		} );
	}

	private function with_signer(): void {
		Filters\expectApplied( 'cueflag_bunny_signer' )->andReturn( new Signer( self::KEY ) );
	}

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

	private static function resource( string $media = self::MEDIA, bool $signed = true ): Resource {
		return new Resource( 10, $media, '', '', false, $signed );
	}

	/** Bunny's own published answer (BunnyCDN.TokenAuthentication, e2e/vectors.json, "path_only"). */
	public function test_the_formula_gives_bunny_s_published_token(): void {
		$segment = ( new \ReflectionMethod( Signer::class, 'segment' ) )->invoke( null, 'SecurityKey', '/abc', 1598024587 );
		$this->assertSame( 'bcdn_token=HS256-uVZvT3SbEoVKYJyDJgbcsDmSFf73cv-uNUVaJiKWpbQ&token_path=%2Fabc&expires=1598024587', $segment );
	}

	public function test_a_token_opens_the_video_s_folder_only(): void {
		$token = ( new Signer( self::KEY ) )->token( self::MEDIA, 2000 );
		$this->assertMatchesRegularExpression( '~^bcdn_token=HS256-[A-Za-z0-9_-]{43}&token_path=%2F' . self::VIDEO . '%2F&expires=2000$~D', $token );
		$this->assertSame( 'https://vz-1.b-cdn.net/' . $token . '/' . self::VIDEO . '/thumbnail.jpg', Signer::url( self::MEDIA, $token, 'thumbnail.jpg' ) );
		$this->assertNotSame( $token, ( new Signer( self::KEY ) )->token( self::MEDIA, 2001 ) );
		$this->assertNotSame( $token, ( new Signer( strrev( self::KEY ) ) )->token( self::MEDIA, 2000 ) );
	}

	public static function bad_media(): array {
		return array(
			'mux'        => array( 'mux:abc', 2000 ),
			'a file'     => array( 'file:' . str_repeat( 'a', 32 ), 2000 ),
			'a path'     => array( 'bunny:vz-1/' . self::VIDEO . '/../x', 2000 ),
			'a new line' => array( self::MEDIA . "\n", 2000 ),
			'no video'   => array( 'bunny:vz-1/', 2000 ),
			'no expiry'  => array( self::MEDIA, 0 ),
		);
	}

	#[DataProvider( 'bad_media' )]
	public function test_anything_else_is_not_signed( string $media, int $exp ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Signer( self::KEY ) )->token( $media, $exp );
	}

	public function test_only_the_site_s_own_zone_is_private_and_only_with_a_key(): void {
		$this->assertFalse( Signer::is_private( self::MEDIA ) ); // no key
		Signer::reset();
		$this->with_signer();
		$this->assertTrue( Signer::is_private( self::MEDIA ) );
		$this->assertFalse( Signer::is_private( 'bunny:vz-2/' . self::VIDEO ) );
		$this->assertFalse( Signer::is_private( 'mux:abc' ) );
		$this->assertFalse( Signer::is_private( '' ) );
	}

	public function test_a_private_video_resolves_signed_without_its_thumbnail(): void {
		$this->with_signer();
		$media = Resolver::resolve( array( 'playback_id' => self::URL, 'signed' => 'off' ) );
		$this->assertTrue( $media->signed ); // the library's privacy, not a switch
		$this->assertSame( '', $media->thumbnail );
		$this->assertSame( self::MEDIA, $media->key() ); // unchanged: progress survives
		$other = Resolver::resolve( array( 'playback_id' => str_replace( 'vz-1', 'vz-2', self::URL ), 'signed' => 'on' ) );
		$this->assertFalse( $other->signed );
		$this->assertStringContainsString( 'thumbnail.jpg', $other->thumbnail );
	}

	public function test_tokens_for_a_private_video(): void {
		$this->with_signer();
		$tokens = Tokens::issue( self::resource(), 7, 1000 );
		$this->assertSame( array( 'video', 'thumbnail', 'storyboard', 'exp', 'ttl' ), array_keys( $tokens ) );
		$this->assertSame( array( '', '', 15400, 14400 ), array( $tokens['thumbnail'], $tokens['storyboard'], $tokens['exp'], $tokens['ttl'] ) );
		$this->assertStringEndsWith( '&expires=15400', $tokens['video'] );
		$this->assertTrue( Tokens::can_sign( self::MEDIA ) );
		$this->assertNull( Tokens::issue( self::resource( signed: false ), 7, 1000 ) );
		$this->assertNull( Tokens::issue( self::resource( 'bunny:vz-2/' . self::VIDEO ), 7, 1000 ) ); // another library: not our key
		$this->assertFalse( Tokens::can_sign( 'bunny:vz-2/' . self::VIDEO ) );
	}

	public function test_a_callback_that_throws_fails_closed_and_logs_its_class_only(): void {
		Filters\expectApplied( 'cueflag_bunny_signer' )->andThrow( new \RuntimeException( 'secret detail' ) );
		$log = self::logged( function (): void {
			$this->assertTrue( Signer::is_private( self::MEDIA ) ); // still private, never printed bare
			$this->assertNull( Tokens::issue( self::resource(), 7 ) );
			$this->assertFalse( Tokens::can_sign( self::MEDIA ) );
		} );
		$this->assertSame( 1, substr_count( $log, 'RuntimeException' ) );
		$this->assertStringNotContainsString( 'secret detail', $log );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constant(): void {
		define( 'CUEFLAG_BUNNY_TOKEN_KEY', self::KEY );
		$this->assertInstanceOf( Signer::class, Signer::from_config() );
		$this->assertSame( 'constants', Signer::origin() );
		$this->assertFalse( Signer::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_broken_constant_fails_closed_and_is_logged_once_without_its_value(): void {
		define( 'CUEFLAG_BUNNY_TOKEN_KEY', 'too short' );
		$log = self::logged( function (): void {
			for ( $i = 0; $i < 3; $i++ ) { // three requests
				Signer::reset();
				$this->assertTrue( Signer::is_private( self::MEDIA ) );
				$this->assertNull( Signer::from_config() );
				$this->assertTrue( Signer::problem() );
			}
		} );
		$this->assertSame( 1, substr_count( $log, 'CUEFLAG_BUNNY_TOKEN_KEY' ) );
		$this->assertFalse( str_contains( $log, 'too short' ), 'the log holds the value' );
	}

	public function test_nothing_that_prints_a_signer_shows_its_key(): void {
		$signer = new Signer( self::KEY );
		ob_start();
		var_dump( $signer );
		$seen = ob_get_clean() . print_r( $signer, true ) . var_export( $signer, true ) . json_encode( $signer ) . print_r( (array) $signer, true );
		try {
			new Signer( substr( self::KEY, 0, 15 ) );
		} catch ( \InvalidArgumentException $e ) {
			$seen .= $e;
		}
		$this->assertFalse( str_contains( $seen, substr( self::KEY, 0, 12 ) ), 'the key was printed' );
		foreach ( array( static fn() => serialize( $signer ), static fn() => clone $signer ) as $try ) {
			try {
				$try();
				$this->fail( 'copied' );
			} catch ( \LogicException | \Error $e ) {
				$this->assertFalse( str_contains( (string) $e, self::KEY ) );
			}
		}
	}

	public function test_captions_of_a_private_video_are_asked_for_with_a_token_that_is_not_kept(): void {
		$this->with_signer();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		$asked       = array();
		Fetch::$fake = static function ( string $url ) use ( &$asked ): array {
			$asked[] = $url;
			return str_ends_with( $url, '/en.vtt' )
				? array( 'ok' => true, 'status' => 200, 'body' => "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n", 'error' => '' )
				: array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		};
		$r = Captions::for_media( self::MEDIA, '', null, true );
		$this->assertSame( array( 'ok', 'Hello' ), array( $r['status'], $r['cues'][0][2] ) );
		$this->assertMatchesRegularExpression( '~^https://vz-1\.b-cdn\.net/bcdn_token=HS256-[\w-]{43}&token_path=%2F' . self::VIDEO . '%2F&expires=\d+/' . self::VIDEO . '/captions/en-US\.vtt$~D', $asked[0] );
		$this->assertStringNotContainsString( 'bcdn_token', serialize( array( $r, $this->transients ) ) );
	}

	public function test_captions_without_a_key_that_works_fetch_nothing(): void {
		Fetch::$fake = static fn() => self::fail( 'fetched' );
		$this->assertSame( 'no_signer', Captions::for_media( 'bunny:vz-2/' . self::VIDEO, '', null, true )['error'] );
	}
}
