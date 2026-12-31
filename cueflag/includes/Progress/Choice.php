<?php
namespace Cueflag\Progress;

use Cueflag\Access;
use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A member's own watch history choice on a page of the site, for members who never see their
 * WordPress profile: the cueflag/history block and [cueflag_history]. One button, in a plain form
 * that posts to the page it is on: no script, and nothing under wp-admin, which sites close to
 * members. It only ever changes the choice of the person signed in.
 */
final class Choice {
	public const TAG = 'cueflag_history';

	/** The button's name (its value is on or off), and the nonce's. */
	public const FIELD = 'cueflag_history_choice';
	public const NONCE = 'cueflag_history_nonce';

	/** Where the page returns to once the form is sent. */
	private const ANCHOR = 'cueflag-history';

	private static bool $anchored = false;
	private static bool $refused  = false;
	private static bool $out      = false;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$anchored = false;
		self::$refused  = false;
		self::$out      = false;
	}

	/** [cueflag_history] */
	public static function shortcode(): string {
		return self::html( '' );
	}

	/** @param string $wrapper the block's own attributes, escaped, or '' */
	public static function html( string $wrapper ): string {
		$user = get_current_user_id();
		if ( $user <= 0 && self::$out ) { // signed in when the page was opened: silence would look like "saved"
			return '<div' . self::wrapper( $wrapper ) . '><p role="alert"' . self::anchor() . '>' . esc_html__( 'That wasn’t saved, because you are no longer signed in. Please sign in and try again.', 'cueflag' ) . '</p></div>';
		}
		if ( $user <= 0 || is_feed() ) {
			return ''; // a visitor's progress is only ever in their browser
		}
		Access::no_page_cache(); // their choice, and their nonce
		$on   = History::on( $user );
		$help = $on
			? __( 'This site saves which videos you watch, how much of each, and where you left off, so you can carry on from any device. If you turn it off, nothing new is saved, and what you watch from then on resumes only in the browser you watch it in. What was saved before stays until you ask us to erase it.', 'cueflag' )
			: __( 'Nothing new is saved about the videos you watch, and they resume only in the browser you watch them in. If you turn it on, this site saves which videos you watch, how much of each, and where you left off, so you can carry on from any device.', 'cueflag' );
		if ( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
			$help .= ' ' . __( 'The lessons you finish are saved either way.', 'cueflag' );
		}
		// The page returns to the form: the redirect keeps the action's fragment, and so does a page that
		// says what went wrong. Not in FluentCommunity, which fetches the content over REST: it isn't
		// there yet when the page opens, and a portal may keep its route in the fragment.
		$action = function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ? '' : '#' . self::ANCHOR;
		return '<div' . self::wrapper( $wrapper ) . '><form method="post" action="' . $action . '"' . self::anchor() . '>'
			. ( self::$refused ? '<p role="alert">' . esc_html__( 'That wasn’t saved, because this page had been open for too long. Please try again.', 'cueflag' ) . '</p>' : '' )
			. '<p><strong>' . esc_html( $on ? __( 'Your watch history is on.', 'cueflag' ) : __( 'Your watch history is off.', 'cueflag' ) ) . '</strong></p>'
			. '<p>' . esc_html( $help ) . '</p>'
			. '<input type="hidden" name="' . esc_attr( self::NONCE ) . '" value="' . esc_attr( wp_create_nonce( self::FIELD ) ) . '">'
			. '<button type="submit" class="wp-element-button button" name="' . esc_attr( self::FIELD ) . '" value="' . ( $on ? 'off' : 'on' ) . '">'
			. esc_html( $on ? __( 'Turn watch history off', 'cueflag' ) : __( 'Turn watch history on', 'cueflag' ) )
			. '</button></form></div>';
	}

	/** The id the browser returns to: one a page. */
	private static function anchor(): string {
		$id             = self::$anchored ? '' : ' id="' . self::ANCHOR . '"';
		self::$anchored = true;
		return $id;
	}

	private static function wrapper( string $attributes ): string {
		return '' === $attributes ? ' class="cueflag-history"' : ' ' . $attributes;
	}

	/** wp_loaded: the form was sent, to whichever page it is on. Saved, the browser goes back to that page, so a reload sends nothing again. */
	public static function handle(): void {
		$value = $_POST[ self::FIELD ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked below; only two fixed words are ever stored
		$user  = get_current_user_id();
		if ( ! in_array( $value, array( 'on', 'off' ), true ) ) {
			return;
		}
		if ( $user <= 0 ) {
			self::$out = true; // the page says so
			return;
		}
		$nonce = $_POST[ self::NONCE ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- wp_verify_nonce() compares it
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::FIELD ) ) {
			self::$refused = true; // the page says so
			return;
		}
		self::choose( $user, $value );
		$here = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitize_url()
		self::leave( '/' . ltrim( $here, '/\\' ) );
	}

	/**
	 * Off is always kept as their own choice, whatever the site's setting becomes. On is kept only
	 * where the site has it off: elsewhere they follow the site again, so that turning history off
	 * for everyone includes them.
	 */
	private static function choose( int $user, string $value ): void {
		if ( 'on' === $value && Settings::get()['history'] ) {
			delete_user_meta( $user, History::META );
			return;
		}
		update_user_meta( $user, History::META, $value );
	}

	private static function leave( string $to ): void {
		nocache_headers();
		if ( wp_safe_redirect( $to, 303, 'Cueflag' ) ) {
			exit;
		}
	}
}
