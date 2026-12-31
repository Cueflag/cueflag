<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Captions;
use Cueflag\Fetch;
use Cueflag\Mux\Signer;
use Cueflag\Sources;
use Cueflag\Tokens;

final class CaptionsTest extends TestCase {
	use ThrowawayKey;
	use FakeMuxCache;

	private const KID = 'CaptionsTestKid1';
	/** @var array<string, mixed> */
	private array $store = array();
	/** @var array<string, int> the TTL each key was last stored with */
	private array $ttls = array();
	private string $locale = 'en_US';

	protected function setUp(): void {
		parent::setUp();
		$this->store  = array();
		$this->ttls   = array();
		$this->locale = 'en_US';
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$this->store[ $k ] = $v;
				$this->ttls[ $k ]  = $ttl;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->store[ $k ] );
				return true;
			}
		);
		Functions\when( 'get_locale' )->alias( fn() => $this->locale );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $k ) ) );
		$this->serve_fixtures();
	}

	private function serve_fixtures(): void {
		$dir        = dirname( __DIR__ ) . '/fixtures/hls/';
		Fetch::$fake = static function ( string $url ) use ( $dir ): array {
			$file = match ( true ) {
				str_starts_with( $url, 'https://stream.mux.com/' ) => 'master.m3u8',
				str_contains( $url, '/en/subtitles.m3u8' )         => 'subtitles.m3u8',
				str_ends_with( (string) parse_url( $url, PHP_URL_PATH ), '/0.vtt' ) => '0.vtt',
				str_ends_with( (string) parse_url( $url, PHP_URL_PATH ), '/1.vtt' ) => '1.vtt',
				default => null,
			};
			return null === $file
				? array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' )
				: array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( $dir . $file ), 'error' => '' );
		};
	}

	/** Fetch that fails the test if the network is touched. */
	private function offline(): void {
		Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
	}

	/** Serve a custom master, playlist and segment body. */
	private function serve( string $master, string $playlist, string $segment = '' ): void {
		Fetch::$fake = static function ( string $url ) use ( $master, $playlist, $segment ): array {
			$body = match ( true ) {
				str_starts_with( $url, 'https://stream.mux.com/' ) => $master,
				str_ends_with( (string) parse_url( $url, PHP_URL_PATH ), '.m3u8' ) => $playlist,
				default => $segment,
			};
			return array( 'ok' => true, 'status' => 200, 'body' => $body, 'error' => '' );
		};
	}

	private function master( string $uri ): string {
		return "#EXTM3U\n#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID=\"s\",NAME=\"English\",AUTOSELECT=YES,DEFAULT=NO,FORCED=NO,LANGUAGE=\"en\",URI=\"{$uri}\"\n";
	}

	/** @param list<Captions\Provider>|Captions\Provider $providers */
	private function providers( $providers ): void {
		Filters\expectApplied( 'cueflag_caption_providers' )->andReturn( $providers );
	}

	private function provider( array $answer ): Captions\Provider {
		return new class( $answer ) implements Captions\Provider {
			public function __construct( private array $answer ) {}
			public function name(): string {
				return 'Test Provider!';
			}
			public function handles( string $media_key ): bool {
				return true;
			}
			public function cues( string $media_key, string $locale ): array {
				return $this->answer;
			}
		};
	}

	private function throwing( string $where ): Captions\Provider {
		return new class( $where ) implements Captions\Provider {
			public function __construct( private string $where ) {}
			public function name(): string {
				$this->maybe( 'name' );
				return 'bad';
			}
			public function handles( string $media_key ): bool {
				$this->maybe( 'handles' );
				return true;
			}
			public function cues( string $media_key, string $locale ): array {
				$this->maybe( 'cues' );
				return array( 'status' => 'none' );
			}
			private function maybe( string $at ): void {
				if ( $this->where === $at || 'cues' === $this->where && 'name' === $at ) {
					throw new \RuntimeException( 'secret detail' );
				}
			}
		};
	}

	public function test_mux_manifest_to_merged_cues(): void {
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( 'ok', $r['status'] );
		$this->assertSame( 'mux-hls', $r['provider'] );
		$this->assertSame( 'en', $r['language'] );
		$this->assertCount( 4, $r['cues'] ); // the boundary cue once
		$this->assertSame( 'This line crosses the boundary.', $r['cues'][2][2] );
	}

	public function test_cached_by_environment_and_media_key(): void {
		Captions::for_media( 'mux:abc123' );
		$this->offline();
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123' )['status'] ); // from the cache
		$keys = array_keys( $this->store );
		$this->assertCount( 2, $keys ); // the value and its small status
		$this->assertMatchesRegularExpression( '/^cueflag_cc_[0-9a-f]{24}$/D', $keys[0] );
		$this->assertSame( Captions::cache_key( 'mux:abc123' ), $keys[0] );
		$this->assertSame( $keys[0] . '_s', $keys[1] );
	}

	public function test_the_key_depends_on_environment_media_and_locale(): void {
		$base = Captions::cache_key( 'mux:abc123' );
		$this->assertNotSame( $base, Captions::cache_key( 'mux:abc124' ) );
		$this->locale = 'es_ES';
		$this->assertNotSame( $base, Captions::cache_key( 'mux:abc123' ) ); // another locale picks another track
		$this->locale = 'en_US';
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		$this->assertNotSame( $base, Captions::cache_key( 'mux:abc123' ) );
	}

	public function test_no_urls_in_the_cache(): void {
		Captions::for_media( 'mux:abc123' );
		$this->assertStringNotContainsString( 'https://', serialize( $this->store ) );
	}

	public function test_ttls_by_outcome(): void {
		Captions::for_media( 'mux:abc123' );
		$this->assertSame( WEEK_IN_SECONDS, $this->ttls[ Captions::cache_key( 'mux:abc123' ) ] );

		$this->store = array();
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 500, 'body' => '', 'error' => 'http_500' );
		Captions::for_media( 'mux:abc123' );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->ttls[ Captions::cache_key( 'mux:abc123' ) ] );

		$this->store = array();
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\nhttps://stream.mux.com/v.m3u8\n", 'error' => '' );
		$this->assertSame( 'none', Captions::for_media( 'mux:abc123' )['status'] );
		$this->assertSame( 6 * HOUR_IN_SECONDS, $this->ttls[ Captions::cache_key( 'mux:abc123' ) ] );
	}

	public function test_failure_cached_briefly_and_named(): void {
		Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 500, 'body' => '', 'error' => 'http_500' );
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( 'error', $r['status'] );
		$this->assertStringContainsString( 'http_500', $r['error'] );
		$this->offline();
		$this->assertStringContainsString( 'http_500', Captions::for_media( 'mux:abc123' )['error'] ); // not retried at once
	}

	public function test_busy_while_another_request_builds(): void {
		$this->store[ Captions::cache_key( 'mux:abc123' ) . '_lock' ] = 1;
		$this->assertSame( 'busy', Captions::for_media( 'mux:abc123' )['status'] );
		$this->assertArrayNotHasKey( Captions::cache_key( 'mux:abc123' ), $this->store ); // busy is never cached
	}

	public function test_the_lock_is_held_for_40_seconds_while_building_and_then_released(): void {
		$key   = Captions::cache_key( 'mux:abc123' ) . '_lock';
		$seen  = array();
		$inner = Fetch::$fake;
		Fetch::$fake = function ( string $url, int $max ) use ( $key, &$seen, $inner ) {
			$seen[] = array( $this->store[ $key ] ?? null, $this->ttls[ $key ] ?? null );
			return $inner( $url, $max );
		};
		Captions::for_media( 'mux:abc123' );
		$this->assertSame( array( 1, 40 ), $seen[0] );
		$this->assertArrayNotHasKey( $key, $this->store );
	}

	public function test_the_lock_is_released_when_a_provider_throws(): void {
		$boom = new class() implements Captions\Provider {
			public function name(): string {
				return 'boom';
			}
			public function handles( string $media_key ): bool {
				return true;
			}
			public function cues( string $media_key, string $locale ): array {
				throw new \RuntimeException( 'secret detail' );
			}
		};
		Filters\expectApplied( 'cueflag_caption_providers' )->andReturn( array( $boom ) );
		$r = Captions::for_media( 'x:1' );
		$this->assertSame( 'error', $r['status'] );
		$this->assertStringNotContainsString( 'secret', $r['error'] );
		$this->assertArrayNotHasKey( Captions::cache_key( 'x:1' ) . '_lock', $this->store );
		$this->assertSame( 'error', Captions::for_media( 'x:1' )['status'] ); // and it's cached briefly, not a stuck lock
	}

	public function test_a_malformed_provider_answer_is_an_error(): void {
		$bad = new class() implements Captions\Provider {
			public function name(): string {
				return 'bad';
			}
			public function handles( string $media_key ): bool {
				return true;
			}
			public function cues( string $media_key, string $locale ): array {
				return array( 'status' => 'ok' ); // no cues
			}
		};
		Filters\expectApplied( 'cueflag_caption_providers' )->andReturn( array( $bad ) );
		$this->assertSame( 'error', Captions::for_media( 'x:1' )['status'] );
	}

	public function test_a_corrupt_cache_entry_is_rebuilt(): void {
		$this->store[ Captions::cache_key( 'mux:abc123' ) ] = array( 'status' => 'ok', 'cues' => 'nope' );
		$this->assertCount( 4, Captions::for_media( 'mux:abc123' )['cues'] );
		$this->store[ Captions::cache_key( 'mux:abc123' ) ] = 'garbage';
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123' )['status'] );
	}

	public function test_a_value_over_4_mib_is_cached_as_too_large(): void {
		$this->providers( array( $this->provider( array( 'status' => 'ok', 'language' => 'en', 'cues' => array_fill( 0, 3000, array( 0.0, 1.0, str_repeat( 'a', 2000 ), '' ) ) ) ) ) );
		$r = Captions::for_media( 'x:1' );
		$this->assertSame( array( 'error', 'too_large' ), array( $r['status'], $r['error'] ) );
		$this->assertSame( 6 * HOUR_IN_SECONDS, $this->ttls[ Captions::cache_key( 'x:1' ) ] );
		$this->assertSame( 'too_large', $this->store[ Captions::cache_key( 'x:1' ) ]['error'] );
		$this->assertArrayNotHasKey( Captions::cache_key( 'x:1' ) . '_lock', $this->store );
	}

	public function test_a_store_that_refuses_the_value_is_cached_as_too_large(): void {
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				if ( is_array( $v ) && 'ok' === ( $v['status'] ?? '' ) ) {
					return false; // e.g. Memcached's 1 MB limit
				}
				$this->store[ $k ] = $v;
				return true;
			}
		);
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( 'too_large', $r['error'] );
		$this->assertSame( 'too_large', $this->store[ Captions::cache_key( 'mux:abc123' ) ]['error'] );
	}

	public function test_no_provider_for_other_media(): void {
		$this->assertSame( 'none', Captions::for_media( 'youtube:dQw4w9WgXcQ' )['status'] );
		$this->assertSame( 'none', Captions::for_media( '' )['status'] );
		$this->assertSame( 'error', Captions::for_media( 'mux:../../etc' )['status'] );
		$this->assertSame( array(), array_filter( array_keys( $this->store ), fn( $k ) => str_contains( $k, 'youtube' ) ) );
	}

	public function test_has_provider(): void {
		$this->assertTrue( Captions::has_provider( 'mux:abc123' ) );
		$this->assertFalse( Captions::has_provider( 'youtube:dQw4w9WgXcQ' ) );
		$this->assertFalse( Captions::has_provider( '' ) );
		$this->assertSame( array(), $this->store );
	}

	public function test_cached_state_reads_the_cache_and_never_fetches(): void {
		$this->offline();
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
		$this->assertSame( 'unknown', Captions::cached_state( 'youtube:x' ) );

		$key = Captions::cache_key( 'mux:abc123' ) . '_s'; // never the value itself
		$this->store[ $key ] = 'ok';
		$this->assertSame( 'cues', Captions::cached_state( 'mux:abc123' ) );
		$this->store[ $key ] = 'none';
		$this->assertSame( 'none', Captions::cached_state( 'mux:abc123' ) );
		$this->store[ $key ] = 'error';
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
		$this->store[ $key ] = array( 'garbage' );
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
	}

	public function test_offer_state_is_cached_state_or_null_without_a_provider(): void {
		$this->offline();
		$this->assertNull( Captions::offer_state( 'youtube:x' ) );
		$this->assertNull( Captions::offer_state( '' ) );
		$this->assertSame( 'unknown', Captions::offer_state( 'mux:abc123' ) );
		$this->store[ Captions::cache_key( 'mux:abc123' ) . '_s' ] = 'none';
		$this->assertSame( 'none', Captions::offer_state( 'mux:abc123' ) );
		$this->store[ Captions::cache_key( 'mux:abc123' ) . '_s' ] = 'ok';
		$this->assertSame( 'cues', Captions::offer_state( 'mux:abc123' ) );
	}

	public function test_flush_drops_the_entry(): void {
		Captions::for_media( 'mux:abc123' );
		Captions::flush( 'mux:abc123' );
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
	}

	public function test_storing_the_same_value_twice_keeps_the_cues(): void {
		// Database mode: update_option() returns false when nothing changed.
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v, $ttl = 0 ) {
				$same              = isset( $this->store[ $k ] ) && $this->store[ $k ] === $v;
				$this->store[ $k ] = $v;
				return ! $same;
			}
		);
		$first = Captions::for_media( 'mux:abc123' );
		unset( $this->store[ Captions::cache_key( 'mux:abc123' ) . '_s' ] );
		$store = new \ReflectionMethod( Captions::class, 'store' );
		$again = $store->invoke( null, Captions::cache_key( 'mux:abc123' ), $first );
		$this->assertSame( 'ok', $again['status'] );
		$this->assertSame( 'ok', $this->store[ Captions::cache_key( 'mux:abc123' ) ]['status'] );
		$this->assertSame( 'cues', Captions::cached_state( 'mux:abc123' ) );
	}

	public function test_a_flush_gives_a_new_generation_not_a_counter(): void {
		Captions::flush( 'mux:abc123' );
		$a = Captions::cache_key( 'mux:abc123' );
		usleep( 2 );
		Captions::flush( 'mux:abc123' );
		$this->assertNotSame( $a, Captions::cache_key( 'mux:abc123' ) );
	}

	public function test_the_generation_marker_expires_after_the_longest_an_entry_lives(): void {
		Captions::flush( 'mux:abc123' );
		$key = 'cueflag_cg_' . substr( md5( 'mux:abc123' ), 0, 24 );
		$this->assertArrayHasKey( $key, $this->store );
		$this->assertSame( Captions::TTL, $this->ttls[ $key ], 'not autoloaded forever' );
		$this->assertGreaterThanOrEqual( max( Captions::TTL, Captions::NONE_TTL, Captions::MISS_TTL ), $this->ttls[ $key ] );
	}

	public function test_non_finite_times_and_long_text_are_dropped_or_cut(): void {
		$cues = array( array( INF, 2.0, 'a', '' ), array( 1.0, NAN, 'b', '' ), array( 1.0, 2.0, str_repeat( 'é', \Cueflag\Vtt::MAX_TEXT + 10 ), '' ) );
		$this->providers( array( $this->provider( array( 'status' => 'ok', 'language' => 'en', 'cues' => $cues ) ) ) );
		$r = Captions::for_media( 'x:1' );
		$this->assertCount( 1, $r['cues'] );
		$this->assertSame( \Cueflag\Vtt::MAX_TEXT, mb_strlen( $r['cues'][0][2] ) );
	}

	public function test_flush_clears_every_locale(): void {
		Captions::for_media( 'mux:abc123' );
		$this->locale = 'es_ES';
		Captions::for_media( 'mux:abc123' );
		Captions::flush( 'mux:abc123' );
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
		$this->locale = 'en_US';
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123' )['status'] ); // rebuilt
	}

	public function test_a_throwing_handles_is_skipped(): void {
		$this->providers( array( $this->throwing( 'handles' ), $this->provider( array( 'status' => 'none' ) ) ) );
		$this->assertTrue( Captions::has_provider( 'x:1' ) );
		$this->assertSame( 'none', Captions::for_media( 'x:1' )['status'] );
	}

	public function test_only_throwing_providers_mean_no_provider(): void {
		$this->providers( array( $this->throwing( 'handles' ) ) );
		$this->assertFalse( Captions::has_provider( 'x:1' ) );
		$this->assertSame( 'unknown', Captions::cached_state( 'x:1' ) );
		$this->assertSame( 'none', Captions::for_media( 'x:1' )['status'] );
	}

	public function test_a_throwing_name_is_survived(): void {
		$this->providers( array( $this->throwing( 'name' ) ) );
		$r = Captions::for_media( 'x:1' );
		$this->assertSame( array( 'none', 'unknown' ), array( $r['status'], $r['provider'] ) );
		$this->assertArrayNotHasKey( Captions::cache_key( 'x:1' ) . '_lock', $this->store );
	}

	public function test_the_provider_name_is_a_key(): void {
		$this->providers( array( $this->provider( array( 'status' => 'none' ) ) ) );
		$this->assertSame( 'testprovider', Captions::for_media( 'y:1' )['provider'] );
	}

	public function test_a_single_provider_from_the_filter_is_wrapped(): void {
		$this->providers( $this->provider( array( 'status' => 'none' ) ) );
		$this->assertTrue( Captions::has_provider( 'x:1' ) );
	}

	public function test_provider_output_is_normalised_before_caching(): void {
		$cues = array(
			array( 1.0, 2.0, 'ok', '' ),
			array( '3', '4', 'string numbers', 'v' ),
			array( 5.0, 6.0 ),
			array( 'a', 6.0, 'x', '' ),
			array( 7.0, 8.0, array( 'x' ), '' ),
			'junk',
		);
		$this->providers( array( $this->provider( array( 'status' => 'ok', 'language' => 'en-US', 'cues' => $cues, 'extra' => 'dropped', 'error' => 'ignored' ) ) ) );
		$r = Captions::for_media( 'x:1' );
		$this->assertSame( array( 'provider', 'status', 'language', 'cues' ), array_keys( $r ) );
		$this->assertSame( array( array( 1.0, 2.0, 'ok', '' ), array( 3.0, 4.0, 'string numbers', 'v' ) ), $r['cues'] );
		$this->assertSame( $r, $this->store[ Captions::cache_key( 'x:1' ) ] );
	}

	public function test_language_and_error_must_look_right(): void {
		$cue = array( array( 1.0, 2.0, 'a', '' ) );
		$this->providers( array( $this->provider( array( 'status' => 'ok', 'language' => '<script>', 'cues' => $cue ) ) ) );
		$this->assertSame( 'und', Captions::for_media( 'x:1' )['language'] );
	}

	public function test_an_error_code_cannot_carry_a_url(): void {
		$this->providers( array( $this->provider( array( 'status' => 'error', 'error' => 'Bad <b>Error</b> https://x.test/?sig=1' ) ) ) );
		$this->assertSame( 'unknown', Captions::for_media( 'y:1' )['error'] );
	}

	public function test_a_plain_error_code_is_kept(): void {
		$this->providers( array( $this->provider( array( 'status' => 'error', 'error' => 'master:http_500' ) ) ) );
		$this->assertSame( 'master:http_500', Captions::for_media( 'y:1' )['error'] );
	}

	public function test_cues_are_capped(): void {
		$cues = array_fill( 0, \Cueflag\Vtt::MAX_CUES + 5, array( 1.0, 2.0, 'a', '' ) );
		$this->providers( array( $this->provider( array( 'status' => 'ok', 'language' => 'en', 'cues' => $cues ) ) ) );
		$this->assertCount( \Cueflag\Vtt::MAX_CUES, Captions::for_media( 'x:1' )['cues'] );
	}

	public function test_the_lock_uses_the_object_cache_when_there_is_one(): void {
		$cache = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $k, $v, $g = '', $ttl = 0 ) use ( &$cache ) {
				if ( isset( $cache[ $k ] ) ) {
					return false;
				}
				$cache[ $k ] = $ttl;
				return true;
			}
		);
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $k ) use ( &$cache ) {
				unset( $cache[ $k ] );
				return true;
			}
		);
		$lock = Captions::cache_key( 'mux:abc123' ) . '_lock';
		$seen = null;
		$base = Fetch::$fake;
		Fetch::$fake = function ( string $url, int $max ) use ( &$cache, $lock, &$seen, $base ) {
			$seen ??= $cache[ $lock ] ?? null;
			return $base( $url, $max );
		};
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123' )['status'] );
		$this->assertSame( 40, $seen );
		$this->assertSame( array(), $cache );
		$this->assertArrayNotHasKey( $lock, $this->store );
		Captions::flush( 'mux:abc123' );
		$cache[ Captions::cache_key( 'mux:abc123' ) . '_lock' ] = 40; // someone else is building
		$this->assertSame( 'busy', Captions::for_media( 'mux:abc123' )['status'] );
	}

	/** A master with Mux's generated "English CC" (AUTOSELECT) and an uploaded "English", each with its own words. */
	private function serve_two_english_tracks(): void {
		Fetch::$fake = static function ( string $url ): array {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			$body = match ( true ) {
				str_starts_with( $url, 'https://stream.mux.com/' ) => "#EXTM3U\n"
					. "#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID=\"s\",NAME=\"English CC\",AUTOSELECT=YES,DEFAULT=NO,FORCED=NO,LANGUAGE=\"en\",URI=\"https://manifest-test.fastly.mux.com/gen/subtitles.m3u8\"\n"
					. "#EXT-X-MEDIA:TYPE=SUBTITLES,GROUP-ID=\"s\",NAME=\"English\",AUTOSELECT=NO,DEFAULT=NO,FORCED=NO,LANGUAGE=\"en\",URI=\"https://manifest-test.fastly.mux.com/up/subtitles.m3u8\"\n",
				str_ends_with( $path, '.m3u8' ) => "#EXTM3U\n#EXT-X-TARGETDURATION:30\n#EXTINF:30,\n" . ( str_contains( $path, '/gen/' ) ? 'gen' : 'up' ) . ".vtt\n#EXT-X-ENDLIST\n",
				default => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n" . ( str_ends_with( $path, '/gen.vtt' ) ? 'Machine words' : 'Author words' ) . "\n",
			};
			return array( 'ok' => true, 'status' => 200, 'body' => $body, 'error' => '' );
		};
	}

	public function test_mux_reads_the_uploaded_track_when_the_mux_cache_lists_the_generated_one(): void {
		$this->fake_mux_cache();
		$this->serve_two_english_tracks();
		$this->put_mux( 'abc123', array( 'policy' => 'public', 'generated' => array( array( 'language' => 'en', 'name' => 'English CC' ) ) ) );
		$r = ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' );
		$this->assertSame( 'ok', $r['status'] );
		$this->assertSame( 'Author words', $r['cues'][0][2] );
		$this->assertSame( array(), $this->mux_scheduled ); // the cache answered: no lookup
	}

	public function test_mux_without_the_api_falls_back_to_the_name_rule(): void {
		$this->fake_mux_cache();
		$this->mux_credentials = null;
		\Cueflag\Mux\Credentials::reset();
		$this->serve_two_english_tracks();
		$r = ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' );
		$this->assertSame( 'Machine words', $r['cues'][0][2] ); // "English CC" doesn't say generated
	}

	public function test_mux_waits_for_the_lookup_before_choosing_between_two_tracks_in_one_language(): void {
		// The cache doesn't know the ID yet: a background lookup is scheduled, and the answer is a
		// miss (retried in minutes), not a week of the wrong track.
		$this->fake_mux_cache();
		$this->serve_two_english_tracks();
		$r = ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' );
		$this->assertSame( array( 'status' => 'error', 'error' => 'tracks_pending' ), $r );
		$this->assertCount( 1, $this->mux_scheduled );
		// One track per language: no reason to wait.
		$this->serve_fixtures();
		$this->assertSame( 'ok', ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' )['status'] );
		// WP-Cron never ran: once the queued mark lapses (5 minutes), the name rule decides.
		$this->serve_two_english_tracks();
		foreach ( array_keys( $this->mux_transients ) as $k ) {
			if ( str_ends_with( $k, '_q' ) ) {
				unset( $this->mux_transients[ $k ] );
			}
		}
		$this->assertTrue( \Cueflag\Mux\Client::pending( 'abc123' ) );
		$this->assertSame( 'Machine words', ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' )['cues'][0][2] );
		$this->assertCount( 1, $this->mux_scheduled ); // the event still waits: nothing queued again
		// An answer cached before 0.7.0 (no list): the name rule, at once.
		$this->serve_two_english_tracks();
		$this->put_mux( 'abc123', array( 'policy' => 'public' ) );
		$this->assertSame( 'Machine words', ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' )['cues'][0][2] );
	}

	public function test_mux_refuses_a_playlist_off_mux(): void {
		$asked = array();
		Fetch::$fake = function ( string $url ) use ( &$asked ): array {
			$asked[] = $url;
			return array( 'ok' => true, 'status' => 200, 'body' => $this->master( 'https://evil.example/en/subtitles.m3u8' ), 'error' => '' );
		};
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( array( 'error', 'playlist_host' ), array( $r['status'], $r['error'] ) );
		$this->assertCount( 1, $asked ); // only the master
	}

	public function test_mux_refuses_segments_off_mux(): void {
		$asked = array();
		$list  = "#EXTM3U\n#EXT-X-TARGETDURATION:30\n#EXTINF:30,\nhttps://evil.example/0.vtt\n#EXT-X-ENDLIST\n";
		$this->serve( $this->master( 'https://manifest.fastly.mux.com/en/subtitles.m3u8' ), $list );
		$inner = Fetch::$fake;
		Fetch::$fake = function ( string $url, int $max ) use ( &$asked, $inner ) {
			$asked[] = $url;
			return $inner( $url, $max );
		};
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( array( 'error', 'segments' ), array( $r['status'], $r['error'] ) );
		$this->assertNotContains( 'https://evil.example/0.vtt', $asked );
	}

	public function test_segments_without_cues_are_an_error_not_none(): void {
		$list = "#EXTM3U\n#EXT-X-TARGETDURATION:30\n#EXTINF:30,\nhttps://chunk.fastly.mux.com/0.vtt\n#EXT-X-ENDLIST\n";
		$this->serve( $this->master( 'https://manifest.fastly.mux.com/en/subtitles.m3u8' ), $list, "WEBVTT\n\n" );
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( array( 'error', 'no_cues' ), array( $r['status'], $r['error'] ) );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $this->ttls[ Captions::cache_key( 'mux:abc123' ) ] );
	}

	public function test_an_explicit_captions_file_wins(): void {
		Filters\expectApplied( 'cueflag_caption_providers' )->never();
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/uploads' ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nFrom a file.", 'error' => '' );
		$r = Captions::for_media( 'mux:abc123', 'u:https://media.example.com/a.vtt' );
		$this->assertSame( array( 'ok', 'file' ), array( $r['status'], $r['provider'] ) );
		$this->assertSame( 'From a file.', $r['cues'][0][2] );
	}

	// ---- Signed Mux videos (Phase 4, Task 7) -------------------------------------------------

	/** The site's signer is a throwaway one, supplied the way a secrets manager would. */
	private function with_signer(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( self::KID, Signer::parse_key( self::throwaway()[0] ) ) );
	}

	/**
	 * The fixtures behind a signed playback ID: the bare master is 403, the master with a token
	 * is served, and so are the playlist and segments it names (whose own signatures are Mux's).
	 * Records every URL asked for.
	 *
	 * @param list<string> $asked
	 */
	private function serve_signed( array &$asked, string $tokened_error = '' ): void {
		$this->serve_fixtures();
		$inner       = Fetch::$fake;
		Fetch::$fake = static function ( string $url, int $max ) use ( &$asked, $inner, $tokened_error ): array {
			$asked[] = $url;
			if ( str_starts_with( $url, 'https://stream.mux.com/' ) ) {
				if ( ! str_contains( $url, '?token=' ) ) {
					return array( 'ok' => false, 'status' => 403, 'body' => '', 'error' => 'http_403' );
				}
				if ( '' !== $tokened_error ) {
					return array( 'ok' => false, 'status' => 0, 'body' => '', 'error' => $tokened_error );
				}
			}
			return $inner( $url, $max );
		};
	}

	/** A token's payload, after checking its signature against the throwaway public key. */
	private function jwt( string $token ): array {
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

	/** Nothing in $haystack carries our token, a JWT, or a tokened URL. */
	private function assert_tokenless( string $haystack, string $what ): void {
		$this->assertStringNotContainsString( 'token=', $haystack, $what );
		$this->assertDoesNotMatchRegularExpression( '/eyJ[A-Za-z0-9_-]{8,}/', $haystack, $what );
	}

	public function test_a_signed_video_s_captions_are_fetched_with_a_five_minute_video_token(): void {
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		$before = time();
		$r      = Captions::for_media( 'mux:abc123', '', null, true );
		$after  = time();
		$this->assertSame( array( 'ok', 'mux-hls', 'en' ), array( $r['status'], $r['provider'], $r['language'] ) );
		$this->assertCount( 4, $r['cues'] );
		$this->assertSame( 'https://stream.mux.com/abc123.m3u8', $asked[0] ); // the unsigned try first
		$this->assertMatchesRegularExpression( '#^https://stream\.mux\.com/abc123\.m3u8\?token=([A-Za-z0-9_.-]+)$#D', $asked[1] );
		$claims = $this->jwt( rawurldecode( substr( $asked[1], strpos( $asked[1], '=' ) + 1 ) ) );
		$this->assertSame( array( 'abc123', 'v' ), array( $claims['sub'], $claims['aud'] ) );
		$this->assertGreaterThanOrEqual( $before + 300, $claims['exp'] );
		$this->assertLessThanOrEqual( $after + 300, $claims['exp'] );
		// The playlist and its segments as before: the manifest's own URLs, never our token.
		$this->assertSame( 'https://manifest-test.fastly.mux.com/en/subtitles.m3u8?expires=1&signature=c', $asked[2] );
		$this->assertCount( 5, $asked ); // and its two segments
		foreach ( array_slice( $asked, 2 ) as $url ) {
			$this->assertStringNotContainsString( 'token=', $url );
		}
	}

	public function test_a_signed_video_whose_master_is_public_mints_no_token(): void {
		Filters\expectApplied( 'cueflag_signer' )->never();
		$this->serve_fixtures(); // 200 for the bare master
		$r = ( new Captions\MuxHls() )->signed_cues( 'mux:abc123', 'en_US' );
		$this->assertSame( 'ok', $r['status'] );
	}

	public function test_through_captions_a_public_master_mints_no_token_either(): void {
		$this->with_signer();
		$asked = array();
		$this->serve_fixtures();
		$inner       = Fetch::$fake;
		Fetch::$fake = static function ( string $url, int $max ) use ( &$asked, $inner ): array {
			$asked[] = $url;
			return $inner( $url, $max );
		};
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123', '', null, true )['status'] );
		$this->assert_tokenless( implode( "\n", $asked ), 'fetched URLs' );
	}

	public function test_an_unsigned_video_never_signs_even_when_the_master_is_403(): void {
		// Only a resource marked signed (and so needing an integration's yes) may use the key (R2).
		Filters\expectApplied( 'cueflag_signer' )->never();
		$asked = array();
		$this->serve_signed( $asked );
		$r = Captions::for_media( 'mux:abc123' );
		$this->assertSame( array( 'error', 'master:http_403' ), array( $r['status'], $r['error'] ) );
		$this->assertSame( array( 'https://stream.mux.com/abc123.m3u8' ), $asked );
		$this->assertSame( array( 'error', 'master:http_403' ), array_values( array_intersect_key( ( new Captions\MuxHls() )->cues( 'mux:abc123', 'en_US' ), array_flip( array( 'status', 'error' ) ) ) ) );
	}

	public function test_a_signed_video_without_a_signer_has_no_captions_and_touches_nothing(): void {
		// No unsigned fallback (R2), and no fetch at all: the player is "unavailable" too.
		$this->offline();
		$r = Captions::for_media( 'mux:abc123', '', null, true );
		$this->assertSame( array( 'mux-hls', 'error', 'no_signer' ), array( $r['provider'], $r['status'], $r['error'] ) );
		$this->assertSame( array(), $this->store ); // nothing remembered: adding the key works at once
	}

	public function test_a_signed_video_without_a_signer_ignores_its_cached_cues(): void {
		$signer = new Signer( self::KID, Signer::parse_key( self::throwaway()[0] ) );
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () use ( &$signer ) {
				return $signer;
			}
		);
		$asked = array();
		$this->serve_signed( $asked );
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123', '', null, true )['status'] );
		Signer::reset(); // a later request…
		$signer = null;  // …after the key was removed
		$this->offline();
		$this->assertSame( 'no_signer', Captions::for_media( 'mux:abc123', '', null, true )['error'] );
	}

	public function test_the_provider_alone_gives_today_s_error_for_a_403_without_a_signer(): void {
		$asked = array();
		$this->serve_signed( $asked );
		$r = ( new Captions\MuxHls() )->signed_cues( 'mux:abc123', 'en_US' );
		$this->assertSame( array( 'error', 'master:http_403' ), array( $r['status'], $r['error'] ) );
		$this->assertCount( 1, $asked );
	}

	public function test_a_throwing_signer_callback_is_no_signer_logged_by_class_only(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'secret detail' );
			}
		);
		$this->offline();
		$log = self::logged(
			function () {
				$this->assertSame( 'no_signer', Captions::for_media( 'mux:abc123', '', null, true )['error'] );
			}
		);
		$this->assertStringContainsString( 'RuntimeException', $log );
		$this->assertStringNotContainsString( 'secret detail', $log );
	}

	public function test_signed_and_unsigned_never_share_a_cache_entry(): void {
		// The unsigned key is Phase 1's, unchanged; the signed one is its own namespace.
		$this->assertSame( 'cueflag_cc_' . substr( md5( 'local|public|v1|en_US||mux:abc123' ), 0, 24 ), Captions::cache_key( 'mux:abc123' ) );
		$this->assertSame( 'cueflag_cc_' . substr( md5( 'local|signed|v1|en_US||mux:abc123' ), 0, 24 ), Captions::cache_key( 'mux:abc123', true ) );

		// Cues fetched with the key never answer an unsigned resource naming the same ID…
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123', '', null, true )['status'] );
		$this->assertSame( 'cues', Captions::offer_state( 'mux:abc123', true ) );
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123' ) );
		$this->assertSame( 'master:http_403', Captions::for_media( 'mux:abc123' )['error'] );
		$this->assertSame( 'error', $this->store[ Captions::cache_key( 'mux:abc123' ) ]['status'] );
		$this->assertSame( 'ok', $this->store[ Captions::cache_key( 'mux:abc123', true ) ]['status'] );

		// …and an unsigned resource's cache never answers a signed one.
		$this->store = array();
		$this->serve_fixtures();
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc124' )['status'] );
		$this->offline();
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc124', true ) );
	}

	public function test_flush_clears_both_namespaces(): void {
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		Captions::for_media( 'mux:abc123', '', null, true );
		$this->serve_fixtures();
		Captions::for_media( 'mux:abc123' );
		$signed   = Captions::cache_key( 'mux:abc123', true );
		$unsigned = Captions::cache_key( 'mux:abc123' );
		Captions::flush( 'mux:abc123' );
		foreach ( array( $signed, $signed . '_s', $unsigned, $unsigned . '_s' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $this->store );
		}
		$this->assertSame( 'unknown', Captions::cached_state( 'mux:abc123', true ) );
	}

	public function test_a_signed_video_s_token_is_never_cached_logged_or_returned(): void {
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		$log = self::logged(
			function () use ( &$r ) {
				$r = Captions::for_media( 'mux:abc123', '', null, true );
			}
		);
		$this->assertSame( 'ok', $r['status'] );
		$this->assertStringContainsString( '?token=', $asked[1] ); // it was used…
		$this->assert_tokenless( serialize( $this->store ), 'the cache' ); // …and forgotten
		$this->assertStringNotContainsString( 'https://', serialize( $this->store ) );
		$this->assert_tokenless( serialize( array_keys( $this->store ) ), 'the cache keys' );
		$this->assertSame( array( Captions::cache_key( 'mux:abc123', true ), Captions::cache_key( 'mux:abc123', true ) . '_s' ), array_keys( $this->store ) );
		$this->assert_tokenless( serialize( $r ), 'the result' );
		$this->assert_tokenless( $log, 'the error log' );
	}

	public function test_a_failed_signed_fetch_names_no_token_anywhere(): void {
		Functions\when( 'current_user_can' )->justReturn( true ); // an editor, with WP_DEBUG
		foreach ( array( 'http_403', 'http_500', 'http_request_failed', 'too_large' ) as $error ) {
			$this->store = array();
			Signer::reset();
			Tokens::reset();
			$this->with_signer();
			$asked = array();
			$this->serve_signed( $asked, $error );
			$log = self::logged(
				function () use ( &$r ) {
					$r = Captions::for_media( 'mux:abc123', '', null, true );
				}
			);
			$this->assertSame( array( 'error', 'master:' . $error ), array( $r['status'], $r['error'] ), $error );
			$this->assertCount( 2, $asked );
			$this->assert_tokenless( serialize( $r ), $error . ': the result' );
			$this->assert_tokenless( serialize( $this->store ), $error . ': the cache' );
			$this->assert_tokenless( $log, $error . ': the error log' );
			// The editors' debug comment names the source and the code only.
			$this->assert_tokenless( Sources::debug( 'captions', $r['error'], true ), $error . ': the debug comment' );
		}
	}

	public function test_a_signed_playlist_failure_names_no_url(): void {
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		$inner       = Fetch::$fake;
		Fetch::$fake = static function ( string $url, int $max ) use ( $inner ): array {
			return str_contains( $url, 'subtitles.m3u8' )
				? array( 'ok' => false, 'status' => 403, 'body' => '', 'error' => 'http_403' )
				: $inner( $url, $max );
		};
		$r = Captions::for_media( 'mux:abc123', '', null, true );
		$this->assertSame( array( 'error', 'playlist:http_403' ), array( $r['status'], $r['error'] ) );
		$this->assert_tokenless( serialize( $this->store ), 'the cache' );
	}

	public function test_a_third_party_provider_answers_a_signed_video_in_the_signed_namespace(): void {
		// It knows nothing of signing, so it is asked as before; what it says is kept apart all the same.
		$this->with_signer();
		$this->providers( $this->provider( array( 'status' => 'ok', 'language' => 'en', 'cues' => array( array( 0, 1, 'Hi' ) ) ) ) );
		$this->assertSame( 'ok', Captions::for_media( 'mux:abc123', '', null, true )['status'] );
		$this->assertArrayHasKey( Captions::cache_key( 'mux:abc123', true ), $this->store );
		$this->assertArrayNotHasKey( Captions::cache_key( 'mux:abc123' ), $this->store );
	}

	public function test_a_signed_captions_transcript_reads_the_signed_captions(): void {
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/uploads' ) );
		$this->offline();
		$this->assertSame( array( 'error', 'no_signer' ), array_values( Sources::document( 'captions', 'mux:abc123', '', null, true ) ) );
		Signer::reset(); // a later request, with the key
		$this->with_signer();
		$asked = array();
		$this->serve_signed( $asked );
		$this->assertSame( 'ok', Sources::document( 'captions', 'mux:abc123', '', null, true )['status'] );
		$this->assertCount( 5, $asked );
	}

	// ---- Bunny Stream ------------------------------------------------------------------------------

	private const BUNNY = 'bunny:vz-1/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';

	/** @param array<string, string> $files name => body; anything else is 404. @return \ArrayObject the names asked for */
	private function bunny( array $files, string $error = 'http_404' ): \ArrayObject {
		$asked       = new \ArrayObject();
		Fetch::$fake = static function ( string $url ) use ( $files, $asked, $error ): array {
			$base = 'https://vz-1.b-cdn.net/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe/captions/';
			self::assertStringStartsWith( $base, $url );
			$name    = substr( $url, strlen( $base ) );
			$asked[] = $name;
			return isset( $files[ $name ] )
				? array( 'ok' => true, 'status' => 200, 'body' => $files[ $name ], 'error' => '' )
				: array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => $error );
		};
		return $asked;
	}

	public function test_bunny_captions_in_the_site_s_language_else_english(): void {
		$vtt          = "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n";
		$this->locale = 'pt_BR';
		$asked        = $this->bunny( array( 'en-auto.vtt' => $vtt, 'fr.vtt' => $vtt ) );
		$r            = Captions::for_media( self::BUNNY );
		$this->assertSame( array( 'pt-BR.vtt', 'pt.vtt', 'pt-auto.vtt', 'en.vtt', 'en-auto.vtt' ), $asked->getArrayCopy() );
		$this->assertSame( array( 'ok', 'bunny-stream', 'en' ), array( $r['status'], $r['provider'], $r['language'] ) );
		$this->assertSame( 'Hello', $r['cues'][0][2] );
		Captions::for_media( self::BUNNY );
		$this->assertCount( 5, $asked ); // cached
		$this->assertSame( DAY_IN_SECONDS, $this->ttls[ Captions::cache_key( self::BUNNY ) ] ); // edited at Bunny, unseen here
	}

	public function test_bunny_without_captions_and_a_failure(): void {
		$this->bunny( array() );
		$this->assertSame( 'none', Captions::for_media( self::BUNNY )['status'] );
		$this->store = array();
		$asked       = $this->bunny( array(), 'http_403' );
		$this->assertSame( 'error', Captions::for_media( self::BUNNY )['status'] );
		$this->assertCount( 1, $asked ); // refused is not "no such language"
	}

	public function test_a_plain_file_has_no_provider(): void {
		$this->offline();
		$this->assertSame( 'none', Captions::for_media( 'file:' . str_repeat( '0f', 16 ) )['status'] );
	}
}
