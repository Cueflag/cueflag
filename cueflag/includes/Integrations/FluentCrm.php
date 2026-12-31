<?php
namespace Cueflag\Integrations;

use Cueflag\Progress\History;
use Cueflag\Progress\Name;
use Cueflag\Progress\Schema;
use Cueflag\Progress\Store;
use Cueflag\Settings;
use Cueflag\Time;

defined( 'ABSPATH' ) || exit;

/**
 * FluentCRM: a "Videos" tab on a contact's profile, with what they watched while signed in. It only
 * reads. FluentCRM decides who sees it (its "read contacts" permission, checked by the route that asks
 * for the tab), and cleans the HTML again before showing it.
 */
final class FluentCrm {
	public const KEY = 'cueflag_videos';

	/** The most recently watched videos listed: a tab has no pages. */
	private const VIDEOS = 100;

	/** init: FluentCRM's API is there by then, and so are translations. */
	public static function boot(): void {
		if ( ! defined( 'FLUENTCRM' ) || ! function_exists( 'FluentCrmApi' ) ) {
			return;
		}
		try {
			FluentCrmApi( 'extender' )->addProfileSection( self::KEY, __( 'Videos', 'cueflag' ), array( self::class, 'section' ) );
		} catch ( \Throwable ) {
			return; // a FluentCRM without this API: no tab
		}
	}

	/**
	 * The tab: FluentCRM's array with a heading and HTML.
	 *
	 * @param mixed $content
	 * @param mixed $contact FluentCRM's Subscriber
	 */
	public static function section( $content, $contact = null ): array {
		$content = is_array( $content ) ? $content : array();
		try {
			// FluentCRM's own rule for whose account this is: the linked one, or one with the same email (by default, only once it is confirmed).
			$user = is_object( $contact ) ? (int) $contact->getWpUserId() : 0;
			$html = self::html( $user );
		} catch ( \Throwable ) {
			$html = self::text( __( 'This contact’s videos can’t be shown right now.', 'cueflag' ) );
		}
		return array( 'heading' => __( 'Videos', 'cueflag' ), 'content_html' => $html ) + $content;
	}

	private static function html( int $user ): string {
		if ( $user <= 0 ) {
			return self::text( __( 'This contact has no user account on this site. Cueflag saves what people watch only while they are signed in.', 'cueflag' ) );
		}
		$seen = Schema::ready() ? Store::of_user( $user, self::VIDEOS ) : null;
		if ( null === $seen ) {
			return self::text( __( 'The progress table can’t be read.', 'cueflag' ) );
		}
		$off = History::on( $user ) ? '' : self::text( __( 'Watch history is off for this person, so nothing new is saved. It can be changed on their WordPress profile.', 'cueflag' ) );
		if ( array() === $seen['rows'] ) {
			return '' !== $off ? $off : self::text( __( 'Nothing yet. A video is listed once this person has watched some of it while signed in, where resuming is on or a lesson counts seconds watched.', 'cueflag' ) );
		}
		$html = $off . self::text( sprintf(
			/* translators: 1: number of videos, 2: number of them finished */
			__( 'Videos: %1$s. Finished: %2$s.', 'cueflag' ),
			number_format_i18n( $seen['videos'] ),
			number_format_i18n( $seen['finished'] )
		) );
		$html .= '<table class="fc_horizontal_table"><thead><tr>';
		foreach ( array( __( 'Video', 'cueflag' ), __( 'Watched', 'cueflag' ), __( 'Left off at', 'cueflag' ), __( 'Finished', 'cueflag' ), __( 'Last watched', 'cueflag' ) ) as $name ) {
			$html .= '<th scope="col">' . esc_html( $name ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( $seen['rows'] as $row ) {
			$html .= '<tr><td>' . Name::html( $row['media'], false ) . '</td>';
			$html .= '<td>' . esc_html( self::watched( $row['watched_ds'], $row['duration_ds'] ) ) . '</td>';
			$html .= '<td>' . esc_html( $row['position_ds'] >= 10 ? self::time( $row['position_ds'] ) : '–' ) . '</td>';
			$html .= '<td>' . esc_html( self::date( $row['completed_at'] ) ) . '</td>';
			$html .= '<td>' . esc_html( self::date( $row['written_at'] ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';
		if ( $seen['videos'] > count( $seen['rows'] ) ) {
			/* translators: %s: a number of videos */
			$html .= self::text( sprintf( __( 'The %s most recently watched are listed.', 'cueflag' ), number_format_i18n( count( $seen['rows'] ) ) ) );
		}
		$notes = __( 'Watched counts each part of a video once, however often it was played. Finished is the day they had watched at least 95% of it. Watching while signed out isn’t counted.', 'cueflag' );
		$keep  = (int) Settings::get()['progress_keep'];
		if ( $keep > 0 ) {
			/* translators: %s: a number of months */
			$notes .= ' ' . sprintf( __( 'Progress is deleted after %s months without watching (Settings → Cueflag → Progress).', 'cueflag' ), number_format_i18n( $keep ) );
		}
		return $html . self::text( $notes );
	}

	/** "38% of 12:30", "Under 1% of 12:30"; the time alone when the length isn't known. */
	private static function watched( int $watched, int $duration ): string {
		if ( $duration <= 0 ) {
			return self::time( $watched );
		}
		$percent = (int) floor( 100 * min( 1, $watched / $duration ) );
		if ( 0 === $percent && $watched > 0 ) {
			/* translators: %s: the video's length, such as 12:30 */
			return sprintf( __( 'Under 1%% of %s', 'cueflag' ), self::time( $duration ) );
		}
		/* translators: 1: a percentage as a whole number, 2: the video's length, such as 12:30 */
		return sprintf( __( '%1$s%% of %2$s', 'cueflag' ), number_format_i18n( $percent ), self::time( $duration ) );
	}

	private static function time( int $ds ): string {
		return Time::format( intdiv( $ds, 10 ) );
	}

	private static function date( ?int $unix ): string {
		return null === $unix ? '–' : (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $unix );
	}

	/** A paragraph, in line with the tab's own heading. */
	private static function text( string $text ): string {
		return '<p style="padding:0 20px">' . esc_html( $text ) . '</p>';
	}
}
