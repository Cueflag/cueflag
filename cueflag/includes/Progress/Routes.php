<?php
namespace Cueflag\Progress;

use Cueflag\Access;
use Cueflag\Resource;
use Cueflag\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * GET and POST /cueflag/v1/progress/{ref} (design §6 "Progress"; R1, R2, R4, R5). Registered by
 * Rest::register() on its namespace, so Rest's handling applies to every answer: no-store and
 * noindex headers, DONOTCACHEPAGE, JSONP refused, foreign CORS dropped, no batching.
 *
 * Who and what come from the session and the player's sealed reference only, authorized afresh
 * with purpose `progress` (Access::check(), which runs WordPress's answer and cueflag_can_view,
 * so a lesson's reference is FluentCommunity's to allow). Members only: a visitor keeps progress
 * in the browser (plan Q6) and gets 401. A live reference, or one with no video Store keeps
 * progress for, is 404.
 *
 * POST takes a report, JSON or form-encoded (navigator.sendBeacon() sends
 * application/x-www-form-urlencoded with `_wpnonce` and `data`, the JSON; WordPress's cookie
 * check reads `_wpnonce` from $_REQUEST, which wp_magic_quotes() makes $_GET + $_POST, so a
 * beacon authenticates like fetch() with X-WP-Nonce):
 *
 *     { "base": int, "position": number|null, "duration": number|null,
 *       "ranges": [[start, end], …], "ended": bool }
 *
 * in seconds. `base` is required; the rest may be left out or null. Nothing else is read: no completion,
 * watched seconds, user or media. Policy::merge() decides what's saved and credited, with the
 * server's clock, inside Store::write(). The body is capped at MAX_BODY bytes, by its declared
 * length and by what was read, before it's decoded. Ranges are parsed against the 12 h ceiling
 * and clipped to the known duration by the merge, so a client whose media runs a little longer
 * than Mux says loses only the overhang, not the whole report.
 *
 * Both answer { version, position, duration, watched, completed, ranges } in seconds, one
 * decimal. There is no rate limit here (P4-15): the credit clock bounds what a flood can credit.
 */
final class Routes {
	/** Bytes of request body, beacons included. */
	public const MAX_BODY = 16384;

	/** json_decode() depth: the report, its ranges, a pair, and a little room for keys we ignore. */
	private const DEPTH = 6;

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		register_rest_route(
			Rest::NS,
			'/progress/' . Rest::REF,
			array(
				array(
					'methods'             => 'GET', // HEAD is answered by the GET handler
					'callback'            => array( self::class, 'read' ),
					'permission_callback' => array( self::class, 'permit' ),
					'args'                => Rest::ref_args(),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'write' ),
					'permission_callback' => array( self::class, 'permit' ),
					'args'                => Rest::ref_args(),
				),
			)
		);
	}

	/**
	 * permission_callback: true, or why not: 401 cueflag_login (a visitor), Access::check()'s
	 * errors for purpose `progress`, 404 cueflag_no_progress (live, or no video progress is kept
	 * for), 403 cueflag_history_off (this member's watch history is off: a page opened before it was
	 * stops reporting), 503 cueflag_progress_off (the table isn't installed). The policy runs once per request
	 * (Rest memoizes it), however often this is asked.
	 */
	public static function permit( \WP_REST_Request $request ): true|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to save your progress.', 'cueflag' ), array( 'status' => 401 ) );
		}
		// Before the reference: a page left open until it expired must hear this too, and forget what it noted.
		if ( ! History::on( get_current_user_id() ) ) {
			return new \WP_Error( 'cueflag_history_off', __( 'Your watch history is off, so progress isn’t saved.', 'cueflag' ), array( 'status' => 403 ) );
		}
		$r = Rest::resource( $request, 'progress' );
		if ( $r instanceof \WP_Error ) {
			return $r;
		}
		if ( $r->live || '' === Store::media_key( $r->media ) ) {
			return new \WP_Error( 'cueflag_no_progress', __( 'Progress isn’t kept for this video.', 'cueflag' ), array( 'status' => 404 ) );
		}
		if ( ! Schema::ready() ) {
			return new \WP_Error( 'cueflag_progress_off', __( 'Progress isn’t being saved on this site right now.', 'cueflag' ), array( 'status' => 503 ) );
		}
		return true;
	}

	/** GET: this member's row for the reference's video, or a blank one (version 0). Writes nothing. */
	public static function read( \WP_REST_Request $request ): \WP_REST_Response {
		$r = self::resource( $request );
		if ( $r instanceof \WP_Error ) {
			return Rest::respond( $r );
		}
		try {
			$row = Store::get( get_current_user_id(), Store::media_key( $r->media ) ) ?? Policy::blank();
		} catch ( \Throwable ) { // the store's own failures, and anything a database drop-in throws
			return Rest::respond( self::failed() );
		}
		return Rest::respond( self::payload( $row ) );
	}

	/** POST: merge a report into this member's row. */
	public static function write( \WP_REST_Request $request ): \WP_REST_Response {
		$r = self::resource( $request );
		if ( $r instanceof \WP_Error ) {
			return Rest::respond( $r );
		}
		$report = self::report( $request ); // before any database call
		if ( $report instanceof \WP_Error ) {
			return Rest::respond( $report );
		}
		$key = Store::media_key( $r->media );
		$mux = self::mux_duration( $key, $r );
		$now = time();
		try {
			$row = Store::write( get_current_user_id(), $key, static fn( array $stored ): array => Policy::merge( $stored, $report, $mux, $now ) );
		} catch ( \Throwable $e ) { // the store's own failures, and anything a database drop-in throws
			return Rest::respond( $e instanceof \RuntimeException && Store::BUSY === $e->getCode() ? self::busy() : self::failed() );
		}
		return Rest::respond( self::payload( $row ) );
	}

	/**
	 * A row as the routes answer it: seconds with one decimal; `completed` whether completed_at is
	 * set (Policy's 95 %, not a lesson's threshold).
	 *
	 * @return array{version: int, position: float, duration: float, watched: float, completed: bool, ranges: list<array{0: float, 1: float}>}
	 */
	public static function payload( array $row ): array {
		$seconds = static fn( mixed $ds ): float => round( (int) $ds / 10, 1 );
		return array(
			'version'   => (int) $row['version'],
			'position'  => $seconds( $row['position_ds'] ),
			'duration'  => $seconds( $row['duration_ds'] ),
			'watched'   => $seconds( $row['watched_ds'] ),
			'completed' => null !== $row['completed_at'],
			'ranges'    => array_map( static fn( array $r ): array => array( $seconds( $r[0] ), $seconds( $r[1] ) ), Ranges::union( (array) $row['ranges'] ) ),
		);
	}

	/** The authorized resource (permit() again: memoized), or why not. */
	private static function resource( \WP_REST_Request $request ): Resource|\WP_Error {
		$allowed = self::permit( $request );
		return $allowed instanceof \WP_Error ? $allowed : Rest::resource( $request, 'progress' );
	}

	/**
	 * The report, in Policy's terms (deciseconds), or 400 cueflag_bad_progress: a body over
	 * MAX_BODY (declared or read), a content type other than JSON or form-encoded, a form without
	 * a `data` string, JSON that isn't an object, or a field of the wrong type.
	 *
	 * @return array{base: int, position_ds: ?int, duration_ds: ?int, ranges: list<array{0: int, 1: int}>, ended: bool}|\WP_Error
	 */
	private static function report( \WP_REST_Request $request ): array|\WP_Error {
		$length = $request->get_header( 'content_length' );
		if ( null !== $length && ( ! ctype_digit( $length ) || strlen( $length ) > 9 || (int) $length > self::MAX_BODY ) ) {
			return self::bad();
		}
		$body = $request->get_body();
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BODY ) {
			return self::bad();
		}
		$type = $request->get_content_type()['value'] ?? '';
		if ( 'application/x-www-form-urlencoded' === $type ) {
			$json = $request->get_body_params()['data'] ?? null;
		} elseif ( $request->is_json_content_type() ) {
			$json = $body;
		} else {
			return self::bad();
		}
		if ( ! is_string( $json ) || '' === $json || strlen( $json ) > self::MAX_BODY ) {
			return self::bad();
		}
		$raw = json_decode( $json, true, self::DEPTH );
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return self::bad();
		}
		$base     = $raw['base'] ?? null;
		$position = self::seconds( $raw, 'position' );
		$duration = self::seconds( $raw, 'duration' );
		$ranges   = isset( $raw['ranges'] ) ? Ranges::parse( $raw['ranges'], Policy::MAX_DURATION_DS ) : array(); // absent or null: none
		$ended    = $raw['ended'] ?? false;
		if ( ! is_int( $base ) || $base < 0 || false === $position || false === $duration || null === $ranges || ! is_bool( $ended ) ) {
			return self::bad();
		}
		return array(
			'base'        => $base,
			'position_ds' => $position,
			'duration_ds' => $duration,
			'ranges'      => $ranges,
			'ended'       => $ended,
		);
	}

	/** A field in seconds as deciseconds: null when absent or null, false when it isn't a non-negative number. */
	private static function seconds( array $raw, string $key ): int|false|null {
		if ( ! isset( $raw[ $key ] ) ) {
			return null;
		}
		return Ranges::to_ds( $raw[ $key ] ) ?? false;
	}

	/**
	 * The video's duration from Mux, in deciseconds, or null when not known. Until Mux\Client
	 * (Tasks 7 and 8) answers it from its cache, nothing does, and Policy pins the client's.
	 *
	 * @return int|null between Policy::MIN_DURATION_DS and MAX_DURATION_DS
	 */
	private static function mux_duration( string $key, Resource $resource ): ?int {
		/**
		 * The video's duration as Mux knows it, in deciseconds (an int), or null for unknown. Read on
		 * every progress write; answer from a cache, never with a request to Mux. Anything but an int
		 * between 1 s and 12 h counts as unknown.
		 *
		 * @param int|null $duration_ds null
		 * @param string   $media_key   "mux:<playback ID>", or another of Store::KEY's
		 * @param Resource $resource    the reference's, as sealed at render
		 */
		$ds = apply_filters( 'cueflag_progress_mux_duration', null, $key, $resource );
		return is_int( $ds ) && $ds >= Policy::MIN_DURATION_DS && $ds <= Policy::MAX_DURATION_DS ? $ds : null;
	}

	private static function bad(): \WP_Error {
		return new \WP_Error( 'cueflag_bad_progress', __( 'This progress report couldn’t be read.', 'cueflag' ), array( 'status' => 400 ) );
	}

	private static function busy(): \WP_Error {
		return new \WP_Error( 'cueflag_busy', __( 'Still saving. Try again in a moment.', 'cueflag' ), array( 'status' => 503 ) );
	}

	private static function failed(): \WP_Error {
		return new \WP_Error( 'cueflag_progress_error', __( 'Progress couldn’t be saved or loaded. Try again later.', 'cueflag' ), array( 'status' => 500 ) );
	}
}
