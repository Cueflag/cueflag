<?php
namespace Cueflag\Mux;

use Cueflag\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * The block editor's Mux picker (plan Task 9, Q2; design §13 R7: browsing isn't embedding).
 * Registered by Rest::register() on its namespace, so Rest's handling applies to every answer:
 * no-store and noindex, DONOTCACHEPAGE, JSONP refused, foreign CORS dropped, no batching.
 *
 * - GET /cueflag/v1/mux/assets?cursor= lists the environment, so it needs more than editing
 *   posts: `edit_posts` and a literal true from `cueflag_can_browse_mux` (by default
 *   `edit_others_posts`: editors and administrators). Answers
 *   { items: [ { asset_id, title, duration, status, created_at, playback_ids: [ { id, policy } ] } ], next }.
 *   `next` is '' on the last page. A cursor holds `+`, `/` and `=`: send it percent-encoded
 *   (encodeURIComponent), as a raw `+` in a query string reads as a space and is refused.
 * - GET /cueflag/v1/mux/playback/{id} tells an author about the one ID they typed: `edit_posts`.
 *   Answers { policy, type, title, duration, status }.
 * - `duration` is seconds with one decimal, or null (unknown, or a live stream), on both routes.
 *   `created_at` is a Unix time (0 when Mux gave none).
 * - Titles are Mux's plain text, NOT HTML-escaped (JSON is safe to send). A consumer must render
 *   them as text only (a text node, React's children), never as HTML.
 * - Only these keys leave: each answer is rebuilt from an allow-list here, whatever Client or its
 *   cache holds. Never the credentials, their hint or environment, a Mux error body or header.
 *
 * Malformed params (a cursor or ID outside its pattern) get WordPress's own 400
 * rest_invalid_param, which it decides before the permission check: a visitor with a bad cursor
 * sees 400, not 401. That's acceptable: the patterns are static and public, and nothing runs
 * (no capability check, cache read or request) before the refusal. The callbacks check again.
 *
 * Who: a visitor 401 cueflag_login (REST cookie auth needs the X-WP-Nonce, so a cookie without
 * one is a visitor), anyone else without the capability 403 cueflag_forbidden. Then no
 * credentials: 503 cueflag_mux_off, asking nothing. Mux's failures become fixed codes and messages
 * (STATUS; Client::message()).
 *
 * Per-user limits: any author can send fresh IDs, and each one that misses the cache costs up to
 * two of the environment's GETs (100 in a bucket, shared with the site's background lookups); an
 * empty bucket holds every request for the environment (Client's 429 hold). So a user may make
 * LOOKUPS lookups that ask Mux, and PAGES page fetches that ask Mux, per WINDOW seconds; answers
 * from the cache (Client::would_request(), which schedules nothing) don't count. Over the limit:
 * 429 cueflag_mux_slow_down with Retry-After. A fixed window in a transient per user and kind
 * (cueflag_mux__user_<kind>_<user ID>, removed with the rest by uninstall). Not atomic: a race
 * may let a few extra through, which is harmless.
 */
final class PickerRoutes {
	public const ASSETS   = '/mux/assets';
	public const PLAYBACK = '/mux/playback/(?P<id>[A-Za-z0-9]{1,128})';

	/** Lookups that ask Mux, per user per WINDOW. */
	public const LOOKUPS = 30;
	/** Asset pages fetched from Mux, per user per WINDOW. */
	public const PAGES = 20;
	public const WINDOW = 5 * MINUTE_IN_SECONDS;
	/** Retry-After, in seconds, when Mux itself is rate limiting (Client's hold lasts 20 s to an hour). */
	public const MUX_RETRY = 60;

	/** Client::last_error() code => [ REST code, HTTP status ]. */
	private const STATUS = array(
		'unauthorized'   => array( 'cueflag_mux_unauthorized', 502 ),
		'forbidden'      => array( 'cueflag_mux_forbidden', 502 ),
		'not_found'      => array( 'cueflag_mux_not_found', 404 ),
		'rate_limited'   => array( 'cueflag_mux_rate_limited', 503 ),
		'unavailable'    => array( 'cueflag_mux_unavailable', 504 ),
		'bad_response'   => array( 'cueflag_mux_bad_response', 502 ),
		'bad_cursor'     => array( 'cueflag_mux_bad_cursor', 400 ),
		'not_configured' => array( 'cueflag_mux_off', 503 ),
	);

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		register_rest_route(
			Rest::NS,
			self::ASSETS,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'browse' ),
				'permission_callback' => array( self::class, 'permit_browse' ),
				'args'                => array(
					'cursor' => array(
						'type'              => 'string',
						'required'          => false,
						// '' (?cursor=) is the first page, as no cursor is.
						'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && ( '' === $value || 1 === preg_match( Client::CURSOR, $value ) ),
					),
				),
			)
		);
		register_rest_route(
			Rest::NS,
			self::PLAYBACK,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'lookup' ),
				'permission_callback' => array( self::class, 'permit_lookup' ),
				'args'                => array(
					'id' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( Client::ID, $value ),
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may browse the Mux library: `edit_posts`, and a literal true from
	 * `cueflag_can_browse_mux`. Also the editor's `mux.browse` (Block::editor_data()).
	 */
	public static function can_browse(): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		/**
		 * Whether this user may list the site's Mux library in the block editor's picker. Only a
		 * literal true allows it, and never for someone who can't edit posts. Anyone who can edit
		 * posts may still look up an ID they typed.
		 *
		 * On multisite, credentials from wp-config.php (not ones saved in Settings) are shared by the whole network, so by
		 * default an editor on any subsite can list the whole Mux environment. Narrow it here (by
		 * blog or user), or give each site its own token, or none, with `cueflag_mux_credentials`.
		 *
		 * @param bool $allowed whether they can edit others' posts (editors and administrators)
		 * @param int  $user_id the current user
		 */
		return true === apply_filters( 'cueflag_can_browse_mux', current_user_can( 'edit_others_posts' ), get_current_user_id() );
	}

	/** permission_callback for /mux/assets. */
	public static function permit_browse( \WP_REST_Request $request ): true|\WP_Error {
		return self::permit( $request, self::can_browse() );
	}

	/** permission_callback for /mux/playback/{id}. */
	public static function permit_lookup( \WP_REST_Request $request ): true|\WP_Error {
		return self::permit( $request, current_user_can( 'edit_posts' ) );
	}

	private static function permit( \WP_REST_Request $request, bool $allowed ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to use the Mux library.', 'cueflag' ), array( 'status' => 401 ) );
		}
		if ( ! $allowed ) {
			return new \WP_Error( 'cueflag_forbidden', __( 'You can’t use this part of the Mux library.', 'cueflag' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** GET /mux/assets: one page of the library, trimmed to the allow-list. */
	public static function browse( \WP_REST_Request $request ): \WP_REST_Response {
		$cursor = $request->get_param( 'cursor' ) ?? '';
		if ( ! is_string( $cursor ) || ( '' !== $cursor && 1 !== preg_match( Client::CURSOR, $cursor ) ) ) {
			return self::fail( 'bad_cursor' );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		if ( Client::would_request_page( $cursor ) ) {
			$wait = self::spend( 'assets', self::PAGES );
			if ( $wait > 0 ) {
				return self::slow_down( $wait );
			}
		}
		$page = Client::assets( $cursor );
		if ( $page instanceof \WP_Error ) {
			// A missing asset list is no "no such video": something about the request was wrong.
			return self::fail( 'not_found' === $page->get_error_code() ? 'bad_response' : (string) $page->get_error_code() );
		}
		$items = array();
		foreach ( is_array( $page['items'] ?? null ) ? $page['items'] : array() as $asset ) {
			$item = is_array( $asset ) ? self::item( $asset ) : null;
			if ( $item ) {
				$items[] = $item;
			}
		}
		$next = $page['next'] ?? '';
		return Rest::respond(
			array(
				'items' => $items,
				'next'  => is_string( $next ) && 1 === preg_match( Client::CURSOR, $next ) ? $next : '',
			)
		);
	}

	/** GET /mux/playback/{id}: what Mux says this one ID is. */
	public static function lookup( \WP_REST_Request $request ): \WP_REST_Response {
		$id = $request->get_url_params()['id'] ?? ''; // the path only: a query string can't override it
		if ( ! is_string( $id ) || 1 !== preg_match( Client::ID, $id ) ) {
			return Rest::respond( new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) ) );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		if ( Client::would_request( $id ) ) {
			$wait = self::spend( 'lookup', self::LOOKUPS );
			if ( $wait > 0 ) {
				return self::slow_down( $wait );
			}
		}
		$answer = Client::lookup( $id );
		if ( null === $answer ) {
			return self::fail( '' === Client::last_error() ? 'bad_response' : Client::last_error() );
		}
		// Kept even when last_error() is set: that's Client's last good answer, still true enough.
		$ds = $answer['duration_ds'] ?? null;
		return Rest::respond(
			array(
				'policy'   => self::text( $answer['policy'] ?? '' ),
				'type'     => self::text( $answer['type'] ?? '' ),
				'title'    => self::text( $answer['title'] ?? '' ),
				'duration' => is_int( $ds ) && $ds > 0 ? round( $ds / 10, 1 ) : null,
				'status'   => self::text( $answer['status'] ?? '' ),
			)
		);
	}

	/** One asset, rebuilt from the allow-list; null when its ID isn't one. */
	private static function item( array $asset ): ?array {
		$id = $asset['asset_id'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( Client::ID, $id ) ) {
			return null;
		}
		$ids = array();
		foreach ( is_array( $asset['playback_ids'] ?? null ) ? $asset['playback_ids'] : array() as $pb ) {
			if ( is_array( $pb ) && is_string( $pb['id'] ?? null ) && 1 === preg_match( Client::ID, $pb['id'] ) && is_string( $pb['policy'] ?? null ) ) {
				$ids[] = array( 'id' => $pb['id'], 'policy' => $pb['policy'] );
			}
		}
		$duration = $asset['duration'] ?? null;
		return array(
			'asset_id'     => $id,
			'title'        => self::text( $asset['title'] ?? '' ),
			'duration'     => ( is_int( $duration ) || is_float( $duration ) ) && $duration > 0 ? round( (float) $duration, 1 ) : null,
			'status'       => self::text( $asset['status'] ?? '' ),
			'created_at'   => is_int( $asset['created_at'] ?? null ) ? $asset['created_at'] : 0,
			'playback_ids' => $ids,
		);
	}

	private static function text( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Takes one from this user's budget of $kind: 0 when allowed, else the seconds until the
	 * window ends. Also the Captions panel's limits (TrackRoutes) and the video upload's
	 * (UploadRoutes), each kind a budget of its own.
	 */
	public static function spend( string $kind, int $max ): int {
		$key    = 'cueflag_mux__user_' . $kind . '_' . get_current_user_id();
		$now    = time();
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! is_int( $window['until'] ?? null ) || ! is_int( $window['n'] ?? null ) || $window['until'] <= $now ) {
			$window = array( 'n' => 0, 'until' => $now + self::WINDOW );
		}
		if ( $window['n'] >= $max ) {
			return max( 1, min( self::WINDOW, $window['until'] - $now ) );
		}
		++$window['n'];
		set_transient( $key, $window, max( 1, $window['until'] - $now ) );
		return 0;
	}

	private static function slow_down( int $wait ): \WP_REST_Response {
		$response = Rest::respond( new \WP_Error( 'cueflag_mux_slow_down', __( 'Too many Mux lookups. Try again in a few minutes.', 'cueflag' ), array( 'status' => 429 ) ) );
		$response->header( 'Retry-After', (string) $wait );
		return $response;
	}

	/** A Client code as its fixed REST error: never Mux's words. */
	private static function fail( string $code ): \WP_REST_Response {
		[ $rest, $status ] = self::STATUS[ $code ] ?? self::STATUS['bad_response'];
		$message           = 'not_configured' === $code ? __( 'The Mux API isn’t set up on this site.', 'cueflag' ) : Client::message( $code );
		$response          = Rest::respond( new \WP_Error( $rest, $message, array( 'status' => $status ) ) );
		if ( 'rate_limited' === $code ) {
			$response->header( 'Retry-After', (string) self::MUX_RETRY );
		}
		return $response;
	}
}
