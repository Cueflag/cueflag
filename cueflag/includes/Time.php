<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Time {
	/** A week. Anything longer is a typo, not a chapter. */
	public const MAX_SECONDS = 86400 * 7;

	/** "62:41", "1:02:41", "95", "0:04.5" → seconds; null when malformed. */
	public static function to_seconds( string|int|float $value ): ?float {
		if ( is_int( $value ) || is_float( $value ) ) {
			return is_finite( (float) $value ) && $value >= 0 && $value <= self::MAX_SECONDS ? (float) $value : null;
		}
		$parts = explode( ':', trim( $value ) );
		if ( count( $parts ) > 3 ) {
			return null;
		}
		$last = count( $parts ) - 1;
		foreach ( $parts as $i => $part ) {
			$pattern = $i === $last ? '/^\d+(\.\d+)?$/D' : '/^\d+$/D';
			if ( ! preg_match( $pattern, $part ) ) {
				return null;
			}
		}
		$seconds = (float) array_pop( $parts );
		if ( $parts && $seconds >= 60 ) {
			return null;
		}
		$minutes = $parts ? (int) array_pop( $parts ) : 0;
		if ( $parts && $minutes >= 60 ) {
			return null;
		}
		$hours = $parts ? (int) array_pop( $parts ) : 0;
		$total = (float) ( $hours * 3600 + $minutes * 60 ) + $seconds;
		return $total <= self::MAX_SECONDS ? $total : null;
	}

	public static function format( float|int $seconds ): string {
		$s = (int) floor( max( 0, $seconds ) );
		$h = intdiv( $s, 3600 );
		$m = intdiv( $s % 3600, 60 );
		$r = $s % 60;
		return $h ? sprintf( '%d:%02d:%02d', $h, $m, $r ) : sprintf( '%d:%02d', $m, $r );
	}
}
