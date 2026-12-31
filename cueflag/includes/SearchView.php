<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * The skin's {{search}} slot: a Search button and its panel, which <cueflag-search> runs. The
 * panel asks /cueflag/v1/cues/{ref} for the cues to search, with the player's reference: never a
 * URL or a media ID. One line, so wpautop leaves it alone.
 */
final class SearchView {
	/** Characters a query needs before it searches, and the most markers drawn (decision 42). */
	public const MIN   = 2;
	public const LIMIT = 500;

	/**
	 * @param string $uid the player's internal uid: the panel's ids are "{uid}_search…"
	 * @param string $ref the player's reference (Access::mint())
	 */
	public static function render( string $uid, string $ref ): string {
		$label  = __( 'Search this video', 'cueflag' );
		$toggle = $uid . '_search-toggle';
		$panel  = $uid . '_search';
		$input  = $uid . '_search-input';
		$config = array(
			'endpoint' => wp_make_link_relative( rest_url( 'cueflag/v1/cues/' ) ),
			'ref'      => $ref,
		);
		if ( is_user_logged_in() ) {
			// Only for members: a visitor's request carrying a stale nonce is refused by WordPress.
			$config['nonce'] = wp_create_nonce( 'wp_rest' );
		}
		$config += array(
			'min'   => self::MIN,
			'limit' => self::LIMIT,
			// Plurals as singular and plural templates (decision 46): the client picks one.
			'i18n'  => array(
				'loading'     => __( 'Loading search…', 'cueflag' ),
				'none'        => __( 'No matches', 'cueflag' ),
				/* translators: %d: 1 */
				'one'         => __( '%d match', 'cueflag' ),
				/* translators: %d: a number of matches, more than one */
				'many'        => __( '%d matches', 'cueflag' ),
				/* translators: %d: the most matches shown */
				'more'        => __( 'More than %d matches', 'cueflag' ),
				/* translators: 1: this match's number, 2: the number of matches */
				'position'    => __( 'Match %1$d of %2$d', 'cueflag' ),
				'unavailable' => __( 'Search isn’t available for this video.', 'cueflag' ),
				'login'       => __( 'Log in again to search this video.', 'cueflag' ),
				'denied'      => __( 'You don’t have access to search this video.', 'cueflag' ),
				'reload'      => __( 'This page is out of date. Reload it to search this video.', 'cueflag' ),
			),
		);

		$head = sprintf(
			'<cueflag-search class="cueflag-search">'
			. '<button type="button" class="media-button cueflag-search-toggle" id="%1$s" aria-label="%2$s" aria-expanded="false" aria-controls="%3$s">%4$s</button>'
			. '<media-tooltip trigger="%1$s" side="bottom" class="media-popup media-popup-safe-area media-popup-transition media-popup-surface media-tooltip">%5$s</media-tooltip>'
			. '<div class="cueflag-search-panel" id="%3$s" role="group" aria-label="%2$s" hidden>'
			. '<label class="cueflag-visually-hidden" for="%6$s">%7$s</label>'
			. '<input type="search" id="%6$s" class="cueflag-search-input" placeholder="%8$s" autocomplete="off" spellcheck="false" enterkeyhint="search">'
			. '<span class="cueflag-search-count" aria-hidden="true"></span>'
			. '<button type="button" class="media-button cueflag-search-prev" aria-label="%9$s" disabled>%10$s</button>'
			. '<button type="button" class="media-button cueflag-search-next" aria-label="%11$s" disabled>%12$s</button>'
			. '<button type="button" class="media-button cueflag-search-close" aria-label="%13$s">%14$s</button>'
			. '</div>'
			// Outside the panel, which is display: none while closed: a live region must never be.
			. '<span class="cueflag-search-status cueflag-visually-hidden" role="status"></span>'
			. '<script type="application/json" class="cueflag-search-config">',
			esc_attr( $toggle ),
			esc_attr( $label ),
			esc_attr( $panel ),
			self::icon( 'M9.5 3a6.5 6.5 0 0 1 5.17 10.44l5.45 5.44-1.42 1.42-5.44-5.45A6.5 6.5 0 1 1 9.5 3zm0 2a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9z' ),
			esc_html__( 'Search', 'cueflag' ),
			esc_attr( $input ),
			esc_html( $label ),
			esc_attr__( 'Search', 'cueflag' ),
			esc_attr__( 'Previous match', 'cueflag' ),
			self::icon( 'M15.41 7.41 14 6l-6 6 6 6 1.41-1.41L10.83 12z' ),
			esc_attr__( 'Next match', 'cueflag' ),
			self::icon( 'M8.59 16.59 10 18l6-6-6-6-1.41 1.41L13.17 12z' ),
			esc_attr__( 'Close search', 'cueflag' ),
			self::icon( 'M19 6.41 17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z' )
		);
		// The markup inert, the JSON raw (its own escaping): never one through the other.
		return Html::inert( $head ) . Html::json( $config ) . '</script></cueflag-search>';
	}

	/** A 24px icon, as the chapter menu's: hidden from assistive technology (the button is named). */
	private static function icon( string $path ): string {
		return '<svg class="media-button-icon" width="24" height="24" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="' . esc_attr( $path ) . '"/></svg>';
	}
}
