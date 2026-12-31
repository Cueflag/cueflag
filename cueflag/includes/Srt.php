<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * SubRip (.srt) cues as plain data, in Vtt::parse()'s shape and under its caps:
 * list<array{0: float start, 1: float end, 2: string text, 3: string voice}>, the voice always ''.
 * Text is decoded and tag-free: render it as text, never markup (R3).
 *
 * Lenient as players are: a UTF-8 BOM, CRLF or CR line endings, missing index lines, and a "," or
 * "." before the milliseconds. Positioning codes such as {\an8} are dropped with the tags.
 *
 * An SRT body is rewritten as WebVTT (its timing lines' "," become ".", a WEBVTT header goes on
 * top) and read by Vtt::parse(), so every bound there holds here. Each rewrite is a linear
 * pattern over text already cut to Vtt::MAX_BYTES.
 */
final class Srt {
	private const HEADER = "WEBVTT\n\n";
	private const TIMING = '/^([ \t]*(?:\d{1,4}:)?\d{1,2}:\d{2})[,.](\d{3})([ \t]*-->[ \t]*(?:\d{1,4}:)?\d{1,2}:\d{2})[,.](\d{3})/m';

	public static function parse( string $srt ): array {
		$srt = mb_strcut( $srt, 0, Vtt::MAX_BYTES - strlen( self::HEADER ), 'UTF-8' );
		$srt = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $srt );
		$srt = str_replace( array( "\r\n", "\r" ), "\n", mb_scrub( $srt, 'UTF-8' ) );
		$srt = (string) preg_replace( self::TIMING, '$1.$2$3.$4', $srt );
		$srt = (string) preg_replace( '/\{\\\\[^{}\n]*\}/', '', $srt );
		return Vtt::parse( self::HEADER . $srt );
	}
}
