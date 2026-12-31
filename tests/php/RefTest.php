<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Ref;
use PHPUnit\Framework\Attributes\DataProvider;

final class RefTest extends TestCase {
	private const SALT   = 'test-auth-salt-test-auth-salt-test-auth-salt-test-auth-salt-1234';
	/** The nine claims schema 1 had: seal() fills in the rest. */
	private const CLAIMS = array( 'p' => 12032, 'm' => 'mux:abc', 't' => 'u:https://media.example.com/a.json', 'c' => '', 'u' => 0, 'x' => 0, 'r' => 1796000000, 'g' => 1 );
	/** What seal() fills in when they're left out. */
	private const DEFAULTS = array( 'k' => '', 's' => 0, 'l' => 0 );

	/** @var array<string, mixed> options get_option() answers from */
	private array $options = array();

	protected function setUp(): void {
		parent::setUp();
		$this->options = array( 'cueflag_ref_rotation' => 1 );
		Functions\when( 'wp_salt' )->alias( static fn( $scheme = 'auth' ) => 'auth' === $scheme ? self::SALT : 'some-other-scheme' );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
	}

	/** Seals any plaintext with the site's current key, as seal() would: to test what open() makes of it. */
	private static function box( string $plaintext ): string {
		return ( new \ReflectionMethod( Ref::class, 'box' ) )->invoke( null, $plaintext );
	}

	/** What open() gives back for $claims sealed in schema 2, in schema order. */
	private static function opened( array $claims ): array {
		return array( 'v' => 2 ) + $claims + self::DEFAULTS;
	}

	/** A schema 2 plaintext's claims, all twelve, as seal() writes them. */
	private static function v2( array $change = array() ): array {
		return array_merge( self::opened( self::CLAIMS ), $change );
	}

	private static function raw( string $ref ): string {
		return (string) base64_decode( strtr( $ref, '-_', '+/' ) );
	}

	public function test_round_trip(): void {
		$ref = Ref::seal( self::CLAIMS );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{40,2048}$/D', $ref );
		$this->assertSame( self::opened( self::CLAIMS ), Ref::open( $ref ) );
	}

	public function test_a_v1_shaped_seal_opens_in_schema_2_with_no_scope_unsigned_and_on_demand(): void {
		$claims = Ref::open( Ref::seal( self::CLAIMS ) );
		$this->assertSame( array( 2, '', 0, 0 ), array( $claims['v'], $claims['k'], $claims['s'], $claims['l'] ) );
	}

	public function test_claims_come_back_in_schema_order_and_v_may_be_passed(): void {
		$shuffled = array_reverse( self::CLAIMS, true );
		$this->assertSame( self::opened( self::CLAIMS ), Ref::open( Ref::seal( $shuffled ) ) );
		$this->assertSame( self::opened( self::CLAIMS ), Ref::open( Ref::seal( array( 'v' => 2 ) + self::CLAIMS ) ) );
		$this->assertSame( self::v2(), Ref::open( Ref::seal( array_reverse( self::v2(), true ) ) ) );
	}

	public function test_scope_signed_and_live_round_trip(): void {
		$claims = array( 'k' => 'fc_lesson:4', 's' => 1, 'l' => 1 ) + self::CLAIMS;
		$this->assertSame( self::v2( array( 'k' => 'fc_lesson:4', 's' => 1, 'l' => 1 ) ), Ref::open( Ref::seal( $claims ) ) );
		foreach ( array( array( 's' => 1 ), array( 'l' => 1 ), array( 'k' => 'acme_event:12' ) ) as $one ) {
			$this->assertSame( self::v2( $one ), Ref::open( Ref::seal( $one + self::CLAIMS ) ), (string) json_encode( $one ) );
		}
	}

	public static function good_scopes(): array {
		return array(
			'one letter'      => array( 'a:1' ),
			'a lesson'        => array( 'fc_lesson:12' ),
			'digits, _'       => array( 'a1_b2:9' ),
			'32 characters'   => array( 'a' . str_repeat( 'b', 31 ) . ':4' ),
			'18 digits'       => array( 'x:' . str_repeat( '9', 18 ) ),
			'a trailing zero' => array( 'x:10' ),
		);
	}

	#[DataProvider( 'good_scopes' )]
	public function test_a_scope_is_a_name_and_a_positive_id( string $scope ): void {
		$this->assertSame( $scope, Ref::open( Ref::seal( array( 'k' => $scope ) + self::CLAIMS ) )['k'] );
		$this->assertSame( 1, preg_match( \Cueflag\Resource::SCOPE, $scope ) );
	}

	public function test_resource_scope_is_ref_scope(): void {
		$this->assertSame( Ref::SCOPE, \Cueflag\Resource::SCOPE );
	}

	public function test_unicode_survives(): void {
		$claims = array( 't' => 'u:https://media.example.com/café “notes”.vtt' ) + self::CLAIMS;
		$this->assertSame( $claims['t'], Ref::open( Ref::seal( $claims ) )['t'] );
	}

	public function test_a_fixed_vector_still_opens(): void {
		// Sealed once (schema 1; again in 0.11.0, when the plugin's name and so its key changed) under
		// this salt, site 3 and rotation 7. A change to the
		// context, the info string, the key derivation or the encoding retires every live
		// reference: this fails first. Schema 1 opens with no scope, unsigned and on demand, and
		// keeps `v` = 1 so Access can tell it apart.
		Functions\when( 'wp_salt' )->justReturn( 'fixed-vector-salt-fixed-vector-salt-fixed-vector-salt-fixed-vec' );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		$this->options['cueflag_ref_rotation'] = 7;
		$ref = 'vvOUWPqt-RaBLj29tMDuWCfG7Pm36v5b613PYWZiegdlGeRoEeoqI30nfy4cnmXApoeajo88zOoF0RKgRTqPY88LIs2NZSeAmdhyGpAQA-F6mccB8joywW1FSAzAJWhlHQ3YiIvmAFf32plt5BfMQuvcgxtDr7u7fv0iI0uVxE4Ig-G7_4jYopLQBTCkurofaB36j-su2NG7BkhY9upoBKcTP7WrIJcuM_ID_w';
		$this->assertSame(
			array( 'v' => 1, 'p' => 11884, 'm' => 'mux:abc', 't' => 'u:https://media.example.com/café.json', 'c' => 'a:11994', 'u' => 5, 'x' => 1796043200, 'r' => 1796000000, 'g' => 1, 'k' => '', 's' => 0, 'l' => 0 ),
			Ref::open( $ref )
		);
	}

	public function test_an_empty_salt_seals_and_opens_nothing(): void {
		$ref = Ref::seal( self::CLAIMS );
		Functions\when( 'wp_salt' )->justReturn( '' );
		$this->assertNull( Ref::open( $ref ) );
		$this->expectException( \RuntimeException::class );
		Ref::seal( self::CLAIMS );
	}

	public function test_opaque_and_fresh_each_time(): void {
		$a = Ref::seal( self::CLAIMS );
		$this->assertNotSame( $a, Ref::seal( self::CLAIMS ) ); // random nonce
		$this->assertNotSame( substr( self::raw( $a ), 0, 24 ), substr( self::raw( Ref::seal( self::CLAIMS ) ), 0, 24 ) );
		$this->assertStringNotContainsString( 'media.example.com', self::raw( $a ) );
		$this->assertStringNotContainsString( '12032', self::raw( $a ) );
		$this->assertStringNotContainsString( '=', $a ); // no padding: it goes in a URL path
	}

	public function test_a_typical_reference_is_short(): void {
		$player = array( 'p' => 11884, 'm' => 'mux:MadeUp00Playback02Id00ForTestsOnly01AbCdEfGh02Xyz', 't' => 'captions', 'c' => '', 'u' => 0, 'x' => 0, 'r' => 1796000000, 'g' => 0 );
		$this->assertLessThanOrEqual( 265, strlen( Ref::seal( $player ) ) ); // 255
		$member = array( 'u' => 12345, 'x' => 1796043200 ) + $player;
		$this->assertLessThanOrEqual( 280, strlen( Ref::seal( $member ) ) ); // 272
		$lesson = array( 'p' => 0, 'r' => 0, 'k' => 'fc_lesson:12345', 's' => 1 ) + $member;
		$this->assertLessThanOrEqual( 285, strlen( Ref::seal( $lesson ) ) ); // 275
	}

	public function test_any_change_fails(): void {
		$ref = Ref::seal( self::CLAIMS );
		for ( $i = 0, $n = strlen( $ref ); $i < $n; $i++ ) { // every character, the last one too: the encoding is canonical
			foreach ( array( 'A', 'B', '-' ) as $c ) {
				if ( $c !== $ref[ $i ] ) {
					$t       = $ref;
					$t[ $i ] = $c;
					$this->assertNull( Ref::open( $t ), "character $i to $c" );
				} else {
					$this->addToAssertionCount( 1 ); // the same character isn't a change: the count doesn't depend on the ref
				}
			}
		}
		$this->assertNull( Ref::open( substr( $ref, 0, -1 ) ) );
		$this->assertNull( Ref::open( substr( $ref, 0, -2 ) ) );
		$this->assertNull( Ref::open( substr( $ref, 1 ) ) );
		$this->assertNull( Ref::open( $ref . 'A' ) );
		$this->assertNull( Ref::open( $ref . '=' ) );
		// Standard base64 isn't accepted. Only a reference with a "-" or "_" spells differently in
		// it (about 1 in 600 has neither), so seal until one does.
		do {
			$url_safe = Ref::seal( self::CLAIMS );
		} while ( false === strpbrk( $url_safe, '-_' ) );
		$standard = strtr( $url_safe, '-_', '+/' );
		$this->assertNotSame( $url_safe, $standard );
		$this->assertNull( Ref::open( $standard ) );
		$this->assertNull( Ref::open( " $ref" ) );
		$this->assertNull( Ref::open( "$ref\n" ) );
	}

	public function test_the_last_character_has_one_spelling(): void {
		// 4-character groups carry 3 bytes; a short final group leaves low bits that must be zero.
		$ref = Ref::seal( self::CLAIMS );
		if ( 0 === strlen( $ref ) % 4 ) {
			$ref = Ref::seal( array( 'm' => 'mux:abcd' ) + self::CLAIMS );
		}
		$this->assertNotSame( 0, strlen( $ref ) % 4 );
		$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
		$opened   = 0;
		foreach ( str_split( $alphabet ) as $c ) {
			$opened += null === Ref::open( substr( $ref, 0, -1 ) . $c ) ? 0 : 1;
		}
		$this->assertSame( 1, $opened );
	}

	public function test_another_key_rotation_salt_or_site_fails(): void {
		$ref = Ref::seal( self::CLAIMS );
		$this->assertNotNull( Ref::open( $ref ) );

		$this->options['cueflag_ref_rotation'] = 2; // bumped: every reference is retired
		$this->assertNull( Ref::open( $ref ) );
		$this->assertNotNull( Ref::open( Ref::seal( self::CLAIMS ) ) );

		$this->options['cueflag_ref_rotation'] = 1;
		$this->assertNotNull( Ref::open( $ref ) );
		Functions\when( 'wp_salt' )->justReturn( 'another-salt' );
		$this->assertNull( Ref::open( $ref ) );

		Functions\when( 'wp_salt' )->justReturn( self::SALT );
		Functions\when( 'get_current_blog_id' )->justReturn( 2 ); // multisite shares the salts across sites
		$this->assertNull( Ref::open( $ref ) );
	}

	public function test_missing_or_odd_rotation_counts_as_one(): void {
		$ref = Ref::seal( self::CLAIMS );
		foreach ( array( null, 0, -3, '1', 'junk', array() ) as $odd ) {
			$this->options['cueflag_ref_rotation'] = $odd;
			if ( null === $odd ) {
				unset( $this->options['cueflag_ref_rotation'] );
			}
			$this->assertNotNull( Ref::open( $ref ), var_export( $odd, true ) );
		}
		$this->options['cueflag_ref_rotation'] = '2';
		$this->assertNull( Ref::open( $ref ) );
	}

	public function test_the_key_is_derived_not_the_salt(): void {
		$raw    = self::raw( Ref::seal( self::CLAIMS ) );
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box    = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$naive  = array(
			substr( self::SALT, 0, 32 ),
			hash( 'sha256', self::SALT, true ),
			hash_hmac( 'sha256', 'cueflag-ref|1', self::SALT, true ), // the plan's first draft
			hash_hkdf( 'sha256', self::SALT, 32 ),                    // HKDF with no context
		);
		foreach ( $naive as $i => $key ) {
			$this->assertFalse( sodium_crypto_secretbox_open( $box, $nonce, $key ), "naive key $i" );
		}
	}

	public static function garbage(): array {
		return array(
			'empty'        => array( '' ),
			'short'        => array( 'abc' ),
			'just a nonce' => array( str_repeat( 'A', 54 ) ),
			'too long'     => array( str_repeat( 'A', 3000 ) ),
			'one too long' => array( str_repeat( 'A', Ref::MAX_LENGTH + 1 ) ),
			'not base64'   => array( 'not base64!!' ),
			'a path'       => array( '../../etc/passwd' ),
			'percent'      => array( str_repeat( 'A', 60 ) . '%00' ),
			'non-ASCII'    => array( str_repeat( 'A', 60 ) . 'é' ),
			'length 4n+1'  => array( str_repeat( 'A', 101 ) ), // no valid base64 has this length
			'zeros'        => array( str_repeat( 'A', 200 ) ),
		);
	}

	#[DataProvider( 'garbage' )]
	public function test_garbage( string $bad ): void {
		$this->assertNull( Ref::open( $bad ) );
	}

	public static function bad_plaintexts(): array {
		$ok = self::v2();
		$v1 = array( 'v' => 1 ) + self::CLAIMS;
		$j  = static fn( array $c ): string => (string) json_encode( $c, JSON_UNESCAPED_SLASHES );
		return array(
			'control'                  => array( $j( $ok ), true ),
			'scoped, signed, live'     => array( $j( array( 'k' => 'fc_lesson:4', 's' => 1, 'l' => 1 ) + $ok ), true ),
			'version 3'                => array( $j( array( 'v' => 3 ) + $ok ), false ),
			'version 1, twelve claims' => array( $j( array( 'v' => 1 ) + $ok ), false ),
			'version 0'                => array( $j( array( 'v' => 0 ) + $ok ), false ),
			'version as string'        => array( $j( array( 'v' => '2' ) + $ok ), false ),
			'no version'               => array( $j( array_diff_key( $ok, array( 'v' => 0 ) ) ), false ),
			'missing scope'            => array( $j( array_diff_key( $ok, array( 'k' => 0 ) ) ), false ),
			'missing signed'           => array( $j( array_diff_key( $ok, array( 's' => 0 ) ) ), false ),
			'missing live'             => array( $j( array_diff_key( $ok, array( 'l' => 0 ) ) ), false ),
			'version 2, nine claims'   => array( $j( array( 'v' => 2 ) + self::CLAIMS ), false ),
			'signed 2'                 => array( $j( array( 's' => 2 ) + $ok ), false ),
			'live 2'                   => array( $j( array( 'l' => 2 ) + $ok ), false ),
			'signed as bool'           => array( $j( array( 's' => true ) + $ok ), false ),
			'live as string'           => array( $j( array( 'l' => '1' ) + $ok ), false ),
			'scope as int'             => array( $j( array( 'k' => 4 ) + $ok ), false ),
			'scope as null'            => array( $j( array( 'k' => null ) + $ok ), false ),
			'scope uppercase'          => array( $j( array( 'k' => 'FC:4' ) + $ok ), false ),
			'scope id 0'               => array( $j( array( 'k' => 'fc_lesson:0' ) + $ok ), false ),
			'scope, a newline'         => array( $j( array( 'k' => "fc_lesson:4\n" ) + $ok ), false ),
			'missing claim'            => array( $j( array_diff_key( $ok, array( 'g' => 0 ) ) ), false ),
			'extra claim'              => array( $j( $ok + array( 'z' => 0 ) ), false ),
			'renamed claim'            => array( $j( array_diff_key( $ok, array( 'g' => 0 ) ) + array( 'G' => 1 ) ), false ),
			'int as string'            => array( $j( array( 'p' => '12032' ) + $ok ), false ),
			'int as float'             => array( str_replace( '"p":12032', '"p":12032.0', $j( $ok ) ), false ),
			'int as bool'              => array( $j( array( 'g' => true ) + $ok ), false ),
			'negative'                 => array( $j( array( 'u' => -1 ) + $ok ), false ),
			'huge int'                 => array( str_replace( '"x":0', '"x":99999999999999999999', $j( $ok ) ), false ),
			'gated 2'                  => array( $j( array( 'g' => 2 ) + $ok ), false ),
			'string as int'            => array( $j( array( 'm' => 5 ) + $ok ), false ),
			'string as null'           => array( $j( array( 'c' => null ) + $ok ), false ),
			'nested'                   => array( $j( array( 't' => array( 'u' => 'x' ) ) + $ok ), false ),
			'a list'                   => array( $j( array_values( $ok ) ), false ),
			'a scalar'                 => array( '1', false ),
			'not JSON'                 => array( 'v=1&p=12032', false ),
			'trailing junk'            => array( $j( $ok ) . 'x', false ),
			'empty'                    => array( '', false ),
			// Schema 1: exactly its nine claims, of their types.
			'v1'                       => array( $j( $v1 ), true ),
			'v1, a scope'              => array( $j( $v1 + array( 'k' => '' ) ), false ),
			'v1, signed'               => array( $j( $v1 + array( 's' => 0 ) ), false ),
			'v1, missing claim'        => array( $j( array_diff_key( $v1, array( 'g' => 0 ) ) ), false ),
			'v1, renamed claim'        => array( $j( array_diff_key( $v1, array( 'g' => 0 ) ) + array( 'k' => '' ) ), false ),
			'v1, version string'       => array( $j( array( 'v' => '1' ) + $v1 ), false ),
			'v1, gated 2'              => array( $j( array( 'g' => 2 ) + $v1 ), false ),
			'v1, negative'             => array( $j( array( 'p' => -1 ) + $v1 ), false ),
			'v1, int as string'        => array( $j( array( 'u' => '5' ) + $v1 ), false ),
			'v1, string as int'        => array( $j( array( 'm' => 5 ) + $v1 ), false ),
			'v1, a list'               => array( $j( array_values( $v1 ) ), false ),
			// Documented: json_decode() keeps a duplicate key's last value. Only this site's key
			// can seal a plaintext, and seal() never writes one.
			'duplicate key'            => array( str_replace( '"g":1', '"g":1,"g":0', $j( $ok ) ), true ),
		);
	}

	#[DataProvider( 'bad_plaintexts' )]
	public function test_open_wants_exactly_the_schema( string $plaintext, bool $opens ): void {
		$this->assertSame( $opens, null !== Ref::open( self::box( $plaintext ) ) );
	}

	public function test_a_duplicate_key_keeps_the_last_value(): void {
		$json = str_replace( '"g":1', '"g":1,"g":0', (string) json_encode( self::v2(), JSON_UNESCAPED_SLASHES ) );
		$this->assertSame( 0, Ref::open( self::box( $json ) )['g'] );
	}

	public function test_a_v1_plaintext_opens_with_the_new_claims_filled_in(): void {
		$json = (string) json_encode( array( 'v' => 1 ) + self::CLAIMS, JSON_UNESCAPED_SLASHES );
		$this->assertSame( array( 'v' => 1 ) + self::CLAIMS + self::DEFAULTS, Ref::open( self::box( $json ) ) );
	}

	public static function bad_claims(): array {
		return array(
			'negative'            => array( array( 'p' => -1 ) ),
			'gated 2'             => array( array( 'g' => 2 ) ),
			'int as string'       => array( array( 'u' => '5' ) ),
			'int as bool'         => array( array( 'g' => true ) ),
			'string as int'       => array( array( 'c' => 0 ) ),
			'version 1'           => array( array( 'v' => 1 ) ), // schema 1 is opened, never sealed
			'version 3'           => array( array( 'v' => 3 ) ),
			'version 0'           => array( array( 'v' => 0 ) ),
			'version string'      => array( array( 'v' => '2' ) ),
			'version null'        => array( array( 'v' => null ) ),
			'extra claim'         => array( array( 'z' => 1 ) ),
			'signed 2'            => array( array( 's' => 2 ) ),
			'live 2'              => array( array( 'l' => 2 ) ),
			'signed bool'         => array( array( 's' => true ) ),
			'live negative'       => array( array( 'l' => -1 ) ),
			'scope FC:4'          => array( array( 'k' => 'FC:4' ) ),
			'scope id 0'          => array( array( 'k' => 'fc_lesson:0' ) ),
			'scope id 04'         => array( array( 'k' => 'fc_lesson:04' ) ),
			'scope no id'         => array( array( 'k' => 'a:' ) ),
			'scope no name'       => array( array( 'k' => ':4' ) ),
			'scope no colon'      => array( array( 'k' => 'fc_lesson4' ) ),
			'scope 33 characters' => array( array( 'k' => 'a' . str_repeat( 'b', 32 ) . ':4' ) ),
			'scope 19 digits'     => array( array( 'k' => 'x:' . str_repeat( '9', 19 ) ) ),
			'scope digit first'   => array( array( 'k' => '1a:4' ) ),
			'scope a dash'        => array( array( 'k' => 'fc-lesson:4' ) ),
			'scope a space'       => array( array( 'k' => 'fc_lesson: 4' ) ),
			'scope newline'       => array( array( 'k' => "fc_lesson:4\n" ) ),
			'scope two ids'       => array( array( 'k' => 'fc_lesson:4:5' ) ),
			'scope int'           => array( array( 'k' => 4 ) ),
			'scope null'          => array( array( 'k' => null ) ),
			'scope array'         => array( array( 'k' => array( 'fc_lesson:4' ) ) ),
			'bad UTF-8'           => array( array( 't' => "u:https://media.example.com/\xC3(.vtt" ) ),
			'too long'            => array( array( 't' => 'u:https://media.example.com/' . str_repeat( 'a', 1500 ) ) ),
		);
	}

	#[DataProvider( 'bad_claims' )]
	public function test_seal_wants_exactly_the_schema( array $change ): void {
		$this->expectException( \InvalidArgumentException::class );
		Ref::seal( $change + self::CLAIMS );
	}

	public function test_seal_wants_every_claim_but_the_ones_it_fills_in(): void {
		foreach ( array_keys( self::CLAIMS ) as $k ) {
			try {
				Ref::seal( array_diff_key( self::CLAIMS, array( $k => 0 ) ) );
				$this->fail( "sealed without $k" );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
		// v, k, s and l are filled in: schema 2, no scope, unsigned, on demand.
		foreach ( array( 'k', 's', 'l' ) as $k ) {
			$this->assertSame( self::v2(), Ref::open( Ref::seal( array_diff_key( self::v2(), array( $k => 0 ) ) ) ), $k );
		}
	}

	public function test_the_longest_reference_that_seals_also_opens(): void {
		$claims = self::CLAIMS;
		for ( $n = 1200; $n < 1600; $n++ ) {
			$claims['t'] = str_repeat( 'a', $n );
			try {
				$ref = Ref::seal( $claims );
			} catch ( \InvalidArgumentException ) {
				break;
			}
			$this->assertLessThanOrEqual( Ref::MAX_LENGTH, strlen( $ref ) );
			$this->assertSame( $claims['t'], Ref::open( $ref )['t'] ?? null, "length $n" );
		}
		$this->assertLessThan( 1600, $n, 'seal() refuses claims too long to open' );
	}

	public function test_errors_name_no_secret_and_no_claim(): void {
		try {
			Ref::seal( array( 'p' => -1 ) + self::CLAIMS );
			$this->fail( 'no exception' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringNotContainsString( self::SALT, $e->getMessage() );
			$this->assertStringNotContainsString( 'media.example.com', $e->getMessage() );
			$this->assertStringNotContainsString( '-1', $e->getMessage() );
		}
		foreach ( array( array( 'k' => 'Secret_Scope:4' ), array( 'v' => 1 ) ) as $change ) {
			try {
				Ref::seal( $change + self::CLAIMS );
				$this->fail( 'no exception' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertStringNotContainsString( 'Secret_Scope', $e->getMessage() );
				$this->assertStringNotContainsString( 'media.example.com', $e->getMessage() );
			}
		}
	}
}
