<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Shortcodes {
	public static function register(): void {
		add_shortcode( 'cueflag', array( self::class, 'player' ) );
		// Registered so wptexturize leaves its quotes alone, and so a stray one prints nothing (an
		// editor gets a note). A player reads its own chapters from its content, not through this.
		add_shortcode( 'cueflag_chapter', array( self::class, 'orphan_chapter' ) );
		add_shortcode( 'cueflag_transcript', array( self::class, 'transcript' ) );
		add_shortcode( Playlist::TAG, array( Playlist::class, 'shortcode' ) );
		add_shortcode( Progress\Choice::TAG, array( Progress\Choice::class, 'shortcode' ) );
		add_shortcode( 'cueflag_time', array( self::class, 'time' ) );
		// After wpautop and shortcode_unautop (core's, at the same priority, are added first) and
		// before do_shortcode() at 11.
		foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content' ) as $hook ) {
			add_filter( $hook, array( self::class, 'close_unclosed' ), 10 );
		}
	}

	/** Whether this request has shown an editor the orphan-chapter note. */
	private static bool $orphan_noted = false;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$orphan_noted = false;
	}

	/**
	 * A [cueflag_chapter] outside any player: nothing, or for an editor a short note, once per
	 * request (a whole chapter list orphaned by a single-line player would repeat it otherwise).
	 */
	public static function orphan_chapter(): string {
		if ( self::$orphan_noted || doing_action( 'wp_head' ) || is_feed() || ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		self::$orphan_noted = true;
		return Html::inert( '<span class="cueflag-error">' . esc_html__( 'Cueflag: one or more [cueflag_chapter] tags on this page aren’t inside a player, so they show nothing. Put them between [cueflag …] and [/cueflag].', 'cueflag' ) . '</span>' );
	}

	/** A literal "[/cueflag]": WordPress ends a player's content at the first one, wherever it is. */
	private const CLOSER = '[/cueflag]';

	/**
	 * Pairs players before WordPress does. WordPress pairs [cueflag …] with the next [/cueflag] on
	 * the page, even one inside another shortcode: above a membership gate, an unclosed player
	 * would take the gate's opener and the gated player's [/cueflag], leaving the rest of the gate
	 * (notes, downloads) and its stray closer as plain text for everyone.
	 *
	 * The rule, for each player and the next [/cueflag] WordPress would pair it with: if anything
	 * between them is a tag other than [cueflag_chapter], the player gets a [/cueflag] right after
	 * its leading chapters, so it holds nothing else. If one of those tags is a second player
	 * (self-closing or not), the first is a single line instead: closed right after its own
	 * opener, it takes no chapters, and any before the second player belong to neither. That point is between the player and the
	 * first other tag, so it can't cross into or out of a gate. The original [/cueflag] then
	 * belongs to another player opened in between, if there is one; if not, it would be stray,
	 * and it is removed. Tags are read loosely (every "[name" and "[/name", registered or not), so
	 * no balance is worked out and nothing a gate needs is miscounted. Brackets inside HTML
	 * elements and comments are skipped, as do_shortcodes_in_html_tags() escapes them before
	 * WordPress pairs anything.
	 *
	 * @param mixed $content
	 * @return mixed $content, with players closed
	 */
	public static function close_unclosed( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}
		$players = str_contains( $content, self::CLOSER );
		$inline  = 1 === preg_match( self::inline_regex(), $content );
		if ( ! $players && ! $inline ) {
			return $content;
		}
		$content = self::neutralize_escaped( $content );
		if ( $players ) {
			$content = self::close_players( $content );
		}
		return $inline ? self::close_inline( $content ) : $content;
	}

	/** Any timestamp tag or [cueflag_transcript, opener or closer. */
	private static function inline_regex(): string {
		return '#\[/?(?:' . self::names( array_merge( self::timestamp_tags(), array( 'cueflag_transcript' ) ) ) . ')(?![\w-])#';
	}

	/** @param list<string> $tags as a regex alternation */
	private static function names( array $tags ): string {
		return implode( '|', array_map( static fn( $t ) => preg_quote( $t, '#' ), $tags ) );
	}

	/**
	 * The shortcodes that are timestamps: `cueflag_time`, and any a shim registers straight to
	 * Shortcodes::time() (`add_shortcode( 'pptime', array( \Cueflag\Shortcodes::class, 'time' ) )`)
	 * and names through `cueflag_timestamp_tags`. They get the pairing pass and the fail-closed
	 * fallback, and count as Cueflag's own (never gates). cueflag_time can't be dropped.
	 *
	 * @return list<string>
	 */
	public static function timestamp_tags(): array {
		/**
		 * Shortcode names handled as timestamps, e.g. a [pptime] shim registered to
		 * Shortcodes::time(). Names are letters, digits, "_" and "-".
		 *
		 * @param list<string> $tags array( 'cueflag_time' )
		 */
		$tags = (array) apply_filters( 'cueflag_timestamp_tags', array( 'cueflag_time' ) );
		$out  = array( 'cueflag_time' );
		foreach ( $tags as $tag ) {
			if ( is_string( $tag ) && preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $tag ) && ! in_array( $tag, array( 'cueflag', 'cueflag_chapter', 'cueflag_transcript', 'cueflag_playlist', 'cueflag_block_slot' ), true ) ) {
				$out[] = $tag;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The tags a timestamp's content may hold: they never pair across a gate (a transcript is always self-closed). */
	private const TIME_MAY_HOLD = array( 'cueflag_transcript' );

	/**
	 * The players' half of close_unclosed(), on content whose escaped players are neutralized.
	 */
	private static function close_players( string $content ): string {
		$seen    = self::mask_html( $content ); // same offsets, no brackets inside markup
		$tags    = self::tags( $seen );
		$edits   = array(); // offset => [ length to remove, text to insert ]
		foreach ( $tags as $tag ) {
			$opener = 'cueflag' === $tag['name'] && ! $tag['close'] ? self::opener( $seen, $tag['at'] ) : null;
			if ( ! $opener || $opener['self'] ) { // no [[escaped]] one is left: neutralize_escaped()
				continue;
			}
			$closer = strpos( $seen, self::CLOSER, $opener['end'] );
			if ( false === $closer ) {
				continue; // WordPress reads it as self-closing: it takes nothing in
			}
			$inside = array_values( array_filter( $tags, static fn( $t ) => $t['at'] >= $opener['end'] && $t['at'] < $closer ) );
			$others = array_filter( $inside, static fn( $t ) => 'cueflag_chapter' !== $t['name'] );
			if ( ! $others ) {
				continue; // only chapters: closed as written
			}
			$at = $opener['end'];
			if ( ! self::holds_player( $seen, $others ) ) {
				foreach ( $inside as $t ) { // after its leading chapters, which stay its own
					if ( 'cueflag_chapter' !== $t['name'] || $t['close'] ) {
						break;
					}
					$at = (int) strpos( $seen, ']', $t['at'] ) + 1;
				}
			}
			$edits[ $at ] = array( 0, self::CLOSER );
			$another = array_filter( $others, static fn( $t ) => 'cueflag' === $t['name'] && ! $t['close'] && false === ( self::opener( $seen, $t['at'] )['self'] ?? true ) );
			if ( ! $another ) {
				$edits[ $closer ] = array( strlen( self::CLOSER ), '' );
			}
		}
		return self::apply_edits( $content, $edits );
	}

	/**
	 * The same for [cueflag_time] and [cueflag_transcript], which WordPress pairs the same way: an
	 * opener written without "/]" takes everything up to the next closer of its name, wherever it
	 * is, and [cueflag_time] runs do_shortcode() over it. Above a gate, that was the gate's opener
	 * and what it gates, shown to everyone.
	 *
	 * - [cueflag_transcript] takes no content: every opener becomes self-closing ("… /]") and every
	 *   [/cueflag_transcript] is removed. What it held is the page's again.
	 * - [cueflag_time] keeps its content when nothing between it and the next [/cueflag_time] is a
	 *   tag other than a transcript. Otherwise it becomes self-closing, the stamp alone, and its
	 *   content shows after it. The closer then belongs to a later timestamp opened in between, if
	 *   one is; if not it would be stray, and it is removed.
	 *
	 * Tags are read loosely and brackets inside markup are skipped, as for players; inside a
	 * timestamp only registered shortcodes count, so "[laughs]" stays text. Every name in
	 * timestamp_tags() is handled alike.
	 *
	 * Like the players' pass, this runs on the_content and widget text only. Where a theme or
	 * plugin calls do_shortcode() itself, time() still fails closed, but text after a stray
	 * closer there isn't protected: the same limitation as Phase 0's players.
	 */
	private static function close_inline( string $content ): string {
		$seen   = self::mask_html( $content );
		$tags   = self::tags( $seen );
		$stamps = self::timestamp_tags();
		$edits  = array();
		foreach ( $tags as $tag ) {
			if ( 'cueflag_transcript' === $tag['name'] ) {
				if ( $tag['close'] ) {
					if ( str_starts_with( substr( $seen, $tag['at'] ), '[/cueflag_transcript]' ) ) {
						$edits[ $tag['at'] ] = array( strlen( '[/cueflag_transcript]' ), '' );
					}
					continue;
				}
				$opener = self::opener( $seen, $tag['at'], 'cueflag_transcript' );
				if ( $opener && ! $opener['self'] ) {
					$edits[ $opener['end'] - 1 ] = array( 0, ' /' );
				}
				continue;
			}
			$name = $tag['name'];
			if ( $tag['close'] || ! in_array( $name, $stamps, true ) ) {
				continue;
			}
			$opener = self::opener( $seen, $tag['at'], $name );
			if ( ! $opener || $opener['self'] ) {
				continue;
			}
			$close  = '[/' . $name . ']';
			$closer = strpos( $seen, $close, $opener['end'] );
			if ( false === $closer ) {
				continue; // WordPress reads it as self-closing: it takes nothing in
			}
			$inside = array_filter( $tags, static fn( $t ) => $t['at'] >= $opener['end'] && $t['at'] < $closer );
			if ( ! array_filter( $inside, static fn( $t ) => self::counts_in_timestamp( $t['name'], $stamps ) ) ) {
				continue; // closed as written
			}
			$edits[ $opener['end'] - 1 ] = array( 0, ' /' );
			$another = array_filter( $inside, static fn( $t ) => $name === $t['name'] && ! $t['close'] && false === ( self::opener( $seen, $t['at'], $name )['self'] ?? true ) );
			if ( ! $another ) {
				$edits[ $closer ] = array( strlen( $close ), '' );
			}
		}
		return self::apply_edits( $content, $edits );
	}

	/**
	 * Whether a tag inside a timestamp's content makes it the stamp alone: a timestamp, or any
	 * registered shortcode but a transcript. Unregistered "tags" ([laughs], [1]) are text: no
	 * do_shortcode() pass runs them, so they gate nothing.
	 *
	 * @param list<string> $stamps self::timestamp_tags()
	 */
	private static function counts_in_timestamp( string $name, array $stamps ): bool {
		if ( in_array( $name, self::TIME_MAY_HOLD, true ) ) {
			return false;
		}
		return in_array( $name, $stamps, true ) || shortcode_exists( $name );
	}

	/** @param array<int, array{0: int, 1: string}> $edits offset => [ length to remove, text to insert ] */
	private static function apply_edits( string $content, array $edits ): string {
		krsort( $edits );
		foreach ( $edits as $at => [ $length, $text ] ) {
			$content = substr_replace( $content, $text, $at, $length );
		}
		return $content;
	}

	/**
	 * An escaped [[cueflag …]] is only escaped when nothing closes it: core's regex pairs it with
	 * a later [/cueflag] like any opener, so an example above a gate became a player that took the
	 * gate's opener. It becomes &#91;cueflag …&#93;, which reads the same ("[cueflag …]", once
	 * do_shortcode() unescapes it at the end) but can't pair. A "[[/cueflag]]", which core leaves
	 * as written, would still close a player: it becomes "[&#91;/cueflag&#93;]", which reads as
	 * written. Inside HTML markup core escapes them itself, so they're left alone there.
	 */
	private static function neutralize_escaped( string $content ): string {
		$names = self::names( array_merge( self::timestamp_tags(), array( 'cueflag_transcript', 'cueflag' ) ) ); // longer names first: "cueflag" last
		preg_match_all( '#\[\[(?:(?:' . $names . ')(?![\w-])(?:[^\]/]|/(?!\]))*+/?|/(?:' . $names . '))\]\]#', self::mask_html( $content ), $found, PREG_OFFSET_CAPTURE );
		foreach ( array_reverse( $found[0] ) as [ $tag, $at ] ) {
			$text = str_starts_with( $tag, '[[/' )
				? '[&#91;' . substr( $tag, 2, -2 ) . '&#93;]'
				: '&#91;' . substr( $tag, 2, -2 ) . '&#93;';
			$content = substr_replace( $content, $text, $at, strlen( $tag ) );
		}
		return $content;
	}

	/**
	 * $html with every bracket inside an HTML element or comment replaced by a control character,
	 * offsets kept: what do_shortcodes_in_html_tags() leaves WordPress to pair. Elements are split
	 * as get_html_split_regex() splits them: a comment to "-->", a CDATA section to "]]>", else
	 * "<" to the next ">", each running to the end when unterminated.
	 */
	private static function mask_html( string $html ): string {
		return (string) preg_replace_callback( '#<!--.*?(?:-->|$)|<!\[CDATA\[.*?(?:\]\]>|$)|<[^>]*+>?#s', static fn( $m ) => strtr( $m[0], "[]", "\x01\x02" ), $html );
	}

	/**
	 * Every tag-shaped "[name" or "[/name" in $html, registered or not, wherever it sits: a name as
	 * WordPress's shortcode regex reads one. `at` is the offset of its "[".
	 *
	 * @return list<array{name: string, close: bool, at: int}>
	 */
	private static function tags( string $html ): array {
		preg_match_all( '#\[(/?)([^<>&/\[\]\x00-\x20=]+)#', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		return array_map( static fn( $t ) => array( 'name' => $t[2][0], 'close' => '/' === $t[1][0], 'at' => $t[0][1] ), $m );
	}

	/**
	 * The "[cueflag" at $at as a whole tag: the offset past its "]", and whether it opens a player,
	 * as WordPress reads it: not self-closing, and not escaped (escaped needs "[[" and "]]" both).
	 * The escape matters only on leftover()'s path: close_unclosed() neutralizes escaped ones first.
	 * Null when no "]" ends it.
	 *
	 * @return array{end: int, self: bool, escaped: bool, opens: bool}|null
	 */
	private static function opener( string $html, int $at, string $name = 'cueflag' ): ?array {
		if ( ! preg_match( '#\G\[' . preg_quote( $name, '#' ) . '(?![\w-])(?:[^\]/]|/(?!\]))*+(/?)\]#', $html, $m, 0, $at ) ) {
			return null;
		}
		$end     = $at + strlen( $m[0] );
		$escaped = $at > 0 && '[' === $html[ $at - 1 ] && ']' === ( $html[ $end ] ?? '' );
		return array( 'end' => $end, 'self' => '' !== $m[1], 'escaped' => $escaped, 'opens' => '' === $m[1] && ! $escaped );
	}

	/**
	 * Whether $tags (from self::tags( $html )) include a player, self-closing or not, but not an
	 * escaped [[cueflag …]]: one that makes an unclosed player before it a single line.
	 *
	 * @param array<int, array{name: string, close: bool, at: int}> $tags
	 */
	private static function holds_player( string $html, array $tags ): bool {
		foreach ( $tags as $t ) {
			if ( 'cueflag' === $t['name'] && ! $t['close'] && false === ( self::opener( $html, $t['at'] )['escaped'] ?? true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, string>|string $atts    '' when the shortcode has no attributes
	 * @param string|null                  $content the nested [cueflag_chapter] shortcodes
	 */
	public static function player( $atts, $content = '' ): string {
		[ $own, $tail ] = self::split( (string) $content );
		// Another player in what it took in: this one is a single line, and takes no chapters.
		$single = self::holds_player( $tail, self::tags( $tail ) );
		$args   = Origin::bind( self::args( $atts, $single ? '' : $own ), array( 'transcript', 'captions' ), Origin::of_shortcode( $atts, 'cueflag' ) );
		return Playlist::item( $args, static fn( array $a ): string => Render::player( $a ) ) . self::leftover( $own, $tail, $single );
	}

	/**
	 * $content cut at its first tag that isn't a [cueflag_chapter]: this player's own part, and
	 * the tail an unclosed player swallowed ('' for a closed one). An escaped [[tag]] counts as a
	 * tag, so the cut never splits its brackets.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function split( string $content ): array {
		preg_match_all( self::TAG, $content, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $tags as $tag ) {
			if ( 'cueflag_chapter' !== $tag[1][0] ) {
				return array( substr( $content, 0, $tag[0][1] ), substr( $content, $tag[0][1] ) );
			}
		}
		return array( $content, '' );
	}

	/**
	 * Cueflag's own shortcode tags: the only ones a leftover may hold and still be shown (C1). None
	 * gates anything, and what [cueflag_time] encloses stays in the tail, where it is scanned too.
	 */
	private const OWN_TAGS = array( 'cueflag', 'cueflag_chapter', 'cueflag_time', 'cueflag_transcript', 'cueflag_playlist' );

	/**
	 * A tag-shaped "[name", "[/name" or escaped "[[name": a name as WordPress's shortcode regex reads
	 * one, registered or not. Group 1 is the name.
	 */
	private const TAG = '#\[\[?/?([^<>&/\[\]\x00-\x20=]+)#';

	/**
	 * What an unclosed [cueflag …] swallowed, after this player. WordPress pairs it with the next
	 * [/cueflag] on the page, even one inside another shortcode, so everything in between arrives
	 * as its content. Its own part (before any other tag) gives this player its chapters and
	 * shows its text, unless the tail holds another player: then this one is a single line, with
	 * no chapters, and the chapters before the next player render as orphans. The tail, other
	 * players and their chapters, is rendered with the [/cueflag] it took, so the last player
	 * keeps its own chapters.
	 *
	 * In post content and widgets close_unclosed() has already closed any player that holds a tag
	 * other than a chapter, so this sees chapters and text only. It is the fallback for whatever
	 * else runs do_shortcode() (a theme, a plugin, a builder that strips and re-runs
	 * shortcodes). Only when every tag in the tail is Cueflag's own. A swallowed [wlm_private …] has lost its
	 * closer and would read as self-closing, showing what it gates to everyone. Anything else
	 * fails closed: visitors get nothing more, and editors a note saying to close the player.
	 */
	private static function leftover( string $own, string $tail, bool $single = false ): string {
		// A single-line player's chapters are no one's: left in, they render as orphans.
		$text = $single ? $own : (string) preg_replace( '#\[/?cueflag_chapter\b[^\]]*\]#', '', $own );
		if ( '' === $tail && '' === trim( (string) preg_replace( '#<br\s*/?>|</?p>#i', '', $text ) ) ) {
			return '';
		}
		preg_match_all( self::TAG, $tail, $tags );
		if ( array_diff( $tags[1], self::OWN_TAGS, self::timestamp_tags() ) ) {
			return self::note( $tail );
		}
		// The tail has no [/cueflag] (WordPress stopped at the first): give back the one this player
		// took to the tail's first unclosed opener, if it has one. An escaped [[cueflag]] isn't one;
		// a one-sided "[[cueflag …]" is.
		$closer = '';
		foreach ( self::tags( $tail ) as $t ) {
			if ( 'cueflag' === $t['name'] && ! $t['close'] && ( self::opener( $tail, $t['at'] )['opens'] ?? false ) ) {
				$closer = self::CLOSER;
				break;
			}
		}
		return do_shortcode( $text . $tail . $closer );
	}

	/**
	 * For users who can edit_posts: why part of the page is missing, fitted to the case. A tail
	 * with another player's opener, or a closer for something opened before it, came from an
	 * unclosed player; otherwise the player is closed and holds another shortcode. Nothing for
	 * anyone else.
	 */
	private static function note( string $tail ): string {
		if ( doing_action( 'wp_head' ) || is_feed() || ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		$message = self::looks_unclosed( $tail )
			? __( 'Cueflag: this [cueflag] isn’t closed, so it took in everything up to the next [/cueflag], other shortcodes included. Visitors see none of that until you close it: add [/cueflag] after its chapters, or write [cueflag … /] when it has none.', 'cueflag' )
			: __( 'Cueflag: this [cueflag] holds another shortcode, which isn’t shown here: a player holds only [cueflag_chapter] tags. Move the other shortcode after [/cueflag].', 'cueflag' );
		return Html::inert( '<p class="cueflag-error">' . esc_html( $message ) . '</p>' );
	}

	private static function looks_unclosed( string $tail ): bool {
		$open = array();
		foreach ( self::tags( $tail ) as $t ) {
			if ( 'cueflag' === $t['name'] && ! $t['close'] && ( self::opener( $tail, $t['at'] )['opens'] ?? false ) ) {
				return true;
			}
			$open[ $t['name'] ] = ( $open[ $t['name'] ] ?? 0 ) + ( $t['close'] ? -1 : 1 );
			if ( $open[ $t['name'] ] < 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * [cueflag playback_id|src poster title title_display id captions captions_default back_to_start pause_others mux_data mux_data_cookies
	 *          transcript search transcript_below transcript_load transcript_collapsed resume sticky mux_data_consent
	 *          playback_id_field title_field poster_field transcript_field chapters_field captions_field signed_field]…[/cueflag]
	 *
	 * A `…_field` names a custom field on the post the player is on, or for `title_field` and
	 * `poster_field` post data ("post:title", "post:featured_image"): Fields.
	 *
	 * `captions` is two things: on/off, yes/no, true/false or 1/0 (any case) is Phase 0's
	 * "captions on at start" (`captions_default`); anything else names a captions file (a VTT URL
	 * or media ID) for search and a captions transcript. Name media ID 1 by its URL.
	 * `captions_default`, when it is a bool word (a typo is ignored), is the flag and wins over the bool reading of `captions`
	 * (`captions="on" captions_default="off"` is off), so `captions="/x.vtt" captions_default="on"`
	 * gives a file and captions on at start.
	 *
	 * Only these attributes: `post_id` and `gated` are Render::player() arguments for PHP
	 * callers, so an author can't bind a player's reference to another post or claim a gate.
	 *
	 * `id` is the wrapper's id. Set it for a stable link target: without it the default
	 * "cueflag-<playback id>[-n]" is numbered in render order, which isn't always page order.
	 * Ids are lowercased: id="Intro" is linked as #intro.
	 *
	 * Close it with [/cueflag], or write [cueflag … /] when it has no chapters: an unclosed one
	 * encloses everything up to the next [/cueflag] on the page (see leftover()). $content is the
	 * player's own part: player() leaves out what follows a nested player or other shortcode.
	 */
	public static function args( $atts, string $content ): array {
		$bare = self::bare_signed( $atts );
		$a    = shortcode_atts(
			array(
				'playback_id'   => '',
				'src'           => '',
				'poster'        => '',
				'title'         => '', // the custom title, and Mux Data's video title
				'title_display' => '', // hide|mux|custom; '' = the site setting
				'id'            => '',
				'captions'      => '',
				'captions_default' => '', // the flag on its own; wins over captions' bool reading when not empty
				'back_to_start' => '',
				'pause_others'  => '',
				'mux_data'      => '',
				'mux_data_cookies' => '',
				'transcript'    => '', // a URL, a media ID or "captions"
				'search'        => '',
				'transcript_below'     => '',
				'transcript_load'      => '', // open|visible|eager; '' = the site setting
				'transcript_collapsed' => '',
				'resume'        => '', // on|off; '' = the site setting
				'sticky'        => '', // on|off; '' = the site setting
				'mux_data_consent' => '', // on only: wait for consent (Settings::effective)
				'signed'        => '', // a signed Mux playback ID (Resolver)
				'mode'          => '', // live, or on demand
				'autoplay'      => '', // on: starts by itself, muted
				'loop'          => '', // on: starts again when it ends
			) + self::field_atts( Fields::ARGUMENTS ),
			$atts,
			'cueflag'
		);
		if ( $bare ) {
			$a['signed'] = 'on';
		}
		$a = self::with_fields( $a );
		$captions = is_scalar( $a['captions'] ) ? (string) $a['captions'] : '';
		$explicit = is_scalar( $a['captions_default'] ) ? (string) $a['captions_default'] : '';
		unset( $a['captions'] );
		if ( null !== filter_var( $captions, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE ) ) { // '' included
			$a['captions_default'] = $captions;
		} else {
			$a['captions_default'] = '';
			$a['captions']         = $captions;
		}
		// The explicit attribute wins, so an author can give a captions file and "captions on at start" together.
		if ( null !== filter_var( $explicit, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE ) && '' !== trim( $explicit ) ) {
			$a['captions_default'] = $explicit;
		}
		$a['chapters'] = Chapters::rows_from_shortcode_content( $content ); // Render::player() normalizes them, once.
		return $a;
	}

	/** @param list<string> $names @return array<string, string> each one's `…_field` attribute, for shortcode_atts() */
	private static function field_atts( array $names ): array {
		return array_fill_keys( array_map( static fn( $n ) => $n . '_field', $names ), '' );
	}

	/** $a with its `…_field` attributes moved into `fields`, by argument. A transcript's `src` is its `transcript`. */
	private static function with_fields( array $a ): array {
		$fields = array();
		foreach ( $a as $name => $source ) {
			if ( str_ends_with( (string) $name, '_field' ) ) {
				$argument = substr( $name, 0, -6 );
				$argument = 'src' === $argument ? 'transcript' : $argument;

				$fields[ $argument ] = $source;
				unset( $a[ $name ] );
			}
		}
		$a['fields'] = Fields::clean( $fields );
		return $a;
	}

	/**
	 * Whether a bare `signed` came in ([cueflag … signed /]): WordPress hands it over as a
	 * number-keyed value, which shortcode_atts() drops, and the video would stay unsigned. It wins
	 * over signed="off".
	 */
	private static function bare_signed( $atts ): bool {
		if ( ! is_array( $atts ) ) {
			return false;
		}
		foreach ( $atts as $key => $value ) {
			if ( is_int( $key ) && is_string( $value ) && 'signed' === strtolower( trim( $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * [cueflag_transcript src playback_id captions for load collapsed heading id signed
	 *                     src_field playback_id_field captions_field signed_field /]
	 *
	 * Self-closing: in post content close_unclosed() makes every opener so, and drops any closer.
	 * Only these attributes: `post_id` and `gated` are Render::transcript() arguments for PHP
	 * callers, so an author can't bind a transcript's reference to another post. Any content is
	 * ignored.
	 *
	 * @param array<string, string>|string $atts
	 */
	public static function transcript( $atts ): string {
		$bare = self::bare_signed( $atts );
		$args = ( shortcode_atts(
			array(
				'src'         => '',
				'playback_id' => '',
				'captions'    => '',
				'for'         => '',
				'load'        => '',
				'collapsed'   => '',
				'heading'     => '',
				'id'          => '',
				'signed'      => '',
			) + self::field_atts( array( 'src', 'playback_id', 'captions', 'signed' ) ),
			$atts,
			'cueflag_transcript'
		) );
		if ( $bare ) {
			$args['signed'] = 'on';
		}
		return Render::transcript( Origin::bind( self::with_fields( $args ), array( 'src', 'captions' ), Origin::of_shortcode( $atts, 'cueflag_transcript' ) ) );
	}

	/**
	 * [cueflag_time time="0:31" for="" stamp="show|hide"]content[/cueflag_time], or
	 * [cueflag_time time="0:31" /] for the time alone: always write the "/]", or WordPress pairs it
	 * with the next [/cueflag_time] on the page. Its content is text and markup: in post content,
	 * close_unclosed() makes one holding another shortcode self-closing; elsewhere it shows only
	 * its time (editors get a note). A [cueflag_transcript /] inside is fine, and unregistered
	 * bracketed text ("[laughs]") stays text.
	 *
	 * A shim registers its own tag straight here, with that tag named in `cueflag_timestamp_tags`
	 * so the pairing pass covers it: add_shortcode( 'pptime', array( Shortcodes::class, 'time' ) ).
	 * Don't wrap Render::time() and do_shortcode() instead: that skips both protections.
	 *
	 * @param string $tag the tag WordPress ran, for shortcode_atts() and the editors' note
	 *
	 * @param array<string, string>|string $atts
	 * @param string|null                  $content
	 */
	public static function time( $atts, $content = null, $tag = 'cueflag_time' ): string {
		$tag = is_string( $tag ) && '' !== $tag ? $tag : 'cueflag_time';
		$a   = shortcode_atts( array( 'time' => '', 'for' => '', 'stamp' => '' ), $atts, $tag );
		if ( null !== $content && self::time_swallowed( (string) $content ) ) {
			// Fail closed, where no pairing pass ran: what it took in may be a gate's.
			return Render::time( $a['time'], null, $a ) . self::time_note( $tag );
		}
		return Render::time( $a['time'], null === $content ? null : do_shortcode( (string) $content ), $a );
	}

	/** Whether a timestamp's content holds a tag it may not: another timestamp, or a registered shortcode. */
	private static function time_swallowed( string $content ): bool {
		$stamps = self::timestamp_tags();
		foreach ( self::tags( self::mask_html( $content ) ) as $t ) {
			if ( self::counts_in_timestamp( $t['name'], $stamps ) ) {
				return true;
			}
		}
		return false;
	}

	private static function time_note( string $tag ): string {
		if ( doing_action( 'wp_head' ) || is_feed() || ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		$message = sprintf(
			/* translators: 1: a shortcode such as [cueflag_time], 2: its closer, 3: its self-closing form */
			__( 'Cueflag: this %1$s holds another shortcode, so only its time is shown. Close it with %2$s right after its text, or write %3$s for the time alone.', 'cueflag' ),
			'[' . $tag . ']',
			'[/' . $tag . ']',
			'[' . $tag . ' time="…" /]'
		);
		return Html::inert( '<span class="cueflag-error">' . esc_html( $message ) . '</span>' );
	}
}
