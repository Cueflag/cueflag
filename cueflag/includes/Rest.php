<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * The two sidecar routes (design §13 R1; decisions 35, 39 and 45) and the token route (§6
 * "Tokens"; R1, R2). They're directly addressable, so they gate themselves: each request's
 * reference is opened and authorized by Access::check(), which re-runs the policy, and only the
 * Resource it returns names what is read. Nothing else in the request is used.
 *
 * - The progress routes (`/progress/{ref}`, GET and POST, purpose `progress`) are
 *   Progress\Routes, registered here so the namespace's handling below applies to them too.
 * - The block editor's Mux picker routes (`/mux/assets` and `/mux/playback/{id}`) are
 *   Mux\PickerRoutes, likewise. They take no reference: they gate on capabilities.
 * - The block editor's Captions panel routes (`/mux/tracks/{id}`, GET and POST, and
 *   `/mux/tracks/{id}/{track}`, DELETE) are Mux\TrackRoutes, likewise: capabilities and
 *   TrackPolicy, no reference.
 * - The block editor's video upload routes (`/mux/uploads`, POST, and `/mux/uploads/{id}`, GET
 *   and DELETE) are Mux\UploadRoutes, likewise: capabilities and UploadPolicy, no reference.
 * - The block editor's `/transcript-chapters/{id}` (TranscriptChapters), likewise: capabilities
 *   and the attachment's `read_post`, no reference.
 * - The token route (`/token/{ref}`, purpose `playback`) mints a signed video's playback tokens
 *   afresh on every request, after the whole policy has run again for this viewer: a refresh is
 *   where a lapsed membership is refused (R1). Nothing it answers is cached, by us or anyone
 *   (R2), and it never falls back to an unsigned URL: an unsigned resource is 404, and no signer
 *   (or one that fails) is 500. Its error bodies never hold a token.
 * - The reference comes from the path only. For a GET, WordPress lets the query string (and a
 *   JSON body) override a route's URL parameters, so `$request['ref']` isn't used.
 * - permission_callback opens and authorizes it. The callback needs the Resource, and
 *   rest_send_allow_header() asks permission_callback a second time, so the answer is kept for
 *   the request object (a WeakMap: never keyed by the reference string, and gone with the
 *   request). The policy runs once per request.
 * - Every response on cueflag/v1 is `Cache-Control: private, no-store` and `X-Robots-Tag: noindex`,
 *   errors included: those WordPress raises before our callbacks (rest_no_route for an overlong
 *   reference, rest_invalid_param, a permission error) get them in post_dispatch(), and pre_serve()
 *   sends them again after `_envelope` has replaced the response and its headers.
 * - Every response on cueflag/v1 also defines DONOTCACHEPAGE (Access::no_page_cache()), wherever
 *   it leaves: our callbacks, post_dispatch(), pre_serve(), and the JSONP refusal. Page caches
 *   don't all read Cache-Control: LiteSpeed Cache's "Cache REST API" (on by default,
 *   data/const.default.json "cache-rest": "1") caches a visitor's REST GETs for its REST TTL
 *   and lets only the constant stop it (litespeed-cache 7.9.4, src/control.cls.php:658,
 *   Control::output()). A cached token answer would freeze `exp` and skip the policy (R1, R2).
 * - JSONP is off for these routes, and refused if it gets through: a <script> on another site
 *   could read it. CORS headers that WordPress echoes for any Origin, with credentials, are
 *   dropped for origins that aren't this site's.
 * - Batch requests (/batch/v1) are refused by WordPress: the routes don't set `allow_batch`.
 * - Error bodies carry a fixed message per code, never a claim, a URL, a path or an upstream
 *   error: a provider's "none" and "error" give the same 404.
 *
 * Rate limiting is out of scope, except the Mux picker's, the Captions panel's and the video
 * upload's per-user limits on requests to the Mux API (Mux\PickerRoutes, Mux\TrackRoutes,
 * Mux\UploadRoutes): a site should limit /wp-json/cueflag/v1/ per IP at its WAF or web server. A
 * cache miss can start upstream fetches, bounded by Sources' and Captions' locks and their cached
 * misses.
 */
final class Rest {
	public const NS          = 'cueflag/v1';
	public const REF         = '(?P<ref>[A-Za-z0-9_-]{' . self::MIN_REF . ',' . Ref::MAX_LENGTH . '})';
	public const MAX_CUES    = 20000;
	public const RETRY_AFTER = 5; // seconds, for 503 cueflag_busy
	private const MIN_REF    = 40;
	private const SHAPE      = '/^[A-Za-z0-9_-]{' . self::MIN_REF . ',' . Ref::MAX_LENGTH . '}$/D';
	private const HEADERS    = array(
		'Cache-Control' => 'private, no-store',
		'X-Robots-Tag'  => 'noindex',
	);
	private const ROUTE      = '#^/cueflag/v1(?:/|$)#i'; // WordPress matches routes case-insensitively
	private const CORS       = array( 'Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials', 'Access-Control-Allow-Methods' );

	/** @var \WeakMap<\WP_REST_Request, array{0: string, 1: string, 2: Resource|\WP_Error}>|null this request's answer */
	private static ?\WeakMap $seen = null;
	/** @var list<array{0: \WP_REST_Request, 1: string}> the requests whose callbacks are running and their routes, outermost first (enter() and leave()) */
	private static array $serving = array();

	/** rest_api_init */
	public static function register(): void {
		// route => Access purpose
		foreach ( array( 'transcript' => 'transcript', 'cues' => 'cues', 'token' => 'playback' ) as $route => $purpose ) {
			register_rest_route(
				self::NS,
				'/' . $route . '/' . self::REF,
				array(
					'methods'             => 'GET', // HEAD is answered by the GET handler
					'callback'            => array( self::class, $route ),
					'permission_callback' => static fn( $request ) => self::authorize( $request, $purpose ),
					'args'                => self::ref_args(),
				)
			);
		}
		Progress\Routes::register(); // GET and POST /progress/{ref}
		Mux\PickerRoutes::register(); // the block editor's Mux picker: GET /mux/assets and /mux/playback/{id}
		Mux\TrackRoutes::register(); // the block editor's Captions panel: GET, POST /mux/tracks/{id}; DELETE /mux/tracks/{id}/{track}
		Mux\UploadRoutes::register(); // the block editor's video upload: POST /mux/uploads; GET, DELETE /mux/uploads/{id}
		Bunny\Routes::register(); // the same for the Bunny library: GET /bunny/videos and /{id}; POST /bunny/uploads; GET, DELETE /{id}
		TranscriptChapters::register(); // the block editor's chapters from a picked transcript file
		FieldList::register(); // the block editor's custom fields: GET /fields
		// Early, so later filters (other plugins' cache headers) see ours.
		add_filter( 'rest_post_dispatch', array( self::class, 'post_dispatch' ), 1, 3 );
		// After rest_send_cors_headers() (10).
		add_filter( 'rest_pre_serve_request', array( self::class, 'pre_serve' ), 11, 4 );
		add_filter( 'rest_jsonp_enabled', array( self::class, 'jsonp_enabled' ) );
		// Which route's callback is running, for renders that must know (serving()). WordPress
		// applies both filters once for every request it dispatches, errors included, nested
		// (rest_do_request(), embeds, batches) as well as the main one.
		add_filter( 'rest_request_before_callbacks', array( self::class, 'enter' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'leave' ), PHP_INT_MAX, 3 );
	}

	/** rest_request_before_callbacks, first: $request's route is being served. Returns $response unchanged. */
	public static function enter( $response, $handler = array(), $request = null ) {
		if ( $request instanceof \WP_REST_Request ) {
			self::$serving[] = array( $request, (string) $request->get_route() );
		}
		return $response;
	}

	/**
	 * rest_request_after_callbacks, last: $request is done, and so is anything it dispatched that
	 * never reached its own after-callbacks (a callback that threw, say). A request never entered
	 * changes nothing. Returns $response unchanged.
	 */
	public static function leave( $response, $handler = array(), $request = null ) {
		if ( ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		for ( $i = count( self::$serving ) - 1; $i >= 0; $i-- ) {
			if ( self::$serving[ $i ][0] === $request ) {
				self::$serving = array_slice( self::$serving, 0, $i );
				break;
			}
		}
		return $response;
	}

	/**
	 * Whether a REST route matching $pattern (a regex, case-insensitive like WordPress's routes)
	 * has its callbacks running now: the request being served, or one it dispatched. Render asks
	 * for the block renderer, Integrations\FluentCommunity for FluentCommunity's routes.
	 */
	public static function serving( string $pattern ): bool {
		foreach ( self::$serving as [ , $route ] ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return true;
			}
		}
		return false;
	}

	/** For tests: no route is being served. */
	public static function reset(): void {
		self::$serving = array();
	}

	/** The `ref` URL parameter's arguments, for every route on the namespace. */
	public static function ref_args(): array {
		return array(
			'ref' => array(
				'type'              => 'string',
				'required'          => true,
				// WordPress calls this with ( $value, $request, $param ): a one-argument
				// callable such as 'is_string' throws ArgumentCountError on PHP 8.
				'validate_callback' => static fn( $value, $request = null, $param = '' ): bool => is_string( $value ) && 1 === preg_match( self::SHAPE, $value ),
			),
		);
	}

	/**
	 * rest_jsonp_enabled: off for cueflag/v1, so `?_jsonp=` gets WordPress's plain JSON 400
	 * (rest_callback_disabled), never a script another site could load. serve_request() asks
	 * before it builds the request, so the route is rest_api_loaded()'s query var, and it sends
	 * that 400 before any response filter runs: our headers go out here.
	 */
	public static function jsonp_enabled( mixed $enabled ): mixed {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
		if ( ! is_string( $route ) || 1 !== preg_match( self::ROUTE, $route ) ) {
			return $enabled;
		}
		Access::no_page_cache();
		$server = rest_get_server();
		foreach ( self::HEADERS as $name => $value ) {
			$server->send_header( $name, $value );
		}
		return false;
	}

	/** permission_callback: true, or why not (Access::check()'s errors, or 400 cueflag_bad_request). */
	public static function authorize( \WP_REST_Request $request, string $purpose ): true|\WP_Error {
		$r = self::resource( $request, $purpose );
		return $r instanceof Resource ? true : $r;
	}

	public static function transcript( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( self::transcript_payload( self::resource( $request, 'transcript' ) ) );
	}

	public static function cues( \WP_REST_Request $request ): \WP_REST_Response {
		return self::respond( self::cues_payload( self::resource( $request, 'cues' ) ) );
	}

	public static function token( \WP_REST_Request $request ): \WP_REST_Response {
		$r = self::resource( $request, 'playback' );
		if ( 'HEAD' === $request->get_method() && $r instanceof Resource && $r->signed ) {
			// The whole policy has run, but HEAD sends no body: nothing to sign for. Without a
			// signer it answers as GET would (500 cueflag_no_signer), still minting nothing.
			return self::respond( Tokens::can_sign( $r->media ) ? array() : self::no_signer() );
		}
		return self::respond( self::token_payload( $r ) );
	}

	/**
	 * Fresh tokens for a signed resource Access has just allowed for playback, or why not: Access's
	 * errors unchanged, 404 cueflag_not_signed (checked before anything is minted: the policy
	 * allows an unsigned video on a public post), or 500 cueflag_no_signer when no tokens can be
	 * made (no signing key, or a signer or cueflag_token_ttl callback that failed: Tokens logs it).
	 *
	 * @return array{video: string, thumbnail: string, storyboard: string, exp: int, ttl: int}|\WP_Error
	 *         `storyboard` is '' for live.
	 */
	public static function token_payload( Resource|\WP_Error $r ): array|\WP_Error {
		if ( $r instanceof \WP_Error ) {
			return $r;
		}
		if ( ! $r->signed ) {
			return new \WP_Error( 'cueflag_not_signed', __( 'This video doesn’t use signed playback.', 'cueflag' ), array( 'status' => 404 ) );
		}
		return Tokens::issue( $r, get_current_user_id() ) ?? self::no_signer();
	}

	private static function no_signer(): \WP_Error {
		return new \WP_Error( 'cueflag_no_signer', __( 'Signed playback isn’t set up on this site.', 'cueflag' ), array( 'status' => 500 ) );
	}

	/** @return array{source: string, paragraphs: int, html: string}|\WP_Error */
	public static function transcript_payload( Resource|\WP_Error $r ): array|\WP_Error {
		if ( $r instanceof \WP_Error ) {
			return $r;
		}
		$result = Sources::document( $r->transcript, $r->media, $r->captions, $r->owner(), $r->signed );
		if ( 'busy' === $result['status'] ) {
			return self::busy();
		}
		if ( 'ok' !== $result['status'] ) { // none or error, alike
			return new \WP_Error( 'cueflag_no_transcript', __( 'The transcript isn’t available.', 'cueflag' ), array( 'status' => 404 ) );
		}
		return array(
			'source'     => $result['doc']->source,
			'paragraphs' => count( $result['doc']->paragraphs ),
			'html'       => TranscriptView::body( $result['doc'] ),
		);
	}

	/**
	 * The transcript's cues when it's a file (design §6), else the captions: the explicit captions
	 * file, then the media key's provider (decision 36).
	 *
	 * @return array{source: 'transcript'|'captions', from: string, cues: list<array{0: float, 1: float, 2: string}>, truncated: bool, language?: string}|\WP_Error
	 *         `language`: the captions', when a provider knows it
	 */
	public static function cues_payload( Resource|\WP_Error $r ): array|\WP_Error {
		if ( $r instanceof \WP_Error ) {
			return $r;
		}
		$owner = $r->owner();
		if ( '' !== $r->transcript && 'captions' !== $r->transcript ) {
			$t = Sources::document( $r->transcript, '', '', $owner );
			if ( 'busy' === $t['status'] ) {
				// Another request is fetching it: answering with the captions now would give this
				// viewer different matches from the next one.
				return self::busy();
			}
			if ( 'ok' === $t['status'] ) {
				$cues = $t['doc']->search_cues();
				if ( $cues ) {
					return self::cue_list( 'transcript', $t['doc']->source, $cues );
				}
			}
		}
		$cc = Captions::for_media( $r->media, $r->captions, $owner, $r->signed );
		if ( 'busy' === $cc['status'] ) {
			return self::busy();
		}
		if ( 'ok' === $cc['status'] ) {
			$language = (string) ( $cc['language'] ?? 'und' );
			return self::cue_list( 'captions', (string) $cc['provider'], $cc['cues'] ) + ( 'und' !== $language ? array( 'language' => $language ) : array() );
		}
		return new \WP_Error( 'cueflag_no_cues', __( 'Search isn’t available for this video.', 'cueflag' ), array( 'status' => 404 ) );
	}

	/**
	 * rest_post_dispatch, for every response on cueflag/v1, including WordPress's own errors: our
	 * headers. 403 rest_cookie_invalid_nonce (an expired X-WP-Nonce) passes through unchanged: the
	 * client reloads, which gives a logged-in viewer a fresh nonce.
	 *
	 * @param mixed $response a WP_HTTP_Response
	 * @param mixed $server   WP_REST_Server
	 * @param mixed $request  WP_REST_Request
	 */
	public static function post_dispatch( mixed $response, mixed $server, mixed $request ): mixed {
		if ( ! self::ours( $request ) || ! $response instanceof \WP_HTTP_Response ) {
			return $response;
		}
		return self::headers( $response );
	}

	/**
	 * rest_pre_serve_request: sends our headers again (`_envelope` has replaced the response, and
	 * with it the headers post_dispatch() set), has floats encoded by their shortest form, and drops
	 * the credentialed CORS headers WordPress echoes for any Origin when the origin isn't this
	 * site's.
	 *
	 * @param mixed $served  whether another filter served it
	 * @param mixed $result  the response about to be sent
	 * @param mixed $request WP_REST_Request
	 * @param mixed $server  WP_REST_Server
	 */
	public static function pre_serve( mixed $served, mixed $result, mixed $request, mixed $server ): mixed {
		if ( ! self::ours( $request ) || ! is_object( $server ) ) {
			return $served;
		}
		Access::no_page_cache();
		foreach ( self::HEADERS as $name => $value ) {
			$server->send_header( $name, $value );
		}
		// The response is JSON-encoded after this filter. A host's serialize_precision = 17 (old
		// php.ini files) would print the progress routes' 12.3 as 12.300000000000001: -1, PHP's
		// default since 7.1, prints the shortest form that reads back the same. It stays -1 for
		// the rest of the request, which is harmless: only this response is left to send.
		ini_set( 'serialize_precision', '-1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky,Squiz.PHP.DiscouragedFunctions.Discouraged
		$origin = get_http_origin();
		if ( $origin && ! is_allowed_http_origin( $origin ) ) {
			foreach ( self::CORS as $name ) {
				$server->remove_header( $name );
			}
		}
		return $served;
	}

	/**
	 * Access::check() for the reference in this request's path, once per request and purpose (the
	 * progress routes read it too).
	 */
	public static function resource( \WP_REST_Request $request, string $purpose ): Resource|\WP_Error {
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return new \WP_Error( 'cueflag_bad_request', __( 'This request isn’t supported.', 'cueflag' ), array( 'status' => 400 ) );
		}
		$ref    = $request->get_url_params()['ref'] ?? '';
		$ref    = is_string( $ref ) ? $ref : '';
		$seen   = self::$seen ??= new \WeakMap();
		$cached = $seen[ $request ] ?? null;
		if ( null !== $cached && $cached[0] === $purpose && $cached[1] === $ref ) {
			return $cached[2];
		}
		$r                = Access::check( $ref, $purpose ); // its own length and alphabet check comes first
		$seen[ $request ] = array( $purpose, $ref, $r );
		return $r;
	}

	/** Whether a request is on cueflag/v1. WordPress matches routes case-insensitively. */
	private static function ours( mixed $request ): bool {
		return $request instanceof \WP_REST_Request && 1 === preg_match( self::ROUTE, (string) $request->get_route() );
	}

	private static function cue_list( string $source, string $from, array $cues ): array {
		return array(
			'source'    => $source,
			'from'      => $from,
			// start, end and text only: nothing else in a cue leaves the server
			'cues'      => array_map( static fn( $c ) => array( round( (float) $c[0], 3 ), round( (float) $c[1], 3 ), (string) $c[2] ), array_slice( $cues, 0, self::MAX_CUES ) ),
			'truncated' => count( $cues ) > self::MAX_CUES,
		);
	}

	private static function busy(): \WP_Error {
		return new \WP_Error( 'cueflag_busy', __( 'Still preparing. Try again in a moment.', 'cueflag' ), array( 'status' => 503 ) );
	}

	/** A payload or an error as a response, with our headers (Retry-After on 503 cueflag_busy). */
	public static function respond( array|\WP_Error $payload ): \WP_REST_Response {
		return self::headers( $payload instanceof \WP_Error ? rest_convert_error_to_response( $payload ) : new \WP_REST_Response( $payload ) );
	}

	/** Our headers on $response, Retry-After on 503 cueflag_busy, and no page cache. */
	private static function headers( \WP_HTTP_Response $response ): \WP_HTTP_Response {
		Access::no_page_cache();
		foreach ( self::HEADERS as $name => $value ) {
			$response->header( $name, $value );
		}
		$data = $response->get_data();
		if ( 503 === $response->get_status() && is_array( $data ) && 'cueflag_busy' === ( $data['code'] ?? '' ) ) {
			$response->header( 'Retry-After', (string) self::RETRY_AFTER );
		}
		return $response;
	}
}
