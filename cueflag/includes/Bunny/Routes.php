<?php
namespace Cueflag\Bunny;

use Cueflag\Mux\PickerRoutes;
use Cueflag\Mux\UploadPolicy;
use Cueflag\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * The block editor's Bunny library and uploads. Registered by Rest::register() on its namespace, so
 * Rest's handling applies to every answer: no-store and noindex, JSONP refused, foreign CORS
 * dropped, no batching. The rules are the Mux routes' own:
 *
 * - GET /bunny/videos?page=&search= lists the library: `edit_posts`, and a literal true from
 *   `cueflag_can_browse_bunny` (by default, whoever may browse Mux's).
 * - GET /bunny/videos/{id} tells an author about one video they named: `edit_posts`.
 * - POST /bunny/uploads { post | lesson, size, title?, captions? } starts an upload:
 *   UploadPolicy::can_upload(). Its answer holds a signature for that one video, never the key.
 * - GET and DELETE /bunny/uploads/{id} follow and cancel it: `upload_files`, and only the user who
 *   started it (Uploads).
 *
 * Only the keys built here leave; failures are fixed codes and messages. Titles are plain text, NOT
 * HTML-escaped: a consumer renders them as text only. Per-user limits as PickerRoutes'.
 */
final class Routes {
	public const VIDEOS  = '/bunny/videos';
	public const VIDEO   = '/bunny/videos/(?P<id>[0-9a-f-]{36})';
	public const UPLOADS = '/bunny/uploads';
	public const UPLOAD  = '/bunny/uploads/(?P<id>[0-9a-f-]{36})';

	private const SEARCH_MAX = 100;
	/** A code from Client or Uploads => HTTP status. The REST code is cueflag_bunny_<code>. */
	private const STATUS = array(
		'not_configured' => 503,
		'unauthorized'   => 502,
		'not_found'      => 404,
		'rate_limited'   => 503,
		'unavailable'    => 504,
		'bad_response'   => 502,
		'read_only'      => 403,
		'rejected'       => 422,
		'not_allowed'    => 403,
		'too_large'      => 413,
		'not_kept'       => 503,
		'too_late'       => 409,
	);

	public static function register(): void {
		$id       = array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( Client::ID, $value ),
		);
		$positive = static fn( bool $required ): array => array(
			'type'              => 'integer',
			'minimum'           => 1,
			'required'          => $required,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => self::positive( $value ) > 0,
		);
		$text     = static fn( int $max ): array => array(
			'type'              => 'string',
			'required'          => false,
			'maxLength'         => $max,
			'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && mb_strlen( $value, 'UTF-8' ) <= $max,
		);
		register_rest_route( Rest::NS, self::VIDEOS, array(
			'methods'             => 'GET',
			'callback'            => array( self::class, 'browse' ),
			'permission_callback' => static fn( \WP_REST_Request $request ) => self::permit( $request, self::can_browse() ),
			'args'                => array( 'page' => $positive( false ), 'search' => $text( self::SEARCH_MAX ) ),
		) );
		register_rest_route( Rest::NS, self::VIDEO, array(
			'methods'             => 'GET',
			'callback'            => array( self::class, 'lookup' ),
			'permission_callback' => static fn( \WP_REST_Request $request ) => self::permit( $request, current_user_can( 'edit_posts' ) ),
			'args'                => array( 'id' => $id ),
		) );
		register_rest_route( Rest::NS, self::UPLOADS, array(
			'methods'             => 'POST',
			'callback'            => array( self::class, 'start' ),
			'permission_callback' => array( self::class, 'permit_start' ),
			'args'                => array(
				'post'     => $positive( false ),
				'lesson'   => $positive( false ),
				'size'     => $positive( true ),
				'title'    => $text( 1024 ),
				'captions' => array(
					'type'              => 'string',
					'required'          => false,
					'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => '' === $value || ( is_string( $value ) && 1 === preg_match( Client::LANGUAGE, $value ) ),
				),
			),
		) );
		$follow = static fn( \WP_REST_Request $request ) => self::permit( $request, current_user_can( 'upload_files' ) );
		register_rest_route( Rest::NS, self::UPLOAD, array(
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => $follow,
				'args'                => array( 'id' => $id ),
			),
			array(
				'methods'             => 'DELETE',
				'callback'            => array( self::class, 'cancel' ),
				'permission_callback' => $follow,
				'args'                => array( 'id' => $id ),
			),
		) );
	}

	/** Whether the current user may list the Bunny library. Also the editor's `bunny.browse`. */
	public static function can_browse(): bool {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}
		/**
		 * Whether this user may list the site's Bunny library in the block editor's picker. Only a
		 * literal true allows it, and never for someone who can't edit posts. Anyone who can edit
		 * posts may still look up a video they named.
		 *
		 * @param bool $allowed whether they may browse Mux's (cueflag_can_browse_mux; by default editors and administrators)
		 * @param int  $user_id the current user
		 */
		return true === apply_filters( 'cueflag_can_browse_bunny', PickerRoutes::can_browse(), get_current_user_id() );
	}

	public static function permit_start( \WP_REST_Request $request ): true|\WP_Error {
		$where = self::where( $request );
		if ( null === $where && is_user_logged_in() ) {
			return self::bad_request();
		}
		return self::permit( $request, null !== $where && UploadPolicy::can_upload( $where ) );
	}

	private static function permit( \WP_REST_Request $request, bool $allowed ): true|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return self::bad_request();
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'cueflag_login', __( 'Log in to use the Bunny library.', 'cueflag' ), array( 'status' => 401 ) );
		}
		return $allowed ? true : new \WP_Error( 'cueflag_forbidden', __( 'You can’t use this part of the Bunny library.', 'cueflag' ), array( 'status' => 403 ) );
	}

	public static function browse( \WP_REST_Request $request ): \WP_REST_Response {
		$page   = self::positive( $request->get_param( 'page' ) ?? 1 );
		$search = $request->get_param( 'search' ) ?? '';
		if ( $page < 1 || $page > Client::MAX_PAGE || ! is_string( $search ) || mb_strlen( $search ) > self::SEARCH_MAX ) {
			return Rest::respond( self::bad_request() );
		}
		$search = trim( $search );
		$wait   = Client::would_request_page( $page, $search ) ? PickerRoutes::spend( 'bunny_list', 2 * PickerRoutes::PAGES ) : 0; // a search is several
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$list = Client::videos( $page, $search );
		return $list instanceof \WP_Error
			? self::fail( 'not_found' === $list->get_error_code() ? 'unauthorized' : (string) $list->get_error_code(), false ) // no such library
			: Rest::respond( array( 'items' => array_map( array( self::class, 'item' ), $list['items'] ), 'more' => $list['more'] ) );
	}

	public static function lookup( \WP_REST_Request $request ): \WP_REST_Response {
		$id   = self::path_id( $request );
		$wait = '' !== $id && Client::would_request( $id ) ? PickerRoutes::spend( 'bunny_lookup', PickerRoutes::LOOKUPS ) : 0;
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$video = '' === $id ? null : Client::lookup( $id );
		return null === $video ? self::fail( '' === $id ? 'not_found' : Client::last_error(), false ) : Rest::respond( self::item( $video ) );
	}

	public static function start( \WP_REST_Request $request ): \WP_REST_Response {
		$where    = self::where( $request );
		$size     = self::positive( $request->get_param( 'size' ) );
		$title    = $request->get_param( 'title' ) ?? '';
		$captions = $request->get_param( 'captions' ) ?? '';
		if ( null === $where || $size < 1 || ! is_string( $title ) || ! is_string( $captions ) ) {
			return Rest::respond( self::bad_request() );
		}
		return self::answer( 'bunny_start', \Cueflag\Mux\UploadRoutes::STARTS, static fn() => Uploads::start( $where, $size, $title, $captions ) );
	}

	public static function status( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::path_id( $request );
		return self::answer( 'bunny_status', \Cueflag\Mux\UploadRoutes::READS, static fn() => Uploads::status( $id ) );
	}

	public static function cancel( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::path_id( $request );
		return self::answer( 'bunny_cancel', \Cueflag\Mux\UploadRoutes::CANCELS, static function () use ( $id ) {
			$done = Uploads::cancel( $id );
			return true === $done ? array( 'cancelled' => true, 'id' => $id ) : $done;
		} );
	}

	/** Spends one of the user's $max, then answers with what $do gives. */
	private static function answer( string $kind, int $max, callable $do ): \WP_REST_Response {
		if ( ! Credentials::from_config() ) {
			return self::fail( 'not_configured' );
		}
		$wait = PickerRoutes::spend( $kind, $max );
		if ( $wait > 0 ) {
			return self::slow_down( $wait );
		}
		$answer = $do();
		return $answer instanceof \WP_Error ? self::fail( (string) $answer->get_error_code() ) : Rest::respond( $answer );
	}

	/** A video as the editor gets it. */
	private static function item( array $video ): array {
		return array(
			'id'         => $video['id'],
			'address'    => Client::address( $video['id'] ),
			'title'      => $video['title'],
			'duration'   => $video['length'],
			'status'     => $video['status'],
			'progress'   => $video['progress'],
			'created_at' => $video['created_at'],
			'captions'   => $video['captions'],
			'chapters'   => count( $video['chapters'] ),
		);
	}

	/** @return array{post: int}|array{lesson: int}|null */
	private static function where( \WP_REST_Request $request ): ?array {
		$post   = $request->get_param( 'post' );
		$lesson = $request->get_param( 'lesson' );
		if ( ( null === $post ) === ( null === $lesson ) ) {
			return null;
		}
		$id = self::positive( $post ?? $lesson );
		return $id > 0 ? array( null === $lesson ? 'post' : 'lesson' => $id ) : null;
	}

	private static function path_id( \WP_REST_Request $request ): string {
		$id = $request->get_url_params()['id'] ?? ''; // the path only: a query string can't override it
		return is_string( $id ) && 1 === preg_match( Client::ID, $id ) ? $id : '';
	}

	private static function positive( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		return is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $value ) ? (int) $value : 0;
	}

	private static function bad_request(): \WP_Error {
		return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
	}

	private static function slow_down( int $wait ): \WP_REST_Response {
		$response = Rest::respond( new \WP_Error( 'cueflag_bunny_slow_down', __( 'Too many Bunny requests. Try again in a few minutes.', 'cueflag' ), array( 'status' => 429 ) ) );
		$response->header( 'Retry-After', (string) $wait );
		return $response;
	}

	/** @param bool $upload whether it is about an upload: some codes say something else for one */
	private static function fail( string $code, bool $upload = true ): \WP_REST_Response {
		$code     = isset( self::STATUS[ $code ] ) ? $code : 'bad_response';
		$response = Rest::respond( new \WP_Error( 'cueflag_bunny_' . $code, $upload ? Uploads::message( $code ) : Client::message( $code ), array( 'status' => self::STATUS[ $code ] ) ) );
		if ( 'rate_limited' === $code ) {
			$response->header( 'Retry-After', '60' );
		}
		return $response;
	}
}
