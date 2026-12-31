<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Tells a shortcode that was written in the content from one that got into the page some other way.
 *
 * A shortcode is only text until do_shortcode() runs, and by then blocks have printed other people's
 * text beside it: a visitor's comment, a member's name, a post's title. So before any block renders,
 * each player or transcript shortcode in the source gets an attribute with a random value made for this
 * request. Nobody else's text can hold it, and it is worth only what was written with it: the same
 * video, fields and media IDs, for the authors of that source (Origin).
 */
final class Stamp {
	private const ATTRIBUTE = 'cueflag_stamp';
	private const TAG       = '/(?<!\[)\[(cueflag(?:_transcript)?)(?![\w-])([^\]]*)/';

	/** @var array<string, array{0: list<int>, 1: array<string, string>, 2: string}> stamp => [ Origin::posts(), claims(), the shortcode's name ] */
	private static array $stamps = array();

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$stamps = array();
	}

	/**
	 * $text, as its author wrote it, with its shortcodes stamped. One already stamped keeps its own.
	 *
	 * @param list<int> $origin the posts it comes from; nothing is stamped when one is unknown
	 */
	public static function add( string $text, array $origin ): string {
		if ( ! str_contains( $text, '[cueflag' ) || in_array( 0, $origin, true ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			self::TAG,
			static function ( array $m ) use ( $origin ): string {
				// In a block's attributes, as JSON: \u0022 is a quote.
				$written = (string) preg_replace_callback( '/\\\\u00([0-7][0-9a-f])/i', static fn( $c ) => chr( (int) hexdec( $c[1] ) ), $m[2] );
				$written = str_ends_with( $written, '/' ) ? substr( $written, 0, -1 ) : $written; // of "/]", as WordPress reads it
				$claims  = self::claims( shortcode_parse_atts( $written ) );
				if ( str_contains( $m[2], self::ATTRIBUTE ) ) {
					return $m[0];
				}
				try {
					$stamp = bin2hex( random_bytes( 16 ) );
				} catch ( \Exception ) {
					return $m[0];
				}
				self::$stamps[ $stamp ] = array( $origin, $claims, $m[1] );
				return '[' . $m[1] . ' ' . self::ATTRIBUTE . '=' . $stamp . $m[2]; // no quotes: it may be inside JSON
			},
			$text
		);
	}

	/** A parsed block with every shortcode in it stamped: in its HTML, its attributes and, if $deep, its inner blocks. */
	public static function add_to_block( array $block, array $origin, bool $deep ): array {
		$add = static function ( &$value ) use ( $origin ): void {
			$value = is_string( $value ) ? self::add( $value, $origin ) : $value;
		};
		foreach ( array( 'innerHTML', 'innerContent', 'attrs' ) as $part ) {
			if ( is_array( $block[ $part ] ?? null ) ) {
				array_walk_recursive( $block[ $part ], $add );
			} elseif ( is_string( $block[ $part ] ?? null ) ) {
				$block[ $part ] = self::add( $block[ $part ], $origin );
			}
		}
		foreach ( $deep && is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $i => $inner ) {
			$block['innerBlocks'][ $i ] = is_array( $inner ) ? self::add_to_block( $inner, $origin, true ) : $inner;
		}
		return $block;
	}

	/** The text without stamps, for shortcodes that didn't run. */
	public static function remove( string $text ): string {
		return str_contains( $text, self::ATTRIBUTE ) ? (string) preg_replace( '/ ' . self::ATTRIBUTE . '=[0-9a-f]{32}/', '', $text ) : $text;
	}

	/**
	 * The posts a running shortcode was written in, or null for one with no stamp of ours, or whose
	 * name or attributes aren't those stamped (an unclosed tag before it takes in the whole of it).
	 *
	 * @return list<int>|null
	 */
	public static function origin( mixed $atts, string $tag ): ?array {
		$stamp = is_array( $atts ) && is_string( $atts[ self::ATTRIBUTE ] ?? null ) ? $atts[ self::ATTRIBUTE ] : '';
		$known = self::$stamps[ $stamp ] ?? null;
		return $known && $tag === $known[2] && self::claims( $atts ) === $known[1] ? $known[0] : null;
	}

	/** What a shortcode asks for that depends on who wrote it: its video, whether it is signed, its `…_field` attributes, and media IDs. */
	public static function claims( mixed $atts ): array {
		$claims = array();
		foreach ( is_array( $atts ) ? $atts : array() as $name => $value ) {
			if ( is_int( $name ) ) { // a bare word
				$claims += 'signed' === strtolower( trim( (string) $value ) ) ? array( ' signed' => 'signed' ) : array();
				continue;
			}
			$file = in_array( $name, array( 'transcript', 'captions' ), true ) && preg_match( '/^\s*\d+\s*$/D', (string) $value );
			if ( $file || in_array( $name, array( 'playback_id', 'src', 'signed' ), true ) || str_ends_with( $name, '_field' ) ) {
				$claims[ $name ] = (string) $value;
			}
		}
		ksort( $claims );
		return $claims;
	}
}
