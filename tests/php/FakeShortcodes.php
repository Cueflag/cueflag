<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;

/**
 * Enough of WordPress's shortcode API to test how tags pair up: add_shortcode(),
 * shortcode_exists() and do_shortcode(), with get_shortcode_regex()'s pattern, so an
 * unclosed tag takes the next closer on the page as WordPress has it do.
 *
 * Also as do_shortcode() does: it returns content untouched when no registered tag opens in
 * it; before the main pass it escapes every bracket inside an HTML element or comment to
 * &#91; / &#93;, as do_shortcodes_in_html_tags() leaves them, so a "[/x]" in a comment or an
 * attribute closes nothing; and it ends with unescape_invalid_shortcodes(). Not modelled:
 * do_shortcodes_in_html_tags() running a shortcode inside an attribute (here it's only
 * escaped), wp_kses_attr_parse()'s view of odd markup, and the $ignore_html argument.
 *
 * Filters added with filter() run as do_shortcode_tag() runs them: `pre_do_shortcode_tag`
 * ( $return, $tag, $attr, $m ) first, and a non-false answer is the output, with the callback and
 * `do_shortcode_tag` skipped; else `do_shortcode_tag` ( $output, $tag, $attr, $m ). By priority,
 * then in the order added. Brain Monkey's add_filter() only records, so tests add them here.
 */
final class FakeShortcodes {
	/** @var array<string, callable> */
	private static array $tags = array();
	/** @var array<string, array<int, list<callable>>> hook => priority => callbacks */
	private static array $filters = array();

	public static function install(): void {
		self::$tags    = array();
		self::$filters = array();
		Functions\when( 'add_shortcode' )->alias( static function ( string $tag, callable $callback ): void {
			self::$tags[ $tag ] = $callback;
		} );
		Functions\when( 'shortcode_exists' )->alias( static fn( string $tag ): bool => isset( self::$tags[ $tag ] ) );
		Functions\when( 'do_shortcode' )->alias( array( self::class, 'run' ) );
	}

	public static function filter( string $hook, callable $callback, int $priority = 10 ): void {
		self::$filters[ $hook ][ $priority ][] = $callback;
		ksort( self::$filters[ $hook ] );
	}

	private static function apply( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( self::$filters[ $hook ] ?? array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$value = $callback( $value, ...$args );
			}
		}
		return $value;
	}

	public static function run( string $content ): string {
		if ( ! self::$tags || ! str_contains( $content, '[' ) ) {
			return $content;
		}
		preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $content, $opened );
		if ( ! array_intersect( array_keys( self::$tags ), $opened[1] ) ) {
			return $content;
		}
		// get_html_split_regex(): a comment to "-->", a CDATA section to "]]>" (or the end), else "<" to the next ">" (or the end).
		$content = (string) preg_replace_callback( '#<!--.*?(?:-->|$)|<!\[CDATA\[.*?(?:\]\]>|$)|<[^>]*+>?#s', static fn( $m ) => strtr( $m[0], array( '[' => '&#91;', ']' => '&#93;' ) ), $content );
		$names = implode( '|', array_map( static fn( $t ) => preg_quote( $t, '/' ), array_keys( self::$tags ) ) );
		// wp-includes/shortcodes.php, get_shortcode_regex().
		$regex = '\[(\[?)(' . $names . ')(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*?)(?:(\/)\]|\](?:([^\[]*+(?:\[(?!\/\2\])[^\[]*+)*+)\[\/\2\])?)(\]?)';
		$content = preg_replace_callback( '/' . $regex . '/', static function ( array $m ): string {
			if ( '[' === $m[1] && ']' === ( $m[6] ?? '' ) ) {
				return substr( $m[0], 1, -1 ); // [[escaped]]
			}
			$atts   = self::atts( $m[3] );
			$return = self::apply( 'pre_do_shortcode_tag', false, $m[2], $atts, $m );
			if ( false !== $return ) {
				return (string) $return;
			}
			// As in do_shortcode_tag(): a self-closing or unclosed tag gets '' (group 6 always matches).
			$output = $m[1] . call_user_func( self::$tags[ $m[2] ], $atts, $m[5] ?? null, $m[2] ) . $m[6];
			return (string) self::apply( 'do_shortcode_tag', $output, $m[2], $atts, $m );
		}, $content );
		return strtr( (string) $content, array( '&#91;' => '[', '&#93;' => ']' ) ); // unescape_invalid_shortcodes()
	}

	/** shortcode_parse_atts(), for name="value", name=value, "positional" values and bare words; '' when there are none. */
	public static function atts( string $text ): array|string {
		preg_match_all( '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|(\S+)(?:\s|$)/', $text, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$atts = array();
		foreach ( $found as $f ) {
			if ( null !== ( $f[1] ?? $f[3] ) ) {
				$atts[ strtolower( $f[1] ?? $f[3] ) ] = $f[2] ?? $f[4];
			} else {
				$atts[] = $f[5] ?? $f[6];
			}
		}
		return $atts ? $atts : '';
	}
}
