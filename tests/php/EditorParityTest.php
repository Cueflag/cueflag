<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Chapters;
use Cueflag\Resolver;
use Cueflag\Settings;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The block editor's helpers.js predicts what the server does with a block's playback ID,
 * chapter lines and title display. tests/js/parity.test.ts holds helpers.js to the same fixture.
 */
final class EditorParityTest extends TestCase {
	private static function fixture( string $key ): array {
		$cases = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/editor-parity.json' ), true )[ $key ];
		$names = array_map( static fn( $c ) => json_encode( $c['input'] ?? $c['text'] ?? array( $c['block'], $c['site'] ) ), $cases );
		return array_combine( $names, $cases );
	}

	public static function ids(): array {
		return array_map( static fn( $c ) => array( $c['input'], $c['id'] ), self::fixture( 'ids' ) );
	}

	public static function sources(): array {
		return array_map( static fn( $c ) => array( $c['input'], $c['zone'], $c['source'] ), json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/editor-parity.json' ), true )['sources'] );
	}

	public static function chapters(): array {
		return array_map( static fn( $c ) => array( $c['text'], $c['kept'] ), self::fixture( 'chapters' ) );
	}

	public static function title_displays(): array {
		return array_map( static fn( $c ) => array( $c['block'], $c['site'], $c['custom'] ), self::fixture( 'titleDisplay' ) );
	}

	#[DataProvider( 'ids' )]
	public function test_resolver_agrees_with_the_fixture( string $input, string $id ): void {
		$this->assertSame( $id, Resolver::resolve( array( 'playback_id' => $input ) )?->playback_id ?? '' );
	}

	#[DataProvider( 'sources' )]
	public function test_video_sources_agree_with_the_fixture( string $input, string $zone, ?array $source ): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => $zone ) );
		$m = Resolver::resolve( array( 'playback_id' => $input ) );
		$m = null !== $m && ! $m->is_mux() ? $m : null;
		$this->assertSame( null === $source, null === $m );
		if ( null !== $m ) {
			$this->assertSame( array( $source['provider'], $source['src'], $source['hls'], $source['thumbnail'] ), array( $m->provider, $m->src, $m->hls, $m->thumbnail ) );
			if ( 'bunny' === $source['provider'] ) {
				$this->assertStringEndsWith( '/' . $source['name'], $m->playback_id );
			}
		}
	}

	#[DataProvider( 'chapters' )]
	public function test_chapters_agree_with_the_fixture( string $text, int $kept ): void {
		$this->assertCount( $kept, Chapters::normalize( Chapters::rows_from_lines( $text ) ) );
	}

	#[DataProvider( 'title_displays' )]
	public function test_title_display_agrees_with_the_fixture( string $block, string $site, bool $custom ): void {
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => $site ) );
		$this->assertSame( $custom, 'custom' === Settings::effective( array( 'title_display' => $block ) )['title_display'] );
	}
}
