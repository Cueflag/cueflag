<?php
namespace Cueflag;

use Cueflag\Integrations\FluentCommunity;
use Cueflag\Progress\History;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress's privacy tools, beside Progress\Store's exporter and eraser for the progress table:
 * the text suggested for the site's privacy policy, and what Cueflag keeps in user meta
 * (FluentCommunity lesson records, and the person's own watch history choice).
 */
final class Privacy {
	/** Lesson records, by user meta prefix, whether or not FluentCommunity is active now. */
	private const RECORDS = array( FluentCommunity::META, FluentCommunity::MANUAL );

	/** admin_init: Settings → Privacy → Policy Guide. It says what this site's settings do, so WordPress tells the administrator when that changes. */
	public static function policy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Cueflag', wp_kses_post( self::text() ) );
	}

	public static function text(): string {
		$s    = Settings::get();
		$keep = (int) $s['progress_keep'];
		$html = '<p class="privacy-policy-tutorial">' . esc_html__( 'This follows your Cueflag settings now. If your members can’t open their WordPress profile, name the page where you put the Cueflag Watch History block instead. Leave out the video services your site doesn’t use, and check what each service says about its own use of data.', 'cueflag' ) . '</p>';

		$browser = __( 'When you watch a video on this site, your browser may remember where you stopped, which parts you watched, and the playback speed, captions, and transcript choices you made. This stays in your browser until you clear it.', 'cueflag' );
		$html   .= '<h3>' . esc_html__( 'Videos', 'cueflag' ) . '</h3><p>' . esc_html( $browser ) . '</p>';

		$member = $s['history']
			? __( 'If you are signed in, we also save on our server which videos you watch, how much of each, where you left off, and when you finished, so that you can carry on from another device and so that we can see how our videos are used. You can turn this off under “Watch history” on your WordPress profile, or ask us to.', 'cueflag' )
			: __( 'If you are signed in, we save which videos you watch on our server only if “Watch history” is turned on in your WordPress profile.', 'cueflag' );
		$member .= ' ' . ( $keep > 0
			/* translators: %s: a number of months */
			? sprintf( __( 'It is deleted when you haven’t watched the video for %s months, or with your account.', 'cueflag' ), number_format_i18n( $keep ) )
			: __( 'We keep it until your account is deleted, or until you ask us to erase it.', 'cueflag' ) );
		$html .= '<p>' . esc_html( $member ) . '</p>';
		if ( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
			$html .= '<p>' . esc_html__( 'When you finish the video of a course lesson, we save that with your account, so that the lesson can be completed.', 'cueflag' ) . '</p>';
		}

		$html .= '<p>' . esc_html__( 'Our videos are delivered by video services: Mux, Bunny, YouTube, or Vimeo. To send you a video, its picture, or its captions, the service receives your IP address and details of your browser, as any website does.', 'cueflag' );
		if ( $s['embed_thumbnails'] ) {
			$html .= ' ' . esc_html__( 'The picture of a YouTube or Vimeo video may be loaded from that service before you play it.', 'cueflag' );
		}
		$html .= ' ' . esc_html__( 'Once you play a YouTube or Vimeo video, that service’s own player runs, and may set cookies and collect data under its own privacy policy.', 'cueflag' ) . '</p>';

		if ( $s['mux_data'] ) {
			$text = __( 'For videos delivered by Mux, we use Mux Data to measure playback. Mux receives the page’s address, your IP address, your browser, device, and connection, what the player does (play, pause, waiting, errors), and a random ID for the visit.', 'cueflag' )
				. ' ' . __( 'If you are signed in, it also receives a code that stands for your account, but not your name or email address. It doesn’t if you chose Off yourself under “Watch history”.', 'cueflag' );
			if ( $s['mux_data_cookies'] ) {
				$text .= ' ' . __( 'Mux also sets a cookie, to recognize a returning viewer.', 'cueflag' );
			}
			if ( $s['mux_data_consent'] ) {
				$text .= ' ' . __( 'This starts only after you agree to it.', 'cueflag' );
			}
			$html .= '<p>' . esc_html( $text ) . '</p>';
		}
		return $html;
	}

	/** wp_privacy_personal_data_exporters */
	public static function exporters( mixed $exporters ): mixed {
		if ( is_array( $exporters ) ) {
			$exporters['cueflag-lessons'] = array(
				'exporter_friendly_name' => __( 'Cueflag lessons and choices', 'cueflag' ),
				'callback'               => array( self::class, 'export' ),
			);
		}
		return $exporters;
	}

	/** wp_privacy_personal_data_erasers */
	public static function erasers( mixed $erasers ): mixed {
		if ( is_array( $erasers ) ) {
			$erasers['cueflag-lessons'] = array(
				'eraser_friendly_name' => __( 'Cueflag lessons', 'cueflag' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}
		return $erasers;
	}

	/** @return array{data: list<array>, done: bool} */
	public static function export( mixed $email, mixed $page = 1 ): array {
		$user = self::user( $email );
		$data = array();
		$own  = $user > 0 ? History::own( $user ) : '';
		if ( '' !== $own ) {
			$data[] = self::item( 'cueflag-choices', __( 'Video choices', 'cueflag' ), 'cueflag-history', array(
				__( 'Watch history', 'cueflag' ) => 'on' === $own ? __( 'On', 'cueflag' ) : __( 'Off', 'cueflag' ),
			) );
		}
		foreach ( self::records( $user ) as $key => $value ) {
			$ended  = str_starts_with( $key, FluentCommunity::META );
			$lesson = (int) substr( $key, strlen( $ended ? FluentCommunity::META : FluentCommunity::MANUAL ) );
			$title  = FluentCommunity::lesson_title( $lesson );
			$data[] = self::item( 'cueflag-lessons', __( 'Lesson videos', 'cueflag' ), $key, array(
				__( 'Lesson', 'cueflag' ) => '' !== $title ? $title : (string) $lesson,
			) + ( $ended
				? array( __( 'Video finished', 'cueflag' ) => self::video( $value ) )
				: array( __( 'Marked incomplete by the student', 'cueflag' ) => __( 'Yes', 'cueflag' ) )
			) );
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * The lesson records. A lesson already completed stays completed (FluentCommunity keeps that);
	 * one that isn't asks for its video again. The watch history choice stays: erasing an "off"
	 * would start saving the history of someone who asked for none.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( mixed $email, mixed $page = 1 ): array {
		$user    = self::user( $email );
		$removed = false;
		$failed  = false;
		foreach ( array_keys( self::records( $user ) ) as $key ) {
			if ( delete_user_meta( $user, $key ) ) {
				$removed = true;
			} else {
				$failed = true;
			}
		}
		$messages = $failed ? array( __( 'Some Cueflag lesson records couldn’t be erased. Try again later.', 'cueflag' ) ) : array();
		if ( $user > 0 && '' !== History::own( $user ) ) {
			$messages[] = __( 'This person’s own choice about their video watch history was kept, so that it is still followed.', 'cueflag' );
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $failed,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/** A video's title with its ID, or its key as saved: as Progress\Store's export names them too. */
	public static function video( string $media ): string {
		$title = Progress\Name::title( $media );
		return '' !== $title ? $title . ' (' . $media . ')' : $media;
	}

	/** @return array<string, string> this person's lesson records: meta key => value */
	private static function records( int $user ): array {
		$all = $user > 0 ? get_user_meta( $user ) : array();
		$own = array();
		foreach ( is_array( $all ) ? $all : array() as $key => $values ) {
			foreach ( self::RECORDS as $prefix ) {
				if ( str_starts_with( (string) $key, $prefix ) ) {
					$value               = is_array( $values ) ? reset( $values ) : $values;
					$own[ (string) $key ] = is_scalar( $value ) ? (string) $value : '';
				}
			}
		}
		return $own;
	}

	private static function user( mixed $email ): int {
		$user = is_string( $email ) && '' !== $email ? get_user_by( 'email', $email ) : false;
		return is_object( $user ) ? (int) $user->ID : 0;
	}

	/** @param array<string, string> $fields name => value */
	private static function item( string $group, string $label, string $id, array $fields ): array {
		$data = array();
		foreach ( $fields as $name => $value ) {
			$data[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		return array(
			'group_id'    => $group,
			'group_label' => $label,
			'item_id'     => $id,
			'data'        => $data,
		);
	}
}
