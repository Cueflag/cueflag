<?php
namespace Cueflag\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * Watched ranges: lists of `[start_ds, end_ds]` integer pairs, end exclusive (design §6
 * "Progress"). Pure: no WordPress. src/lib/progress.ts mirrors union, clip, length, added, take,
 * bound and to_ds, held to the same cases by tests/fixtures/progress-parity.json.
 *
 * Every step errs toward crediting less: a gap, even of 1 ds, is never filled, bound() only
 * drops, and anything malformed is refused or skipped.
 */
final class Ranges {
	public const MAX_RANGES = 100; // after union
	public const MAX_INPUT  = 200; // ranges in one payload

	/** 2^53 - 1: the largest integer both PHP floats and JavaScript numbers hold exactly. */
	private const MAX_SAFE = 9007199254740991;

	/**
	 * Seconds → deciseconds: round half up of seconds × 10, as JS Math.round() does. Not round():
	 * before PHP 8.4 it takes 0.49999999999999994 for a half. Only a finite, non-negative int or
	 * float; never a numeric string or a bool. Null otherwise, or past 2^53 - 1.
	 */
	public static function to_ds( mixed $seconds ): ?int {
		if ( ! is_int( $seconds ) && ! is_float( $seconds ) ) {
			return null;
		}
		$seconds = (float) $seconds;
		if ( ! is_finite( $seconds ) || $seconds < 0 ) {
			return null;
		}
		$ds    = $seconds * 10;
		$whole = floor( $ds );
		$ds    = $ds - $whole >= 0.5 ? $whole + 1 : $whole;
		return $ds <= self::MAX_SAFE ? (int) $ds : null;
	}

	/**
	 * Parse a client list: each [start, end] numbers in seconds (≤ 1 decimal used),
	 * 0 ≤ start < end ≤ $limit_ds/10 + 1, compared once rounded to deciseconds. At most MAX_INPUT
	 * ranges. Anything else → null for the whole payload. The order is kept; union() sorts.
	 *
	 * @return list<array{0:int,1:int}>|null
	 */
	public static function parse( mixed $raw, int $limit_ds ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_INPUT ) {
			return null;
		}
		$ceiling = $limit_ds + 10;
		$out     = array();
		foreach ( $raw as $pair ) {
			if ( ! is_array( $pair ) || ! array_is_list( $pair ) || 2 !== count( $pair ) ) {
				return null;
			}
			$start = self::to_ds( $pair[0] );
			$end   = self::to_ds( $pair[1] );
			if ( null === $start || null === $end || $start >= $end || $end > $ceiling ) {
				return null;
			}
			$out[] = array( $start, $end );
		}
		return $out;
	}

	/**
	 * Sorted and merged: only ranges that overlap or touch join (a 1-ds gap stays, so 1-ds ranges
	 * 1 ds apart never add up to more than they cover). Starts below 0 are raised to 0; empty, backwards and malformed entries (anything but two ints) are
	 * skipped. clip() cuts the result to a duration.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public static function union( array ...$lists ): array {
		return self::normalize( array_merge( ...$lists ) );
	}

	/**
	 * Each range cut to [0, $limit_ds]; ranges left empty are dropped. The order is kept.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public static function clip( array $ranges, int $limit_ds ): array {
		$out = array();
		foreach ( self::valid( $ranges ) as [ $start, $end ] ) {
			$start = max( 0, $start );
			$end   = min( $limit_ds, $end );
			if ( $start < $end ) {
				$out[] = array( $start, $end );
			}
		}
		return $out;
	}

	/** The deciseconds a union covers: the sum of its lengths. */
	public static function length( array $ranges ): int {
		$total = 0;
		foreach ( self::valid( $ranges ) as [ $start, $end ] ) {
			$total += max( 0, $end - $start );
		}
		return $total;
	}

	/**
	 * $new minus $old: the deciseconds $new adds, sorted; overlaps within $new are counted once.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public static function added( array $old, array $new ): array {
		$old = self::union( $old );
		$out = array();
		$i   = 0;
		$n   = count( $old );
		foreach ( self::union( $new ) as [ $start, $end ] ) {
			while ( $i < $n && $old[ $i ][1] <= $start ) {
				++$i;
			}
			$j = $i;
			while ( $start < $end && $j < $n && $old[ $j ][0] < $end ) {
				if ( $old[ $j ][0] > $start ) {
					$out[] = array( $start, $old[ $j ][0] );
				}
				$start = max( $start, $old[ $j ][1] );
				++$j;
			}
			if ( $start < $end ) {
				$out[] = array( $start, $end );
			}
		}
		return $out;
	}

	/**
	 * Keep at most MAX_RANGES: drop the shortest ranges first, and of equal lengths the
	 * later-starting one (under-credits, never over-credits). Only drops: what's kept is never
	 * merged, so the length can't rise. The rest stay in time order.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public static function bound( array $ranges ): array {
		$ranges = self::valid( $ranges );
		$excess = count( $ranges ) - self::MAX_RANGES;
		if ( $excess > 0 ) {
			$order = array_keys( $ranges );
			usort(
				$order,
				static fn( $a, $b ) => array( $ranges[ $a ][1] - $ranges[ $a ][0], $ranges[ $b ][0] ) <=> array( $ranges[ $b ][1] - $ranges[ $b ][0], $ranges[ $a ][0] )
			);
			foreach ( array_slice( $order, 0, $excess ) as $drop ) {
				unset( $ranges[ $drop ] );
			}
		}
		usort( $ranges, static fn( $a, $b ) => $a <=> $b );
		return $ranges;
	}

	/**
	 * The first $budget deciseconds of $ranges, in time order (for trimming credit). Overlaps are
	 * counted once.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	public static function take( array $ranges, int $budget ): array {
		$out = array();
		foreach ( self::union( $ranges ) as [ $start, $end ] ) {
			if ( $budget <= 0 ) {
				break;
			}
			$end    = min( $end, $start + $budget );
			$budget -= $end - $start;
			$out[]   = array( $start, $end );
		}
		return $out;
	}

	/**
	 * Sorted, starts raised to 0, empties dropped, overlapping or touching ranges joined.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	private static function normalize( array $ranges ): array {
		$ranges = self::valid( $ranges );
		foreach ( $ranges as $i => [ $start, $end ] ) {
			$ranges[ $i ] = array( max( 0, $start ), $end );
		}
		$ranges = array_filter( $ranges, static fn( $r ) => $r[0] < $r[1] );
		usort( $ranges, static fn( $a, $b ) => $a <=> $b );
		$out = array();
		foreach ( $ranges as [ $start, $end ] ) {
			$last = count( $out ) - 1;
			if ( $last >= 0 && $start <= $out[ $last ][1] ) {
				$out[ $last ][1] = max( $out[ $last ][1], $end );
			} else {
				$out[] = array( $start, $end );
			}
		}
		return $out;
	}

	/**
	 * Only `[int, int]` pairs, reindexed; anything else (a stored row's corrupt JSON) is skipped.
	 *
	 * @return list<array{0:int,1:int}>
	 */
	private static function valid( array $ranges ): array {
		$out = array();
		foreach ( $ranges as $r ) {
			if ( is_array( $r ) && 2 === count( $r ) && isset( $r[0], $r[1] ) && is_int( $r[0] ) && is_int( $r[1] ) ) {
				$out[] = array( $r[0], $r[1] );
			}
		}
		return $out;
	}
}
