<?php
namespace Cueflag;

use Cueflag\Progress\History;
use Cueflag\Progress\Schema;
use Cueflag\Progress\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A playlist (U-14): ordinary players, one shown at a time, beside a list to choose them from. The
 * cueflag/playlist block holds cueflag/player blocks, and [cueflag_playlist] holds [cueflag] players.
 * Each is rendered as anywhere else: the same settings, access checks, tokens and progress.
 *
 * The first player is in the page. The others are in <template>s, which a browser parses but doesn't
 * run, until they are chosen (elements/cueflag-playlist.ts).
 *
 * While a playlist renders what it holds, a player that would print itself hands its HTML over here and
 * prints a marker (item()). Only one whose marker is still in what comes out is shown, in that order: a
 * membership shortcode in the playlist that drops what it encloses drops its players.
 */
final class Playlist {
	public const TAG = 'cueflag_playlist';

	private const MARKER = '<!--cueflag:item:%s-->';

	/** @var array<string, array{0: string, 1: ?array}>|null token => [ a player's HTML, playing()'s answer ]; null: no playlist is rendering */
	private static ?array $items = null;
	/** What the player that rendered last said of itself; null for one that is refused or can't play. */
	private static ?array $playing = null;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$items   = null;
		self::$playing = null;
	}

	/**
	 * [cueflag_playlist title="…" next="off"][cueflag …][/cueflag][cueflag …][/cueflag][/cueflag_playlist]
	 *
	 * @param mixed $atts
	 */
	public static function shortcode( $atts, $content = '' ): string {
		$a = shortcode_atts( array( 'title' => '', 'next' => '' ), is_array( $atts ) ? $atts : array(), self::TAG );
		return self::build( static fn() => do_shortcode( (string) $content ), $a, '' );
	}

	/**
	 * blocks/playlist/render.php. WordPress leaves rendering the players in it to us (skip_inner_blocks).
	 * They wait until the shortcodes among them run (Block::run()), so that a gate there decides on them; in
	 * a post's content, the playlist itself waits for the shortcode pass (Block::later()).
	 *
	 * @param array<string, mixed> $attributes
	 * @param string               $wrapper    get_block_wrapper_attributes()
	 */
	public static function block( array $attributes, string $wrapper, \WP_Block $block ): string {
		// Without its own callback, this renders the blocks inside, with WordPress's filters (as its Post Template does).
		$inner   = static fn(): string => (string) ( new \WP_Block( array( 'blockName' => 'core/null' ) + $block->parsed_block, $block->context ) )->render( array( 'dynamic' => false ) );
		$options = array(
			'title' => is_scalar( $attributes['title'] ?? null ) ? (string) $attributes['title'] : '',
			'next'  => is_scalar( $attributes['next'] ?? null ) ? (string) $attributes['next'] : '',
		);
		$slots   = Block::held( $inner );
		return Block::later( static fn( bool $direct ): string => self::build( static fn() => Block::run( $slots ), $options, $wrapper, $direct ) );
	}

	/**
	 * A block's or shortcode's player: its HTML, or in a playlist, a marker for it. There Loop does nothing
	 * (the next video follows), and only the first may start by itself.
	 *
	 * @param \Closure $render ( array $args ): string
	 */
	public static function item( array $args, \Closure $render ): string {
		if ( null === self::$items ) {
			return $render( $args );
		}
		$args['loop'] = '';
		if ( self::$items ) {
			$args['autoplay'] = '';
		}
		self::$playing = null;
		$html          = $render( $args );
		if ( '' === trim( $html ) ) {
			return '';
		}
		$token                 = count( self::$items ) . 'x' . wp_rand( 100000, 999999 );
		self::$items[ $token ] = array( $html, self::$playing );
		return sprintf( self::MARKER, $token );
	}

	/** Render::player()'s word on a player that plays: what the list says of it. $title_mode: the one it shows its title by. */
	public static function playing( Media $media, Resource $resource, string $wrapper, string $title_mode ): void {
		if ( null === self::$items ) {
			return;
		}
		$title = $media->title;
		if ( '' === $title && 'mux' === $title_mode && $media->is_mux() ) {
			$title = (string) ( Mux\Client::cached( $media->playback_id )['title'] ?? '' ); // shown on the player too, once it loads
		}
		/** This filter is documented in includes/Progress/Routes.php */
		$length        = apply_filters( 'cueflag_progress_mux_duration', null, $media->key(), $resource );
		self::$playing = array(
			'title'  => $title,
			'length' => is_int( $length ) && $length > 0 ? $length : null, // deciseconds
			'player' => $wrapper,
			'media'  => $media->key(),
		);
	}

	/**
	 * @param \Closure $inner (): string renders the players
	 * @param bool     $again whether a shortcode pass may still come over what this prints: the shortcodes in it have run
	 */
	private static function build( \Closure $inner, array $options, string $wrapper, bool $again = false ): string {
		if ( null !== self::$items ) {
			return $inner(); // a playlist in a playlist: its players are the outer one's
		}
		self::$items = array();
		try {
			$content = $inner();
		} finally {
			$rendered      = self::$items ?? array();
			self::$items   = null;
			self::$playing = null;
		}
		$items = array();
		// Anything that isn't a player is shown after the playlist: a membership plugin's "join to watch", say.
		$rest = (string) preg_replace_callback(
			'/' . sprintf( self::MARKER, '(\d+x\d+)' ) . '/',
			static function ( array $m ) use ( $rendered, &$items ): string {
				if ( isset( $rendered[ $m[1] ] ) ) {
					$items[ $m[1] ] = $rendered[ $m[1] ];
				}
				return '';
			},
			$content
		);
		$empty = '' === trim( wp_strip_all_tags( $rest ) ) && 1 !== preg_match( '/<(?:img|picture|svg|iframe|form|input|button|video|audio|object|embed)\b/i', $rest );
		$rest  = $empty ? '' : '<div class="cueflag-playlist-rest">' . force_balance_tags( $rest ) . '</div>';
		if ( $again ) { // text that reads as a shortcode, printed by one that ran, stays text; a script's brackets are its own
			$parts = preg_split( '#(<(script|style)\b.*?</\2\s*>)#is', $rest, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array();
			$rest  = '';
			foreach ( $parts as $i => $part ) { // text, a whole script, its name, text…
				$rest .= array( Html::inert( $part ), $part, '' )[ $i % 3 ];
			}
		}
		$items = array_values( $items );
		if ( ! $items ) {
			return is_feed() ? '' : $rest;
		}
		if ( is_feed() || 1 === count( $items ) ) {
			$html = implode( "\n", array_column( $items, 0 ) ) . ( is_feed() ? '' : $rest );
		} else {
			$html = self::view( $items, $options ) . $rest;
		}
		// Always in a <div>: a custom element in a <p> would lose its content, which closes the paragraph.
		return '<div' . ( '' === $wrapper ? '' : ' ' . $wrapper ) . '>' . $html . '</div>';
	}

	/** @param list<array{0: string, 1: ?array}> $items */
	private static function view( array $items, array $options ): string {
		$title  = trim( wp_strip_all_tags( $options['title'] ) );
		$seen   = self::seen( array_filter( array_column( array_column( $items, 1 ), 'media' ) ) );
		$panels = '';
		$rows   = '';
		foreach ( $items as $i => [ $html, $video ] ) {
			/* translators: %d: a video's place in a playlist, for one with no title */
			$name    = '' !== ( $video['title'] ?? '' ) ? $video['title'] : sprintf( __( 'Video %d', 'cueflag' ), $i + 1 );
			$mine    = $seen[ $video['media'] ?? '' ] ?? array( 'done' => false, 'share' => 0.0 );
			$panels .= 0 === $i ? '<div class="cueflag-playlist-item">' . $html . '</div>' : '<div class="cueflag-playlist-item" hidden><template>' . $html . '</template></div>';
			$rows   .= Html::inert( sprintf(
				'<li><button type="button" class="cueflag-playlist-pick"%s%s%s><span class="cueflag-playlist-number" aria-hidden="true">%d</span><span class="cueflag-playlist-name">%s</span><span class="cueflag-playlist-time">%s</span><span class="cueflag-playlist-seen"%s>%s</span></button></li>',
				0 === $i ? ' aria-current="true"' : '',
				null === $video ? '' : ' data-player="' . esc_attr( $video['player'] ) . '" data-media="' . esc_attr( $video['media'] ) . '"',
				$mine['share'] > 0 && ! $mine['done'] ? ' style="--cueflag-watched:' . esc_attr( number_format( $mine['share'], 3, '.', '' ) ) . '"' : '',
				$i + 1,
				esc_html( $name ),
				null === ( $video['length'] ?? null ) ? '' : esc_html( Time::format( intdiv( $video['length'], 10 ) ) ),
				$mine['done'] ? '' : ' hidden',
				esc_html__( 'Watched', 'cueflag' )
			) );
		}
		/* translators: 1: the place of the video that is shown, 2: how many the playlist has */
		$count = __( '%1$s of %2$s', 'cueflag' );
		return Html::inert( sprintf(
			'<cueflag-playlist class="cueflag-playlist" role="group" aria-label="%s" data-count="%s"%s%s>',
			esc_attr( '' !== $title ? $title : __( 'Playlist', 'cueflag' ) ),
			esc_attr( $count ),
			'' !== trim( $options['next'] ) && false === Settings::override_bool( $options['next'] ) ? '' : ' data-next',
			Render::accent_style( Settings::get()['accent_color'] )
		) )
			. '<div class="cueflag-playlist-players">' . $panels . '</div>'
			. Html::inert( sprintf(
				'<div class="cueflag-playlist-side"><p class="cueflag-playlist-head"><span class="cueflag-playlist-title">%s</span> <span class="cueflag-playlist-count">%s</span></p><ol class="cueflag-playlist-list">',
				esc_html( '' !== $title ? $title : __( 'Playlist', 'cueflag' ) ),
				esc_html( sprintf( $count, 1, count( $items ) ) )
			) )
			. $rows . '</ol><p class="cueflag-playlist-status" role="status"></p></div></cueflag-playlist>';
	}

	/**
	 * What this member has watched of these videos. A visitor's is in their browser, which adds its own,
	 * and so is a member's whose watch history is off.
	 *
	 * @param list<string> $media
	 * @return array<string, array{done: bool, share: float}>
	 */
	private static function seen( array $media ): array {
		$viewer = get_current_user_id();
		if ( ! $media || ! History::on( $viewer ) || ! Schema::ready() ) {
			return array();
		}
		try {
			$rows = Store::get_many( $viewer, $media );
		} catch ( \RuntimeException ) { // logged by the store: a list without its marks
			return array();
		}
		return array_map(
			static fn( array $row ): array => array(
				'done'  => null !== $row['completed_at'],
				'share' => $row['duration_ds'] > 0 ? min( 1.0, $row['watched_ds'] / $row['duration_ds'] ) : 0.0,
			),
			$rows
		);
	}
}
