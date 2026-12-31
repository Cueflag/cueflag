<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/** Pure colour maths for the accent: WCAG 2 relative luminance and contrast. */
final class Color {
	/** '#000' or '#fff', whichever contrasts more with $hex (black on a tie or an unparseable colour). */
	public static function text_for( string $hex ): string {
		$l = self::luminance( $hex );
		if ( null === $l ) {
			return '#000';
		}
		return ( 1.05 / ( $l + 0.05 ) ) > ( ( $l + 0.05 ) / 0.05 ) ? '#fff' : '#000';
	}

	/** The WCAG contrast ratio, 1–21; 1 when either colour can't be read. */
	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		if ( null === $la || null === $lb ) {
			return 1.0;
		}
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/** Relative luminance of #rgb or #rrggbb, 0–1; null otherwise. */
	public static function luminance( string $hex ): ?float {
		if ( ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/iD', trim( $hex ), $m ) ) {
			return null;
		}
		$h = 3 === strlen( $m[1] ) ? preg_replace( '/(.)/', '$1$1', $m[1] ) : $m[1];
		$channel = static function ( string $pair ): float {
			$c = hexdec( $pair ) / 255;
			return $c <= 0.04045 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		return 0.2126 * $channel( substr( $h, 0, 2 ) )
			+ 0.7152 * $channel( substr( $h, 2, 2 ) )
			+ 0.0722 * $channel( substr( $h, 4, 2 ) );
	}
}
