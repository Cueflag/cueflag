<?php
namespace Cueflag\Integrations;

use Cueflag\Assets;
use Cueflag\Block;
use Cueflag\Html;
use Cueflag\Mux\Client;
use Cueflag\Progress\History;
use Cueflag\Progress\Policy;
use Cueflag\Progress\Schema;
use Cueflag\Progress\Store;
use Cueflag\Render;
use Cueflag\Resolver;
use Cueflag\Resource;
use Cueflag\Rest;
use Cueflag\Settings;
use FluentCommunity\App\Services\Helper;
use FluentCommunity\Modules\Course\Model\Course;
use FluentCommunity\Modules\Course\Model\CourseLesson;
use FluentCommunity\Modules\Course\Services\CourseHelper;
use FluentCommunity\Modules\Course\Services\LessonVideoGateService;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Cueflag does with FluentCommunity, in one place: FC's hooks are internal and may change
 * (design §11). Tested against FC 2.19.0. Mux\UploadPolicy asks can_manage_lesson() before an upload from the lesson editor, and the lesson editor's data comes from editor_lesson(). If a hook disappears, players still play in lessons and
 * the lesson editor may lose the block. Completion depends on which: without the response filters
 * or the portal footer nothing reports a video's end, so a lesson with a counting video stays
 * locked until the site turns fc_require_end off; without public_meta() or allowed(), the button or
 * the server stops enforcing it. A missing cueflag-fc.js build fails open (Assets::fc_built()).
 * Lesson binding: without lesson_access_info (or when a lesson body renders outside its window)
 * nothing is bound, so a lesson's unsigned players render unscoped (their references still the
 * viewer's own and short-lived, but no longer re-checked against the lesson), and its signed
 * players are refused (and so are players whose Mux ID the API hasn't looked up yet, which may
 * be signed): can_view() refuses an unscoped signed video rendered in the_content of a
 * REST request that has no post or is on FluentCommunity's REST namespace (degraded()), which is
 * how FC renders lesson bodies. Without CourseHelper::getLessonAccess() every lesson-bound request
 * is refused.
 */
final class FluentCommunity {
	/** User meta, plus the lesson ID: the media key that reached its end (Phase 3, playhead mode). */
	public const META = 'cueflag_fc_ended_';
	/**
	 * User meta, plus the lesson ID: 1 once the student un-completed the lesson (owner, plan Q5).
	 * They may complete it again by hand, never automatically.
	 */
	public const MANUAL = 'cueflag_fc_manual_';
	/**
	 * A media key the integration accepts: a Mux one, as Media::key() makes it, 128 characters of ID
	 * at most. The route's media argument and required() both use it; src/fc/lesson.ts mirrors it.
	 * It is the progress store's (one source), so a lesson's required video is always a key
	 * progress is kept for.
	 */
	public const MEDIA_KEY = Store::KEY;
	/** A positive ID, as digits (no sign, no leading zero, 18 digits at most: never past PHP_INT_MAX). */
	private const ID = '/^[1-9][0-9]{0,17}$/D';

	/** @var array<string, Requirement> requirement(), by md5 of the lesson body, for this request */
	private static array $required = array();
	/** Whether a failure to reset progress has been logged in this request. */
	private static bool $logged = false;
	/** @var array<string, ?array> progress rows read for done() and the marker, "user|key", for this request (never for /fc/ended) */
	private static array $rows = array();
	/** @var array<string, true> "user|course" whose seconds lessons' rows row() has read in one query, for this request */
	private static array $batched = array();
	/** @var array<int, string> lesson ID => its body, filled by public_meta() as FC formats each lesson */
	private static array $messages = array();
	/** @var array<int, bool> lesson ID => whether FC's own video gate is on for it, beside $messages */
	private static array $gated = array();
	/** @var array<string, bool> "user|lesson" => whether the lesson was completed when FC's route was asked to un-complete it (allowed()) */
	private static array $completing = array();
	/** A lesson scope this integration owns: fc_lesson:<lesson ID>, the ID as ID describes it. */
	private const SCOPE = '/^fc_lesson:([1-9][0-9]{0,17})$/D';
	/** The lesson whose body FC is about to render (lesson_access()), or 0: the render window. */
	private static int $window = 0;
	/** @var array<int, string> lesson ID => body, of the lessons FC let this viewer view and hasn't formatted yet (lesson_access()) */
	private static array $open = array();
	/** True while can_view() asks FC, so FC's own lesson_access_info doesn't move the window. */
	private static bool $checking = false;
	/** @var array<string, array{0: bool, 1: string}> "lesson|user" => FC's answer and the lesson's body, for this request */
	private static array $decisions = array();

	/** plugins_loaded, 20: FC defines its version constant when it loads, and load order isn't guaranteed. */
	public static function boot(): void {
		if ( ! defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
			return;
		}
		add_action( 'fluent_community/portal_head', array( self::class, 'portal_head' ) );
		add_action( 'fluent_community/portal_footer', array( self::class, 'portal_footer' ) );
		add_filter( 'fluent_community/allowed_block_types', array( self::class, 'allowed_blocks' ) );
		add_action( 'fluent_enqueue_block_editor_assets', array( self::class, 'editor_assets' ) );
		add_filter( 'fluent_com_editor/asset_listed_slugs', array( self::class, 'editor_slugs' ) );
		add_filter( 'fluent_community/asset_listed_slugs', array( self::class, 'editor_slugs' ) );
		// Completion (playhead and seconds modes). FC's own video gate runs at 10 (meta) and 11 (completion).
		add_filter( 'fluent_community/lesson/get_public_meta', array( self::class, 'public_meta' ), 20, 2 );
		add_filter( 'fluent_community/is_allowed_to_complete_lesson', array( self::class, 'allowed' ), 20, 3 );
		add_filter( 'fluent_community/course_lesson_api_response', array( self::class, 'lesson_response' ) );
		add_filter( 'fluent_community/course_api_response', array( self::class, 'course_response' ) );
		add_action( 'fluent_community/course/lesson_marked_incomplete', array( self::class, 'lesson_incomplete' ), 10, 2 );
		add_action( 'fluent_community/course/progress_reset', array( self::class, 'progress_reset' ), 10, 2 );
		add_action( 'fluent_community/lesson/before_deleted', array( self::class, 'lesson_deleted' ) );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		// Seconds mode: the lesson's required video records what's watched even with resume off.
		add_filter( 'cueflag_progress_required', array( self::class, 'progress_required' ), 10, 2 );
		// Lesson binding (Phase 4): references minted in a lesson body name the lesson, and every
		// request re-checks FC's own access rule for it. Last on lesson_access_info, so the window
		// sees FC's final answer (FC Pro's sequential lock included); first on cueflag_can_view, so
		// later integrations can still refuse.
		add_filter( 'fluent_community/course/lesson_access_info', array( self::class, 'lesson_access' ), PHP_INT_MAX, 5 );
		add_filter( 'the_content', array( self::class, 'body_begins' ), PHP_INT_MIN );
		add_filter( 'cueflag_render_scope', array( self::class, 'render_scope' ), 10, 2 );
		add_filter( 'cueflag_can_view', array( self::class, 'can_view' ), 5, 4 );
		// The window never outlives the REST response it opened in (FC's lessons and courses, and
		// every other route whose callback asked FC about a lesson without rendering one).
		add_filter( 'rest_post_dispatch', array( self::class, 'end_of_response' ), PHP_INT_MAX );
	}

	/** The portal is headless (no wp_head), so the placeholder rules go in by hand, before the stylesheet loads. */
	public static function portal_head(): void {
		echo '<style id="cueflag-fc-critical">' . Assets::critical_css() . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- our own constant CSS
	}

	/** The loader's config, then the loader (a module, like FC's own scripts). Nothing without both built scripts. */
	public static function portal_footer(): void {
		if ( ! Assets::fc_built() ) {
			return;
		}
		echo '<script type="application/json" id="cueflag-fc-config">' . Html::json( self::config() ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- Html::json escapes for a script
		wp_print_script_tag( array( 'type' => 'module', 'src' => Assets::url( 'cueflag-fc.js' ), 'id' => 'cueflag-fc-js' ) ); // the portal prints no enqueued scripts
	}

	/**
	 * What cueflag-fc.js needs. `js` is byte for byte the URL WordPress's script modules print for
	 * 'cueflag', so a page that also enqueued it evaluates the module once.
	 */
	public static function config(): array {
		return array(
			'js'   => Assets::url( 'cueflag.js' ),
			'css'  => Assets::url( 'cueflag.css' ),
			'rest' => rest_url( 'cueflag/v1/fc/ended' ),
			'i18n' => array(
				'pending'    => __( 'Watch this video to the end to complete this lesson.', 'cueflag' ),
				/* translators: %s: the title of a video in a playlist */
				'pendingNamed' => __( 'Watch “%s” to the end to complete this lesson.', 'cueflag' ),
				'done'       => __( 'Video watched. You can now complete this lesson.', 'cueflag' ),
				'completing' => __( 'Video watched. The lesson will be marked complete.', 'cueflag' ),
				'retrying'   => __( 'Couldn’t save that you watched this video. Trying again…', 'cueflag' ),
				'failed'     => __( 'Couldn’t save that you watched this video. Reload the page and try again.', 'cueflag' ),
				// Seconds mode (src/fc/notice.ts): the sentence in the live region, the numbers after it in a quiet span.
				/* translators: %s: the share of the video to watch, a number from 1 to 100 */
				'secondsPending' => __( 'Watch at least %s%% of this video to complete the lesson.', 'cueflag' ),
				/* translators: 1: the share of the video to watch, a number from 1 to 100, 2: the title of a video in a playlist */
				'secondsPendingNamed' => __( 'Watch at least %1$s%% of “%2$s” to complete the lesson.', 'cueflag' ),
				/* translators: 1: minutes watched so far, 2: the video's length in minutes */
				'secondsMinutes' => __( '%1$s of %2$s minutes so far.', 'cueflag' ),
				/* translators: 1: seconds watched so far, 2: the video's length in seconds (a video under two minutes) */
				'secondsSeconds' => __( '%1$s of %2$s seconds so far.', 'cueflag' ),
				'unsaved'        => __( 'Your progress couldn’t be saved yet. It will try again.', 'cueflag' ),
				'unsavedStopped' => __( 'Your progress couldn’t be saved. Reload the page to keep saving your progress.', 'cueflag' ),
			),
		);
	}

	/** Cueflag's blocks. */
	private const BLOCKS = array( 'cueflag/player', 'cueflag/playlist', 'cueflag/history' );

	/** fluent_community/allowed_block_types: FC's lesson editor offers only the listed blocks. */
	public static function allowed_blocks( $blocks ) {
		return is_array( $blocks ) ? array_values( array_unique( array_merge( $blocks, self::BLOCKS ), SORT_REGULAR ) ) : $blocks;
	}

	/** fluent_enqueue_block_editor_assets: FC's editor page doesn't fire enqueue_block_editor_assets. */
	public static function editor_assets(): void {
		// FC's editor page never bootstraps server-side block definitions (core's edit screen does),
		// so editor.js's registerBlockType( name, { edit, save } ) would find no title or attributes
		// and register nothing. Hand wp-blocks our blocks' own definitions, and no one else's.
		if ( function_exists( 'get_block_editor_server_block_settings' ) ) {
			$all = get_block_editor_server_block_settings();
			$ours = is_array( $all ) ? array_filter( array_intersect_key( $all, array_flip( self::BLOCKS ) ), 'is_array' ) : array();
			if ( $ours ) {
				wp_add_inline_script(
					'wp-blocks',
					'wp.blocks.unstable__bootstrapServerSideBlockDefinitions(' . Html::json( $ours ) . ');',
					'after'
				);
			}
		}
		Block::editor_data( self::editor_lesson() ); // the Mux picker's per-user data, which core's hook would add; the lesson decides who may upload
		wp_enqueue_script( Block::HELPERS_HANDLE );
		wp_enqueue_script( Block::editor_handle() );
		wp_enqueue_script( Block::playlist_handle() );
		wp_enqueue_script( Block::history_handle() );
	}

	/**
	 * FC dequeues plugin assets whose URL doesn't match these patterns. It implodes them with "|"
	 * into `#…#`, and its own look like '\/gutenberg\/': a regex fragment, slashes escaped.
	 */
	public static function editor_slugs( $slugs ) {
		$slugs   = is_array( $slugs ) ? $slugs : array();
		$slugs[] = '\/' . preg_quote( basename( untrailingslashit( CUEFLAG_DIR ) ), '/' ) . '\/';
		return $slugs;
	}

	/*
	 * Completion (design §6; R4). A lesson's required video is the first cueflag/player block in
	 * its body that counts toward completion and names a video (owner, Q2).
	 *
	 * Playhead mode: the student's browser reports when it reaches its end; the server re-derives
	 * the user, the course, enrollment, access and the required video before recording it, and FC's
	 * own completion PUT is refused until that record matches. A convenience, not proof of
	 * attention: a student can seek to the end.
	 *
	 * Seconds mode (Phase 2): the lesson can be completed once the progress table's row for the
	 * required video has watched ≥ threshold of its duration, as the server credited it (Policy:
	 * ranges, the credit clock, Mux's duration or the first plausible client one). The browser's
	 * report is only a nudge: the route checks the row and answers 409 until then.
	 *
	 * Either mode: a student who un-completes a lesson keeps the pass and completes it by hand from
	 * then on (owner, plan Q5).
	 */

	/**
	 * The media key a lesson body requires, or '' for none. Depth-first through innerBlocks, in
	 * document order: a block's `completion` (on/off words) wins, else the fc_require_end setting;
	 * the key is the one the block's player renders with (data-cueflag-media). Blocks that don't
	 * count, name no video, or have a key that doesn't match MEDIA_KEY are passed over. Memoized
	 * for the request.
	 */
	public static function required( string $message ): string {
		return self::requirement( $message )->key;
	}

	/**
	 * What a lesson body requires: required()'s key, and how it's measured. The block's
	 * completionMode (playhead or seconds) wins; '' and anything else follow the site's
	 * fc_completion. A numeric completionThreshold wins too, clamped to 1–100 as the setting is
	 * ("150" is 100, "0" is 1, "70.5" is 70); anything else follows fc_threshold. Memoized for the
	 * request, like required().
	 */
	public static function requirement( string $message ): Requirement {
		if ( 1 !== preg_match( '#<!--\s+wp:cueflag/player#', $message ) ) {
			return new Requirement();
		}
		$hash = md5( $message );
		if ( ! isset( self::$required[ $hash ] ) ) {
			$settings = Settings::get();
			$block    = self::first( parse_blocks( $message ), (bool) $settings['fc_require_end'] );
			if ( null === $block ) {
				self::$required[ $hash ] = new Requirement();
			} else {
				[ $key, $attrs ] = $block;
				$mode            = is_string( $attrs['completionMode'] ?? null ) ? strtolower( trim( $attrs['completionMode'] ) ) : '';
				$threshold       = $attrs['completionThreshold'] ?? null;
				$threshold       = is_string( $threshold ) ? trim( $threshold ) : $threshold;
				self::$required[ $hash ] = new Requirement(
					$key,
					in_array( $mode, Settings::FC_COMPLETIONS, true ) ? $mode : $settings['fc_completion'],
					// Settings::sanitize()'s rule for fc_threshold.
					( is_int( $threshold ) || is_float( $threshold ) || is_string( $threshold ) ) && is_numeric( $threshold ) ? max( 1, min( 100, (int) $threshold ) ) : (int) $settings['fc_threshold']
				);
			}
		}
		return self::$required[ $hash ];
	}

	/**
	 * What a lesson body requires of this student. Seconds watched are counted from their watch
	 * history: with that off there are none, so the video has to play to its end instead.
	 */
	private static function requirement_for( int $user, string $message ): Requirement {
		$r = self::requirement( $message );
		return $r->seconds() && $user > 0 && ! History::on( $user ) ? new Requirement( $r->key, 'playhead', $r->threshold ) : $r;
	}

	/** A lesson's title, for a personal data export; '' when FluentCommunity or the lesson isn't there. */
	public static function lesson_title( int $lesson ): string {
		try {
			$model = $lesson > 0 && class_exists( CourseLesson::class ) ? CourseLesson::find( $lesson ) : null;
			return is_object( $model ) && is_string( $model->title ?? null ) ? $model->title : '';
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * fluent_community/lesson/get_public_meta, 20: FC's SPA locks the button while
	 * `is_video_gated && !video_watched` (course admins and completed lessons exempt). A lesson
	 * without a required Cueflag video keeps FC's own values, so FC's FluentPlayer gate still
	 * works. Remembers the lesson's body for the response filters. Without the portal loader nothing
	 * could unlock the button, so the meta is left as it came (fail open: playhead mode is a convenience).
	 */
	public static function public_meta( $meta, $lesson ) {
		// FC builds a lesson's meta right after rendering its body: the render window ends here,
		// whatever else this does, with the portal loader or without.
		if ( is_object( $lesson ) && self::$window > 0 && self::id( $lesson->id ?? null ) === self::$window ) {
			self::$window = 0;
		}
		if ( is_object( $lesson ) ) {
			unset( self::$open[ self::id( $lesson->id ?? null ) ] );
		}
		if ( ! is_array( $meta ) || ! is_object( $lesson ) || ! Assets::fc_built() ) {
			return $meta;
		}
		$id      = self::id( $lesson->id ?? null );
		$message = self::message( $lesson );
		if ( $id > 0 ) {
			self::$messages[ $id ] = $message;
			self::$gated[ $id ]    = self::fc_gated( $lesson );
		}
		$user     = get_current_user_id();
		$required = self::requirement_for( $user, $message );
		if ( '' === $required->key ) {
			return $meta;
		}
		$watched = self::done( $user, $id, $required, self::id( $lesson->space_id ?? null ) );
		if ( ! empty( $meta['is_video_gated'] ) ) {
			// FC's own gate (a FluentPlayer video) is on too: both videos must be watched, and FC's threshold stays.
			$watched = $watched && ! empty( $meta['video_watched'] );
		} else {
			$meta['video_completion_threshold'] = 100;
		}
		// A student who un-completed the lesson completes it by hand from then on (plan Q5).
		$auto = (bool) Settings::get()['fc_auto_complete'] && ! self::manual( $user, $id );
		if ( ! empty( $meta['is_video_gated'] ) ) {
			$auto = $auto && ! empty( $meta['video_auto_complete'] ); // FC's own setting too
		}
		$meta['is_video_gated']      = true;
		$meta['video_watched']       = $watched;
		$meta['video_auto_complete'] = $auto;
		return $meta;
	}

	/**
	 * fluent_community/is_allowed_to_complete_lesson, 20: the server-side lock. It only ever turns
	 * an allowed completion into a refusal: un-completing (FC's "incomplete") is never blocked, a
	 * refusal stays one, and course admins pass, as with FC's own gate. Any other state is
	 * checked, as FC's gate does. Fails closed: an error while reading refuses. Without the portal
	 * loader, which alone reports a video's end, it never refuses (as public_meta()).
	 *
	 * For "incomplete" it notes whether the lesson is completed now, before FC changes it:
	 * lesson_incomplete() keeps a pass only for a lesson that was.
	 */
	public static function allowed( $allowed, $lesson = null, $state = '' ) {
		if ( 'incomplete' === $state && is_object( $lesson ) ) {
			self::before_incomplete( $lesson );
		}
		if ( ! $allowed || 'incomplete' === $state || ! Assets::fc_built() ) {
			return $allowed;
		}
		try {
			if ( ! is_object( $lesson ) ) {
				return $allowed;
			}
			$required = self::requirement_for( get_current_user_id(), self::message( $lesson ) );
			if ( '' === $required->key ) {
				return $allowed;
			}
			$course = $lesson->course;
			if ( is_object( $course ) && $course->isCourseAdmin( Helper::getCurrentUser() ) ) {
				return $allowed;
			}
			return self::done( get_current_user_id(), self::id( $lesson->id ), $required ) ? $allowed : false;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * rest_api_init: POST /cueflag/v1/fc/ended. On cueflag/v1, so Rest's no-store, noindex, JSONP
	 * and CORS handling covers it; batch requests are refused (no allow_batch). The client sends
	 * only {course, lesson, media}; everything else comes from the server.
	 */
	public static function register_route(): void {
		$id = array(
			'type'              => 'integer',
			'required'          => true,
			'minimum'           => 1,
			// WordPress calls these with ( $value, $request, $param ); a validate_callback replaces its schema check.
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::id( $value ) > 0,
			'sanitize_callback' => static fn( $value, $request = null, $param = '' ): int => absint( $value ),
		);
		register_rest_route(
			Rest::NS,
			'/fc/ended',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'ended' ),
				// Without a valid X-WP-Nonce WordPress treats the request as user 0: 401.
				'permission_callback' => static fn( $request = null ): bool => is_user_logged_in(),
				'args'                => array(
					'course' => $id,
					'lesson' => $id,
					'media'  => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( self::MEDIA_KEY, $value ),
					),
				),
			)
		);
	}

	/**
	 * The route's callback: FC's own checks for its completion PUT, in its order, then the media
	 * must be the lesson's required video. Records it for the current user (a repeat changes
	 * nothing; a record for a replaced video is overwritten). Fixed messages only.
	 */
	public static function ended( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$user   = get_current_user_id();
		$course = self::id( $request->get_param( 'course' ) );
		$lesson = self::id( $request->get_param( 'lesson' ) );
		$media  = $request->get_param( 'media' );
		if ( $user <= 0 ) {
			return new \WP_Error( 'cueflag_fc_not_enrolled', __( 'Enroll in this course first.', 'cueflag' ), array( 'status' => 403 ) );
		}
		try {
			$c = $course > 0 ? Course::find( $course ) : null;
			if ( ! is_object( $c ) || 'published' !== $c->status ) {
				return self::not_found();
			}
			if ( ! CourseHelper::isEnrolled( $c->id ) ) {
				return new \WP_Error( 'cueflag_fc_not_enrolled', __( 'Enroll in this course first.', 'cueflag' ), array( 'status' => 403 ) );
			}
			$l = $lesson > 0 ? CourseLesson::find( $lesson ) : null;
			if ( ! is_object( $l ) || self::id( $l->space_id ) !== self::id( $c->id ) || 'course_lesson' !== $l->type || 'published' !== $l->status ) {
				return self::not_found();
			}
			if ( ! CourseHelper::canAccessLesson( $l, $c, Helper::getCurrentUser(), CourseHelper::getCourseEnrollment( $c->id ) ) ) {
				return new \WP_Error( 'cueflag_fc_locked', __( 'This lesson is locked.', 'cueflag' ), array( 'status' => 403 ) );
			}
			$required = self::requirement_for( $user, self::message( $l ) );
			if ( '' === $required->key || ! is_string( $media ) || $required->key !== $media ) {
				return new \WP_Error( 'cueflag_fc_not_counted', __( 'This video doesn’t count toward this lesson.', 'cueflag' ), array( 'status' => 404 ) );
			}
			if ( $required->seconds() && ! self::kept( $user, $lesson, $required ) ) {
				// The server's own row, read now: a database error is a 500 below, never a pass.
				$row = Store::get( $user, $required->key );
				if ( ! self::reached( $row, $required ) ) {
					return new \WP_Error(
						'cueflag_fc_not_enough',
						__( 'Not enough of this video has been watched yet.', 'cueflag' ),
						array(
							'status'  => 409,
							'watched' => self::seconds( null === $row ? 0 : $row['watched_ds'] ),
							'needed'  => self::needed( $row, $required ),
						)
					);
				}
			}
			// Seconds mode records the pass too, so a later switch to playhead mode still sees it.
			update_user_meta( $user, self::META . $lesson, $required->key );
			// A lesson with FC's own FluentPlayer gate too: both videos must be watched before FC unlocks.
			$fc_gated = self::fc_gated( $l );
			$watched  = ! $fc_gated || ! LessonVideoGateService::isCompletionBlockedFor( $l, Helper::getCurrentUser() );
			$auto     = (bool) Settings::get()['fc_auto_complete'] && ! self::manual( $user, $lesson ) && ( ! $fc_gated || LessonVideoGateService::isAutoCompleteEnabled( $l ) );
			return new \WP_REST_Response(
				array(
					'watched' => $watched,
					'auto'    => $auto,
				)
			);
		} catch ( \Throwable ) {
			return new \WP_Error( 'cueflag_fc_error', __( 'Couldn’t save that you watched this video.', 'cueflag' ), array( 'status' => 500 ) );
		}
	}

	/** fluent_community/course_lesson_api_response: $data['lesson'] is a formatted lesson. */
	public static function lesson_response( $data ) {
		self::close(); // the lesson is rendered: nothing more to bind
		if ( ! is_array( $data ) || ! is_array( $data['lesson'] ?? null ) ) {
			return $data;
		}
		$data['lesson'] = self::mark( $data['lesson'], null );
		return $data;
	}

	/** fluent_community/course_api_response: formatted lessons by section; only the requested one has content. */
	public static function course_response( $data ) {
		self::close(); // the lessons are rendered: nothing more to bind
		if ( ! is_array( $data ) || ! is_array( $data['sections'] ?? null ) ) {
			return $data;
		}
		$course = is_object( $data['course'] ?? null ) ? $data['course'] : null;
		foreach ( $data['sections'] as $s => $section ) {
			if ( ! is_array( $section ) || ! is_array( $section['lessons'] ?? null ) ) {
				continue;
			}
			foreach ( $section['lessons'] as $l => $lesson ) {
				if ( is_array( $lesson ) ) {
					$data['sections'][ $s ]['lessons'][ $l ] = self::mark( $lesson, $course );
				}
			}
		}
		return $data;
	}

	/**
	 * fluent_community/course/lesson_marked_incomplete (owner, plan Q5; replaces Phase 3's P3-4):
	 * a student who un-completes a lesson they had completed may complete it again by hand,
	 * whether or not they watch again, in either measure, and never automatically from then on.
	 * FC fires this whenever the student has a completion reaction, one already "incomplete" too,
	 * so it acts only when allowed() saw the lesson completed as FC's route was asked to
	 * un-complete it (this request, this student, once). Then the pass is kept: the record is
	 * written for the lesson's current required video when there is none (FC's completion was the
	 * only evidence), and the manual flag is set. A record for another video (the required one was
	 * replaced since) stays: the new video locks the lesson again. Watched ranges are untouched.
	 */
	public static function lesson_incomplete( $lesson, $user_id ): void {
		$id   = is_object( $lesson ) ? self::id( $lesson->id ?? null ) : 0;
		$user = self::id( $user_id );
		if ( $id <= 0 || $user <= 0 ) {
			return;
		}
		$was = self::$completing[ $user . '|' . $id ] ?? false;
		unset( self::$completing[ $user . '|' . $id ] );
		if ( ! $was ) {
			return; // not un-completing a completed lesson: nothing to keep
		}
		$key = self::requirement( self::message( $lesson ) )->key;
		if ( '' === $key ) {
			return; // no Cueflag video to keep a pass for
		}
		$stored = get_user_meta( $user, self::META . $id, true );
		if ( '' === $stored || false === $stored || null === $stored ) {
			update_user_meta( $user, self::META . $id, $key );
		}
		update_user_meta( $user, self::MANUAL . $id, 1 );
	}

	/**
	 * fluent_community/course/progress_reset: the student starts again, videos included: each
	 * lesson's record and manual flag, and the watched seconds of every seconds-mode lesson's
	 * required video. One query for the lessons. A progress failure doesn't stop the rest.
	 * A row is per member and video, so this also clears that video's watched seconds for this
	 * student everywhere it's used (the saved resume position stays).
	 */
	public static function progress_reset( $course, $user_id ): void {
		$id   = is_object( $course ) ? self::id( $course->id ?? null ) : 0;
		$user = self::id( $user_id );
		if ( $id <= 0 || $user <= 0 ) {
			return;
		}
		foreach ( CourseLesson::where( 'space_id', $id )->pluck( 'message', 'id' ) as $lesson => $message ) {
			$lesson = self::id( $lesson );
			if ( $lesson <= 0 ) {
				continue;
			}
			delete_user_meta( $user, self::META . $lesson );
			delete_user_meta( $user, self::MANUAL . $lesson );
			$required = self::requirement( is_string( $message ) ? $message : '' );
			if ( $required->seconds() ) {
				self::reset_progress( $user, $required->key );
			}
		}
	}

	/**
	 * fluent_community/lesson/before_deleted: every student's record and manual flag for that
	 * lesson. Progress rows stay: they're per member and video, and the video may be used in other
	 * lessons and pages.
	 */
	public static function lesson_deleted( $lesson ): void {
		$id = is_object( $lesson ) ? self::id( $lesson->id ?? null ) : 0;
		if ( $id <= 0 ) {
			return;
		}
		delete_metadata( 'user', 0, self::META . $id, '', true );
		delete_metadata( 'user', 0, self::MANUAL . $id, '', true );
	}

	/**
	 * cueflag_progress_required: true for a player rendered in a lesson (its resource bound to
	 * fc_lesson:<id>) when it shows the lesson's required video and the lesson is in seconds mode,
	 * so the seconds watched reach the server even with resume off. Anything else passes through.
	 * Reads the lesson body can_view() just read for the render (no query), else loads it.
	 */
	public static function progress_required( $required, $resource = null ) {
		if ( true === $required || ! $resource instanceof Resource || 1 !== preg_match( self::SCOPE, $resource->scope, $m ) ) {
			return $required;
		}
		try {
			$id      = (int) $m[1];
			$message = self::$decisions[ $id . '|' . get_current_user_id() ][1] ?? null;
			if ( null === $message ) {
				$lesson  = CourseLesson::find( $id );
				$message = is_object( $lesson ) ? self::message( $lesson ) : '';
			}
			$r = self::requirement( $message );
			return $r->seconds() && $r->key === Store::media_key( $resource->media ) ? true : $required;
		} catch ( \Throwable ) {
			return $required;
		}
	}

	/*
	 * Lesson binding (Phase 4, plan Q12 and Q13; design §13 R1). FC renders a lesson body through
	 * the_content with no post and no hook that names the lesson, so the integration remembers the
	 * lessons FC has allowed (lesson_access_info runs before the body renders: for the lesson alone
	 * in getLessonBySlug(), for all of the course's in processCourse()), tells by the body which of
	 * them is rendering (body_begins()) and answers cueflag_render_scope with
	 * fc_lesson:<id> while the_content runs. The window opens only for the current viewer, in a
	 * REST request, and closes in get_public_meta, which FC runs right after the body, in the
	 * response filters, and at the end of every REST response outside the_content. Every reference
	 * minted in it carries the scope, and every request on one runs can_view(): FC's own rule for
	 * this viewer, now.
	 */

	/**
	 * fluent_community/course/lesson_access_info, last: remembers the lesson when FC lets this
	 * request's viewer view it (it may render the body next), forgets any other. Never changes
	 * FC's answer. Ignored while can_view() asks FC itself.
	 *
	 * FC also asks without rendering anything (canAccessLesson(), isLockedLesson(), search, this
	 * integration's /fc/ended), and for users other than the viewer. So the window opens only for
	 * the current user (FC's user model, or nothing for a visitor) and only in a REST request (FC
	 * renders lesson bodies nowhere else), and end_of_response() closes it when a REST response is
	 * done, whatever asked.
	 *
	 * FC 2.19 checks every lesson of a course before it renders the one asked for, so the last one
	 * checked isn't always the one rendered: body_begins() tells which it is by its body. A check
	 * made while the_content runs (FC's course blocks) is never for the body being rendered.
	 */
	public static function lesson_access( $access, $lesson = null, $course = null, $user = null, $ctx = array() ) {
		if ( self::$checking || doing_filter( 'the_content' ) ) {
			return $access;
		}
		$id = is_object( $lesson ) ? self::id( $lesson->id ?? null ) : 0;
		// FC always passes the lesson's own course; anything else binds nothing.
		$own = $id > 0 && is_object( $course ) && self::id( $course->id ?? null ) > 0
			&& self::id( $course->id ?? null ) === self::id( $lesson->space_id ?? null );
		// FC renders lesson bodies over REST only. On a page, a theme widget asking FC about a lesson
		// before the_content would otherwise scope an unrelated post's players to it.
		$rest         = function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
		self::$window = $rest && $own && self::viewer( $user ) && is_array( $access ) && ! empty( $access['can_view'] ) ? $id : 0;
		if ( self::$window > 0 ) {
			self::$open[ $id ] = self::message( $lesson );
		} else {
			unset( self::$open[ $id ] );
		}
		return $access;
	}

	/**
	 * the_content, first: the window moves to the lesson whose body this is. FC passes the body as
	 * stored, or without its shortcodes when its author may not edit posts. A body that is no
	 * lesson's (another plugin changed it) keeps the window when only one lesson was checked, and
	 * is bound to none when several were. Not for a the_content inside another. Returns $content.
	 */
	public static function body_begins( $content ) {
		if ( ! self::$open || ! is_string( $content ) || count( array_keys( $GLOBALS['wp_current_filter'] ?? array(), 'the_content', true ) ) > 1 ) {
			return $content;
		}
		foreach ( self::$open as $id => $body ) {
			if ( '' !== $body && ( $content === $body || strip_shortcodes( $body ) === $content ) ) {
				self::$window = $id;
				return $content;
			}
		}
		if ( count( self::$open ) > 1 ) {
			self::$window = 0;
		}
		return $content;
	}

	/** No lesson's body is rendering any more. */
	private static function close(): void {
		self::$window = 0;
		self::$open   = array();
	}

	/**
	 * rest_post_dispatch, last: a REST response is complete (each request of a batch, each
	 * embedded one), so no lesson body is rendering for it any more. Returns $result unchanged.
	 * Not while the_content runs: a block in the lesson body may preload REST data, and
	 * rest_preload_api_request() applies rest_post_dispatch by hand, mid-body. Not
	 * rest_request_after_callbacks either: a rest_do_request() made inside a lesson body would
	 * fire it too.
	 */
	public static function end_of_response( $result ) {
		if ( doing_filter( 'the_content' ) ) {
			return $result;
		}
		self::close();
		return $result;
	}

	/**
	 * cueflag_render_scope: fc_lesson:<id> for a render inside the_content while a lesson's
	 * window is open; otherwise whatever came in (another integration's scope, or none).
	 */
	public static function render_scope( $scope, $args = array() ) {
		if ( '' === $scope && self::$window > 0 && doing_filter( 'the_content' ) ) {
			return 'fc_lesson:' . self::$window;
		}
		return $scope;
	}

	/**
	 * cueflag_can_view, 5: answers for fc_lesson:<id> resources, refuses an unscoped signed one
	 * (or one whose Mux ID is still pending) where a lesson body may be rendering unbound (degraded()), and passes $allowed through
	 * untouched for anything else (unscoped, signed outside a lesson, another integration's
	 * scope). For a lesson it's true only when all of these hold, and false on any error:
	 * - the question is about the current user;
	 * - the lesson exists, is a course lesson, and its course exists;
	 * - both are published, unless the viewer is a course admin (FC's own exemption);
	 * - FC's getLessonAccess() lets this viewer open it (enrollment, drip, free preview, admins);
	 * - the lesson's body names the resource's video (a stale window binds nothing else), and a
	 *   signed resource has a video to look for.
	 * Purpose doesn't matter: viewing the lesson allows render, transcript, cues, playback and
	 * progress.
	 * FC's answer is memoized per lesson and user for the request; it can be called any number of
	 * times inside the_content, and never moves the render window.
	 */
	public static function can_view( $allowed, $resource = null, $user_id = 0, $purpose = '' ) {
		if ( ! $resource instanceof Resource ) {
			return $allowed;
		}
		if ( '' === $resource->scope && ( $resource->signed || self::pending( $resource ) ) && self::degraded( $resource ) ) {
			// Fail closed where lesson binding failed (review I3): signed media, or an ID the Mux
			// cache hasn't seen yet, whose unbound reference would be honoured as signed later.
			return false;
		}
		if ( 1 !== preg_match( self::SCOPE, $resource->scope, $m ) ) {
			return $allowed;
		}
		$was            = self::$checking;
		self::$checking = true;
		try {
			$uid = get_current_user_id();
			if ( ! is_int( $user_id ) || $user_id !== $uid ) {
				return false;
			}
			$key = $m[1] . '|' . $uid;
			if ( ! isset( self::$decisions[ $key ] ) ) {
				self::$decisions[ $key ] = self::decide( (int) $m[1] );
			}
			[ $ok, $message ] = self::$decisions[ $key ];
			return $ok && self::names( $message, $resource );
		} catch ( \Throwable ) {
			return false;
		} finally {
			self::$checking = $was;
		}
	}

	/** Whether $resource is a Mux playback ID the API hasn't been asked about yet (Client::pending()): it may be signed. */
	private static function pending( Resource $resource ): bool {
		return 1 === preg_match( '/^mux:([A-Za-z0-9]{1,128})$/D', $resource->media, $m ) && Client::pending( $m[1] );
	}

	/**
	 * Whether an unscoped render of $resource may be a lesson body that lesson binding missed: it
	 * runs in the_content during a REST request, and either has no post or is served by one of
	 * FluentCommunity's REST routes. FC renders a lesson body exactly so (formatLessonData() runs
	 * it through the_content in its REST callbacks, with no post), and in a working lesson the
	 * render window would have scoped it (render_scope()). So when FC's lesson_access_info is
	 * dropped or renamed, or FC renders a body outside the window, a signed video there is
	 * refused, as before U-4, instead of playing unbound. Both signals, either enough: FC's
	 * namespace can be changed (FLUENT_COMMUNITY_REST_NAMESPACE, read as FC 2.17.0's config does),
	 * and something may leave a global post set. A page render, the REST API's copy of a post
	 * (its post is set up) and Cueflag's own routes (no the_content) are untouched; any other
	 * postless the_content in a REST request on a site with FC active is refused too.
	 */
	private static function degraded( Resource $resource ): bool {
		if ( ! doing_filter( 'the_content' ) || ! function_exists( 'wp_is_serving_rest_request' ) || ! wp_is_serving_rest_request() ) {
			return false;
		}
		if ( 0 === $resource->post_id ) {
			return true;
		}
		$ns = defined( 'FLUENT_COMMUNITY_REST_NAMESPACE' ) && is_string( FLUENT_COMMUNITY_REST_NAMESPACE ) && '' !== FLUENT_COMMUNITY_REST_NAMESPACE
			? FLUENT_COMMUNITY_REST_NAMESPACE
			: 'fluent-community';
		return Rest::serving( '#^/' . preg_quote( trim( $ns, '/' ), '#' ) . '(?:/|$)#i' );
	}

	/**
	 * Whether FC lets the current user manage lesson $lesson_id's course, as FC's own lesson routes
	 * decide it (CourseAdminPolicy, FC 2.17.0): the lesson exists; their FC profile, if they have
	 * one, is active; they have course creator access; and they're a site admin to FC
	 * (Helper::isSuperAdmin()) or an admin of the lesson's course (a course admin, or the course
	 * creator who made it). Mux\UploadPolicy asks it for an upload from FC's lesson editor (upload
	 * plan Task 2, the owner's answer Q2). Fails closed: FC inactive (its classes missing) or any
	 * error while asking refuses.
	 */
	public static function can_manage_lesson( int $lesson_id ): bool {
		if ( $lesson_id <= 0 ) {
			return false;
		}
		try {
			$lesson = CourseLesson::find( $lesson_id );
			// The type check guards against FC's global scope on lessons changing (find() would then return other rows).
			if ( ! is_object( $lesson ) || 'course_lesson' !== ( $lesson->type ?? null ) ) {
				return false;
			}
			$profile = Helper::getCurrentProfile();
			if ( is_object( $profile ) && self::id( $profile->user_id ?? null ) !== get_current_user_id() ) {
				// FC's profile cache isn't keyed by user: one read before a user switch is someone else's.
				$profile = Helper::getCurrentProfile( false );
			}
			if ( $profile && 'active' !== ( $profile->status ?? null ) ) {
				return false;
			}
			$user = Helper::getCurrentUser(); // FC: false for a visitor
			if ( ! is_object( $user ) || ! $user->hasCourseCreatorAccess() ) {
				return false;
			}
			if ( Helper::isSuperAdmin() ) {
				return true;
			}
			$course = $lesson->course;
			return is_object( $course ) && (bool) $course->isCourseAdmin( $user );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * The lesson FC's block editor is open on in this request, or 0. FC opens its lesson editor
	 * as a page requested with `fluent_community_block_editor`, `context=course_lesson` and
	 * `lesson_id` (FluentBlockEditorHandler); its `core/editor` post ID is a dummy post's. This
	 * is only a hint for the editor: the upload routes check the lesson again (can_manage_lesson()).
	 */
	public static function editor_lesson(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a hint read like FC reads it; the routes check again
		if ( ! isset( $_REQUEST['fluent_community_block_editor'], $_REQUEST['context'], $_REQUEST['lesson_id'] ) ) {
			return 0;
		}
		$context = $_REQUEST['context']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with one word below
		$lesson  = $_REQUEST['lesson_id']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed, and read as a number, below
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! is_string( $context ) || 'course_lesson' !== wp_unslash( $context ) || ! is_string( $lesson ) ) {
			return 0;
		}
		return self::id( wp_unslash( $lesson ) );
	}

	/** For tests: forget this request's memos, lesson bodies and render window. */
	public static function reset(): void {
		self::$required  = array();
		self::$logged    = false;
		self::$rows       = array();
		self::$batched    = array();
		self::$messages   = array();
		self::$gated      = array();
		self::$completing = array();
		self::close();
		self::$checking  = false;
		self::$decisions = array();
	}

	/**
	 * FC's answer for lesson $id and the current user, and the lesson's body.
	 *
	 * @return array{0: bool, 1: string}
	 */
	private static function decide( int $id ): array {
		$lesson = CourseLesson::find( $id );
		if ( ! is_object( $lesson ) || 'course_lesson' !== ( $lesson->type ?? null ) ) {
			return array( false, '' );
		}
		$cid    = self::id( $lesson->space_id ?? null );
		$course = $cid > 0 ? Course::find( $cid ) : null;
		if ( ! is_object( $course ) ) {
			return array( false, '' );
		}
		$user = Helper::getCurrentUser() ?: null; // FC: false for a visitor
		if ( ! $course->isCourseAdmin( $user ) && ( 'published' !== $course->status || 'published' !== $lesson->status ) ) {
			return array( false, '' );
		}
		$access = CourseHelper::getLessonAccess( $lesson, $course, $user, CourseHelper::getCourseEnrollment( $course->id ) );
		return array( is_array( $access ) && ! empty( $access['can_view'] ), self::message( $lesson ) );
	}

	/**
	 * Whether $message names the resource's video: its Mux playback ID as a whole word (block
	 * attributes and stream.mux.com URLs both have it so), or, for a video that isn't on Mux, an
	 * address that is that video's (Resolver::url_key()). A resource with no video (a lone
	 * transcript) needs none, unless it's signed.
	 */
	private static function names( string $message, Resource $resource ): bool {
		if ( '' === $resource->media ) {
			return ! $resource->signed;
		}
		if ( 1 !== preg_match( self::MEDIA_KEY, $resource->media ) ) {
			return false;
		}
		if ( ! str_starts_with( $resource->media, 'mux:' ) ) {
			foreach ( self::addresses( $message ) as $url ) {
				if ( Resolver::url_key( $url ) === $resource->media ) {
					return true;
				}
			}
			return false;
		}
		$id = substr( $resource->media, strlen( 'mux:' ) );
		return 1 === preg_match( '/(?<![A-Za-z0-9])' . preg_quote( $id, '/' ) . '(?![A-Za-z0-9])/', $message );
	}

	/**
	 * The https addresses in a lesson's body, as an author typed them: block attributes are JSON (a
	 * "--" or "&" is a \u escape there, and a slash may be escaped), a shortcode's are HTML.
	 *
	 * @return list<string>
	 */
	private static function addresses( string $message ): array {
		$text = (string) preg_replace_callback(
			'/(?:\\\\u[0-9a-fA-F]{4})+/', // runs, so a surrogate pair stays together
			static fn( array $m ): string => (string) ( json_decode( '"' . $m[0] . '"' ) ?? $m[0] ),
			str_replace( '\\/', '/', $message )
		);
		$text .= "\n" . html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		preg_match_all( '~https://[^\x00-\x20"\'<>\\\\\[\]]+~i', $text, $m );
		return array_values( array_unique( $m[0] ) );
	}

	/**
	 * The first counting block's media key and its attributes, depth-first; null for none. The key
	 * is the one progress is kept under too (Store::media_key( Resolver::media_key( Block::args() ) )).
	 *
	 * @return array{0: string, 1: array}|null
	 */
	private static function first( array $blocks, bool $default ): ?array {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'cueflag/player' === ( $block['blockName'] ?? null ) ) {
				$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				if ( 'live' === Render::mode( $attrs['mode'] ?? '' ) ) {
					continue; // a live stream has no end: it never counts toward completion
				}
				$word  = $attrs['completion'] ?? '';
				// '' (Site default) and words that aren't on/off follow the site, like effective().
				$counts = ( '' === $word ? null : Settings::override_bool( $word ) ) ?? $default;
				// A key the route would refuse could never be reported: it doesn't count.
				$key = $counts ? Store::media_key( Resolver::media_key( Block::args( $attrs ) ) ) : '';
				// YouTube's rules forbid rewarding or requiring that one of its videos is watched.
				if ( '' !== $key && ! str_starts_with( $key, 'youtube:' ) ) {
					return array( $key, $attrs );
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && $block['innerBlocks'] ) {
				$found = 'cueflag/playlist' === ( $block['blockName'] ?? null ) ? self::last( $block['innerBlocks'], $default ) : self::first( $block['innerBlocks'], $default );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * A playlist's: the last of its videos that counts, because FluentCommunity goes on to the next lesson
	 * once this one is complete. One that is in it twice has its first place, even if only the second
	 * counts: the page reports the video, not the copy.
	 *
	 * @return array{0: string, 1: array}|null as first()
	 */
	private static function last( array $blocks, bool $default ): ?array {
		$videos = array();
		foreach ( $blocks as $block ) {
			$video = self::first( array( $block ), $default );
			if ( null !== $video ) {
				$videos[ $video[0] ] ??= $video; // one that is there keeps its place
			} elseif ( 'cueflag/player' === ( $block['blockName'] ?? null ) && is_array( $block['attrs'] ?? null ) ) {
				$videos += array( Resolver::media_key( Block::args( $block['attrs'] ) ) => null );
			}
		}
		$videos = array_filter( $videos );
		return $videos ? end( $videos ) : null;
	}

	/**
	 * Whether $user may complete lesson $id as far as its required video goes. Nothing required:
	 * true. Playhead mode: the record names the required video. Seconds mode: the server's row for
	 * it has watched ≥ threshold of its duration (Policy::reached(), never completed_at), or the
	 * student un-completed the lesson (the record plus the manual flag, plan Q5). A plain record
	 * (an `ended` report from playhead mode) never satisfies seconds mode. Fails closed: a database
	 * error reads as not done. $course: the row may come from this request's memo, read with the
	 * course's other seconds lessons' rows (the lesson's meta and marker); 0, as the completion
	 * lock passes it, reads it afresh.
	 */
	private static function done( int $user, int $id, Requirement $r, int $course = 0 ): bool {
		if ( '' === $r->key ) {
			return true;
		}
		if ( $user <= 0 || $id <= 0 ) {
			return false;
		}
		if ( ! $r->seconds() ) {
			return self::recorded( $user, $id, $r->key );
		}
		if ( self::kept( $user, $id, $r ) ) {
			return true;
		}
		try {
			return self::reached( $course > 0 ? self::row( $user, $r->key, $course ) : Store::get( $user, $r->key ), $r );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Store::get(), remembered for the request: FC formats a lesson's meta and its marker in one
	 * response (a course page: every lesson's), and nothing in that request writes progress. On
	 * the first miss for a course, the rows of all its seconds lessons' videos are read in one
	 * query (Store::get_many()); if that can't be done, one row at a time. A failure isn't
	 * remembered.
	 *
	 * @throws \RuntimeException as Store::get()
	 */
	private static function row( int $user, string $key, int $course ): ?array {
		$memo = $user . '|' . $key;
		if ( ! array_key_exists( $memo, self::$rows ) && ! isset( self::$batched[ $user . '|' . $course ] ) ) {
			self::$batched[ $user . '|' . $course ] = true;
			try {
				$keys = array( $key );
				foreach ( CourseLesson::where( 'space_id', $course )->pluck( 'message', 'id' ) as $message ) {
					$r = self::requirement( is_string( $message ) ? $message : '' );
					if ( $r->seconds() ) {
						$keys[] = $r->key;
					}
				}
				$keys  = array_values( array_unique( $keys ) );
				sort( $keys );
				$found = Store::get_many( $user, $keys );
				foreach ( $keys as $k ) {
					self::$rows[ $user . '|' . $k ] ??= $found[ $k ] ?? null;
				}
			} catch ( \Throwable ) {
				// One row at a time instead, below.
			}
		}
		if ( ! array_key_exists( $memo, self::$rows ) ) {
			self::$rows[ $memo ] = Store::get( $user, $key );
		}
		return self::$rows[ $memo ];
	}

	/** Whether $user's record for lesson $id is $key. */
	private static function recorded( int $user, int $id, string $key ): bool {
		$stored = get_user_meta( $user, self::META . $id, true );
		return is_string( $stored ) && $stored === $key;
	}

	/** Whether $user un-completed lesson $id (the manual flag): completing it is by hand from then on. */
	private static function manual( int $user, int $id ): bool {
		if ( $user <= 0 || $id <= 0 ) {
			return false;
		}
		$flag = get_user_meta( $user, self::MANUAL . $id, true );
		return is_scalar( $flag ) && '1' === (string) $flag;
	}

	/** Seconds mode: the pass the student keeps after un-completing (record for this video and the flag). */
	private static function kept( int $user, int $id, Requirement $r ): bool {
		return self::recorded( $user, $id, $r->key ) && self::manual( $user, $id );
	}

	/** Whether a progress row has enough watched for $r. No row, or no duration: no. */
	private static function reached( ?array $row, Requirement $r ): bool {
		return null !== $row && Policy::reached( (int) $row['watched_ds'], self::duration_ds( $row, $r ), $r->threshold );
	}

	/**
	 * Seconds that must be watched, rounded up to a whole second (so the client never asks before
	 * the server would agree); 0 while the duration isn't known.
	 */
	private static function needed( ?array $row, Requirement $r ): int {
		$duration = self::duration_ds( $row, $r );
		return $duration > 0 ? intdiv( $r->threshold * $duration + 999, 1000 ) : 0;
	}

	/**
	 * The video's duration in deciseconds: the row's (what the server's gate uses), else, before
	 * a row has one, Mux's or Bunny's from the cache (cached(): no request); 0 when not known.
	 */
	private static function duration_ds( ?array $row, Requirement $r ): int {
		$ds = null === $row ? 0 : (int) $row['duration_ds'];
		if ( $ds > 0 ) {
			return $ds;
		}
		$ds = Client::progress_duration( \Cueflag\Bunny\Client::progress_duration( \Cueflag\Embed::progress_duration( null, $r->key ), $r->key ), $r->key );
		return is_int( $ds ) ? $ds : 0;
	}

	/** Deciseconds as seconds, one decimal, as the progress route answers them. */
	private static function seconds( mixed $ds ): float {
		return round( (int) $ds / 10, 1 );
	}

	/**
	 * Store::reset() for $user and $media; a failure (logged by the store, or thrown by a database
	 * drop-in: logged here, once) never stops FC's own reset.
	 */
	private static function reset_progress( int $user, string $media ): void {
		try {
			if ( ! Schema::ready() ) {
				return; // no table: nothing kept
			}
			Store::reset( $user, $media );
		} catch ( \Throwable ) {
			if ( ! self::$logged ) {
				self::$logged = true;
				error_log( 'Cueflag: video progress could not be reset for a FluentCommunity lesson.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/** allowed()'s note for lesson_incomplete(): whether the current user has $lesson completed now. */
	private static function before_incomplete( object $lesson ): void {
		$id     = self::id( $lesson->id ?? null );
		$course = self::id( $lesson->space_id ?? null );
		$user   = get_current_user_id();
		if ( $id > 0 && $course > 0 && $user > 0 ) {
			self::$completing[ $user . '|' . $id ] = self::completed( $course, $id );
		}
	}

	/** Whether FC's own FluentPlayer video gate is on for $lesson; false without that part of FC, or on an error. */
	private static function fc_gated( object $lesson ): bool {
		try {
			return class_exists( LessonVideoGateService::class ) && method_exists( LessonVideoGateService::class, 'isGatedLesson' ) && (bool) LessonVideoGateService::isGatedLesson( $lesson );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** Whether the current user has completed lesson $id of course $course in FC (its own memoized query). */
	private static function completed( int $course, int $id ): bool {
		try {
			$ids = CourseHelper::getCompletedLessonIds( $course, get_current_user_id() );
		} catch ( \Throwable ) {
			return false;
		}
		return is_array( $ids ) && in_array( $id, array_map( 'intval', $ids ), true );
	}

	/** The current viewer is a logged-in student enrolled in $course, and not one of its admins. */
	private static function student( object $course ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user = Helper::getCurrentUser();
		return $user && ! $course->isCourseAdmin( $user ) && CourseHelper::isEnrolled( $course->id );
	}

	/**
	 * A formatted lesson with the marker the portal client reads put in front of its content, for
	 * a gated viewer; otherwise as it came. Its body comes from public_meta()'s map (FC formats
	 * the lesson first), else the lesson is loaded by ID.
	 */
	private static function mark( array $lesson, ?object $course ): array {
		$content = $lesson['content'] ?? null;
		$id      = self::id( $lesson['id'] ?? null );
		$cid     = self::id( $lesson['course_id'] ?? null );
		if ( ! is_string( $content ) || '' === $content || $id <= 0 || $cid <= 0 || ! Assets::fc_built() ) {
			return $lesson;
		}
		try {
			if ( ! array_key_exists( $id, self::$messages ) || ! array_key_exists( $id, self::$gated ) ) {
				$model = CourseLesson::find( $id );
				if ( ! is_object( $model ) || self::id( $model->space_id ) !== $cid ) {
					return $lesson;
				}
				self::$messages[ $id ] = self::message( $model );
				self::$gated[ $id ]    = self::fc_gated( $model );
			}
			$required = self::requirement_for( get_current_user_id(), self::$messages[ $id ] );
			if ( '' === $required->key ) {
				return $lesson;
			}
			if ( ! is_object( $course ) || self::id( $course->id ?? null ) !== $cid ) {
				$course = Course::find( $cid );
			}
			if ( ! is_object( $course ) || ! self::student( $course ) ) {
				return $lesson;
			}
			$user = get_current_user_id();
			$row  = null;
			if ( $required->seconds() ) {
				try {
					$row = self::row( $user, $required->key, $cid );
				} catch ( \Throwable ) {
					$row = null; // read as nothing watched: the lock fails closed, the notice shows no numbers
				}
				$reached = self::reached( $row, $required );
				$done    = self::kept( $user, $id, $required ) || $reached;
			} else {
				$reached = false;
				$done    = self::done( $user, $id, $required );
			}
			$stored = get_user_meta( $user, self::META . $id, true );
			$marker = array(
				'lesson' => $id,
				'course' => $cid,
				'media'  => $required->key,
				// Completed in FC already (say, before the lesson held a Cueflag player): nothing to watch.
				'done'   => $done || self::completed( $cid, $id ),
				// Un-completed once: by hand from then on (plan Q5).
				'auto'   => (bool) Settings::get()['fc_auto_complete'] && ! self::manual( $user, $id ),
				// Whether un-completing would leave it locked, so the client mustn't unlock FC's button
				// then: FC's own video gate is on (FC wants its video again), or the record names a
				// video the lesson no longer requires (lesson_incomplete() keeps it) and the seconds
				// watched don't pass by themselves.
				'relock' => self::$gated[ $id ] || ( is_string( $stored ) && '' !== $stored && $stored !== $required->key && ! $reached ),
			);
			if ( $required->seconds() ) {
				// What the notice shows before the player's first answer from the progress route.
				$marker += array(
					'mode'      => 'seconds',
					'threshold' => $required->threshold,
					'needed'    => self::needed( $row, $required ),
					'watched'   => self::seconds( null === $row ? 0 : $row['watched_ds'] ),
					'duration'  => self::seconds( self::duration_ds( $row, $required ) ),
				);
			}
		} catch ( \Throwable ) {
			return $lesson; // no marker: the server-side lock still applies
		}
		$lesson['content'] = '<template data-cueflag-fc-lesson="' . esc_attr( (string) wp_json_encode( $marker ) ) . '"></template>' . $content;
		return $lesson;
	}

	/**
	 * Whether FC's $user is this request's viewer: a user object whose ID is the current user's,
	 * or no user (FC's false or null) for a visitor.
	 */
	private static function viewer( mixed $user ): bool {
		$current = get_current_user_id();
		if ( is_object( $user ) ) {
			return $current > 0 && self::id( $user->ID ?? null ) === $current;
		}
		return empty( $user ) && 0 === $current;
	}

	/** A lesson model's body, '' when it has none. */
	private static function message( object $lesson ): string {
		$message = $lesson->message ?? '';
		return is_string( $message ) ? $message : '';
	}

	/** A positive integer ID from an int or a digit string; else 0. */
	private static function id( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		return is_string( $value ) && 1 === preg_match( self::ID, $value ) ? (int) $value : 0;
	}

	private static function not_found(): \WP_Error {
		return new \WP_Error( 'cueflag_fc_not_found', __( 'That lesson wasn’t found.', 'cueflag' ), array( 'status' => 404 ) );
	}
}
