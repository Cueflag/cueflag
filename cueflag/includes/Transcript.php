<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * A transcript: paragraphs of text, each tiled by timed segments, and optional chapters. Read from
 * the pipeline's cue points JSON (from_json / from_array) or grouped from caption cues (from_cues).
 * Ported from an earlier private plugin, with bounds on every field (R3).
 *
 * `s` and `e` are CHARACTER offsets into `text` (the pipeline is Python, which counts characters):
 * mb_substr, never substr. A paragraph whose segments don't tile its text, in order and exactly,
 * renders untimed.
 */
final class Transcript {
	public const MAX_PARAGRAPHS     = 5000;
	public const MAX_SEGMENTS       = 500;     // per paragraph
	public const MAX_TOTAL_SEGMENTS = 100000;  // in all; past it, paragraphs render untimed
	public const MAX_TEXT           = 20000;   // characters per paragraph
	public const MAX_TOTAL_TEXT     = 2000000; // characters in all; past it, paragraphs are dropped
	public const MAX_CHAPTERS       = 500;
	public const MAX_BYTES          = 2097152; // of JSON text (the real file is 160 KB)
	public const MAX_DEPTH          = 64;      // of JSON nesting (R3); the real shape is 5 deep
	public const SOURCES            = array( 'json', 'vtt', 'captions' );

	/**
	 * @param list<array{time: float, speaker: string, chapter: string, text: string, segments: list<array{t: float, end: float, s: int, e: int}>}> $paragraphs
	 * @param list<array{time: float, title: string}> $chapters raw rows: Chapters::normalize() cleans them
	 */
	private function __construct(
		public readonly array $paragraphs,
		public readonly array $chapters,
		public readonly string $source,
	) {}

	/** The pipeline's JSON text, bounded in size and depth before it is decoded. */
	public static function from_json( string $json, string $source = 'json' ): ?self {
		$json = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $json );
		if ( strlen( $json ) > self::MAX_BYTES || ! preg_match( '/^\s*\{/', $json ) ) {
			return null;
		}
		// json_decode builds the whole tree, ignored keys included, before any cap applies. A container
		// costs far more memory than the bytes that spell it, so count them first. Braces inside strings
		// are counted too, which only makes the check stricter.
		$limit = 2 * self::MAX_PARAGRAPHS + self::MAX_TOTAL_SEGMENTS + self::MAX_CHAPTERS + 100;
		if ( substr_count( $json, '{' ) + substr_count( $json, '[' ) > $limit ) {
			return null;
		}
		return self::from_array( json_decode( $json, true, self::MAX_DEPTH ), $source );
	}

	public static function from_array( mixed $data, string $source = 'json' ): ?self {
		if ( ! is_array( $data ) || ! is_array( $data['paragraphs'] ?? null ) ) {
			return null;
		}
		$paragraphs = array();
		$chars      = 0;
		$segments   = 0;
		foreach ( $data['paragraphs'] as $p ) {
			if ( count( $paragraphs ) >= self::MAX_PARAGRAPHS ) {
				break;
			}
			if ( ! is_array( $p ) || ! is_string( $p['text'] ?? null ) || '' === trim( $p['text'] ) ) {
				continue;
			}
			$text = mb_substr( $p['text'], 0, self::MAX_TEXT, 'UTF-8' ); // a cut paragraph fails tiling: untimed
			[ $text, $segs ] = self::clean( $text, self::segments( $p['segments'] ?? null ) );
			if ( '' === trim( $text ) ) {
				continue;
			}
			$chars += mb_strlen( $text, 'UTF-8' );
			if ( $chars > self::MAX_TOTAL_TEXT ) {
				break;
			}
			$segments += count( $segs );
			if ( $segments > self::MAX_TOTAL_SEGMENTS ) {
				$segs = array();
			}
			$paragraphs[] = array(
				'time'     => $segs[0]['t'] ?? self::seconds( $p['time'] ?? null ) ?? 0.0, // the seek target and the first piece agree
				'speaker'  => self::label( $p['speaker'] ?? null, 200 ),
				'chapter'  => self::label( $p['chapter'] ?? null, 300 ),
				'text'     => $text,
				'segments' => $segs,
			);
		}
		if ( ! $paragraphs ) {
			return null;
		}
		$chapters = array();
		foreach ( is_array( $data['chapters'] ?? null ) ? array_slice( $data['chapters'], 0, self::MAX_CHAPTERS ) : array() as $c ) {
			$time  = is_array( $c ) ? self::seconds( $c['time'] ?? null ) : null;
			$title = is_array( $c ) ? self::label( $c['title'] ?? null, 300 ) : '';
			if ( null !== $time && '' !== $title ) {
				$chapters[] = array( 'time' => $time, 'title' => $title );
			}
		}
		return new self( $paragraphs, $chapters, in_array( $source, self::SOURCES, true ) ? $source : 'json' );
	}

	/**
	 * Caption cues grouped into paragraphs (decision 48). A paragraph breaks on a voice change, a
	 * leading ">>" or "- ", a gap of 2 s or more, at a sentence end once it holds 400 characters,
	 * and never past 1,200 (a single longer cue stands alone). It also breaks before a paragraph would
	 * hold more than MAX_SEGMENTS segments. A cue that is only a marker breaks the next paragraph.
	 * Each cue becomes one segment, so the segments tile by construction.
	 * A cue with a non-finite or negative time, or no text, is skipped.
	 *
	 * @param list<array{0: float, 1: float, 2: string, 3?: string}> $cues
	 */
	public static function from_cues( array $cues, string $source ): ?self {
		$clean = array();
		foreach ( $cues as $cue ) {
			if ( is_array( $cue ) && is_string( $cue[2] ?? null ) ) {
				$start = self::seconds( $cue[0] ?? null );
				$end   = self::seconds( $cue[1] ?? null );
				if ( null !== $start && null !== $end ) {
					$clean[] = array( $start, max( $start, $end ), $cue[2], is_string( $cue[3] ?? null ) ? $cue[3] : '' );
				}
			}
		}
		usort( $clean, static fn( $a, $b ) => $a[0] <=> $b[0] ); // stable: equal starts keep their order
		$paragraphs = array();
		$current    = null;
		$length     = 0;
		$prev_end   = null;
		$prev_voice = '';
		$pending    = false; // a marker-only cue was seen: the next text starts a paragraph
		foreach ( $clean as $cue ) {
			$voice  = $cue[3];
			$marker = (bool) preg_match( '/^(?:>>|-[ \t])/u', $cue[2] );
			$text   = trim( (string) preg_replace( '/^(?:>>|-[ \t])\s*/u', '', $cue[2] ) );
			if ( '' === $text ) {
				$pending = $pending || $marker;
				continue;
			}
			$add = mb_strlen( $text, 'UTF-8' );
			if ( null === $current
				|| $marker
				|| $pending
				|| ( '' !== $voice && $voice !== $prev_voice )
				|| ( null !== $prev_end && round( ( $cue[0] - $prev_end ) * 1000 ) >= 2000 )
				|| ( $length >= 400 && preg_match( '/[.?!…。！？‼؟।]["”’\'»」』)\]]*$/u', $current['text'] ) )
				|| $length + 1 + $add > 1200
				|| count( $current['segments'] ) >= self::MAX_SEGMENTS ) {
				if ( null !== $current ) {
					$paragraphs[] = $current;
				}
				if ( count( $paragraphs ) >= self::MAX_PARAGRAPHS ) {
					$current = null;
					break;
				}
				$current = array( 'time' => $cue[0], 'speaker' => $voice, 'chapter' => '', 'text' => '', 'segments' => array() );
				$length  = 0;
			}
			$pending = false;
			$from    = $length;
			// CJK runs aren't spaced: no space where either side of the join is Han, kana.
			$cjk                   = '/[\p{Han}\p{Hiragana}\p{Katakana}]/u';
			$glue                  = 0 === $length || preg_match( $cjk, mb_substr( $current['text'], -1, 1, 'UTF-8' ) ) || preg_match( $cjk, mb_substr( $text, 0, 1, 'UTF-8' ) ) ? '' : ' ';
			$current['text']      .= $glue . $text;
			$length                = mb_strlen( $current['text'], 'UTF-8' );
			$current['segments'][] = array( 't' => $cue[0], 'end' => $cue[1], 's' => $from, 'e' => $length );
			$prev_end              = $cue[1];
			$prev_voice            = '' !== $voice ? $voice : $prev_voice;
		}
		if ( null !== $current ) {
			$paragraphs[] = $current;
		}
		return $paragraphs ? self::from_array( array( 'paragraphs' => $paragraphs ), $source ) : null;
	}

	/**
	 * One paragraph as [text, time, end] pieces; the whole paragraph as one untimed piece unless its
	 * segments tile it: the first starts at 0, each starts where the last ended, the last ends at
	 * the end of the text.
	 *
	 * @return list<array{text: string, time: ?float, end: ?float}>
	 */
	public function pieces( array $p ): array {
		$text  = $p['text'];
		$whole = array( array( 'text' => $text, 'time' => null, 'end' => null ) );
		if ( ! $p['segments'] ) {
			return $whole;
		}
		$chars  = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array(); // one pass: no repeated mb_substr from the start
		$length = count( $chars );
		$pieces = array();
		$at     = 0;
		foreach ( $p['segments'] as $seg ) {
			if ( $seg['s'] !== $at || $seg['e'] <= $seg['s'] || $seg['e'] > $length ) {
				return $whole;
			}
			$pieces[] = array( 'text' => implode( '', array_slice( $chars, $seg['s'], $seg['e'] - $seg['s'] ) ), 'time' => $seg['t'], 'end' => $seg['end'] );
			$at       = $seg['e'];
		}
		return $at === $length ? $pieces : $whole;
	}

	/**
	 * What search matches against: each timed piece, trimmed; an untimed paragraph as one cue that
	 * runs to the next paragraph.
	 *
	 * @return list<array{0: float, 1: float, 2: string}>
	 */
	public function search_cues(): array {
		$out = array();
		foreach ( $this->paragraphs as $i => $p ) {
			$next = $this->paragraphs[ $i + 1 ]['time'] ?? $p['time'];
			foreach ( $this->pieces( $p ) as $piece ) {
				$text = trim( $piece['text'] );
				if ( '' === $text ) {
					continue;
				}
				$start = $piece['time'] ?? $p['time'];
				$out[] = array( $start, $piece['end'] ?? max( $start, $next ), $text );
			}
		}
		usort( $out, static fn( $a, $b ) => $a[0] <=> $b[0] );
		return $out;
	}

	/** The cache shape: from_array( $a, $a['source'] ) rebuilds an equal document. */
	public function to_array(): array {
		return array( 'source' => $this->source, 'paragraphs' => $this->paragraphs, 'chapters' => $this->chapters );
	}

	private static function segments( mixed $raw ): array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_SEGMENTS ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $s ) {
			$t = is_array( $s ) ? self::seconds( $s['t'] ?? null ) : null;
			if ( null === $t || ! is_int( $s['s'] ?? null ) || ! is_int( $s['e'] ?? null ) ) {
				return array(); // one bad segment: the paragraph renders untimed
			}
			$end   = self::seconds( $s['end'] ?? null );
			$out[] = array( 't' => $t, 'end' => null !== $end && $end >= $t ? $end : $t, 's' => $s['s'], 'e' => $s['e'] );
		}
		return $out;
	}

	private static function seconds( mixed $v ): ?float {
		if ( ! is_int( $v ) && ! is_float( $v ) ) {
			return null;
		}
		return is_finite( (float) $v ) && $v >= 0 && $v <= Time::MAX_SECONDS ? round( (float) $v, 3 ) + 0.0 : null; // + 0.0: no -0.0
	}

	private static function label( mixed $v, int $max ): string {
		return is_string( $v ) ? mb_substr( trim( (string) preg_replace( self::STRIP, '', mb_scrub( $v, 'UTF-8' ) ) ), 0, $max, 'UTF-8' ) : '';
	}

	/**
	 * C0 controls but tab and newline, DEL, and the bidi embeddings, overrides and isolates
	 * (U+202A–202E, U+2066–2069): as the VTT path drops them, so a name can't reorder what
	 * follows it on screen ("txt.exe" shown for "exe.txt").
	 */
	private const STRIP = '/[\x00-\x08\x0B-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

	/**
	 * $text without STRIP's characters, and its segments' character offsets moved to match. A
	 * segment that held only such characters goes; segments that don't fit the text leave the
	 * paragraph untimed.
	 *
	 * @param list<array{t: float, end: float, s: int, e: int}> $segs
	 * @return array{0: string, 1: list<array{t: float, end: float, s: int, e: int}>}
	 */
	private static function clean( string $text, array $segs ): array {
		$text = mb_scrub( $text, 'UTF-8' );
		if ( ! preg_match( self::STRIP, $text ) ) {
			return array( $text, $segs );
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		$out   = '';
		$n     = 0;
		$map   = array( 0 ); // old character offset => new
		foreach ( $chars as $i => $c ) {
			if ( ! preg_match( self::STRIP, $c ) ) {
				$out .= $c;
				++$n;
			}
			$map[ $i + 1 ] = $n;
		}
		$kept = array();
		foreach ( $segs as $seg ) {
			if ( $seg['s'] < 0 || $seg['e'] > count( $chars ) || $seg['e'] < $seg['s'] ) {
				return array( $out, array() );
			}
			$s = $map[ $seg['s'] ];
			$e = $map[ $seg['e'] ];
			if ( $s === $e && $seg['e'] > $seg['s'] ) {
				continue; // only stripped characters
			}
			$kept[] = array( 't' => $seg['t'], 'end' => $seg['end'], 's' => $s, 'e' => $e );
		}
		return array( $out, $kept );
	}
}
