<?php
namespace Cueflag\Mux;

use Cueflag\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * The block editor's "Upload a video to Mux" (upload plan Task 4; the owner's answers Q1 to Q6): a
 * direct upload started, followed and cancelled through Uploads. Registered by Rest::register() on
 * its namespace, so Rest's handling applies to every answer: `private, no-store` and noindex,
 * DONOTCACHEPAGE, JSONP refused, foreign CORS dropped, no batching.
 *
 * - POST /cueflag/v1/mux/uploads with a JSON body { post | lesson, origin, size, title?,
 *   creator_id?, external_id?, policy, quality, mp4?, captions? } starts one (Uploads::start()):
 *   UploadPolicy::can_upload() for that post or lesson. Answers { id, url, timeout }. This is the
 *   only answer that ever holds the upload's URL: it's the permission to upload a file into the
 *   account, so it goes to this user, once, and nothing here stores or logs it.
 * - GET /cueflag/v1/mux/uploads/{upload_id} follows it (Uploads::status()): `upload_files`.
 *   Ownership is Uploads' to check: another user's upload is not_found. Answers { status,
 *   error_type?, asset_status?, playback_id?, policy? }.
 * - DELETE /cueflag/v1/mux/uploads/{upload_id} cancels it (Uploads::cancel()): `upload_files`, and
 *   ownership likewise. It takes nothing but the path, so the editor can send it while the page
 *   unloads: fetch( …, { method: 'DELETE', keepalive: true, headers: { 'X-WP-Nonce': … } } ), with
 *   no body. Answers { cancelled: true, id }. Too late to cancel (the file is in) is 409
 *   cueflag_mux_too_late: the editor then follows the asset instead.
 *
 * Arguments are validated by schema before the permission check (WordPress's 400
 * rest_invalid_param or rest_missing_callback_param; nothing runs before it): `post` and `lesson`
 * positive integers (digits from a query string), `size` a positive integer (digits as a string
 * too: the callback casts it, so it's never refused as too large for its type), `origin` at most
 * 255 characters, `title` at most 512 code points and `creator_id` and `external_id` at most 128
 * (Mux's limits; Uploads cleans each as plain text and counts again), `policy` public or signed,
 * `quality` basic or plus, `mp4` a boolean, `captions` empty or one of
 * Client::UPLOAD_CAPTION_LANGUAGES, `upload_id` by Client::ID. Exactly one of `post` and `lesson`
 * is checked in the permission callback (a schema can't say it, and a missing argument isn't
 * validated): neither or both is 400 cueflag_bad_request. The callbacks check again. The upload's
 * ID comes from the path only: for a GET, WordPress lets the query string override it.
 *
 * Who: a visitor 401 cueflag_login (a login cookie without a valid X-WP-Nonce counts as a visitor: WordPress
 * drops the user, so a request that carries only the cookie can't start or cancel an upload; the POST and
 * the unload DELETE rely on it), anyone else who isn't allowed 403 cueflag_forbidden. Then no
 * credentials: 503 cueflag_mux_off, asking nothing. Failures become fixed codes and messages
 * (STATUS; Uploads::message(), which is Client::message() for Client's codes): never Mux's words.
 * too_long keeps the name of the field that was too long (`field` in the error's data). Answers are
 * rebuilt here from allow-lists, whatever Uploads returns.
 *
 * Per-user limits (as the picker's, P2-13; PickerRoutes::spend(), a fixed window of
 * PickerRoutes::WINDOW): STARTS starts, READS status reads and CANCELS cancels per user, each
 * counted whether or not it asks Mux, after the permission and credentials checks. Over the limit:
 * 429 cueflag_mux_slow_down with Retry-After. Mux's own 429 (or Client's hold after one) is 503
 * cueflag_mux_rate_limited with Retry-After MUX_RETRY.
 *
 * Nothing here runs during a page render: these are REST routes the block editor calls.
 */
final class UploadRoutes {
	public const UPLOADS = '/mux/uploads';
	public const UPLOAD  = '/mux/uploads/(?P<upload_id>[A-Za-z0-9]{1,128})';

	/** Upload starts per user per PickerRoutes::WINDOW. */
	public const STARTS = 6;
	/** Status reads per user per window (the editor polls every 2 s, then every 5 s: 240 leaves room for two tabs). */
	public const READS = 240;
	/** Cancels per user per window. */
	public const CANCELS = 20;
	/** Retry-After, in seconds, when Mux itself is rate limiting. */
	public const MUX_RETRY = PickerRoutes::MUX_RETRY;

	/** A positive integer as JSON or a query string gives it: at most 18 digits, as TrackRoutes'. */
	private const POSITIVE = '/^[1-9][0-9]{0,17}$/D';
	/** The longest origin accepted, in characters. */
	private const ORIGIN_MAX = 255;
	/** An errored upload's error type: a lower-case word, as Client reads it. */
	private const ERROR_TYPE = '/^[a-z_]{1,32}$/D';

	/** A code from Client or Uploads => [ REST code, HTTP status ]. */
	private const STATUS = array(
		'not_configured' => array( 'cueflag_mux_off', 503 ),
		'unauthorized'   => array( 'cueflag_mux_unauthorized', 502 ),
		'forbidden'      => array( 'cueflag_mux_forbidden', 502 ),
		'not_found'      => array( 'cueflag_mux_not_found', 404 ),
		'rate_limited'   => array( 'cueflag_mux_rate_limited', 503 ),
		'unavailable'    => array( 'cueflag_mux_unavailable', 504 ),
		'bad_response'   => array( 'cueflag_mux_bad_response', 502 ),
		'read_only'      => array( 'cueflag_mux_read_only', 403 ),
		'rejected'       => array( 'cueflag_mux_rejected', 422 ),
		'bad_upload'     => array( 'cueflag_mux_bad_upload', 400 ),
		'too_late'       => array( 'cueflag_mux_too_late', 409 ),
		'not_allowed'    => array( 'cueflag_forbidden', 403 ),
		'bad_origin'     => array( 'cueflag_mux_bad_origin', 400 ),
		'too_large'      => array( 'cueflag_mux_too_large', 413 ),
		'no_signing_key' => array( 'cueflag_mux_no_signing_key', 400 ),
		'too_long'       => array( 'cueflag_mux_too_long', 400 ),
		'not_kept'       => array( 'cueflag_mux_not_kept', 503 ),
	);

	/** rest_api_init, from Rest::register(). */
	public static function register(): void {
		register_rest_route(
			Rest::NS,
			self::UPLOADS,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'start' ),
				'permission_callback' => array( self::class, 'permit_start' ),
				'args'                => self::start_args(),
			)
		);
		$upload_id = array(
			'description'       => __( 'The Mux ID of the upload.', 'cueflag' ),
			'type'              => 'string',
			'required'          => true,
			// WordPress calls this with ( $value, $request, $param ).
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( Client::ID, $value ),
		);
		register_rest_route(
			Rest::NS,
			self::UPLOAD,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'status' ),
					'permission_callback' => array( self::class, 'permit_follow' ),
					'args'                => array( 'upload_id' => $upload_id ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'cancel' ),
					'permission_callback' => array( self::class, 'permit_follow' ),
					'args'                => array( 'upload_id' => $upload_id ),
				),
			)
		);
	}

	/** The POST's arguments. Each validate_callback takes WordPress's ( $value, $request, $param ). */
	private static function start_args(): array {
		$where = static fn( string $description ): array => array(
			'description'       => $description,
			'type'              => 'integer',
			'minimum'           => 1,
			'required'          => false,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::positive( $value ) > 0,
		);
		$text  = static fn( string $field, string $description ): array => array(
			'description'       => $description,
			'type'              => 'string',
			'maxLength'         => Uploads::TEXT_MAX[ $field ],
			'required'          => false,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && mb_strlen( $value, 'UTF-8' ) <= Uploads::TEXT_MAX[ $field ],
		);
		return array(
			'post'        => $where( __( 'The post being edited. Give this or lesson, not both.', 'cueflag' ) ),
			'lesson'      => $where( __( 'The FluentCommunity lesson being edited. Give this or post, not both.', 'cueflag' ) ),
			'origin'      => array(
				'description'       => __( 'The editor page’s origin (location.origin): the site’s own.', 'cueflag' ),
				'type'              => 'string',
				'maxLength'         => self::ORIGIN_MAX,
				'required'          => true,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && '' !== $value && strlen( $value ) <= self::ORIGIN_MAX,
			),
			'size'        => array(
				'description'       => __( 'The file’s size in bytes, as the browser reports it.', 'cueflag' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'required'          => true,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::positive( $value ) > 0,
			),
			'title'       => $text( 'title', __( 'The video’s title at Mux: plain text, at most 512 characters.', 'cueflag' ) ),
			'creator_id'  => $text( 'creator_id', __( 'A creator ID kept with the video at Mux: plain text, at most 128 characters.', 'cueflag' ) ),
			'external_id' => $text( 'external_id', __( 'An external ID kept with the video at Mux: plain text, at most 128 characters.', 'cueflag' ) ),
			'policy'      => array(
				'description'       => __( 'How the video is played: public, or signed (needs a signing key).', 'cueflag' ),
				'type'              => 'string',
				'enum'              => Client::UPLOAD_POLICIES,
				'required'          => true,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => in_array( $value, Client::UPLOAD_POLICIES, true ),
			),
			'quality'     => array(
				'description'       => __( 'Mux’s video quality: basic or plus.', 'cueflag' ),
				'type'              => 'string',
				'enum'              => Client::UPLOAD_QUALITIES,
				'required'          => true,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => in_array( $value, Client::UPLOAD_QUALITIES, true ),
			),
			'mp4'         => array(
				'description'       => __( 'Whether Mux also makes an MP4 copy at the highest resolution.', 'cueflag' ),
				'type'              => 'boolean',
				'required'          => false,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_bool( $value ),
			),
			'captions'    => array(
				'description'       => __( 'The language Mux generates captions in, "auto" to detect it, or empty for none.', 'cueflag' ),
				'type'              => 'string',
				'enum'              => array_merge( array( '' ), Client::UPLOAD_CAPTION_LANGUAGES ),
				'required'          => false,
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::captions( $value ),
			),
		);
	}

	/**
	 * permission_callback for POST: UploadPolicy::can_upload() for the request's post or lesson.
	 * Arguments were validated before this, but a missing one wasn't: exactly one of post and
	 * lesson is checked here.
	 */
	public static function permit_start( \WP_REST_Request $request ): true|\WP_Error {
		$denied = self::who( $request );
		if ( true !== $denied ) {
			return $denied;
		}
		$where = self::where( $request );
		if ( null === $where ) {
			return self::bad_request();
		}
		if ( ! UploadPolicy::can_upload( $where ) ) {
			return self::forbidden();
		}
		return true;
	}

	/** permission_callback for GET and DELETE: `upload_files`. Whose upload it is, Uploads checks. */
	public static function permit_follow( \WP_REST_Request $request ): true|\WP_Error {
		$denied = self::who( $request );
		if ( true !== $denied ) {
			return $denied;
		}
		return current_user_can( 'upload_files' ) ? true : self::forbidden();
	}

	/** JSONP refused, then a visitor 401; true otherwise (the caller decides the rest). */
	private static function who( \WP_REST_Request $request ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return self::bad_request();
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to upload videos.', 'cueflag' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/** POST: starts a direct upload (Uploads::start()), and answers its ID, URL and timeout. */
	public static function start( \WP_REST_Request $request ): \WP_REST_Response {
		$where = self::where( $request );
		$size  = self::positive( $request->get_param( 'size' ) );
		if ( null === $where || $size <= 0 ) {
			return Rest::respond( self::bad_request() );
		}
		$fields = array(
			'origin'   => $request->get_param( 'origin' ),
			'size'     => $size,
			'policy'   => $request->get_param( 'policy' ),
			'quality'  => $request->get_param( 'quality' ),
			'mp4'      => $request->get_param( 'mp4' ) ?? false,
			'captions' => $request->get_param( 'captions' ) ?? '',
		);
		foreach ( array_keys( Uploads::TEXT_MAX ) as $field ) {
			$fields[ $field ] = $request->get_param( $field ) ?? '';
		}
		if ( ! is_string( $fields['origin'] ) || ! in_array( $fields['policy'], Client::UPLOAD_POLICIES, true ) || ! in_array( $fields['quality'], Client::UPLOAD_QUALITIES, true )
			|| ! is_bool( $fields['mp4'] ) || ! self::captions( $fields['captions'] ) ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'upload_start', self::STARTS );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		// Uploads::start() runs UploadPolicy::can_upload() again, and its own checks, before asking Mux.
		$made = Uploads::start( $where, $fields );
		if ( $made instanceof \WP_Error ) {
			$data = $made->get_error_data();
			return self::fail( (string) $made->get_error_code(), is_array( $data ) ? ( $data['field'] ?? null ) : null );
		}
		$id      = $made['id'] ?? null;
		$url     = $made['url'] ?? null;
		$timeout = $made['timeout'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( Client::ID, $id ) || ! is_string( $url ) || ! str_starts_with( $url, 'https://' ) || ! is_int( $timeout ) || $timeout < 1 ) {
			return self::fail( 'bad_response' );
		}
		return Rest::respond(
			array(
				'id'      => $id,
				'url'     => $url,
				'timeout' => $timeout,
			)
		);
	}

	/** GET: where one of this user's uploads is (Uploads::status()). Never its URL. */
	public static function status( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::path_id( $request );
		if ( null === $id ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'upload_status', self::READS );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$status = Uploads::status( $id );
		if ( $status instanceof \WP_Error ) {
			return self::fail( (string) $status->get_error_code() );
		}
		$state = $status['status'] ?? null;
		if ( ! in_array( $state, Client::UPLOAD_STATUSES, true ) ) {
			return self::fail( 'bad_response' );
		}
		$out = array( 'status' => $state );
		if ( 'errored' === $state ) {
			$type              = $status['error_type'] ?? null;
			$out['error_type'] = is_string( $type ) && 1 === preg_match( self::ERROR_TYPE, $type ) ? $type : null;
		} elseif ( 'asset_created' === $state ) {
			$asset = $status['asset_status'] ?? null;
			if ( ! in_array( $asset, Uploads::ASSET_STATUSES, true ) ) {
				return self::fail( 'bad_response' );
			}
			$playback = $status['playback_id'] ?? null;
			$policy   = $status['policy'] ?? null;
			$usable   = is_string( $playback ) && 1 === preg_match( Client::ID, $playback ) && in_array( $policy, Client::UPLOAD_POLICIES, true );
			$out     += array(
				'asset_status' => $asset,
				'playback_id'  => $usable ? $playback : null,
				'policy'       => $usable ? $policy : null,
			);
		}
		return Rest::respond( $out );
	}

	/** DELETE: cancels one of this user's uploads that's still waiting (Uploads::cancel()). */
	public static function cancel( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::path_id( $request );
		if ( null === $id ) {
			return Rest::respond( self::bad_request() );
		}
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( 'upload_cancel', self::CANCELS );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$done = Uploads::cancel( $id );
		if ( $done instanceof \WP_Error ) {
			return self::fail( (string) $done->get_error_code() );
		}
		return Rest::respond(
			array(
				'cancelled' => true,
				'id'        => $id,
			)
		);
	}

	/**
	 * Where the upload is for: `['post' => ID]` or `['lesson' => ID]`; null when neither or both is
	 * given, or either isn't a positive integer.
	 *
	 * @return ?array{post?: int, lesson?: int}
	 */
	private static function where( \WP_REST_Request $request ): ?array {
		$post   = $request->get_param( 'post' );
		$lesson = $request->get_param( 'lesson' );
		if ( ( null === $post ) === ( null === $lesson ) ) {
			return null;
		}
		$key = null === $lesson ? 'post' : 'lesson';
		$id  = self::positive( $post ?? $lesson );
		return $id > 0 ? array( $key => $id ) : null;
	}

	/** Whether $value is a captions language the route accepts: empty for none, or one of Mux's. */
	private static function captions( mixed $value ): bool {
		return '' === $value || in_array( $value, Client::UPLOAD_CAPTION_LANGUAGES, true );
	}

	/** An upload's ID from the path only: a query string can't override it. */
	private static function path_id( \WP_REST_Request $request ): ?string {
		$id = $request->get_url_params()['upload_id'] ?? null;
		return is_string( $id ) && 1 === preg_match( Client::ID, $id ) ? $id : null;
	}

	/** A positive integer, or its digits from a query string or a JSON string; 0 for anything else. */
	private static function positive( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		return is_string( $value ) && 1 === preg_match( self::POSITIVE, $value ) ? (int) $value : 0;
	}

	private static function bad_request(): \WP_Error {
		return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
	}

	private static function forbidden(): \WP_Error {
		return new \WP_Error( 'cueflag_forbidden', Uploads::message( 'not_allowed' ), array( 'status' => 403 ) );
	}

	private static function slow_down( int $wait ): \WP_REST_Response {
		$response = Rest::respond( new \WP_Error( 'cueflag_mux_slow_down', __( 'Too many upload requests. Try again in a few minutes.', 'cueflag' ), array( 'status' => 429 ) ) );
		$response->header( 'Retry-After', (string) $wait );
		return $response;
	}

	/**
	 * A Client or Uploads code as its fixed REST error: never Mux's words. too_long names its
	 * field, when it's one of the text fields.
	 */
	private static function fail( string $code, mixed $field = null ): \WP_REST_Response {
		$code              = isset( self::STATUS[ $code ] ) ? $code : 'bad_response';
		[ $rest, $status ] = self::STATUS[ $code ];
		$message           = 'not_configured' === $code ? __( 'The Mux API isn’t set up on this site.', 'cueflag' ) : Uploads::message( $code );
		$data              = array( 'status' => $status );
		if ( 'too_long' === $code && is_string( $field ) && isset( Uploads::TEXT_MAX[ $field ] ) ) {
			$data['field'] = $field;
		}
		$response = Rest::respond( new \WP_Error( $rest, $message, $data ) );
		if ( 'rate_limited' === $code ) {
			$response->header( 'Retry-After', (string) self::MUX_RETRY );
		}
		return $response;
	}
}
