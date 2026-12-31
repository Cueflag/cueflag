<?php
namespace Cueflag\Tests;

use Cueflag\Progress\Policy;
use Cueflag\Progress\Ranges;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Watched ranges in deciseconds. The fixture cases are shared with tests/js/progress-parity.test.ts,
 * which holds src/lib/progress.ts to the same unions, bounds and rounding.
 */
final class ProgressRangesTest extends TestCase {
	private static function fixture( string $key ): array {
		$cases = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/progress-parity.json' ), true )[ $key ];
		$names = array_map( static fn( $c ) => substr( (string) json_encode( $c ), 0, 120 ), $cases );
		// Names must be unique for a data provider; bound's long inputs share a prefix.
		foreach ( $names as $i => $name ) {
			$names[ $i ] = $i . ' ' . $name;
		}
		return array_combine( $names, $cases );
	}

	private static function cases( string $key, string ...$fields ): array {
		return array_map( static fn( $c ) => array_map( static fn( $f ) => $c[ $f ], $fields ), self::fixture( $key ) );
	}

	public static function to_ds_cases(): array {
		return self::cases( 'toDs', 'seconds', 'ds' );
	}

	public static function union_cases(): array {
		return self::cases( 'union', 'lists', 'union' );
	}

	public static function clip_cases(): array {
		return self::cases( 'clip', 'ranges', 'limit', 'clipped' );
	}

	public static function length_cases(): array {
		return self::cases( 'length', 'ranges', 'length' );
	}

	public static function added_cases(): array {
		return self::cases( 'added', 'old', 'new', 'added' );
	}

	public static function take_cases(): array {
		return self::cases( 'take', 'ranges', 'budget', 'taken' );
	}

	public static function bound_cases(): array {
		return self::cases( 'bound', 'ranges', 'kept' );
	}

	public static function resume_cases(): array {
		return self::cases( 'resume', 'position', 'duration', 'saved' );
	}

	public static function reached_cases(): array {
		return self::cases( 'reached', 'watched', 'duration', 'threshold', 'reached' );
	}

	#[DataProvider( 'to_ds_cases' )]
	public function test_to_ds_agrees_with_the_fixture( mixed $seconds, ?int $ds ): void {
		$this->assertSame( $ds, Ranges::to_ds( $seconds ) );
	}

	#[DataProvider( 'union_cases' )]
	public function test_union_agrees_with_the_fixture( array $lists, array $union ): void {
		$this->assertSame( $union, Ranges::union( ...$lists ) );
	}

	#[DataProvider( 'clip_cases' )]
	public function test_clip_agrees_with_the_fixture( array $ranges, int $limit, array $clipped ): void {
		$this->assertSame( $clipped, Ranges::clip( $ranges, $limit ) );
	}

	#[DataProvider( 'length_cases' )]
	public function test_length_agrees_with_the_fixture( array $ranges, int $length ): void {
		$this->assertSame( $length, Ranges::length( $ranges ) );
	}

	#[DataProvider( 'added_cases' )]
	public function test_added_agrees_with_the_fixture( array $old, array $new, array $added ): void {
		$this->assertSame( $added, Ranges::added( $old, $new ) );
	}

	#[DataProvider( 'take_cases' )]
	public function test_take_agrees_with_the_fixture( array $ranges, int $budget, array $taken ): void {
		$this->assertSame( $taken, Ranges::take( $ranges, $budget ) );
	}

	#[DataProvider( 'bound_cases' )]
	public function test_bound_agrees_with_the_fixture( array $ranges, array $kept ): void {
		$this->assertSame( $kept, Ranges::bound( $ranges ) );
		$this->assertLessThanOrEqual( Ranges::length( $ranges ), Ranges::length( Ranges::bound( $ranges ) ) );
	}

	#[DataProvider( 'resume_cases' )]
	public function test_resume_position_agrees_with_the_fixture( int $position, int $duration, int $saved ): void {
		$this->assertSame( $saved, Policy::resume_position( $position, $duration ) );
	}

	#[DataProvider( 'reached_cases' )]
	public function test_reached_agrees_with_the_fixture( int $watched, int $duration, int $threshold, bool $reached ): void {
		$this->assertSame( $reached, Policy::reached( $watched, $duration, $threshold ) );
	}

	public function test_the_bounds(): void {
		$this->assertSame( 100, Ranges::MAX_RANGES );
		$this->assertSame( 200, Ranges::MAX_INPUT );
	}

	// parse: a client's list, in seconds, against a limit in ds (here 600 s).

	public function test_parse_rounds_seconds_to_deciseconds_and_keeps_the_order(): void {
		$this->assertSame( array(), Ranges::parse( array(), 6000 ) );
		$this->assertSame( array( array( 0, 100 ) ), Ranges::parse( array( array( 0, 10 ) ), 6000 ) );
		$this->assertSame( array( array( 123, 201 ) ), Ranges::parse( array( array( 12.34, 20.06 ) ), 6000 ) );
		$this->assertSame( array( array( 200, 300 ), array( 0, 100 ) ), Ranges::parse( array( array( 20, 30 ), array( 0, 10 ) ), 6000 ) );
	}

	public function test_parse_allows_a_second_past_the_limit_and_no_more(): void {
		$this->assertSame( array( array( 0, 6010 ) ), Ranges::parse( array( array( 0, 601 ) ), 6000 ) );
		$this->assertSame( array( array( 0, 6010 ) ), Ranges::parse( array( array( 0, 601.04 ) ), 6000 ), 'only one decimal is used' );
		$this->assertNull( Ranges::parse( array( array( 0, 601.1 ) ), 6000 ) );
		$this->assertNull( Ranges::parse( array( array( 0, 10 ), array( 700, 710 ) ), 6000 ), 'one bad range refuses the whole payload' );
	}

	public static function refused(): array {
		return array(
			'negative start'        => array( array( array( -1, 10 ) ) ),
			'a sliver below zero'   => array( array( array( -0.01, 10 ) ) ),
			'negative end'          => array( array( array( 0, -10 ) ) ),
			'NaN'                   => array( array( array( NAN, 10 ) ) ),
			'infinity'              => array( array( array( 0, INF ) ) ),
			'numeric strings'       => array( array( array( '0', '10' ) ) ),
			'one string'            => array( array( array( 0, '10' ) ) ),
			'a bool'                => array( array( array( true, 10 ) ) ),
			'a null'                => array( array( array( null, 10 ) ) ),
			'start equals end'      => array( array( array( 10, 10 ) ) ),
			'start after end'       => array( array( array( 10, 5 ) ) ),
			'equal once rounded'    => array( array( array( 1.01, 1.04 ) ) ),
			'three numbers'         => array( array( array( 0, 10, 20 ) ) ),
			'one number'            => array( array( array( 0 ) ) ),
			'nested'                => array( array( array( array( 0 ), 10 ) ) ),
			'keyed pair'            => array( array( array( 'start' => 0, 'end' => 10 ) ) ),
			'a flat pair'           => array( array( 0, 10 ) ),
			'keyed list'            => array( array( 'a' => array( 0, 10 ) ) ),
			'a string'              => array( '[[0,10]]' ),
			'null'                  => array( null ),
			'a number'              => array( 10 ),
			'an object'             => array( (object) array( array( 0, 10 ) ) ),
		);
	}

	#[DataProvider( 'refused' )]
	public function test_parse_refuses_junk( mixed $raw ): void {
		$this->assertNull( Ranges::parse( $raw, 6000 ) );
	}

	public function test_parse_takes_at_most_max_input_ranges(): void {
		$list = array_map( static fn( $i ) => array( $i, $i + 0.5 ), range( 0, Ranges::MAX_INPUT - 1 ) );
		$this->assertCount( Ranges::MAX_INPUT, Ranges::parse( $list, 6000 ) );
		$list[] = array( 300, 301 );
		$this->assertNull( Ranges::parse( $list, 6000 ) );
	}

	public function test_parse_refuses_huge_numbers(): void {
		$this->assertNull( Ranges::parse( array( array( 0, 1e300 ) ), 6000 ) );
		$this->assertNull( Ranges::parse( array( array( 0, PHP_INT_MAX ) ), 6000 ) );
	}

	public function test_union_skips_malformed_stored_ranges(): void {
		$this->assertSame( array( array( 0, 10 ) ), Ranges::union( array( array( 0, 10 ), 'x', array( 1 ), array( '2', '9' ), array( 1.5, 30 ), null ) ) );
	}

	public function test_bound_never_raises_the_length_even_with_overlaps(): void {
		// 101 overlapping ranges: dropping one must not join others.
		$ranges = array_map( static fn( $i ) => array( $i * 10, $i * 10 + 11 ), range( 0, 100 ) );
		$kept   = Ranges::bound( $ranges );
		$this->assertCount( Ranges::MAX_RANGES, $kept );
		$this->assertLessThanOrEqual( Ranges::length( $ranges ), Ranges::length( $kept ) );
	}

	public function test_bound_keeps_short_lists_as_they_are(): void {
		$this->assertSame( array( array( 0, 10 ) ), Ranges::bound( array( array( 0, 10 ) ) ) );
		$this->assertSame( array(), Ranges::bound( array() ) );
	}
}
