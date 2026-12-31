<?php
namespace Cueflag\Progress;

use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a member's watch history is kept on the server (owner, 2026-12-24): the site's setting,
 * or what is chosen for that person: on their WordPress profile, by them or by whoever may edit
 * them, or by them on a page of the site (Choice). Off: no row is written or read for them. Their videos still resume in the browser they
 * watched in, under a key of its own (Render::progress_local()), so nothing watched while it was
 * off is sent once it is on again; a page that was open already forgets its copy when the server
 * refuses its next report. Mux Data gets no viewer ID for someone who chose "off". Rows saved before stay until they are erased.
 */
final class History {
	/** User meta: 'on' or 'off'; none follows the site. On multisite the choice follows the person. */
	public const META = 'cueflag_history';

	public static function on( int $user ): bool {
		if ( $user <= 0 ) {
			return false;
		}
		$own = self::own( $user );
		return '' === $own ? (bool) Settings::get()['history'] : 'on' === $own;
	}

	/** What is chosen for this person: on, off, or '' for the site's setting. */
	public static function own( int $user ): string {
		$value = get_user_meta( $user, self::META, true );
		return in_array( $value, array( 'on', 'off' ), true ) ? $value : '';
	}

	/** show_user_profile and edit_user_profile: the choice, on a person's own profile and on the page where others edit them. */
	public static function field( mixed $user ): void {
		$id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : 0;
		if ( $id <= 0 || ! current_user_can( 'edit_user', $id ) ) {
			return;
		}
		$own     = self::own( $id );
		$choices = array(
			''    => Settings::get()['history'] ? __( 'Site default (on)', 'cueflag' ) : __( 'Site default (off)', 'cueflag' ),
			'on'  => __( 'On', 'cueflag' ),
			'off' => __( 'Off', 'cueflag' ),
		);
		echo '<h2>' . esc_html__( 'Videos', 'cueflag' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row"><label for="cueflag-history">' . esc_html__( 'Watch history', 'cueflag' ) . '</label></th><td><select id="cueflag-history" name="' . esc_attr( self::META ) . '" aria-describedby="cueflag-history-help">';
		foreach ( $choices as $value => $name ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $own, $value, false ), esc_html( $name ) );
		}
		$help = get_current_user_id() === $id
			? __( 'On: this site saves which videos you watch while signed in, how much of each, and where you left off, so you can carry on from any device. Off: nothing new is saved, and what you watch from then on resumes only in the browser you watch it in. What was saved before stays until the site’s administrator erases it.', 'cueflag' )
			: __( 'On: this site saves which videos this person watches while signed in, how much of each, and where they left off. Off: nothing new is saved, and what they watch from then on resumes only in the browser they watch it in. What was saved before stays until you erase it (Tools → Erase Personal Data).', 'cueflag' );
		if ( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
			$help .= ' ' . __( 'With it off, a lesson that counts the time watched asks for its video to be played to the end instead. The lessons’ own completions are still saved.', 'cueflag' );
			if ( get_current_user_id() !== $id ) {
				$help .= ' ' . __( 'Skipping to the end counts.', 'cueflag' );
			}
		}
		echo '</select><p class="description" id="cueflag-history-help">' . esc_html( $help ) . '</p></td></tr></table>';
	}

	/** personal_options_update and edit_user_profile_update: WordPress has checked the form's nonce by then. */
	public static function save( mixed $user_id ): void {
		$id    = is_scalar( $user_id ) ? (int) $user_id : 0;
		$value = $_POST[ self::META ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- user-edit.php checks update-user_<ID> before these actions; only two fixed words are ever stored
		if ( $id <= 0 || ! is_string( $value ) || ! current_user_can( 'edit_user', $id ) ) {
			return; // not on the form: leave the choice alone
		}
		if ( in_array( $value, array( 'on', 'off' ), true ) ) {
			update_user_meta( $id, self::META, $value );
		} elseif ( '' === $value ) {
			delete_user_meta( $id, self::META );
		}
	}
}
