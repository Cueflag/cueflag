<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * GET /cueflag/v1/transcript-chapters/{id}: the chapters of a transcript file in the media library,
 * as lines for the block's Chapters box. The block editor asks when an author picks a cue points
 * .json while the box is empty, and fills the box with the answer.
 *
 * Registered by Rest::register() on its namespace, so Rest's handling applies to every answer:
 * no-store and noindex, DONOTCACHEPAGE, JSONP refused, foreign CORS dropped, no batching.
 *
 * - Who: anyone who can `edit_posts`, for an attachment they can `read_post` (Sources' owner
 *   check, with the current user as the owner). A visitor gets 401 cueflag_login, anyone else
 *   without the capability 403 cueflag_forbidden.
 * - The file is read as the player reads it (Sources::document(), the same cache), and the lines
 *   come from Chapters::editable_lines(), so the box holds what the player would show from the file.
 * - Answers { chapters: "0:00 Introduction\n…", count }. A file that reads but has no chapters
 *   (a .vtt, a .json without them) answers '' and 0. Every failure (no such attachment, not a
 *   transcript type, private, trashed, unreadable, too large) is the same 404 cueflag_no_file:
 *   the editor shows nothing for it.
 * - The ID comes from the path only: for a GET, WordPress lets the query string override it.
 */
final class TranscriptChapters {
	public const ROUTE = '/transcript-chapters/(?P<id>[1-9][0-9]{0,17})';

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		register_rest_route(
			Rest::NS,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'answer' ),
				'permission_callback' => array( self::class, 'permit' ),
			)
		);
	}

	public static function permit( \WP_REST_Request $request ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to read this file.', 'cueflag' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'cueflag_forbidden', __( 'You can’t read this file.', 'cueflag' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function answer( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_url_params()['id'] ?? '';
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) ) {
			return Rest::respond( new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) ) );
		}
		$result = Sources::document( 'a:' . $id, '', '', get_current_user_id() );
		if ( 'ok' !== $result['status'] ) {
			return Rest::respond( new \WP_Error( 'cueflag_no_file', __( 'This file can’t be read.', 'cueflag' ), array( 'status' => 404 ) ) );
		}
		$lines = Chapters::editable_lines( $result['doc']->chapters );
		return Rest::respond(
			array(
				'chapters' => $lines,
				'count'    => '' === $lines ? 0 : substr_count( $lines, "\n" ) + 1,
			)
		);
	}
}
