<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * The transcript's markup (decision 39). body() is the one renderer for paragraphs: an eager
 * transcript prints it, and the REST route returns it as `html`, which the client inserts through
 * a <template>. Everything an author or a caption file wrote is text: Html::text() (double
 * encoding), then Html::inert() over the whole, so no later do_shortcode() pass can run it.
 */
final class TranscriptView {
	public const HEADINGS = array( 'h2', 'h3', 'h4' );

	/**
	 * Chapter headings where the chapter changes, a speaker line where the speaker changes (a new
	 * chapter repeats it), then each paragraph with its time stamp and timed pieces. One line: no
	 * newline for wpautop to turn into <p> or <br>.
	 *
	 * @param string $heading h2, h3 or h4 (any case); anything else is h3
	 */
	public static function body( Transcript $doc, string $heading = 'h3' ): string {
		$h       = self::heading( $heading );
		$html    = '';
		$chapter = null;
		$speaker = null;
		foreach ( $doc->paragraphs as $p ) {
			if ( '' !== $p['chapter'] && $p['chapter'] !== $chapter ) {
				$chapter = $p['chapter'];
				$speaker = null;
				$html   .= '<' . $h . ' class="cueflag-transcript-chapter">' . Html::text( $chapter ) . '</' . $h . '>';
			}
			if ( '' !== $p['speaker'] && $p['speaker'] !== $speaker ) {
				$speaker = $p['speaker'];
				$html   .= '<p class="cueflag-transcript-speaker">' . Html::text( $speaker ) . '</p>';
			}
			$seek  = (float) ( $p['segments'][0]['t'] ?? $p['time'] );
			$stamp = Time::format( $seek );
			$html .= sprintf(
				'<p class="cueflag-transcript-para" data-t="%1$s"><button type="button" class="cueflag-transcript-stamp" data-t="%2$s" tabindex="-1" aria-label="%3$s">%4$s</button> ',
				self::t( (float) $p['time'] ),
				self::t( $seek ),
				Html::text( self::play_from( $stamp ) ),
				Html::text( $stamp )
			);
			foreach ( $doc->pieces( $p ) as $piece ) {
				$html .= null === $piece['time']
					? Html::text( $piece['text'] )
					: '<span class="cueflag-seg" data-t="' . self::t( (float) $piece['time'] ) . '">' . Html::text( $piece['text'] ) . '</span>';
			}
			$html .= '</p>';
		}
		return Html::inert( str_replace( array( "\r\n", "\r", "\n" ), ' ', $html ) );
	}

	/**
	 * The <cueflag-transcript> element around a body (eager) or an empty one the client fills.
	 *
	 * @param array{id: string, load: string, for: string, source: string, expanded: bool, accent: string, body: string, config: array} $o
	 *   - `id`, `for`: already reduced to [a-z0-9-] (Render's ids); `for` '' = pair by proximity.
	 *   - `load`: open | visible | eager. `expanded`: whether it starts open.
	 *   - `source`: json | vtt | captions, or pending until the client has loaded it.
	 *   - `accent`: a sanitized #hex, or ''.
	 *   - `body`: body()'s inert HTML, or ''.
	 *   - `config`: the client's JSON config (endpoint, ref, nonce, heading, i18n).
	 */
	public static function shell( array $o ): string {
		$id     = (string) $o['id'];
		$body   = $id . '-body';
		$open   = ! empty( $o['expanded'] );
		$hidden = $open ? '' : ( 'eager' === $o['load'] ? ' hidden="until-found"' : ' hidden' ); // eager: find-in-page still reaches it (A5)
		$style  = '';
		if ( '' !== (string) $o['accent'] ) {
			$style = sprintf( ' style="--cueflag-accent:%s;--cueflag-accent-text:%s"', esc_attr( $o['accent'] ), esc_attr( Color::text_for( $o['accent'] ) ) );
		}
		$head = sprintf(
			'<cueflag-transcript class="cueflag-transcript" id="%1$s" load="%2$s"%3$s data-cueflag-source="%4$s"%5$s>'
			. '<div class="cueflag-transcript-bar">'
			. '<button type="button" class="cueflag-transcript-toggle" aria-expanded="%6$s" aria-controls="%7$s">'
			. '<span class="cueflag-transcript-title">%8$s</span>'
			. '<svg class="cueflag-transcript-chevron" aria-hidden="true" width="16" height="16" viewBox="0 0 16 16"><path fill="currentColor" d="M4 6l4 4 4-4z"/></svg>'
			. '</button>'
			. '<div class="cueflag-transcript-choices"><label class="cueflag-transcript-follow" hidden><input type="checkbox" checked> %9$s</label>'
			. '<label class="cueflag-transcript-follow cueflag-transcript-highlight" hidden><input type="checkbox" checked> %12$s</label></div>'
			. '</div>'
			. '<p class="cueflag-transcript-status" role="status"></p>'
			. '<div class="cueflag-transcript-body" id="%7$s"%10$s>%11$s</div>'
			. '<script type="application/json" class="cueflag-transcript-config">',
			esc_attr( $id ),
			esc_attr( (string) $o['load'] ),
			'' !== (string) $o['for'] ? ' for="' . esc_attr( (string) $o['for'] ) . '"' : '',
			esc_attr( (string) $o['source'] ),
			$style,
			$open ? 'true' : 'false',
			esc_attr( $body ),
			esc_html__( 'Transcript', 'cueflag' ),
			esc_html__( 'Auto-scroll', 'cueflag' ),
			$hidden,
			(string) $o['body'],
			esc_html__( 'Highlight words', 'cueflag' )
		);
		// The markup inert, the JSON raw (its own escaping): never one through the other.
		return Html::inert( $head ) . Html::json( (array) $o['config'] ) . '</script></cueflag-transcript>';
	}

	/** h2, h3 or h4; h3 for anything else. */
	public static function heading( mixed $heading ): string {
		$h = is_string( $heading ) ? strtolower( trim( $heading ) ) : '';
		return in_array( $h, self::HEADINGS, true ) ? $h : 'h3';
	}

	/** The stamp's accessible name, shared with [cueflag_time]. */
	public static function play_from( string $stamp ): string {
		/* translators: %s: a time such as 3:41 */
		return sprintf( __( 'Play from %s', 'cueflag' ), $stamp );
	}

	/** Seconds for a data-t: "0", "4.767". Digits and a dot only, so safe in an attribute as is. */
	public static function t( float $seconds ): string {
		return (string) ( 0 + round( $seconds, 3 ) );
	}
}
