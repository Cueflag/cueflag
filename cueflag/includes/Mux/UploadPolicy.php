<?php
namespace Cueflag\Mux;

use Cueflag\Integrations\FluentCommunity;

defined( 'ABSPATH' ) || exit;

/**
 * Who may upload a video to Mux from the block editor (upload plan Task 2; the owner's answers Q1
 * and Q2).
 *
 * In a post: `upload_files`, `edit_post` on that post, and a literal true from
 * `cueflag_can_upload_mux_video` (by default `edit_others_posts`, as for captions). In a
 * FluentCommunity lesson: `upload_files`, FluentCommunity::can_manage_lesson() (FC's own rule for
 * managing the lesson's course), and the same filter. With FluentCommunity inactive, a lesson is
 * refused. The routes run can_upload(); may_upload_at_all() only tells the editor whether to show
 * the button.
 */
final class UploadPolicy {
	/**
	 * Whether the current user may upload a video to Mux where $where says: `['post' => ID]` or
	 * `['lesson' => ID]`, a positive integer, never both. Anything else is refused.
	 *
	 * @param array<string, mixed> $where
	 */
	public static function can_upload( array $where ): bool {
		if ( 1 !== count( $where ) ) {
			return false;
		}
		$post   = $where['post'] ?? null;
		$lesson = $where['lesson'] ?? null;
		if ( is_int( $post ) ) {
			return $post > 0 && current_user_can( 'upload_files' ) && current_user_can( 'edit_post', $post ) && self::allowed( $post, 0 );
		}
		if ( is_int( $lesson ) ) {
			return $lesson > 0 && current_user_can( 'upload_files' ) && FluentCommunity::can_manage_lesson( $lesson ) && self::allowed( 0, $lesson );
		}
		return false;
	}

	/**
	 * Whether the current user could upload at all (`upload_files` and the filter), with no post or
	 * lesson. It only tells the editor whether to show the button: the routes run can_upload().
	 */
	public static function may_upload_at_all(): bool {
		return current_user_can( 'upload_files' ) && self::allowed( 0, 0 );
	}

	private static function allowed( int $post_id, int $lesson_id ): bool {
		/**
		 * Whether this user may upload videos to Mux from the block editor. Only a literal true
		 * allows it, and never for someone who can't upload files, or who can't edit the post (or,
		 * in FluentCommunity's lesson editor, manage the lesson's course). Every upload costs Mux
		 * storage and encoding, so the default is editors and administrators. The check isn't
		 * bound to a video: there's none yet.
		 *
		 * @param bool $allowed   whether they can edit others' posts
		 * @param int  $user_id   the current user
		 * @param int  $post_id   the post being edited; 0 in a lesson, or when the editor only asks whether to show the button
		 * @param int  $lesson_id the FluentCommunity lesson being edited; 0 in a post, or when the editor only asks
		 */
		return true === apply_filters( 'cueflag_can_upload_mux_video', current_user_can( 'edit_others_posts' ), get_current_user_id(), $post_id, $lesson_id );
	}
}
