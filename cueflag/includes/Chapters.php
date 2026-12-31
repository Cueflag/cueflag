<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/** A chapter is array{time: float, title: string}. */
final class Chapters {
	/**
	 * @param array<int, array{time?: mixed, title?: mixed}> $raw
	 * @return list<array{time: float, title: string}>
	 */
	public static function normalize( array $raw, ?float $duration = null ): array {
		$by_time = array();
		foreach ( $raw as $row ) {
			$raw_time = $row['time'] ?? null;
			$time     = is_string( $raw_time ) || is_int( $raw_time ) || is_float( $raw_time ) ? Time::to_seconds( $raw_time ) : null;
			$title    = self::clean_title( is_scalar( $row['title'] ?? null ) ? (string) $row['title'] : '' );
			if ( null === $time || '' === $title || ( $duration && $time >= $duration ) ) {
				continue;
			}
			$key = sprintf( '%.3F', $time );
			if ( ! isset( $by_time[ $key ] ) ) { // First chapter at a given time wins.
				$by_time[ $key ] = array( 'time' => $time, 'title' => $title );
			}
		}
		usort( $by_time, static fn( $a, $b ) => $a['time'] <=> $b['time'] );
		return array_values( $by_time );
	}

	/**
	 * Strips only tag-shaped markup, so "I <3 writing" and "a < b" survive, then
	 * decodes entities and collapses whitespace (including &nbsp;) to single spaces.
	 */
	public static function clean_title( string $raw ): string {
		$title = preg_replace( '#<br\s*/?>#i', ' ', $raw );
		$title = preg_replace( '#</?[a-z][a-z0-9-]*(?:\s[^<>]*)?/?>#i', '', $title );
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = preg_replace( '/[\s\x{00A0}]+/u', ' ', $title );
		return trim( (string) $title );
	}

	/**
	 * Reads [cueflag_chapter time="" title=""] tags out of a [cueflag]…[/cueflag] body.
	 * Parsed here rather than with do_shortcode(), which would need a callback per tag
	 * and give back strings, not data.
	 *
	 * Known limit: a `]` inside a title isn't supported (WordPress has the same limit).
	 */
	public static function from_shortcode_content( string $content ): array {
		return self::normalize( self::rows_from_shortcode_content( $content ) );
	}

	/**
	 * The same tags as raw rows, neither decoded nor validated, for a caller that
	 * normalizes later (Render::player() does): normalizing twice decodes entities twice.
	 *
	 * @return list<array<string, string>>
	 */
	public static function rows_from_shortcode_content( string $content ): array {
		preg_match_all( '/\[cueflag_chapter\b([^\]]*)\]/', $content, $tags );
		$rows = array();
		foreach ( $tags[1] as $attr_text ) {
			preg_match_all( '/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/', self::straighten_delimiters( $attr_text ), $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
			$row = array();
			foreach ( $pairs as $p ) { // Double-quoted, single-quoted or bare: whichever matched.
				$row[ strtolower( $p[1] ) ] = $p[2] ?? $p[3] ?? $p[4] ?? '';
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Curly quotes from wptexturize or a pasted document become straight ones, but only
	 * where they delimit a value: right after `=` (spaces allowed), or right before
	 * whitespace, `/` or the tag's end. An apostrophe inside a value ("An Author’s Guide",
	 * "Don’t panic") stays as it is. Their numeric entities are treated the same way.
	 */
	private static function straighten_delimiters( string $attr_text ): string {
		$attr_text = str_replace(
			array( '&#8220;', '&#8221;', '&#8243;', '&#8216;', '&#8217;' ),
			array( "\u{201C}", "\u{201D}", "\u{2033}", "\u{2018}", "\u{2019}" ),
			$attr_text
		);
		foreach ( array( '"' => '\x{201C}\x{201D}\x{2033}', "'" => '\x{2018}\x{2019}' ) as $straight => $curly ) {
			$attr_text = (string) preg_replace( '/(=\s*)[' . $curly . ']/u', '${1}' . $straight, $attr_text );
			$attr_text = (string) preg_replace( '/[' . $curly . '](?=[\s\/]|$)/u', $straight, $attr_text );
		}
		return $attr_text;
	}

	/**
	 * "0:00 Introduction" or "0:00 - Introduction", one per line. The possessive
	 * quantifiers stop a time-only line ("1:23") from donating its last digit as a title.
	 */
	public static function from_lines( string $text ): array {
		return self::normalize( self::rows_from_lines( $text ) );
	}

	/**
	 * The same lines as raw rows, neither decoded nor validated, for a caller that normalizes
	 * later (the block passes these to Render::player(), which does): normalizing twice decodes
	 * entities twice.
	 *
	 * @return list<array{time: string, title: string}>
	 */
	public static function rows_from_lines( string $text ): array {
		$rows = array();
		// /u: byte-wise, \R would split Å, ą and many CJK characters at their 0x85 byte.
		// Invalid UTF-8 makes preg_split() fail: no chapters then.
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			if ( preg_match( '/^\s*([\d:.]++)\s*+(?:[-–—]\s*)?+(.+?)\s*$/u', $line, $m ) ) {
				$rows[] = array( 'time' => $m[1], 'title' => $m[2] );
			}
		}
		return $rows;
	}

	public static function to_lines( array $chapters ): string {
		return implode( "\n", array_map( static fn( $c ) => Time::format( $c['time'] ) . ' ' . $c['title'], $chapters ) );
	}

	/**
	 * Raw rows (a transcript file's chapters) as lines for the block's Chapters box: one per
	 * chapter normalize() keeps, in its order, with the same times (to the millisecond, its key)
	 * and titles, so the box shows what the player shows from the file.
	 *
	 * Each title is the cleaned one, written so that normalize() reads it back unchanged when the
	 * player renders the box, and so that it survives wp_kses, which WordPress runs over block
	 * attributes on save for anyone without unfiltered_html: a bare `<` ("I <3 writing") would
	 * make kses drop everything up to the next `>`, chapters on other lines included. So `<` is
	 * written `&lt;`, and an `&` that would start an entity `&amp;`; a bare `&` and `>` stay as
	 * they are (kses turns them into entities that decode back). A fraction of a second is kept
	 * ("1:02.5"). A title that starts with a dash gets the "0:00 - title" form, whose separator
	 * takes only the first dash.
	 *
	 * @param array<int, mixed> $raw
	 */
	public static function editable_lines( array $raw ): string {
		$lines = array();
		foreach ( self::normalize( array_values( array_filter( $raw, 'is_array' ) ) ) as $c ) {
			[ $whole, $frac ] = explode( '.', sprintf( '%.3F', $c['time'] ) ); // normalize()'s own key
			$frac    = rtrim( $frac, '0' );
			$title   = (string) preg_replace( '/&(?=#?[A-Za-z0-9]+;)/', '&amp;', $c['title'] );
			$title   = str_replace( '<', '&lt;', $title );
			$lines[] = Time::format( (int) $whole ) . ( '' !== $frac ? '.' . $frac : '' ) . ( preg_match( '/^[-–—]/u', $title ) ? ' - ' : ' ' ) . $title;
		}
		return implode( "\n", $lines );
	}
}
