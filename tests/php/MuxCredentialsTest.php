<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Credentials;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The Mux API token. Fakes only: no real token is ever used, printed or committed. Assertions
 * about the secret use str_contains() with assertFalse(), so a failure never prints it.
 */
final class MuxCredentialsTest extends TestCase {
	private const ID     = 'cueflagtestid0001';
	private const SECRET = 'fakeSecret+for/cueflag=tests0123456789';

	/** @var array<string, array{value: mixed, ttl: int}> a transient store that outlives Credentials::reset(), like the site's */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( $k ) => array_key_exists( $k, $this->transients ) ? $this->transients[ $k ]['value'] : false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$this->transients[ $k ] = array( 'value' => $v, 'ttl' => $ttl );
				return true;
			}
		);
	}

	private static function credentials( string $id = self::ID, string $secret = self::SECRET ): Credentials {
		return new Credentials( $id, $secret );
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

	/** True when $haystack holds the secret, its Basic form, or a good part of either. */
	private static function leaks( string $haystack, string $secret = self::SECRET ): bool {
		$basic = base64_encode( self::ID . ':' . $secret );
		return str_contains( $haystack, $secret )
			|| str_contains( $haystack, substr( $secret, 0, 12 ) )
			|| str_contains( $haystack, substr( $secret, -12 ) )
			|| str_contains( $haystack, $basic )
			|| str_contains( $haystack, substr( $basic, -16 ) );
	}

	public function test_hint_is_the_id_s_last_four(): void {
		$this->assertSame( '0001', self::credentials()->hint() );
	}

	public function test_environment_is_12_hex_of_a_namespaced_hash_of_the_id(): void {
		$env = self::credentials()->environment();
		$this->assertSame( substr( hash( 'sha256', 'cueflag-mux|' . self::ID ), 0, 12 ), $env );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/D', $env );
		$this->assertNotSame( $env, self::credentials( 'cueflagtestid0002' )->environment() );
		// The secret plays no part: rotating it keeps the cache.
		$this->assertSame( $env, self::credentials( self::ID, 'anotherFakeSecret0123456789' )->environment() );
	}

	public function test_authorization_is_http_basic_with_the_id_and_secret(): void {
		$this->assertSame( 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ), self::credentials()->authorization() );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function bad_shapes(): array {
		return array(
			'short id'           => array( 'abc1234', self::SECRET ),
			'long id'            => array( str_repeat( 'a', 65 ), self::SECRET ),
			'colon in the id'    => array( 'cueflag:testid0001', self::SECRET ),
			'space in the id'    => array( 'cueflag testid0001', self::SECRET ),
			'newline after id'   => array( self::ID . "\n", self::SECRET ),
			'empty id'           => array( '', self::SECRET ),
			'short secret'       => array( self::ID, 'fifteen-chars15' ),
			'long secret'        => array( self::ID, str_repeat( 's', 257 ) ),
			'newline in secret'  => array( self::ID, "fakeSecret\n0123456789" ),
			'nul in secret'      => array( self::ID, "fakeSecret\x000123456789" ),
			'space in secret'    => array( self::ID, 'fakeSecret 0123456789' ),
			'non-ascii secret'   => array( self::ID, 'fakeSecrét0123456789' ),
			'empty secret'       => array( self::ID, '' ),
		);
	}

	#[DataProvider( 'bad_shapes' )]
	public function test_the_constructor_checks_the_shape_and_never_echoes_it( string $id, string $secret ): void {
		try {
			new Credentials( $id, $secret );
			$this->fail( 'accepted a bad shape' );
		} catch ( \InvalidArgumentException $e ) {
			// The constructor's own frame (the test method's frame above it holds its arguments, of course).
			$frame = $e->getTrace()[0];
			$this->assertSame( array( Credentials::class, '__construct' ), array( $frame['class'] ?? '', $frame['function'] ) );
			$out = $e->getMessage() . print_r( $frame, true );
			$this->assertFalse( '' !== $secret && str_contains( $out, $secret ), 'the exception holds the secret' );
			$this->assertFalse( '' !== $id && str_contains( $e->getMessage(), $id ), 'the message holds the ID' );
		}
	}

	public function test_the_secret_is_redacted_from_traces(): void {
		$param = ( new \ReflectionMethod( Credentials::class, '__construct' ) )->getParameters()[1];
		$this->assertSame( 'secret', $param->getName() );
		$this->assertNotEmpty( $param->getAttributes( \SensitiveParameter::class ) );
	}

	public function test_json_print_r_var_export_var_dump_and_casts_never_hold_the_secret(): void {
		$c = self::credentials();
		$this->assertSame( '[]', json_encode( $c ) );
		$this->assertSame( array(), $c->jsonSerialize() );
		ob_start();
		var_dump( $c );
		$dump = (string) ob_get_clean();
		ob_start();
		debug_zval_dump( $c );
		$zval = (string) ob_get_clean();
		foreach ( array(
			'json'            => (string) json_encode( $c ),
			'json in a list'  => (string) json_encode( array( 'c' => $c ) ),
			'print_r'         => print_r( $c, true ),
			'var_export'      => var_export( $c, true ),
			'var_dump'        => $dump,
			'debug_zval_dump' => $zval,
			'array cast'      => print_r( (array) $c, true ),
			'object vars'     => var_export( get_object_vars( $c ), true ),
		) as $how => $out ) {
			$this->assertFalse( self::leaks( $out ), $how . ' shows the secret' );
		}
		$this->assertSame( array( 'hint' => '…0001', 'secret' => '(redacted)' ), $c->__debugInfo() );
	}

	public function test_credentials_cannot_be_serialized_unserialized_or_cloned(): void {
		try {
			serialize( self::credentials() );
			$this->fail( 'serialized credentials' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'Cueflag: Mux API credentials are not serializable.', $e->getMessage() );
		}
		try {
			unserialize( 'O:' . strlen( Credentials::class ) . ':"' . Credentials::class . '":1:{s:2:"id";s:17:"cueflagtestid0001";}' );
			$this->fail( 'unserialized credentials' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'Cueflag: Mux API credentials are not serializable.', $e->getMessage() );
		}
		$this->expectException( \Error::class ); // a private __clone
		$copy = clone self::credentials(); // phpcs:ignore
		unset( $copy );
	}

	public function test_from_config_is_null_without_the_constants_and_logs_nothing(): void {
		$this->assertFalse( defined( 'CUEFLAG_MUX_TOKEN_ID' ) );
		$this->assertFalse( defined( 'CUEFLAG_MUX_TOKEN_SECRET' ) );
		$this->assertSame( '', self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
		} ) );
		$this->assertSame( '', Credentials::problem() );
		$this->assertSame( '', Credentials::origin() );
		$this->assertFalse( Credentials::failed() );
	}

	public function test_from_config_runs_once_per_request(): void {
		$c = self::credentials();
		Filters\expectApplied( 'cueflag_mux_credentials' )->once()->with( null )->andReturn( $c );
		$this->assertSame( $c, Credentials::from_config() );
		$this->assertSame( $c, Credentials::from_config() );
		$this->assertSame( 'filter', Credentials::origin() );
		Credentials::reset();
		Filters\expectApplied( 'cueflag_mux_credentials' )->once()->andReturn( null );
		$this->assertNull( Credentials::from_config() );
	}

	public function test_the_filter_s_other_answers_are_ignored(): void {
		foreach ( array( 'a string', self::SECRET, true, 1, array( 'id' => self::ID, 'secret' => self::SECRET ), new \stdClass() ) as $answer ) {
			Credentials::reset();
			Filters\expectApplied( 'cueflag_mux_credentials' )->once()->andReturn( $answer );
			$this->assertNull( Credentials::from_config() );
			$this->assertSame( '', Credentials::origin() );
		}
	}

	public function test_a_filter_that_throws_is_logged_by_class_only_and_gives_none(): void {
		Filters\expectApplied( 'cueflag_mux_credentials' )->once()->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'vault said: ' . self::SECRET );
			}
		);
		$log = self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
			$this->assertNull( Credentials::from_config() ); // memoized: logged once
		} );
		$this->assertTrue( Credentials::failed() );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: the Mux API is off: a cueflag_mux_credentials callback failed (RuntimeException).' ) );
		$this->assertFalse( self::leaks( $log ), 'the log holds the secret' );
		$this->assertFalse( str_contains( $log, 'vault' ), 'the log holds the message' );
	}

	public function test_a_throwing_filter_is_logged_at_most_once_an_hour(): void {
		Filters\expectApplied( 'cueflag_mux_credentials' )->twice()->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'no' );
			}
		);
		$log = self::logged( static function (): void {
			Credentials::from_config();
			Credentials::reset(); // the next request
			Credentials::from_config();
		} );
		$this->assertSame( 1, substr_count( $log, 'cueflag_mux_credentials callback failed' ) );
		$this->assertSame( HOUR_IN_SECONDS, $this->transients['cueflag_mux_logged_filter']['ttl'] );
		$this->assertTrue( Credentials::failed() ); // still reported, just not logged again
	}

	// With the constants: each test runs in its own process, which defines fakes.

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_constants(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::SECRET );
		$log = self::logged( function (): void {
			$c = Credentials::from_config();
			$this->assertInstanceOf( Credentials::class, $c );
			$this->assertSame( '0001', $c->hint() );
			$this->assertTrue( 'Basic ' . base64_encode( self::ID . ':' . self::SECRET ) === $c->authorization() );
		} );
		$this->assertTrue( '' === $log, 'something was logged' );
		$this->assertSame( 'constants', Credentials::origin() );
		$this->assertSame( '', Credentials::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_filter_sees_the_constants_credentials_and_may_replace_them(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::SECRET );
		$other = new Credentials( 'cueflagtestid0002', 'anotherFakeSecret0123456789' );
		Filters\expectApplied( 'cueflag_mux_credentials' )->once()->with( \Mockery::on( static fn( $c ) => $c instanceof Credentials && '0001' === $c->hint() ) )->andReturn( $other );
		$this->assertSame( $other, Credentials::from_config() );
		$this->assertSame( 'filter', Credentials::origin() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_the_id_names_the_missing_secret_without_any_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		$log = self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
			$this->assertNull( Credentials::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_SECRET', Credentials::problem() );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: the Mux API is off: CUEFLAG_MUX_TOKEN_SECRET is missing, or is not' ) );
		$this->assertSame( 1, substr_count( trim( $log ), "\n" ) + 1 );
		$this->assertFalse( str_contains( $log, self::ID ), 'the log holds the ID' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_malformed_constant_is_logged_at_most_once_an_hour(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', 'short' );
		$log = self::logged( static function (): void {
			for ( $i = 0; $i < 3; $i++ ) { // three requests
				Credentials::reset();
				Credentials::from_config();
			}
		} );
		$this->assertSame( 1, substr_count( $log, 'CUEFLAG_MUX_TOKEN_SECRET is missing, or is not' ) );
		$this->assertSame( HOUR_IN_SECONDS, $this->transients['cueflag_mux_logged_cueflag_mux_token_secret']['ttl'] );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_SECRET', Credentials::problem() ); // still reported
		// The other constant's problem is its own.
		unset( $this->transients['cueflag_mux_logged_cueflag_mux_token_secret'] );
		$this->assertSame( array(), $this->transients );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_the_secret_names_the_missing_id_without_any_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::SECRET );
		$log = self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_ID', Credentials::problem() );
		$this->assertTrue( str_contains( $log, 'CUEFLAG_MUX_TOKEN_ID is missing, or is not' ), 'the log names the ID constant' );
		$this->assertFalse( self::leaks( $log ), 'the log holds the secret' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_malformed_id_is_refused_without_its_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', 'not/an:id-secretish' );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::SECRET );
		$log = self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_ID', Credentials::problem() );
		$this->assertFalse( str_contains( $log, 'secretish' ), 'the log holds the ID value' );
		$this->assertFalse( self::leaks( $log ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_malformed_secret_is_refused_without_its_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', 'short-secret' );
		$log = self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_SECRET', Credentials::problem() );
		$this->assertFalse( str_contains( $log, 'short-secret' ), 'the log holds the secret' );
		$this->assertFalse( str_contains( $log, self::ID ), 'the log holds the ID' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_non_string_constant_is_refused(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', array( 'not', 'a', 'secret' ) );
		self::logged( function (): void {
			$this->assertNull( Credentials::from_config() );
		} );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_SECRET', Credentials::problem() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_filter_may_supply_credentials_when_the_constants_are_broken(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', 'bad' );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::SECRET );
		$c = self::credentials();
		Filters\expectApplied( 'cueflag_mux_credentials' )->once()->with( null )->andReturn( $c );
		self::logged( function () use ( $c ): void {
			$this->assertSame( $c, Credentials::from_config() );
		} );
		$this->assertSame( 'filter', Credentials::origin() );
		$this->assertSame( 'CUEFLAG_MUX_TOKEN_ID', Credentials::problem() ); // still describes the constants
	}
}
