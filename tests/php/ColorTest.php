<?php
namespace Cueflag\Tests;

use Cueflag\Color;
use PHPUnit\Framework\Attributes\DataProvider;

final class ColorTest extends TestCase {
	public static function accents(): array {
		return array(
			'amber'      => array( '#f5a623', '#000' ),
			'navy'       => array( '#1e3a8a', '#fff' ),
			'white'      => array( '#ffffff', '#000' ),
			'black'      => array( '#000000', '#fff' ),
			'upper case' => array( '#1E3A8A', '#fff' ),
			'short form' => array( '#fff', '#000' ),
			// L ≈ 0.18: white gives 4.48:1, black 4.69:1 — black wins, narrowly.
			'mid grey'   => array( '#777777', '#000' ),
			'brand red'  => array( '#dc2626', '#fff' ),
		);
	}

	#[DataProvider( 'accents' )]
	public function test_text_for_picks_the_higher_contrast( string $accent, string $text ): void {
		$this->assertSame( $text, Color::text_for( $accent ) );
	}

	public function test_contrast_ratio(): void {
		$this->assertEqualsWithDelta( 21.0, Color::contrast( '#000000', '#ffffff' ), 0.001 );
		$this->assertEqualsWithDelta( 1.0, Color::contrast( '#f5a623', '#f5a623' ), 0.001 );
	}

	public function test_unparseable_colour_gets_black_text(): void {
		$this->assertSame( '#000', Color::text_for( 'red' ) );
	}
}
