<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * WebVTT cues as plain data: list<array{0: float start, 1: float end, 2: string text, 3: string voice}>.
 * Text is decoded and tag-free: render it as text, never markup (R3).
 *
 * The input is untrusted, so everything is bounded before a regex sees it: the whole document
 * (MAX_BYTES), each line (MAX_LINE), each cue's raw text (MAX_RAW), the cue count and the decoded
 * text. Every pattern is linear: no nested quantifiers, and the only lazy scans run on text
 * already cut to MAX_RAW.
 */
final class Vtt {
	public const MAX_CUES  = 20000;
	public const MAX_TEXT  = 2000;
	public const MAX_BYTES = 8388608; // 8 MiB of document
	public const MAX_LINE  = 4000;    // bytes kept of any one line
	public const MAX_RAW   = 16000;   // bytes of a cue's raw text, tags included
	public const MERGE_LIMIT = 40000; // cues collected while merging, duplicates removed
	private const TIMING   = '/^\s*((?:\d{1,4}:)?\d{1,2}:\d{2}\.\d{3})[ \t]*-->[ \t]*((?:\d{1,4}:)?\d{1,2}:\d{2}\.\d{3})/';

	public static function parse( string $vtt ): array {
		$vtt = mb_strcut( $vtt, 0, self::MAX_BYTES, 'UTF-8' );
		$vtt = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $vtt );
		// One bad byte (a Windows-1252 quote) would make every /u regex fail on its cue.
		$vtt = str_replace( array( "\r\n", "\r" ), "\n", mb_scrub( $vtt, 'UTF-8' ) );
		// X-TIMESTAMP-MAP is ignored: Mux's segments use LOCAL:0,MPEGTS:900000, so their cue times are already media times.
		if ( ! preg_match( '/^WEBVTT(?:[ \t][^\n]*)?(?:\n|$)/', $vtt ) ) {
			return array();
		}
		$cues   = array();
		$len    = strlen( $vtt );
		$pos    = 0;
		$blocks = 0;
		$first  = true; // the header block: a timing line in it is not a cue
		while ( $pos < $len && $blocks++ < 2 * self::MAX_CUES ) {
			// Walk the text by offset: no array of every block, and each block is cut before it is split.
			$end   = preg_match( '/\n(?:[ \t]*\n)+/', $vtt, $m, PREG_OFFSET_CAPTURE, $pos ) ? $m[0][1] : $len;
			$block = mb_strcut( $vtt, $pos, min( $end - $pos, 2 * self::MAX_LINE + self::MAX_RAW ), 'UTF-8' );
			$pos   = $end + ( isset( $m[0] ) && $end < $len ? strlen( $m[0][0] ) : 1 );
			if ( $first ) {
				$first = false;
				continue;
			}
			if ( preg_match( '/^(?:NOTE|STYLE|REGION)(?:[ \t]|\n|$)/', $block ) ) {
				continue;
			}
			$lines = explode( "\n", $block );
			$n     = count( $lines );
			for ( $i = 0; $i < $n; $i++ ) {
				// The timing line is first, or after a cue identifier (or any stray line).
				if ( ! str_contains( $lines[ $i ], '-->' ) || ! preg_match( self::TIMING, mb_strcut( $lines[ $i ], 0, self::MAX_LINE, 'UTF-8' ), $t ) ) {
					continue;
				}
				// The text ends at the next line with "-->", so a missing blank line can't swallow a cue.
				$raw = '';
				while ( $i + 1 < $n && ! str_contains( $lines[ $i + 1 ], '-->' ) && strlen( $raw ) < self::MAX_RAW ) {
					++$i;
					$raw .= ( '' === $raw ? '' : "\n" ) . mb_strcut( $lines[ $i ], 0, self::MAX_LINE, 'UTF-8' );
				}
				$raw   = mb_strcut( $raw, 0, self::MAX_RAW, 'UTF-8' );
				$start = self::seconds( $t[1] );
				$stop  = self::seconds( $t[2] );
				$voice = preg_match( '/<v(?:\.[\w.-]+)?[ \t]+([^<>]+)>/u', $raw, $v ) ? self::clean( $v[1] ) : '';
				$text  = self::clean( str_contains( $raw, '</rt>' ) ? (string) preg_replace( '#<rt(?:\.[^>]*)?>[^<]*</rt>#u', '', $raw ) : $raw );
				if ( $stop < $start || '' === $text ) {
					continue;
				}
				$cues[] = array( $start, $stop, $text, $voice );
				if ( count( $cues ) >= self::MAX_CUES ) {
					return $cues;
				}
			}
		}
		return $cues;
	}

	/**
	 * One list from many (HLS segments repeat a cue that crosses their boundary), deduped on
	 * start, end and text, sorted by start then end. Lists arrive in playlist order; collecting
	 * stops at MERGE_LIMIT cues, and the result is cut to MAX_CUES.
	 */
	public static function merge( array $lists ): array {
		$acc = array();
		foreach ( $lists as $cues ) {
			if ( ! self::merge_into( $acc, $cues ) ) {
				break;
			}
		}
		return self::finish( $acc );
	}

	/**
	 * Adds one segment's cues to an accumulator (start with `array()`), so a caller can parse and
	 * merge one segment at a time. Returns false once the accumulator is full: stop feeding it.
	 */
	public static function merge_into( array &$acc, array $cues ): bool {
		foreach ( $cues as $cue ) {
			if ( count( $acc ) >= self::MERGE_LIMIT ) {
				return false;
			}
			$acc[ sprintf( '%.3F|%.3F|%s', $cue[0], $cue[1], $cue[2] ) ] ??= $cue;
		}
		return count( $acc ) < self::MERGE_LIMIT;
	}

	/** The accumulator as a sorted, capped cue list. */
	public static function finish( array $acc ): array {
		$all = array_values( $acc );
		usort( $all, static fn( $a, $b ) => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
		return array_slice( $all, 0, self::MAX_CUES );
	}

	private static function seconds( string $stamp ): float {
		$parts = explode( ':', $stamp );
		$s     = (float) array_pop( $parts );
		$m     = (float) array_pop( $parts );
		$h     = $parts ? (float) array_pop( $parts ) : 0.0;
		return round( $h * 3600 + $m * 60 + $s, 3 );
	}

	private static function clean( string $text ): string {
		$text = (string) preg_replace( '/<[^<>]*>/u', '', $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Invisible marks and bidi overrides vanish; whitespace (nbsp included) becomes one space; other controls go.
		$text = (string) preg_replace( '/[\x{200B}\x{200E}\x{200F}\x{FEFF}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $text );
		$text = (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		$text = (string) preg_replace( '/\p{Cc}+/u', '', $text );
		return mb_substr( trim( $text ), 0, self::MAX_TEXT, 'UTF-8' );
	}
}
