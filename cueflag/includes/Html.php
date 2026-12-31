<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/** Output helpers the views share (decision 39). */
final class Html {
	/**
	 * Shortcode syntax in what we print stays text. the_content runs do_shortcode() at priority 11,
	 * after blocks render at 9, so a block player's output (and anything inside a shortcode that
	 * runs do_shortcode() on its content) passes through it: a chapter titled "[cueflag …]" became
	 * a second player, inside the first one's JSON config. For escaped markup only: the entities
	 * read as the same brackets in text and attribute values. Not for the JSON in <script>.
	 * Zero-padded on purpose: do_shortcode() ends with unescape_invalid_shortcodes(), which turns
	 * &#91; and &#93; (only that form) back into brackets for any later pass to run.
	 */
	public static function inert( string $html ): string {
		return strtr( $html, array( '[' => '&#091;', ']' => '&#093;' ) );
	}

	/**
	 * JSON for a <script type="application/json">: <, >, &, ' and " as \u escapes, so nothing in a
	 * string can close the script or open a comment, and brackets escaped inside string literals
	 * only (the arrays' own must stay, and HTML entities mean nothing inside a <script>;
	 * JSON.parse reads \u005b as "["). Never pass this through inert().
	 */
	public static function json( array $data ): string {
		$json = (string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
		return (string) preg_replace_callback(
			'/"(?:[^"\\\\]|\\\\.)*"/', // a JSON string literal
			static fn( array $m ): string => strtr( $m[0], array( '[' => '\\u005b', ']' => '\\u005d' ) ),
			$json
		);
	}

	/**
	 * Decoded text as HTML text or an attribute value. Double-encoding, unlike esc_html(): the text
	 * is decoded, so a literal "&amp;" must show as "&amp;" (Phase 0's chapter rule). Invalid UTF-8
	 * becomes U+FFFD rather than emptying the string.
	 */
	public static function text( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true );
	}
}
