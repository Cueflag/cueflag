<?php
namespace Cueflag\Mux;

use Cueflag\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * The block editor's Captions panel (captions plan Task 5; the owner's answers Q5 and Q7): a Mux
 * video's subtitle tracks, listed, added and deleted through Tracks. Registered by Rest::register()
 * on its namespace, so Rest's handling applies to every answer: `private, no-store` and noindex,
 * DONOTCACHEPAGE, JSONP refused, foreign CORS dropped, no batching.
 *
 * - GET /cueflag/v1/mux/tracks/{playback_id}?post= lists them: `edit_posts`, as the picker's
 *   single-ID lookup. When Tracks::has_pending() says a track the site added may still be
 *   processing (or a second flush of the cached captions is due), Tracks::check() runs first, so
 *   the panel's polling moves the pending checks along. Answers
 *   { tracks: [ { id, name, language_code, closed_captions, status, origin, passthrough? } ],
 *     can_add, live, write, can_edit }.
 *   `write` is 'yes', 'no' or 'unknown' (Client::write_access(): the first list may ask Mux once).
 *   `can_edit` is TrackPolicy::can_edit( post ) for the current user (false without a post): only
 *   what the panel shows. `post` is optional here.
 * - POST /cueflag/v1/mux/tracks/{playback_id} with a JSON body { post, files: [ { attachment,
 *   language, name, sdh?, replace?, keep_both? } ] } adds them (Tracks::add()):
 *   TrackPolicy::can_edit( post ). Sending a file also needs `read_post` on its attachment for the
 *   current user: Tracks::add() runs TrackPolicy::file() on every file, which checks it
 *   (Sources::vet_attachment() with the current user as owner), before anything about that file is
 *   sent or deleted. Answers { results: [ { attachment, ok, code, message, track?: { id, status },
 *   deleted?: [ id ], tracks?: [ track ], cause? } ] }, one per file in order: a file's refusal is
 *   its result, not the request's.
 * - DELETE /cueflag/v1/mux/tracks/{playback_id}/{track_id}?post= deletes one of the video's text
 *   tracks (Tracks::delete()): TrackPolicy::can_edit( post ). Answers { deleted: true, id }.
 *
 * can_edit() isn't bound to the video: a new block may not be saved yet, so nothing ties the
 * playback ID to the post. Anyone who passes it may change captions on any video in the
 * environment. That's acceptable under the filter's default (`edit_others_posts`: editors and
 * administrators); the filter's documentation says so (captions plan Task 9).
 *
 * Arguments are validated by schema before the permission check (WordPress's 400
 * rest_invalid_param or rest_missing_callback_param; nothing runs before it): IDs by Client::ID,
 * `post` a positive integer (digits from a query string), and `files` by the rules Tracks::add()
 * applies itself (Tracks::files(): 1 to MAX_FILES files; `language` by Client::LANGUAGE; `name` 1
 * to NAME_MAX characters of plain text, trimmed; `sdh` and `keep_both` booleans; `replace` at most
 * MAX_REPLACE track IDs), so the route never contradicts it. The callbacks check again. IDs come
 * from the path only: for a GET, WordPress lets the query string override a URL parameter.
 *
 * Who: a visitor 401 cueflag_login, anyone else without the capability 403 cueflag_forbidden. Then
 * no credentials: 503 cueflag_mux_off, asking nothing. Failures become fixed codes and messages
 * (STATUS; Tracks::message(), Client::message()): never Mux's words. Answers are rebuilt here from
 * allow-lists, whatever Tracks returns; a result's message is the fixed one for its code (a
 * message naming a track becomes its code's plain one: the editor has the list).
 *
 * Per-user limits (as the picker's, P2-13; PickerRoutes::spend(), a fixed window of
 * PickerRoutes::WINDOW): LISTS lists, ADDS adds and DELETES deletes per user, each counted whether
 * or not it asks Mux, after the permission and credentials checks. Over the limit: 429
 * cueflag_mux_slow_down with Retry-After. Mux's own 429 (or Client's hold after one) is 503
 * cueflag_mux_rate_limited with Retry-After MUX_RETRY. A POST answer (200) where a file's code or
 * cause is rate_limited carries Retry-After MUX_RETRY too. The busy answer (409 cueflag_mux_busy,
 * another change to the asset is running) says Retry-After BUSY_RETRY.
 *
 * Nothing here runs during a page render: these are REST routes the block editor calls.
 */
final class TrackRoutes {
	public const TRACKS = '/mux/tracks/(?P<playback_id>[A-Za-z0-9]{1,128})';
	public const TRACK  = '/mux/tracks/(?P<playback_id>[A-Za-z0-9]{1,128})/(?P<track_id>[A-Za-z0-9]{1,128})';

	/** Lists per user per PickerRoutes::WINDOW (the panel polls every 5 s for up to 3 minutes after an add: 120 leaves room for two tabs). */
	public const LISTS = 120;
	/** Adds (requests, of up to Tracks::MAX_FILES files each) per user per window. */
	public const ADDS = 10;
	/** Deletes per user per window. */
	public const DELETES = 20;
	/** Retry-After, in seconds, when Mux itself is rate limiting. */
	public const MUX_RETRY = PickerRoutes::MUX_RETRY;
	/** Retry-After, in seconds, when another change to the asset holds its lock. */
	public const BUSY_RETRY = 5;

	/** A positive integer as JSON or a query string gives it: at most 18 digits, as TranscriptChapters'. */
	private const POST_ID = '/^[1-9][0-9]{0,17}$/D';
	/** A track's status as Client lists it. */
	private const STATUS_SHAPE = '/^[a-z_]{1,32}$/D';
	private const ORIGINS      = array( 'cueflag', 'generated', 'embedded', 'other' );
	private const ACCESS       = array( 'yes', 'no', 'unknown' );

	/** A code from Client or Tracks => [ REST code, HTTP status ]. */
	private const STATUS = array(
		'not_configured'  => array( 'cueflag_mux_off', 503 ),
		'unauthorized'    => array( 'cueflag_mux_unauthorized', 502 ),
		'forbidden'       => array( 'cueflag_mux_forbidden', 502 ),
		'not_found'       => array( 'cueflag_mux_not_found', 404 ),
		'rate_limited'    => array( 'cueflag_mux_rate_limited', 503 ),
		'unavailable'     => array( 'cueflag_mux_unavailable', 504 ),
		'bad_response'    => array( 'cueflag_mux_bad_response', 502 ),
		'read_only'       => array( 'cueflag_mux_read_only', 403 ),
		'rejected'        => array( 'cueflag_mux_rejected', 422 ),
		'bad_track'       => array( 'cueflag_mux_bad_track', 400 ),
		'not_allowed'     => array( 'cueflag_forbidden', 403 ),
		'bad_request'     => array( 'cueflag_bad_request', 400 ),
		'busy'            => array( 'cueflag_mux_busy', 409 ),
		'live_stream'     => array( 'cueflag_mux_live_stream', 409 ),
		'not_ready'       => array( 'cueflag_mux_not_ready', 409 ),
		'asset_errored'   => array( 'cueflag_mux_asset_errored', 409 ),
		'track_not_found' => array( 'cueflag_mux_track_not_found', 404 ),
	);

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		$playback = self::id_arg( __( 'The Mux playback ID of the video.', 'cueflag' ) );
		$post     = array(
			'description'       => __( 'The post being edited.', 'cueflag' ),
			'type'              => 'integer',
			'minimum'           => 1,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::post_id( $value ) > 0,
		);
		register_rest_route(
			Rest::NS,
			self::TRACKS,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'list' ),
					'permission_callback' => array( self::class, 'permit_list' ),
					'args'                => array(
						'playback_id' => $playback,
						'post'        => $post + array( 'required' => false ),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'add' ),
					'permission_callback' => array( self::class, 'permit_edit' ),
					'args'                => array(
						'playback_id' => $playback,
						'post'        => $post + array( 'required' => true ),
						'files'       => self::files_arg(),
					),
				),
			)
		);
		register_rest_route(
			Rest::NS,
			self::TRACK,
			array(
				'methods'             => 'DELETE',
				'callback'            => array( self::class, 'delete' ),
				'permission_callback' => array( self::class, 'permit_edit' ),
				'args'                => array(
					'playback_id' => $playback,
					'track_id'    => self::id_arg( __( 'The Mux ID of the track to delete.', 'cueflag' ) ),
					'post'        => $post + array( 'required' => true ),
				),
			)
		);
	}

	private static function id_arg( string $description ): array {
		return array(
			'description'       => $description,
			'type'              => 'string',
			'required'          => true,
			// WordPress calls this with ( $value, $request, $param ).
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( Client::ID, $value ),
		);
	}

	/**
	 * The `files` argument: its schema says what each file holds; the validation is Tracks'
	 * own (Tracks::files()), so the route accepts exactly what Tracks::add() will.
	 */
	private static function files_arg(): array {
		return array(
			'description'       => __( 'The captions files to send, each with its language and name.', 'cueflag' ),
			'type'              => 'array',
			'required'          => true,
			'minItems'          => 1,
			'maxItems'          => Tracks::MAX_FILES,
			'items'             => array(
				'type'       => 'object',
				'properties' => array(
					'attachment' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'language'   => array(
						'description' => __( 'A BCP 47 language tag, such as en or pt-BR.', 'cueflag' ),
						'type'        => 'string',
						'required'    => true,
					),
					'name'       => array(
						'description' => __( 'The track’s name: plain text, 1 to 64 characters once trimmed.', 'cueflag' ),
						'type'        => 'string',
						'required'    => true,
					),
					'sdh'        => array( 'type' => 'boolean' ),
					'replace'    => array(
						'type'     => 'array',
						'maxItems' => Tracks::MAX_REPLACE,
						'items'    => array( 'type' => 'string' ),
					),
					'keep_both'  => array( 'type' => 'boolean' ),
				),
			),
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_array( $value ) && null !== Tracks::files( $value ),
		);
	}

	/** permission_callback for GET: `edit_posts`. */
	public static function permit_list( \WP_REST_Request $request ): true|\WP_Error {
		return self::permit( $request, static fn(): bool => current_user_can( 'edit_posts' ) );
	}

	/** permission_callback for POST and DELETE: TrackPolicy::can_edit() for the request's `post`. */
	public static function permit_edit( \WP_REST_Request $request ): true|\WP_Error {
		return self::permit( $request, static fn(): bool => TrackPolicy::can_edit( self::post_id( $request->get_param( 'post' ) ) ) );
	}

	/** @param callable(): bool $allowed asked only for a logged-in user */
	private static function permit( \WP_REST_Request $request, callable $allowed ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return self::bad_request();
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to change captions.', 'cueflag' ), array( 'status' => 401 ) );
		}
		if ( ! $allowed() ) {
			return new \WP_Error( 'cueflag_forbidden', Tracks::message( 'not_allowed' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/** GET: the video's tracks, after the pending checks when there are any. */
	public static function list( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = self::path_id( $request, 'playback_id' );
		$post = $request->get_param( 'post' );
		if ( null === $id || ( null !== $post && self::post_id( $post ) <= 0 ) ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'tracks', self::LISTS );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		// The asset, through the lookup cache (Tracks::list() reads the same entry): a playback ID's
		// asset never changes. A failure here is list()'s to report.
		$info  = Client::lookup( $id );
		$asset = is_array( $info ) && 'asset' === ( $info['type'] ?? null ) ? ( $info['asset_id'] ?? null ) : null;
		if ( is_string( $asset ) && Tracks::has_pending( $asset ) ) {
			Tracks::check( $asset ); // under the asset's lock; busy, held or failed leaves the list as it is
		}
		$list = Tracks::list( $id );
		if ( $list instanceof \WP_Error ) {
			return self::fail( (string) $list->get_error_code() );
		}
		$write = $list['write'] ?? null;
		return Rest::respond(
			array(
				'tracks'   => self::tracks( $list['tracks'] ?? null ),
				'can_add'  => true === ( $list['can_add'] ?? null ),
				'live'     => true === ( $list['live'] ?? null ),
				'write'    => in_array( $write, self::ACCESS, true ) ? $write : 'unknown',
				'can_edit' => null !== $post && TrackPolicy::can_edit( self::post_id( $post ) ),
			)
		);
	}

	/** POST: sends the files (Tracks::add()), and answers each file's result. */
	public static function add( \WP_REST_Request $request ): \WP_REST_Response {
		$id    = self::path_id( $request, 'playback_id' );
		$post  = self::post_id( $request->get_param( 'post' ) );
		$files = $request->get_param( 'files' );
		if ( null === $id || $post <= 0 || ! is_array( $files ) || null === Tracks::files( $files ) ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'track_add', self::ADDS );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		// Tracks::add() runs TrackPolicy::can_edit() again, and TrackPolicy::file() (read_post on the
		// attachment, for the current user) on every file before anything about it is sent.
		$added = Tracks::add( $post, $id, $files );
		if ( $added instanceof \WP_Error ) {
			return self::fail( (string) $added->get_error_code() );
		}
		$results = array();
		foreach ( is_array( $added['results'] ?? null ) ? $added['results'] : array() as $result ) {
			if ( is_array( $result ) ) {
				$results[] = self::result( $result );
			}
		}
		$response = Rest::respond( array( 'results' => $results ) );
		foreach ( $results as $result ) {
			if ( 'rate_limited' === $result['code'] || 'rate_limited' === ( $result['cause'] ?? null ) ) {
				$response->header( 'Retry-After', (string) self::MUX_RETRY );
				break;
			}
		}
		return $response;
	}

	/** DELETE: deletes one of the video's text tracks (Tracks::delete()). */
	public static function delete( \WP_REST_Request $request ): \WP_REST_Response {
		$id    = self::path_id( $request, 'playback_id' );
		$track = self::path_id( $request, 'track_id' );
		$post  = self::post_id( $request->get_param( 'post' ) );
		if ( null === $id || null === $track || $post <= 0 ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'track_delete', self::DELETES );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$done = Tracks::delete( $post, $id, $track );
		if ( $done instanceof \WP_Error ) {
			return self::fail( (string) $done->get_error_code() );
		}
		return Rest::respond(
			array(
				'deleted' => true,
				'id'      => $track,
			)
		);
	}

	/** One file's result from Tracks::add(), rebuilt from the allow-list with its code's fixed message. */
	private static function result( array $result ): array {
		$code = is_string( $result['code'] ?? null ) && self::known( $result['code'] ) ? $result['code'] : 'bad_response';
		$out  = array(
			'attachment' => is_int( $result['attachment'] ?? null ) && $result['attachment'] > 0 ? $result['attachment'] : 0,
			'ok'         => true === ( $result['ok'] ?? null ) && 'added' === $code,
			'code'       => $code,
			'message'    => self::message( $code, $result['message'] ?? null ),
		);
		$track = $result['track'] ?? null;
		if ( is_array( $track ) && is_string( $track['id'] ?? null ) && 1 === preg_match( Client::ID, $track['id'] ) ) {
			$out['track'] = array(
				'id'     => $track['id'],
				'status' => is_string( $track['status'] ?? null ) && 1 === preg_match( self::STATUS_SHAPE, $track['status'] ) ? $track['status'] : '',
			);
		}
		if ( is_array( $result['deleted'] ?? null ) ) {
			$out['deleted'] = array_values( array_filter( $result['deleted'], static fn( $id ): bool => is_string( $id ) && 1 === preg_match( Client::ID, $id ) ) );
		}
		if ( array_key_exists( 'tracks', $result ) ) {
			$out['tracks'] = self::tracks( $result['tracks'] );
		}
		if ( array_key_exists( 'cause', $result ) ) {
			$cause        = $result['cause'];
			$out['cause'] = is_string( $cause ) && ( in_array( $cause, Client::ERRORS, true ) || 'not_configured' === $cause ) ? $cause : 'bad_response';
		}
		return $out;
	}

	/** Whether a file's result code is one Cueflag gives: added, or TrackPolicy's, Tracks' or Client's. */
	private static function known( string $code ): bool {
		return 'added' === $code || 'not_configured' === $code
			|| in_array( $code, TrackPolicy::ERRORS, true ) || in_array( $code, Tracks::ERRORS, true ) || in_array( $code, Client::ERRORS, true );
	}

	/**
	 * A result's message: the one Tracks gave when it's a fixed message of its code (not_found is
	 * both TrackPolicy's, for the file, and Client's, for the video), else the code's own.
	 */
	private static function message( string $code, mixed $given ): string {
		$fixed = array( Tracks::message( $code ) ); // Client's words for Client's codes
		if ( in_array( $code, TrackPolicy::ERRORS, true ) ) {
			array_unshift( $fixed, TrackPolicy::message( $code ) );
		}
		return is_string( $given ) && in_array( $given, $fixed, true ) ? $given : $fixed[0];
	}

	/**
	 * Tracks as the panel gets them, rebuilt from the allow-list: a track without a usable ID is
	 * left out; a passthrough only when it's Cueflag's own mark.
	 *
	 * @return list<array{id: string, name: string, language_code: string, closed_captions: bool, status: string, origin: string, passthrough?: string, problem?: string}>
	 */
	private static function tracks( mixed $tracks ): array {
		$out = array();
		foreach ( is_array( $tracks ) ? $tracks : array() as $track ) {
			if ( ! is_array( $track ) || ! is_string( $track['id'] ?? null ) || 1 !== preg_match( Client::ID, $track['id'] ) ) {
				continue;
			}
			$item = array(
				'id'              => $track['id'],
				'name'            => self::text( $track['name'] ?? null ),
				'language_code'   => self::text( $track['language_code'] ?? null ),
				'closed_captions' => true === ( $track['closed_captions'] ?? null ),
				'status'          => is_string( $track['status'] ?? null ) && 1 === preg_match( self::STATUS_SHAPE, $track['status'] ) ? $track['status'] : '',
				'origin'          => in_array( $track['origin'] ?? null, self::ORIGINS, true ) ? $track['origin'] : 'other',
			);
			if ( is_string( $track['passthrough'] ?? null ) && 1 === preg_match( Client::PASSTHROUGH, $track['passthrough'] ) ) {
				$item['passthrough'] = $track['passthrough'];
			}
			if ( is_string( $track['problem'] ?? null ) && 1 === preg_match( self::STATUS_SHAPE, $track['problem'] ) ) {
				$item['problem'] = $track['problem'];
			}
			$out[] = $item;
		}
		return $out;
	}

	/** Plain text as Mux listed it, not HTML-escaped (JSON is safe to send): render it as text only. */
	private static function text( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/** An ID from the path only: a query string can't override it. */
	private static function path_id( \WP_REST_Request $request, string $name ): ?string {
		$id = $request->get_url_params()[ $name ] ?? null;
		return is_string( $id ) && 1 === preg_match( Client::ID, $id ) ? $id : null;
	}

	/** A post ID: a positive integer, or its digits from a query string; 0 for anything else. */
	private static function post_id( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		return is_string( $value ) && 1 === preg_match( self::POST_ID, $value ) ? (int) $value : 0;
	}

	private static function bad_request(): \WP_Error {
		return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
	}

	private static function slow_down( int $wait ): \WP_REST_Response {
		$response = Rest::respond( new \WP_Error( 'cueflag_mux_slow_down', __( 'Too many captions requests. Try again in a few minutes.', 'cueflag' ), array( 'status' => 429 ) ) );
		$response->header( 'Retry-After', (string) $wait );
		return $response;
	}

	/** A Client or Tracks code as its fixed REST error: never Mux's words. */
	private static function fail( string $code ): \WP_REST_Response {
		$code              = isset( self::STATUS[ $code ] ) ? $code : 'bad_response';
		[ $rest, $status ] = self::STATUS[ $code ];
		$message           = 'not_configured' === $code ? __( 'The Mux API isn’t set up on this site.', 'cueflag' ) : Tracks::message( $code );
		$response          = Rest::respond( new \WP_Error( $rest, $message, array( 'status' => $status ) ) );
		if ( 'rate_limited' === $code ) {
			$response->header( 'Retry-After', (string) self::MUX_RETRY );
		} elseif ( 'busy' === $code ) {
			$response->header( 'Retry-After', (string) self::BUSY_RETRY );
		}
		return $response;
	}
}
