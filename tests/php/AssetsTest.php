<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Assets;
use PHPUnit\Framework\Attributes\DataProvider;

final class AssetsTest extends TestCase {
	/** A scratch build folder: an entry script and, optionally, the build's version file. */
	private function build( ?string $version, string $js = 'import "./a-123.js";' ): string {
		$dir = sys_get_temp_dir() . '/cueflag-assets-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( $dir );
		file_put_contents( $dir . 'cueflag.js', $js );
		file_put_contents( $dir . 'cueflag.css', 'a{}' );
		if ( null !== $version ) {
			file_put_contents( $dir . 'version', $version );
		}
		return $dir;
	}

	public function test_version_carries_the_builds_hash(): void {
		// A rebuild without a version bump must change the URL: a cached old entry would import
		// hashed chunks that the build (emptyOutDir) has deleted. The build writes the hash.
		$this->assertSame( CUEFLAG_VERSION . '-3ca76290', Assets::version_of( $this->build( "3ca76290\n" ) ) );
	}

	public function test_version_reads_the_file_rather_than_hashing_the_build(): void {
		// Hashing the 1 MB entry script on every request was the cost this file removes.
		$this->assertSame( Assets::version_of( $this->build( '3ca76290', 'one' ) ), Assets::version_of( $this->build( '3ca76290', 'two' ) ) );
	}

	public static function unusable_version_files(): array {
		return array(
			'missing'     => array( null ),
			'empty'       => array( '' ),
			'not hex'     => array( 'zzzzzzzz' ),
			'too long'    => array( '3ca762901' ),
			'markup'      => array( '"><script>' ),
		);
	}

	#[DataProvider( 'unusable_version_files' )]
	public function test_without_a_usable_version_file_it_is_the_plugin_version( ?string $file ): void {
		$this->assertSame( CUEFLAG_VERSION, Assets::version_of( $this->build( $file ) ) );
		$this->assertSame( CUEFLAG_VERSION, Assets::version_of( sys_get_temp_dir() . '/cueflag-no-such-build/' ) );
	}

	public function test_version_is_the_builds_and_is_worked_out_once(): void {
		$this->assertSame( CUEFLAG_VERSION . '-fa1afe1d', Assets::version() ); // the fixture build's version file
		$this->assertSame( Assets::version(), Assets::version() );
		Assets::reset();
		$this->assertSame( Assets::version_of( CUEFLAG_DIR . 'assets/build/' ), Assets::version() ); // by default, the plugin's own
	}

	public function test_built_follows_the_entry_script(): void {
		$this->assertTrue( Assets::built() );
		Assets::reset( sys_get_temp_dir() . '/cueflag-no-such-build/' );
		$this->assertFalse( Assets::built() );
	}

	public function test_fc_built_needs_the_portal_loader_and_the_player(): void {
		$this->assertTrue( Assets::fc_built() );
		$dir = sys_get_temp_dir() . '/cueflag-build-' . uniqid() . '/';
		mkdir( $dir );
		try {
			file_put_contents( $dir . 'cueflag.js', '//' );
			Assets::reset( $dir );
			$this->assertTrue( Assets::built() );
			$this->assertFalse( Assets::fc_built(), 'no cueflag-fc.js' );
			file_put_contents( $dir . 'cueflag-fc.js', '//' );
			$this->assertFalse( Assets::fc_built(), 'memoized' );
			Assets::reset( $dir );
			$this->assertTrue( Assets::fc_built() );
			unlink( $dir . 'cueflag.js' );
			Assets::reset( $dir );
			$this->assertFalse( Assets::fc_built(), 'no cueflag.js' );
		} finally {
			array_map( 'unlink', glob( $dir . '*' ) );
			rmdir( $dir );
		}
	}

	public function test_register_uses_the_version_for_script_and_style(): void {
		Functions\expect( 'wp_register_script_module' )->once()
			->with( 'cueflag', CUEFLAG_URL . 'assets/build/cueflag.js', array(), Assets::version() );
		Functions\expect( 'wp_register_style' )->once()
			->with( 'cueflag', CUEFLAG_URL . 'assets/build/cueflag.css', array(), Assets::version() );
		Assets::register();
		$this->addToAssertionCount( 2 ); // the two expectations, verified in tearDown
	}

	private function stub_page( mixed $queried ): void {
		Functions\when( 'get_queried_object' )->justReturn( $queried );
		// The whole tag name, as has_shortcode() matches it: "[cueflag_time" isn't "[cueflag".
		Functions\when( 'has_shortcode' )->alias( static fn( $content, $tag ) => 1 === preg_match( '/\[' . preg_quote( $tag, '/' ) . '(?![\w-])/', (string) $content ) );
		Functions\when( 'has_block' )->justReturn( false );
	}

	public function test_enqueues_early_for_a_post_with_the_shortcode(): void {
		$this->stub_page( new \WP_Post( 'Intro [cueflag playback_id="abc"] outro' ) );
		Functions\expect( 'wp_enqueue_script_module' )->once()->with( 'cueflag' );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'cueflag' );
		Assets::maybe_enqueue_early();
		$this->addToAssertionCount( 2 );
	}

	public function test_enqueues_early_for_a_transcript_or_a_timestamp(): void {
		foreach ( array( 'See [cueflag_transcript src="12"]', 'At [cueflag_time time="0:31"]this[/cueflag_time]' ) as $content ) {
			$this->stub_page( new \WP_Post( $content ) );
			$queued = 0;
			Functions\when( 'wp_enqueue_script_module' )->alias(
				static function () use ( &$queued ) {
					++$queued;
				}
			);
			Functions\when( 'wp_enqueue_style' )->justReturn( null );
			Assets::maybe_enqueue_early();
			$this->assertSame( 1, $queued, $content );
		}
	}

	public function test_does_nothing_for_a_post_without_a_player(): void {
		$this->stub_page( new \WP_Post( 'No video here [gallery]' ) );
		Functions\expect( 'wp_enqueue_script_module' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		Assets::maybe_enqueue_early();
		$this->addToAssertionCount( 2 );
	}

	public function test_does_nothing_off_a_singular_post(): void {
		$this->stub_page( null );
		Functions\expect( 'wp_enqueue_script_module' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		Assets::maybe_enqueue_early();
		$this->addToAssertionCount( 2 );
	}

	public function test_critical_css_is_the_placeholder_rules_of_the_stylesheet(): void {
		// The portal prints these before the stylesheet loads. Whitespace aside, they must stay what src/cueflag.css says.
		$css      = str_replace( ';}', '}', (string) preg_replace( '/\s+/', '', (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/cueflag.css' ) ) ); // minified: no last semicolon
		$critical = preg_replace( '/\s+/', '', Assets::critical_css() );
		preg_match_all( '/[^{}]+\{[^{}]*\}/', $critical, $rules );
		$this->assertCount( 2, $rules[0] );
		// Both player elements: the on-demand one and the live one (mode="live").
		$this->assertStringContainsString( ':is(video-player,live-video-player):not(:defined)', $critical );
		foreach ( $rules[0] as $rule ) {
			$this->assertStringContainsString( $rule, $css );
		}
	}

	public function test_url_is_the_versioned_build_file(): void {
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
		$this->assertSame( CUEFLAG_URL . 'assets/build/cueflag-fc.js?ver=' . Assets::version(), Assets::url( 'cueflag-fc.js' ) );
	}
}
