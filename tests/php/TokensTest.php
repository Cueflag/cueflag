<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Cueflag\Mux\Signer;
use Cueflag\Resource;
use Cueflag\Tokens;

final class TokensTest extends TestCase {
	use ThrowawayKey;

	private const KID = 'TokensTestKid01';

	protected function setUp(): void {
		parent::setUp();
		Tokens::reset();
	}

	private static function signer(): Signer {
		return new Signer( self::KID, Signer::parse_key( self::throwaway()[0] ) );
	}

	/** The site's signer is a throwaway one, supplied the way a secrets manager would. */
	private function with_signer(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( self::signer() );
	}

	private static function signed( string $media = 'mux:SiHX00Vwg02X', bool $live = false, bool $signed = true ): Resource {
		return new Resource( 10, $media, '', '', false, $signed, '', $live );
	}

	/** A token's payload, after checking its signature against the throwaway public key. */
	private function payload( string $token ): array {
		$parts = explode( '.', $token );
		$this->assertCount( 3, $parts );
		$unb64 = static fn( string $p ): string => (string) base64_decode( strtr( $p, '-_', '+/' ), true );
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], $unb64( $parts[2] ), self::throwaway()[1], OPENSSL_ALGO_SHA256 ) );
		$this->assertSame( self::KID, json_decode( $unb64( $parts[0] ), true )['kid'] );
		return json_decode( $unb64( $parts[1] ), true );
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

	public function test_ttl_is_four_hours_on_demand_and_six_live(): void {
		$this->assertSame( 14400, Tokens::ttl( self::signed(), 7 ) );
		$this->assertSame( 21600, Tokens::ttl( self::signed( 'mux:abc', true ), 7 ) );
	}

	public function test_the_ttl_filter_sees_the_resource_and_viewer_and_is_clamped(): void {
		$r = self::signed();
		Filters\expectApplied( 'cueflag_token_ttl' )->once()->with( 14400, $r, 7 )->andReturn( 60 );
		$this->assertSame( 300, Tokens::ttl( $r, 7 ) );
	}

	public function test_the_ttl_filter_is_clamped_to_a_day(): void {
		Filters\expectApplied( 'cueflag_token_ttl' )->andReturn( 999999 );
		$this->assertSame( 86400, Tokens::ttl( self::signed(), 0 ) );
	}

	public function test_a_numeric_string_ttl_is_read(): void {
		Filters\expectApplied( 'cueflag_token_ttl' )->andReturn( '1800' );
		$this->assertSame( 1800, Tokens::ttl( self::signed(), 0 ) );
	}

	public function test_a_non_numeric_ttl_keeps_the_default(): void {
		foreach ( array( 'long', null, true, array( 600 ), '' ) as $answer ) {
			Filters\expectApplied( 'cueflag_token_ttl' )->once()->andReturn( $answer );
			$this->assertSame( 14400, Tokens::ttl( self::signed(), 0 ), var_export( $answer, true ) );
		}
	}

	public function test_issue_gives_one_token_per_audience_with_one_expiry(): void {
		$this->with_signer();
		$tokens = Tokens::issue( self::signed(), 7, 1000 );
		$this->assertSame( array( 'video', 'thumbnail', 'storyboard', 'exp', 'ttl' ), array_keys( $tokens ) );
		$this->assertSame( array( 15400, 14400 ), array( $tokens['exp'], $tokens['ttl'] ) );
		foreach ( array( 'video' => 'v', 'thumbnail' => 't', 'storyboard' => 's' ) as $key => $aud ) {
			$this->assertSame( array( 'sub' => 'SiHX00Vwg02X', 'aud' => $aud, 'exp' => 15400 ), $this->payload( $tokens[ $key ] ), $key );
		}
	}

	public function test_issue_uses_the_filtered_ttl(): void {
		$this->with_signer();
		Filters\expectApplied( 'cueflag_token_ttl' )->andReturn( 600 );
		$tokens = Tokens::issue( self::signed(), 7, 1000 );
		$this->assertSame( array( 1600, 600 ), array( $tokens['exp'], $tokens['ttl'] ) );
		$this->assertSame( 1600, $this->payload( $tokens['video'] )['exp'] );
	}

	public function test_issue_reads_the_clock_without_a_time(): void {
		$this->with_signer();
		$before = time();
		$tokens = Tokens::issue( self::signed(), 7 );
		$this->assertGreaterThanOrEqual( $before + 14400, $tokens['exp'] );
		$this->assertLessThanOrEqual( time() + 14400, $tokens['exp'] );
	}

	public function test_live_has_no_storyboard_and_lasts_six_hours(): void {
		$this->with_signer();
		$tokens = Tokens::issue( self::signed( 'mux:LiveId01', true ), 7, 1000 );
		$this->assertSame( '', $tokens['storyboard'] );
		$this->assertSame( 22600, $tokens['exp'] );
		$this->assertSame( array( 'sub' => 'LiveId01', 'aud' => 'v', 'exp' => 22600 ), $this->payload( $tokens['video'] ) );
		$this->assertSame( 't', $this->payload( $tokens['thumbnail'] )['aud'] );
	}

	public function test_nothing_for_an_unsigned_resource(): void {
		$this->with_signer();
		$this->assertNull( Tokens::issue( self::signed( 'mux:SiHX00Vwg02X', false, false ), 7, 1000 ) );
	}

	public function test_nothing_for_media_that_is_not_mux(): void {
		$this->with_signer();
		foreach ( array( '', 'youtube:x', 'mux:', 'mux:a.b', "mux:abc\n", 'MUX:abc', 'mux:abc:def' ) as $media ) {
			$this->assertNull( Tokens::issue( self::signed( $media ), 7, 1000 ), var_export( $media, true ) );
		}
	}

	public function test_nothing_without_a_signer(): void {
		$this->assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
	}

	public function test_a_filter_that_returns_something_else_is_no_signer(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( 'a key' );
		$this->assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
	}

	public function test_a_signer_that_throws_gives_nothing_and_logs_once_with_the_class_only(): void {
		$this->with_signer();
		// An expiry in the past makes Signer::token() throw.
		$log = self::logged( static function (): void {
			self::assertNull( Tokens::issue( self::signed(), 7, -99999 ) );
			self::assertNull( Tokens::issue( self::signed(), 7, -99999 ) );
		} );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (InvalidArgumentException)' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'SiHX00Vwg02X', $log );
		$this->assertStringNotContainsString( self::KID, $log );
		$this->assertStringNotContainsString( 'expiry', $log ); // not the exception's message either
	}

	public function test_a_signer_filter_that_throws_gives_nothing_and_logs_once_with_the_class_only(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'vault said: no key for SiHX00Vwg02X' );
			}
		);
		$log = self::logged( static function (): void {
			self::assertFalse( Tokens::failed() );
			self::assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
			self::assertTrue( Tokens::failed() );
			self::assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
			self::assertNull( Tokens::signer() );
		} );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (RuntimeException)' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'vault', $log );
		$this->assertStringNotContainsString( 'SiHX00Vwg02X', $log );
	}

	public function test_signer_catches_a_throwing_filter_on_its_own(): void {
		// Asked first, before issue() has loaded the signer.
		Filters\expectApplied( 'cueflag_signer' )->once()->andReturnUsing(
			static function () {
				throw new \Error( 'vault down' );
			}
		);
		$log = self::logged( static function (): void {
			self::assertNull( Tokens::signer() );
			self::assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
		} );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (Error)' ) );
		$this->assertStringNotContainsString( 'vault', $log );
	}

	public function test_signer_is_the_configured_one(): void {
		$this->assertNull( Tokens::signer() );
		Signer::reset();
		$this->with_signer();
		$this->assertSame( self::KID, Tokens::signer()?->kid() );
		$this->assertFalse( Tokens::failed() );
	}

	public function test_a_ttl_filter_that_throws_gives_nothing_and_logs_once_with_the_class_only(): void {
		// Fails closed: never a default lifetime after a callback that meant to decide it.
		$this->with_signer();
		Filters\expectApplied( 'cueflag_token_ttl' )->andReturnUsing(
			static function () {
				throw new \DomainException( 'plan lookup failed for user 7' );
			}
		);
		$log = self::logged( static function (): void {
			self::assertNull( Tokens::issue( self::signed(), 7, 1000 ) );
			self::assertNull( Tokens::issue( self::signed( 'mux:LiveId01', true ), 7, 1000 ) );
		} );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (DomainException)' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'plan lookup', $log );
	}

	public function test_an_anonymous_exception_logs_no_path(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new class( 'secret' ) extends \RuntimeException {};
			}
		);
		$log = self::logged( static fn() => self::assertNull( Tokens::issue( self::signed(), 7, 1000 ) ) );
		$this->assertStringContainsString( 'Cueflag: playback tokens could not be issued (RuntimeException@anonymous)', $log );
		$this->assertStringNotContainsString( 'TokensTest', $log );
		$this->assertStringNotContainsString( "\0", $log );
	}
}
