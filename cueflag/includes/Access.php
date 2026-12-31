<?php
namespace Cueflag;

use Cueflag\Progress\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Resource-bound authorization (design §13 R1). Render mints references; every REST request opens
 * one, checks it was issued to this viewer, and re-runs the policy. Being logged in is not enough
 * and a nonce is not authorization: the nonce only lets WordPress tell us who the viewer is.
 *
 * Lifetimes (decision 33; signed added by U-4):
 * - a member's reference (`u` > 0): 12 h, and only that member's session can use it;
 * - a visitor's reference from a gated render (`g` = 1, e.g. a ?key= bypass link): 3 h;
 * - a visitor's reference to signed media (`s` = 1), on a post or not: 12 h (owner, 2026-12-16),
 *   so a saved copy of the page can't fetch tokens for ever. Signed pages are never page-cached,
 *   so nothing cached outlives it;
 * - a visitor's ungated reference on a post: no expiry, so cached public pages keep working;
 * - a visitor's reference outside any post: 7 days, as nothing else would retire it.
 *
 * cueflag_ref_ttl can shorten any of them. A signed reference that would outlive 12 h (none sealed
 * since U-4: an older one with no expiry, or a postless one of 7 days) is refused once with 410,
 * and so is an unsigned one the Mux cache now knows as signed: the client asks for a reload, and
 * the reloaded page mints one that expires. A page cache that kept pages from before the Mux API
 * was set up serves the same unsigned references to every visit, so each gets the 410 until the
 * cache is purged: purge the page cache after setting up the Mux API (the manual says so).
 *
 * Every reference on a post is retired by any edit of that post (`r`, its post_modified_gmt).
 *
 * What check() returns is all a route may use: the media key and the transcript and caption
 * descriptors come from the sealed claims, never from request parameters. The routes still read
 * them through Sources (and Captions) on every request, passing Resource::owner(), so a file that
 * has since become private is refused. Anything cached per request must be keyed by the
 * resource, never by the reference string, which differs on every render.
 */
final class Access {
	public const MEMBER_TTL = 12 * HOUR_IN_SECONDS;
	public const GATED_TTL  = 3 * HOUR_IN_SECONDS;
	public const LOOSE_TTL  = 7 * DAY_IN_SECONDS; // a visitor's reference with no post to bind to
	public const PURPOSES   = array( 'render', 'transcript', 'cues', 'playback', 'progress' );
	/** Seconds of clock difference between web servers that outlives_signed() allows. */
	public const SKEW       = 5 * MINUTE_IN_SECONDS;

	/** Whether mint() has logged a failure in this request. */
	private static bool $logged = false;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$logged = false;
	}

	/**
	 * A reference to $r for the current viewer, or null when one can't be sealed (claims too long
	 * or not UTF-8, or no libsodium or auth salt). Null is logged once per request; the caller
	 * renders without search or a transcript. Call can_view( …, 'render' ) first: minting doesn't.
	 */
	public static function mint( Resource $r ): ?string {
		$uid = get_current_user_id();
		self::guard( $r, $uid ); // even when sealing fails: the render is still gated or personal
		try {
			return Ref::seal( array(
				'p' => $r->post_id,
				'm' => $r->media,
				't' => $r->transcript,
				'c' => $r->captions,
				'u' => $uid,
				'x' => self::expiry( $r, $uid ),
				'r' => $r->post_id > 0 ? self::version( $r->post_id ) : 0,
				'g' => $r->gated ? 1 : 0,
				'k' => $r->scope,
				's' => $r->signed ? 1 : 0,
				'l' => $r->live ? 1 : 0,
			) );
		} catch ( \Exception $e ) { // Ref's own, and anything random_bytes() or sodium throw
			if ( ! self::$logged ) {
				self::$logged = true;
				// The class and Ref's own message only: never a claim's value.
				error_log( 'Cueflag: a reference could not be minted (' . get_class( $e ) . ': ' . $e->getMessage() . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return null;
		}
	}

	/**
	 * Call on every render of $r for $uid, whether or not it mints a reference (a denied, eager
	 * or failed render included): a gated render, or any render to a logged-in viewer, keeps the
	 * page out of page caches.
	 */
	public static function guard( Resource $r, int $uid ): void {
		if ( $r->gated || $uid > 0 ) {
			self::no_page_cache();
		}
	}

	/**
	 * Keeps this response out of page caches: DONOTCACHEPAGE is the convention LiteSpeed,
	 * WP Rocket, W3TC and Super Cache read. guard() calls it when a render needs it.
	 */
	public static function no_page_cache(): void {
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page cache plugins' shared name
	}

	/** Unix time, or 0 for none: only a visitor's ungated reference on a post may have none. */
	private static function expiry( Resource $r, int $uid ): int {
		$max = match ( true ) {
			$uid > 0          => self::MEMBER_TTL,
			$r->gated         => self::GATED_TTL,
			$r->signed        => self::MEMBER_TTL, // a visitor's signed reference: 12 h, postless too
			0 === $r->post_id => self::LOOSE_TTL,
			default           => 0,
		};
		/**
		 * A reference's lifetime in seconds. A filter can only shorten it: a member's (12 h), a
		 * gated (3 h), a signed (12 h) or a postless (7 days) reference keeps its default when the
		 * answer is 0 or longer, and a visitor's ungated, unsigned reference on a post (default 0,
		 * no expiry) takes any positive answer.
		 *
		 * @param int      $ttl
		 * @param Resource $resource
		 * @param int      $user_id
		 */
		$ttl = (int) apply_filters( 'cueflag_ref_ttl', $max, $r, $uid );
		if ( $ttl <= 0 ) {
			$ttl = $max;
		} elseif ( $max > 0 ) {
			$ttl = min( $ttl, $max );
		}
		return $ttl > 0 ? time() + $ttl : 0;
	}

	/**
	 * The resource, authorized for this viewer and purpose, or why not:
	 * 410 cueflag_bad_ref (also a schema 1 reference outside any post, and a signed one that
	 * would outlive 12 h), 410 cueflag_expired, 401 cueflag_login, 403 cueflag_wrong_user,
	 * 410 cueflag_stale (also an unsigned reference the Mux cache now knows as signed, when it
	 * would outlive a signed one), 403 cueflag_denied. Every 410 makes the client offer a reload.
	 */
	public static function check( string $ref, string $purpose, ?int $now = null ): Resource|\WP_Error {
		$c = Ref::open( $ref );
		if ( null === $c || ! self::consistent( $c ) ) {
			// 410 like expiry: after a salt change or a rotation, cached pages carry references that
			// won't open, and 410 makes the client offer a reload.
			return self::error( 'cueflag_bad_ref', __( 'This page is out of date. Reload it to continue.', 'cueflag' ), 410 );
		}
		if ( 1 === $c['v'] && 0 === $c['p'] ) {
			// Schema 1 outside any post: FluentCommunity lessons until 0.4.0, bound to no lesson
			// (P3-5). Retired: the reload mints a schema 2 reference bound to the lesson. Schema 1
			// on a post keeps working, so cached public pages don't break.
			return self::error( 'cueflag_bad_ref', __( 'This page is out of date. Reload it to continue.', 'cueflag' ), 410 );
		}
		$now = $now ?? time();
		if ( $c['x'] > 0 && $c['x'] <= $now ) {
			return self::error( 'cueflag_expired', __( 'This page has expired. Reload it to continue.', 'cueflag' ), 410 );
		}
		if ( 1 === $c['s'] && self::outlives_signed( $c['x'], $now ) ) {
			// Sealed before signed references expired in 12 h (a postless visitor's had 7 days):
			// once, the reload mints one that does.
			return self::error( 'cueflag_bad_ref', __( 'This page is out of date. Reload it to continue.', 'cueflag' ), 410 );
		}
		$uid = get_current_user_id();
		if ( $c['u'] > 0 && 0 === $uid ) {
			// Logged out, or the request came without its X-WP-Nonce (REST then runs as user 0).
			return self::error( 'cueflag_login', __( 'Log in again to load this.', 'cueflag' ), 401 );
		}
		if ( $c['u'] !== $uid ) {
			return self::error( 'cueflag_wrong_user', __( 'This page was loaded for another account. Reload it.', 'cueflag' ), 403 );
		}
		if ( $c['p'] > 0 && self::version( $c['p'] ) !== $c['r'] ) {
			// Edited since, or deleted.
			return self::error( 'cueflag_stale', __( 'This page has changed. Reload it to continue.', 'cueflag' ), 410 );
		}
		$resource = Resource::from_claims( $c );
		if ( ! $resource->signed && self::signed_since( $resource->media ) ) {
			// Handed out (s = 0) before Mux's answer was known, or before the Bunny library was made
			// private here: the signed rules apply, whatever the reference says. A reference that would outlive
			// a signed one (a visitor's with no expiry, or a postless one's 7 days) is stale: the
			// reload renders the signed player, with a reference that expires.
			if ( self::outlives_signed( $c['x'], $now ) ) {
				return self::error( 'cueflag_stale', __( 'This page has changed. Reload it to continue.', 'cueflag' ), 410 );
			}
			$resource = new Resource( $resource->post_id, $resource->media, $resource->transcript, $resource->captions, $resource->gated, true, $resource->scope, $resource->live );
		}
		if ( ! self::can_view( $resource, $uid, $purpose ) ) {
			return self::error( 'cueflag_denied', __( 'You don’t have access to this.', 'cueflag' ), 403 );
		}
		return $resource;
	}

	/** Whether a video is one that needs tokens, as far as this site knows now: Mux's cached policy, or the private Bunny library. */
	private static function signed_since( string $media_key ): bool {
		return 1 === preg_match( Store::MUX_KEY, $media_key )
			? in_array( Mux\Client::policy( substr( $media_key, 4 ) ), array( 'signed', 'drm' ), true )
			: Bunny\Signer::is_private( $media_key );
	}

	/**
	 * Claims mint() could have made. Only a visitor's ungated, unsigned reference on a post may
	 * lack an expiry (a member's, a gated or a signed one must expire, and a postless one has no
	 * `r` to retire it), and only a reference on a post carries a version. A signed one with no
	 * expiry was sealed before U-4's 12 hours: its 410 makes the client ask for a reload, once.
	 */
	private static function consistent( array $c ): bool {
		if ( 0 === $c['x'] && ( $c['u'] > 0 || 1 === $c['g'] || 0 === $c['p'] || 1 === $c['s'] ) ) {
			return false;
		}
		return $c['p'] > 0 || 0 === $c['r'];
	}

	/**
	 * Whether expiry $x (0: none) is later than a signed reference may last from $now (MEMBER_TTL),
	 * with SKEW to spare: a reference minted on one web server and checked on another whose clock
	 * runs a little behind is still one mint() made.
	 */
	private static function outlives_signed( int $x, int $now ): bool {
		return 0 === $x || $x > $now + self::MEMBER_TTL + self::SKEW;
	}

	/**
	 * WordPress's answer, then the filter's. The post must exist and not be password-protected
	 * (post_password_required() reads this request's cookie), and be publicly viewable, or
	 * readable by this logged-in viewer. Never `read_post` for a visitor: it refuses logged-out
	 * readers on published posts (design §8).
	 *
	 * The filter can refuse but can't open what WordPress refuses, so an integration that answers
	 * "is this a member?" can't expose a draft. It runs only when WordPress allows. Only a literal
	 * true allows: false, a WP_Error, null, 1 or anything else refuses.
	 *
	 * A signed resource needs one thing more, for every purpose: a post author with the site's
	 * minimum role (role_allows(); owner, 2026-12-24). Without it, anyone who can write a post could
	 * have tokens made for any signed ID they know. It is asked before the filter for the same
	 * reason as WordPress's checks: a callback that answers "is this a member?" can't undo it.
	 *
	 * Past that, a signed resource starts the filter at true like a public one (owner, 2026-12-16;
	 * an integration may refuse). Only a scoped resource starts it at false, and
	 * needs the true of the integration that owns the scope (R1). With no post (post_id 0) there
	 * is nothing for WordPress to check, so the filter's answer alone decides, from the same
	 * start. Core can't tell which callback said true: see the filter's own docblock.
	 */
	public static function can_view( Resource $r, int $user_id, string $purpose ): bool {
		if ( ! in_array( $purpose, self::PURPOSES, true ) ) {
			return false;
		}
		if ( $r->post_id > 0 && ! self::post_visible( $r->post_id, $user_id ) ) {
			return false;
		}
		if ( ! self::role_allows( $r ) ) {
			return false;
		}
		/**
		 * Whether this viewer may see this resource. Runs before render mints a reference (purpose
		 * "render") and on every REST request ("transcript", "cues", "playback": the tokens of
		 * signed media, "progress": a member reading or saving where they are in the video and
		 * what they've watched), and only when WordPress allows: the post exists, isn't password-protected,
		 * and is published or readable by this logged-in viewer. For signed media, only when the
		 * post's author has the site's minimum role too. Anything but a literal true
		 * refuses (false, a WP_Error, 1, null).
		 *
		 * Signed media ($resource->signed) starts at $allowed = true, as public media does: where
		 * WordPress lets this viewer see the post, and its author has the minimum role, Cueflag
		 * makes tokens for a signed ID. To keep a
		 * signed video to members, refuse it here (for every purpose, playback, transcript and
		 * cues included). Scoped resources ($resource->scope, e.g. "fc_lesson:12", which only the
		 * integration that owns the prefix can judge) start at $allowed = false and need a literal
		 * true. Core can't tell which callback answered, so a scope is only as safe as the least
		 * careful callback:
		 * - Answer only for what you own: your own scope prefix, or the signed media you sell.
		 * - For anything else, return $allowed unchanged (or refuse). Never a bare true: a callback
		 *   that returns true for "any logged-in member" also opens every fc_lesson:* scope to
		 *   every member, and overrides any earlier callback's refusal of a signed video.
		 * - Refusing is always safe. The last callback's answer stands, so to narrow another
		 *   integration's yes, refuse at a later priority.
		 *
		 * For a gated render ($resource->gated) to a visitor, core allows: a ?key= bypass link acts
		 * as membership for that page and visit. Check the gate's own rules here if you need to.
		 *
		 * Page caches: a visitor's (user 0) ungated render, denied or not, is cacheable, so the
		 * first visitor's answer is served to the next. An integration whose answer for user 0
		 * varies per request (a cookie, the IP, a token in the URL) must define DONOTCACHEPAGE
		 * itself, or call Access::no_page_cache(), when it answers.
		 *
		 * @param bool     $allowed  true (signed media included); false for a scoped resource, which
		 *                           needs a literal true from the integration that owns it
		 * @param Resource $resource post, media key, sources, `gated`, `signed`, `scope` ('' or
		 *                           an integration's "<name>:<id>"; FluentCommunity's is
		 *                           fc_lesson:<id>) and `live`, as resolved at render
		 * @param int      $user_id  0 for a visitor (a ?key= bypass renders as 0 too)
		 * @param string   $purpose  render | transcript | cues | playback | progress. An integration
		 *                           that allows a scoped resource for playback should allow it for
		 *                           progress too, or members' progress isn't saved.
		 */
		$default = '' === $r->scope;
		return true === apply_filters( 'cueflag_can_view', $default, $r, $user_id, $purpose );
	}

	/**
	 * Whether signed media may play in this post at all, whoever is watching: its author has the
	 * role in Settings → "Minimum role for signed videos", or a higher one. The author named on
	 * the post, now: not who edited it last, and a demoted author's posts stop too. A post with no
	 * author, or whose author is gone, has no role to show and doesn't pass.
	 *
	 * True for what this doesn't govern: unsigned media, a scoped resource (its integration
	 * decides who puts videos there), and one outside any post (a widget or a template, which only
	 * people who manage the site write).
	 */
	public static function role_allows( Resource $r ): bool {
		if ( ! $r->signed || '' !== $r->scope || $r->post_id <= 0 ) {
			return true;
		}
		$author = $r->owner();
		return null !== $author && user_can( $author, Settings::SIGNED_ROLES[ Settings::get()['signed_role'] ] );
	}

	/**
	 * Whether a video may play for whoever wrote this player into the page. role_allows() asks about the
	 * post's author, but a page also prints other people's text, and WordPress runs the shortcodes in it: a
	 * visitor's comment, another post's title, a synced pattern. So for a signed video the author of every
	 * post the player was written in needs the role too, and a player that can't be traced to one is refused.
	 *
	 * An unsigned one that Mux may yet call signed ($unknown) is asked about only when it wasn't written in
	 * the post itself: check() asks for that post's author's role once the answer is in, and can't ask for
	 * anyone else's.
	 *
	 * @param array{0: list<int>, 1: string}|null $by Origin::bind()'s: those posts (0 is unknown; none is the
	 *                                                site's own template or widget) and what printed it. null
	 *                                                for PHP code, which decides for itself
	 */
	public static function source_allows( Resource $r, ?array $by, bool $unknown = false ): bool {
		// Unsigned: all but the post itself. Outside any post there is no such one, and 0 is still unknown.
		$ask = null === $by || $r->signed ? $by[0] ?? array() : array_diff( $by[0], $r->post_id > 0 ? array( $r->post_id ) : array() );
		if ( null === $by || '' !== $r->scope || ( ! $r->signed && ( ! $unknown || ! $ask ) ) ) {
			return true;
		}
		$allowed = true;
		foreach ( $ask as $post ) {
			$author  = $post > 0 ? (int) get_post_field( 'post_author', $post ) : 0;
			$allowed = $allowed && $author > 0 && user_can( $author, Settings::SIGNED_ROLES[ Settings::get()['signed_role'] ] );
		}
		/**
		 * Whether a signed video may play in a player written in these posts. For a page builder or plugin
		 * that keeps shortcodes of its own and prints them in the content, which Cueflag can't tell from a
		 * visitor's text. Answer true only for a $printed_by that nobody but people you trust can write in.
		 *
		 * @param bool     $allowed
		 * @param int[]    $posts      the posts the player was written in; 0: unknown
		 * @param Resource $resource
		 * @param string   $printed_by the shortcode or block that prints it; 'php' for other code that runs in
		 *                             the content's filters; '' for text that may be anyone's, a comment's too
		 */
		return true === apply_filters( 'cueflag_signed_source_allowed', $allowed, $by[0], $r, $by[1] );
	}

	/** Whether Mux may yet say that this unsigned video is signed. */
	public static function may_be_signed( ?Media $media ): bool {
		return null !== $media && ! $media->signed && $media->is_mux() && ( $media->pending || Mux\Client::undecided( $media->playback_id ) );
	}

	/** WordPress's own answer: the post exists, needs no password now, and is published or readable by this logged-in viewer. */
	public static function post_visible( int $post_id, int $user_id ): bool {
		$post = get_post( $post_id );
		return $post && ! post_password_required( $post )
			&& ( is_post_publicly_viewable( $post ) || ( $user_id > 0 && user_can( $user_id, 'read_post', $post->ID ) ) );
	}

	/** The post's post_modified_gmt as Unix time; 0 when there's no such post. */
	private static function version( int $post_id ): int {
		return max( 0, (int) get_post_modified_time( 'U', true, $post_id ) );
	}

	private static function error( string $code, string $message, int $status ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
