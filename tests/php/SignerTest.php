<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Cueflag\Mux\Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class SignerTest extends TestCase {
	use ThrowawayKey;

	private const KID = 'TestKid0123456789abcdefWXYZ';

	private static function signer( string $kid = self::KID ): Signer {
		return new Signer( $kid, Signer::parse_key( self::throwaway()[0] ) );
	}

	private static function unb64( string $part ): string {
		return (string) base64_decode( strtr( $part, '-_', '+/' ), true );
	}

	/** Splits a token and checks its signature with $public. @return array{0: string, 1: string} header and payload JSON */
	private function verify( string $token, string $public ): array {
		$parts = explode( '.', $token );
		$this->assertCount( 3, $parts );
		foreach ( $parts as $part ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/D', $part ); // base64url, no = padding
		}
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], self::unb64( $parts[2] ), $public, OPENSSL_ALGO_SHA256 ) );
		return array( self::unb64( $parts[0] ), self::unb64( $parts[1] ) );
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

	/** True when $haystack holds any part of the throwaway key: its PEM, its base64, or its body. */
	private static function leaks( string $haystack, string $pem ): bool {
		$body = preg_replace( '/-----[^-]+-----|\s+/', '', $pem );
		return str_contains( $haystack, $pem )
			|| str_contains( $haystack, self::muxed( $pem ) )
			|| str_contains( $haystack, substr( (string) $body, 0, 64 ) )
			|| str_contains( $haystack, substr( (string) $body, -64 ) )
			|| str_contains( $haystack, 'PRIVATE KEY' );
	}

	public function test_a_token_is_an_rs256_jwt_with_kid_sub_aud_and_exp(): void {
		[ $head, $body ] = $this->verify( self::signer()->token( 'abc123', 'v', 2000000000 ), self::throwaway()[1] );
		$this->assertSame( '{"alg":"RS256","typ":"JWT","kid":"' . self::KID . '"}', $head );
		$this->assertSame( '{"sub":"abc123","aud":"v","exp":2000000000}', $body );
	}

	public function test_thumbnail_and_storyboard_audiences(): void {
		foreach ( array( 't', 's' ) as $aud ) {
			[ , $body ] = $this->verify( self::signer()->token( 'SiHX00abc', $aud, 1800000000 ), self::throwaway()[1] );
			$this->assertSame( array( 'sub' => 'SiHX00abc', 'aud' => $aud, 'exp' => 1800000000 ), json_decode( $body, true ) );
		}
		$this->assertSame( array( 'v', 't', 's' ), Signer::AUDIENCES );
	}

	public function test_a_token_from_another_key_does_not_verify(): void {
		$token = self::signer()->token( 'abc123', 'v', 2000000000 );
		$other = self::throwaway( 2048, OPENSSL_KEYTYPE_RSA, 'other' )[1];
		$parts = explode( '.', $token );
		$this->assertSame( 0, openssl_verify( $parts[0] . '.' . $parts[1], self::unb64( $parts[2] ), $other, OPENSSL_ALGO_SHA256 ) );
		while ( openssl_error_string() ) {
			// drain
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: int}> */
	public static function bad_tokens(): array {
		return array(
			'gif audience'      => array( 'abc123', 'g', 2000000000 ),
			'drm audience'      => array( 'abc123', 'd', 2000000000 ),
			'empty audience'    => array( 'abc123', '', 2000000000 ),
			'a word'            => array( 'abc123', 'video', 2000000000 ),
			'upper case'        => array( 'abc123', 'V', 2000000000 ),
			'dot in the id'     => array( 'abc.123', 'v', 2000000000 ),
			'slash in the id'   => array( 'abc/123', 'v', 2000000000 ),
			'empty id'          => array( '', 'v', 2000000000 ),
			'newline after id'  => array( "abc123\n", 'v', 2000000000 ),
			'quote in the id'   => array( 'abc"123', 'v', 2000000000 ),
			'an id too long'    => array( str_repeat( 'a', 129 ), 'v', 2000000000 ),
			'zero expiry'       => array( 'abc123', 'v', 0 ),
			'negative expiry'   => array( 'abc123', 'v', -1 ),
		);
	}

	#[DataProvider( 'bad_tokens' )]
	public function test_bad_audiences_ids_and_expiries_throw( string $id, string $aud, int $exp ): void {
		$this->expectException( \InvalidArgumentException::class );
		self::signer()->token( $id, $aud, $exp );
	}

	public function test_parse_key_accepts_mux_s_base64_and_a_raw_pem(): void {
		[ $pem ] = self::throwaway();
		foreach ( array(
			'base64'          => self::muxed( $pem ),
			'base64, wrapped' => chunk_split( self::muxed( $pem ), 64, "\n" ),
			'base64, spaced'  => '  ' . self::muxed( $pem ) . "\n",
			'pem'             => $pem,
			'pem, padded'     => "\n" . $pem . "\n\n",
		) as $form => $raw ) {
			$this->assertInstanceOf( \OpenSSLAsymmetricKey::class, Signer::parse_key( $raw ), $form );
		}
	}

	public function test_parse_key_refuses_anything_but_a_strong_private_rsa_key_silently(): void {
		[ $pem, $public ] = self::throwaway();
		$refused          = array(
			'public pem'       => $public,
			'public base64'    => self::muxed( $public ),
			'ec key'           => self::throwaway( 0, OPENSSL_KEYTYPE_EC )[0],
			'ec base64'        => self::muxed( self::throwaway( 0, OPENSSL_KEYTYPE_EC )[0] ),
			'1024-bit rsa'     => self::muxed( self::throwaway( 1024 )[0] ),
			'garbage'          => 'not a key at all',
			'base64 not a pem' => base64_encode( 'hello, world: this is not a PEM' ),
			'empty'            => '',
			'spaces'           => "  \n ",
			'a file path'      => 'file://' . __FILE__,
			'a truncated pem'  => substr( $pem, 0, 400 ),
			'a mangled pem'    => str_replace( 'M', 'N', $pem ),
			'too long'         => str_repeat( 'A', 20000 ),
		);
		$warnings = array();
		set_error_handler( static function ( int $no, string $msg ) use ( &$warnings ): bool {
			$warnings[] = $msg;
			return true;
		} );
		try {
			foreach ( $refused as $why => $raw ) {
				$this->assertNull( Signer::parse_key( $raw ), $why );
				$this->assertFalse( openssl_error_string(), $why . ': OpenSSL errors drained' );
			}
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $warnings );
	}

	public function test_parse_key_refuses_an_encrypted_key(): void {
		$key = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		if ( false === $key ) {
			while ( openssl_error_string() ) {
				// drain
			}
			$this->markTestSkipped( 'openssl_pkey_new() failed here (no usable openssl.cnf?), so no throwaway key can be made.' );
		}
		openssl_pkey_export( $key, $encrypted, 'a passphrase' ); // in memory only
		$this->assertNull( Signer::parse_key( self::muxed( $encrypted ) ) );
		$this->assertFalse( openssl_error_string() );
	}

	public function test_the_constructor_refuses_a_bad_key_id_or_a_public_key(): void {
		$key = Signer::parse_key( self::throwaway()[0] );
		foreach ( array( '', 'has-dash', 'has space', str_repeat( 'a', 65 ), "kid\n" ) as $kid ) {
			try {
				new Signer( $kid, $key );
				$this->fail( 'accepted ' . json_encode( $kid ) );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertStringNotContainsString( 'has', $e->getMessage() );
			}
		}
		$this->expectException( \InvalidArgumentException::class );
		new Signer( self::KID, openssl_pkey_get_public( self::throwaway()[1] ) );
	}

	public function test_from_config_is_null_without_the_constants_and_logs_nothing(): void {
		$this->assertFalse( defined( 'CUEFLAG_MUX_SIGNING_KEY_ID' ) );
		$this->assertFalse( defined( 'CUEFLAG_MUX_SIGNING_KEY' ) );
		$this->assertSame( '', self::logged( function (): void {
			$this->assertNull( Signer::from_config() );
		} ) );
		$this->assertSame( '', Signer::origin() );
		$this->assertSame( '', Signer::problem() );
	}

	public function test_from_config_runs_once_per_request(): void {
		$signer = self::signer();
		Filters\expectApplied( 'cueflag_signer' )->once()->with( null )->andReturn( $signer );
		$this->assertSame( $signer, Signer::from_config() );
		$this->assertSame( $signer, Signer::from_config() );
		$this->assertSame( 'filter', Signer::origin() );
		Signer::reset();
		Filters\expectApplied( 'cueflag_signer' )->once()->andReturn( null );
		$this->assertNull( Signer::from_config() );
		$this->assertSame( '', Signer::origin() );
	}

	public function test_the_filter_s_other_answers_are_ignored(): void {
		foreach ( array( 'a string', self::throwaway()[0], true, 1, array( 'kid' => 'x' ), new \stdClass() ) as $answer ) {
			Signer::reset();
			Filters\expectApplied( 'cueflag_signer' )->once()->andReturn( $answer );
			$this->assertNull( Signer::from_config() );
			$this->assertSame( '', Signer::origin() );
		}
	}

	public function test_debug_output_and_json_show_only_the_key_id(): void {
		[ $pem ] = self::throwaway();
		$signer  = self::signer();
		$this->assertSame( array( 'kid' => self::KID ), $signer->__debugInfo() );
		$this->assertSame( '{"kid":"' . self::KID . '"}', json_encode( $signer ) );
		ob_start();
		var_dump( $signer );
		$dump = (string) ob_get_clean();
		foreach ( array( 'print_r' => print_r( $signer, true ), 'var_export' => var_export( $signer, true ), 'var_dump' => $dump, 'json' => json_encode( $signer ) ) as $how => $out ) {
			$this->assertFalse( self::leaks( $out, $pem ), $how . ' shows the key' );
			$this->assertTrue( str_contains( $out, self::KID ), $how . ' lacks the key ID' );
		}
		$this->assertStringNotContainsString( 'key', print_r( $signer, true ) );
	}

	public function test_a_signer_cannot_be_serialized_or_unserialized(): void {
		try {
			serialize( self::signer() );
			$this->fail( 'serialized a signer' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'Cueflag: a signer is not serializable.', $e->getMessage() );
		}
		$this->expectException( \LogicException::class );
		unserialize( 'O:' . strlen( Signer::class ) . ':"' . Signer::class . '":1:{s:3:"kid";s:3:"abc";}' );
	}

	public function test_exceptions_never_carry_key_text(): void {
		[ $pem ] = self::throwaway();
		$signer  = self::signer();
		foreach ( self::bad_tokens() as $why => [ $id, $aud, $exp ] ) {
			try {
				$signer->token( $id, $aud, $exp );
				$this->fail( $why );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertFalse( self::leaks( $e->getMessage() . $e->getTraceAsString() . print_r( $e->getTrace(), true ), $pem ), $why );
			}
		}
		try {
			new Signer( 'bad-kid', Signer::parse_key( $pem ) );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertFalse( self::leaks( $e->getMessage() . $e->getTraceAsString() . print_r( $e->getTrace(), true ), $pem ) );
		}
	}

	public function test_parse_key_s_argument_is_redacted_from_traces(): void {
		$param = ( new \ReflectionMethod( Signer::class, 'parse_key' ) )->getParameters()[0];
		$this->assertNotEmpty( $param->getAttributes( \SensitiveParameter::class ) );
		$param = ( new \ReflectionMethod( Signer::class, '__construct' ) )->getParameters()[1];
		$this->assertNotEmpty( $param->getAttributes( \SensitiveParameter::class ) );
	}

	// With the constants: each test runs in its own process, which defines them from a throwaway key.

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constants_with_mux_s_base64_key(): void {
		[ $pem, $public ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $pem ) );
		$log = self::logged( function () use ( $public ): void {
			$signer = Signer::from_config();
			$this->assertInstanceOf( Signer::class, $signer );
			$this->assertSame( self::KID, $signer->kid() );
			[ $head ] = $this->verify( $signer->token( 'abc123', 'v', 2000000000 ), $public );
			$this->assertSame( self::KID, json_decode( $head, true )['kid'] );
		} );
		$this->assertTrue( '' === $log, 'something was logged' );
		$this->assertSame( 'constants', Signer::origin() );
		$this->assertSame( '', Signer::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constants_with_a_raw_pem(): void {
		[ $pem, $public ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', $pem );
		$this->verify( Signer::from_config()->token( 'abc123', 't', 2000000000 ), $public );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unusable_key_logs_one_line_naming_the_constant_never_its_value(): void {
		[ , $public ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $public ) ); // a public key is no use
		$log = self::logged( function (): void {
			$this->assertNull( Signer::from_config() );
			$this->assertNull( Signer::from_config() ); // memoized: logged once
		} );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: signed playback is off: CUEFLAG_MUX_SIGNING_KEY is missing, or is not' ) );
		$this->assertSame( 1, substr_count( trim( $log ), "\n" ) + 1 );
		$this->assertFalse( str_contains( $log, self::muxed( $public ) ) );
		$this->assertFalse( str_contains( $log, substr( self::muxed( $public ), 0, 40 ) ) );
		$this->assertFalse( str_contains( $log, self::KID ) );
		$this->assertSame( 'CUEFLAG_MUX_SIGNING_KEY', Signer::problem() );
		$this->assertSame( '', Signer::origin() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_bad_key_id_is_null_and_logged_without_its_value(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', 'secret-ish/kid' );
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $pem ) );
		$log = self::logged( function (): void {
			$this->assertNull( Signer::from_config() );
		} );
		$this->assertTrue( str_contains( $log, 'CUEFLAG_MUX_SIGNING_KEY_ID is missing, or is not a Mux signing key ID' ), 'the log names the key ID constant' );
		$this->assertFalse( str_contains( $log, 'secret-ish' ), 'the log holds the key ID value' );
		$this->assertFalse( self::leaks( $log, $pem ) );
		$this->assertSame( 'CUEFLAG_MUX_SIGNING_KEY_ID', Signer::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_constant_alone_is_not_enough(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $pem ) );
		$log = self::logged( function (): void {
			$this->assertNull( Signer::from_config() );
		} );
		$this->assertTrue( str_contains( $log, 'CUEFLAG_MUX_SIGNING_KEY_ID is missing' ), 'the log names the key ID constant' );
		$this->assertFalse( self::leaks( $log, $pem ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_non_string_constant_is_refused(): void {
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', array( 'not', 'a', 'key' ) );
		self::logged( function (): void {
			$this->assertNull( Signer::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_SIGNING_KEY', Signer::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_filter_sees_the_constants_signer_and_may_replace_it(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $pem ) );
		$other = new Signer( 'FromAPlugin', Signer::parse_key( self::throwaway( 2048, OPENSSL_KEYTYPE_RSA, 'other' )[0] ) );
		Filters\expectApplied( 'cueflag_signer' )->once()->with( \Mockery::on( static fn( $s ) => $s instanceof Signer && self::KID === $s->kid() ) )->andReturn( $other );
		$this->assertSame( $other, Signer::from_config() );
		$this->assertSame( 'filter', Signer::origin() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_filter_answer_that_is_not_a_signer_keeps_the_constants_signer(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', self::muxed( $pem ) );
		Filters\expectApplied( 'cueflag_signer' )->once()->andReturn( false );
		$this->assertSame( self::KID, Signer::from_config()?->kid() );
		$this->assertSame( 'constants', Signer::origin() );
	}
}
