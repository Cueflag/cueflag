<?php
namespace Cueflag\Bunny;

use Cueflag\Captions;
use Cueflag\Progress\Policy;
use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Bunny Stream's API, for the one library in Settings: list its videos, look one up, and what an
 * upload needs (create, delete, ask for captions).
 *
 * - One HTTP helper, request(), to a fixed host with paths built from validated IDs only, no
 *   redirects, a 1 MiB cap and a 5 s timeout. The only place the key's header goes anywhere.
 * - Lookups and list pages are cached in transients named cueflag_bunny_<environment>_…. A page
 *   render reads the cache only (cached()): a miss schedules one background lookup.
 * - Failures become fixed codes. The log gets the code and the HTTP status: never a body, a header,
 *   a URL, an ID or anything about the key.
 */
final class Client {
	public const HOOK      = 'cueflag_bunny_lookup';
	public const ID        = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';
	public const PER_PAGE  = 50;
	public const MAX_PAGE  = 1000;
	public const TITLE_MAX = 255;
	/** A language as Bunny's transcriber takes it (ISO 639-1). */
	public const LANGUAGE  = '/^[a-z]{2}$/D';

	private const API          = 'https://video.bunnycdn.com/library/';
	private const MAX_BYTES    = 1048576;
	private const TTL_READY    = HOUR_IN_SECONDS; // titles, chapters and captions are edited at Bunny
	private const TTL_SOON     = MINUTE_IN_SECONDS; // still encoding
	private const TTL_FAILED   = 5 * MINUTE_IN_SECONDS;
	private const TTL_ASKED    = 3 * HOUR_IN_SECONDS; // captions asked for: looked for every TTL_FAILED, this long
	private const TTL_GOOD     = 7 * DAY_IN_SECONDS; // the last good answer
	private const TTL_PAGE     = 2 * MINUTE_IN_SECONDS;
	private const TTL_ACCESS   = 12 * HOUR_IN_SECONDS;
	private const MAX_PENDING  = 50; // background lookups scheduled per TTL_FAILED
	private const MAX_CHAPTERS = 200;
	private const MAX_CAPTIONS = 100;

	private static string $error = '';
	/** @var array<string, true> codes logged in this request: each once */
	private static array $logged = array();

	/** Bunny's status numbers. 8 is a video that plays while the rest is still being made. */
	private static function status( mixed $status ): string {
		return match ( $status ) {
			0       => 'waiting',
			4, 8    => 'ready',
			5, 6    => 'failed',
			default => 'processing',
		};
	}

	/** A video's playback address, as an author would paste it. */
	public static function address( string $id ): string {
		return 'https://' . Settings::get()['bunny_zone'] . '.b-cdn.net/' . $id . '/playlist.m3u8';
	}

	/**
	 * One video, asking Bunny when the cache doesn't know (or when $fresh); null for one Bunny
	 * doesn't have, no credentials, or a failure with no last good answer: last_error() says which.
	 *
	 * @return array{id: string, title: string, length: ?int, status: string, progress: int, created_at: int, captions: list<string>, chapters: list<array{time: int, title: string}>}|null
	 */
	public static function lookup( string $id, bool $fresh = false ): ?array {
		self::$error = '';
		$credentials = self::ready( $id );
		if ( ! $credentials ) {
			return null;
		}
		$key   = self::key( $credentials, $id );
		$entry = $fresh ? false : get_transient( $key );
		if ( is_array( $entry ) ) {
			return self::answer( $key, $entry );
		}
		if ( self::held( $credentials ) ) {
			self::$error = 'rate_limited';
			return $fresh ? null : self::last_good( $key );
		}
		$answer = self::request( $credentials, 'GET', '/videos/' . $id );
		$video  = is_array( $answer ) ? self::video( $answer ) : null;
		if ( null !== $video && $id === $video['id'] ) {
			$ready = 'ready' === $video['status'];
			$asked = $ready && ! $video['captions'] && false !== get_transient( $key . '_asked' );
			set_transient( $key, array( 'data' => $video ), $asked ? self::TTL_FAILED : ( $ready ? self::TTL_READY : self::TTL_SOON ) );
			if ( $ready ) {
				$before = self::last_good( $key )['captions'] ?? array();
				set_transient( $key . '_good', $video, self::TTL_GOOD );
				if ( array_diff( $before, $video['captions'] ) || array_diff( $video['captions'], $before ) ) { // "none", or the old ones, may be cached for hours yet
					Captions::flush( 'bunny:' . Settings::get()['bunny_zone'] . '/' . $id );
				}
			}
			return $video;
		}
		self::$error = is_string( $answer ) ? $answer : 'bad_response';
		set_transient( $key, array( 'error' => self::$error ), self::TTL_FAILED );
		if ( 'not_found' === self::$error ) {
			delete_transient( $key . '_good' );
			return null;
		}
		return $fresh ? null : self::last_good( $key );
	}

	/** What the cache knows about a video, never asking Bunny: a miss schedules one background lookup. Never throws. */
	public static function cached( string $id ): ?array {
		$error = self::$error;
		try {
			$credentials = self::ready( $id );
			if ( ! $credentials ) {
				return null;
			}
			$key   = self::key( $credentials, $id );
			$entry = get_transient( $key );
			if ( is_array( $entry ) ) {
				return self::answer( $key, $entry );
			}
			if ( false === get_transient( $key . '_q' ) && ! wp_next_scheduled( self::HOOK, array( $id ) ) && self::reserve( $credentials ) ) {
				set_transient( $key . '_q', 1, self::TTL_FAILED );
				wp_schedule_single_event( time(), self::HOOK, array( $id ) );
			}
			return self::last_good( $key );
		} catch ( \Throwable ) { // a cron or cache drop-in: a page render must never fail on it
			return null;
		} finally {
			self::$error = $error;
		}
	}

	/** cached(), for a media key: null unless it is a video on the library's own pull zone. */
	public static function known( string $media_key ): ?array {
		$id = self::own( $media_key );
		return '' === $id ? null : self::cached( $id );
	}

	/** The ID in a media key on the library's own pull zone; '' for any other. */
	private static function own( string $media_key ): string {
		$zone = 'bunny:' . Settings::get()['bunny_zone'] . '/';
		return 'bunny:/' !== $zone && str_starts_with( $media_key, $zone ) ? substr( $media_key, strlen( $zone ) ) : '';
	}

	/** Whether Cueflag asked Bunny for this video's captions in the last few hours: "none" isn't an answer to keep yet. Cache only. */
	public static function captions_coming( string $media_key ): bool {
		$id          = self::own( $media_key );
		$credentials = 1 === preg_match( self::ID, $id ) ? Credentials::from_config() : null;
		return $credentials && false !== get_transient( self::key( $credentials, $id ) . '_asked' );
	}

	/**
	 * Whether Bunny hasn't answered about this video yet, not even with a failure: a render without its
	 * title or chapters isn't one for a page cache to keep. Whether the lookup has been scheduled doesn't
	 * matter: a site's cron may run late.
	 */
	public static function pending( string $media_key ): bool {
		$id = self::own( $media_key );
		if ( '' === $id || null !== self::cached( $id ) ) {
			return false;
		}
		$credentials = Credentials::from_config();
		return $credentials && 1 === preg_match( self::ID, $id ) && ! is_array( get_transient( self::key( $credentials, $id ) ) );
	}

	/** The cueflag_bunny_lookup event: the ID comes back from the cron option, so it is checked again. */
	public static function scheduled( mixed $id = null ): void {
		if ( is_string( $id ) ) {
			self::lookup( $id );
		}
	}

	/** Whether lookup( $id ) would ask Bunny now. Cache only. */
	public static function would_request( string $id ): bool {
		$credentials = self::ready( $id );
		return $credentials && ! is_array( get_transient( self::key( $credentials, $id ) ) ) && ! self::held( $credentials );
	}

	/**
	 * The `cueflag_progress_mux_duration` filter, for a Bunny video: its length in deciseconds, from
	 * the cache. Bunny rounds to whole seconds, so one is taken off: a lesson must never need a
	 * second that the video doesn't have.
	 */
	public static function progress_duration( mixed $duration = null, mixed $media_key = null ): mixed {
		$length = is_string( $media_key ) && str_starts_with( $media_key, 'bunny:' ) ? self::known( $media_key )['length'] ?? null : null;
		if ( ! is_int( $length ) ) {
			return $duration;
		}
		$ds = max( Policy::MIN_DURATION_DS, ( $length - 1 ) * 10 );
		return $ds <= Policy::MAX_DURATION_DS ? $ds : $duration;
	}

	/**
	 * A page of the library, newest first, for the picker. $search is Bunny's own search.
	 *
	 * @return array{items: list<array>, more: bool}|\WP_Error
	 */
	public static function videos( int $page, string $search ): array|\WP_Error {
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		$key  = self::page_key( $credentials, $page, $search );
		$kept = get_transient( $key );
		if ( is_array( $kept ) && is_array( $kept['items'] ?? null ) && is_bool( $kept['more'] ?? null ) ) {
			return $kept;
		}
		if ( self::held( $credentials ) ) {
			return self::error( 'rate_limited' );
		}
		$query = '?page=' . max( 1, min( self::MAX_PAGE, $page ) ) . '&itemsPerPage=' . self::PER_PAGE . '&orderBy=date' . ( '' === $search ? '' : '&search=' . rawurlencode( $search ) );
		$data  = self::request( $credentials, 'GET', '/videos' . $query );
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		if ( ! is_array( $data['items'] ?? null ) ) {
			return self::error( 'bad_response' );
		}
		$total = is_int( $data['totalItems'] ?? null ) ? $data['totalItems'] : 0;
		$out   = array(
			'items' => array_values( array_filter( array_map( static fn( $v ) => is_array( $v ) ? self::video( $v ) : null, $data['items'] ) ) ),
			'more'  => $page < self::MAX_PAGE && $total > $page * self::PER_PAGE,
		);
		set_transient( $key, $out, self::TTL_PAGE );
		return $out;
	}

	/** Forgets the first page, so that videos() asks Bunny with the key as it is now. */
	public static function forget_page(): void {
		$credentials = Credentials::from_config();
		if ( $credentials ) {
			delete_transient( self::page_key( $credentials, 1, '' ) );
		}
	}

	/** Whether videos() would ask Bunny now. Cache only. */
	public static function would_request_page( int $page, string $search ): bool {
		$credentials = Credentials::from_config();
		return $credentials && ! is_array( get_transient( self::page_key( $credentials, $page, $search ) ) ) && ! self::held( $credentials );
	}

	/** Makes an empty video for an upload to fill, and answers its ID. */
	public static function create( string $title ): string|\WP_Error {
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		$data = self::request( $credentials, 'POST', '/videos', array( 'title' => $title ) );
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		$id = is_string( $data['guid'] ?? null ) ? strtolower( $data['guid'] ) : '';
		return 1 === preg_match( self::ID, $id ) ? $id : self::error( 'bad_response' );
	}

	/** Deletes a video for good. For an upload that never finished only: Uploads::cancel() checks. */
	public static function delete( string $id ): true|\WP_Error {
		return self::write( 'DELETE', $id, '' );
	}

	/** Asks Bunny to make captions from the video's sound, in $language. Bunny charges for it by the minute. */
	public static function transcribe( string $id, string $language ): true|\WP_Error {
		if ( 1 !== preg_match( self::LANGUAGE, $language ) ) {
			return self::error( 'rejected' );
		}
		// Whatever the library's own defaults: captions only. A title or chapters weren't asked for.
		$done = self::write( 'POST', $id, '/transcribe', array(
			'targetLanguages'     => array( $language ),
			'sourceLanguage'      => $language,
			'generateTitle'       => false,
			'generateDescription' => false,
			'generateChapters'    => false,
			'generateMoments'     => false,
		) );
		if ( true === $done ) {
			set_transient( self::key( Credentials::from_config(), $id ) . '_asked', 1, self::TTL_ASKED );
		}
		return $done;
	}

	private static function write( string $method, string $id, string $path, ?array $body = null ): true|\WP_Error {
		self::$error = '';
		$credentials = self::ready( $id );
		if ( ! $credentials ) {
			return self::error( '' === self::$error ? 'not_found' : self::$error );
		}
		$data = self::request( $credentials, $method, '/videos/' . $id . $path, $body );
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		self::forget( $id );
		return true;
	}

	/** Drops what the cache knows about a video, so that the next look asks again. */
	public static function forget( string $id ): void {
		$credentials = self::ready( $id );
		if ( $credentials ) {
			delete_transient( self::key( $credentials, $id ) );
		}
	}

	/** Whether Bunny has refused a change made with this key: it is the read-only one. Cache only. */
	public static function read_only(): bool {
		$credentials = Credentials::from_config();
		return $credentials && false !== get_transient( self::access_key( $credentials ) );
	}

	/** The fixed code of this request's last failure, or ''. */
	public static function last_error(): string {
		return self::$error;
	}

	/** Test hook. */
	public static function reset(): void {
		self::$error  = '';
		self::$logged = array();
	}

	private static function ready( string $id ): ?Credentials {
		if ( 1 !== preg_match( self::ID, $id ) ) {
			return null;
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			self::$error = 'not_configured';
		}
		return $credentials;
	}

	private static function key( Credentials $credentials, string $id ): string {
		return 'cueflag_bunny_' . $credentials->environment() . '_' . $id;
	}

	private static function page_key( Credentials $credentials, int $page, string $search ): string {
		return 'cueflag_bunny_' . $credentials->environment() . '__page_' . substr( hash( 'sha256', $page . '|' . $search ), 0, 32 );
	}

	private static function access_key( Credentials $credentials ): string {
		return 'cueflag_bunny_' . $credentials->environment() . '__ro_' . $credentials->key_id();
	}

	private static function hold_key( Credentials $credentials ): string {
		return 'cueflag_bunny_' . $credentials->environment() . '__hold';
	}

	private static function held( Credentials $credentials ): bool {
		return false !== get_transient( self::hold_key( $credentials ) );
	}

	/** At most MAX_PENDING background lookups per five minutes: content can name any number of videos. */
	private static function reserve( Credentials $credentials ): bool {
		$key    = 'cueflag_bunny_' . $credentials->environment() . '__pending';
		$now    = time();
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! is_int( $window['until'] ?? null ) || ! is_int( $window['n'] ?? null ) || $window['until'] <= $now ) {
			$window = array( 'n' => 0, 'until' => $now + self::TTL_FAILED );
		}
		if ( $window['n'] >= self::MAX_PENDING ) {
			return false;
		}
		++$window['n'];
		set_transient( $key, $window, max( 1, $window['until'] - $now ) );
		return true;
	}

	private static function answer( string $key, array $entry ): ?array {
		if ( is_array( $entry['data'] ?? null ) ) {
			return $entry['data'];
		}
		self::$error = is_string( $entry['error'] ?? null ) ? $entry['error'] : 'bad_response';
		return 'not_found' === self::$error ? null : self::last_good( $key );
	}

	private static function last_good( string $key ): ?array {
		$good = get_transient( $key . '_good' );
		return is_array( $good ) ? $good : null;
	}

	/** Bunny's video, rebuilt from the fields Cueflag uses; null when it isn't one. Text is plain, NOT escaped. */
	private static function video( array $v ): ?array {
		$id = is_string( $v['guid'] ?? null ) ? strtolower( $v['guid'] ) : '';
		if ( 1 !== preg_match( self::ID, $id ) ) {
			return null;
		}
		$length   = $v['length'] ?? null;
		$progress = $v['encodeProgress'] ?? null;
		$created  = is_string( $v['dateUploaded'] ?? null ) && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $v['dateUploaded'], $m ) ? strtotime( $m[0] . 'Z' ) : false;
		$captions = array();
		foreach ( array_slice( is_array( $v['captions'] ?? null ) ? $v['captions'] : array(), 0, self::MAX_CAPTIONS ) as $caption ) {
			$language = is_array( $caption ) ? $caption['srclang'] ?? null : null;
			if ( is_string( $language ) && 1 === preg_match( '/^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}$/D', $language ) ) { // it becomes a file name
				$captions[] = $language;
			}
		}
		$chapters = array();
		foreach ( array_slice( is_array( $v['chapters'] ?? null ) ? $v['chapters'] : array(), 0, self::MAX_CHAPTERS ) as $chapter ) {
			$title = is_array( $chapter ) ? self::text( $chapter['title'] ?? null ) : '';
			if ( '' !== $title && is_int( $chapter['start'] ?? null ) && $chapter['start'] >= 0 ) {
				$chapters[] = array( 'time' => $chapter['start'], 'title' => $title );
			}
		}
		return array(
			'id'         => $id,
			'title'      => self::text( $v['title'] ?? null ),
			'length'     => is_int( $length ) && $length > 0 && $length <= WEEK_IN_SECONDS ? $length : null, // 0 until it's encoded
			'status'     => self::status( $v['status'] ?? null ),
			'progress'   => is_int( $progress ) ? max( 0, min( 100, $progress ) ) : 0,
			'created_at' => is_int( $created ) ? $created : 0,
			'captions'   => $captions,
			'chapters'   => $chapters,
		);
	}

	/** Plain UTF-8 text without controls or bidi overrides, which could reorder the text around it. */
	private static function text( mixed $value ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}
		$value = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $value );
		return trim( mb_substr( $value, 0, self::TITLE_MAX ) );
	}

	/** The only request made with the key. Returns the decoded answer, or a fixed code. */
	private static function request( Credentials $credentials, string $method, string $path, ?array $body = null ): array|string {
		$write = 'GET' !== $method;
		$args  = array(
			'method'              => $method,
			'headers'             => array( 'AccessKey' => $credentials->access_key(), 'Accept' => 'application/json' ),
			'timeout'             => $write ? 10 : 5,
			'redirection'         => 0, // a 3xx is a bad response, never followed with the header
			'limit_response_size' => self::MAX_BYTES + 1,
			'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		}
		try {
			$response = wp_remote_request( self::API . $credentials->library . $path, $args );
		} catch ( \Throwable $e ) {
			// Another plugin's HTTP filter threw. Its trace holds these arguments, header and all: it stops here, unlogged.
			unset( $e );
			return self::fail( 'unavailable', 0 );
		}
		if ( is_wp_error( $response ) ) {
			return self::fail( 'unavailable', 0 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status && ! ( $write && in_array( $status, array( 201, 204 ), true ) ) ) {
			$code = match ( true ) {
				401 === $status                => 'unauthorized',
				403 === $status                => $write ? 'read_only' : 'unauthorized',
				404 === $status                => 'not_found',
				429 === $status                => 'rate_limited',
				$write && 400 === $status      => 'rejected',
				$status < 100, $status >= 500  => 'unavailable',
				default                        => 'bad_response',
			};
			if ( 'rate_limited' === $code ) {
				$header = wp_remote_retrieve_header( $response, 'retry-after' );
				$wait   = is_string( $header ) && 1 === preg_match( '/^\d{1,6}$/D', $header ) ? (int) $header : 0;
				set_transient( self::hold_key( $credentials ), 1, max( 20, min( HOUR_IN_SECONDS, $wait ) ) );
			} elseif ( 'read_only' === $code ) {
				set_transient( self::access_key( $credentials ), 1, self::TTL_ACCESS );
			}
			return 'not_found' === $code ? $code : self::fail( $code, $status );
		}
		if ( 'DELETE' === $method || 204 === $status ) {
			return array();
		}
		$text = (string) wp_remote_retrieve_body( $response );
		$json = strlen( $text ) > self::MAX_BYTES ? null : json_decode( $text, true, 32 );
		return is_array( $json ) ? $json : self::fail( 'bad_response', $status );
	}

	private static function fail( string $code, int $status ): string {
		if ( ! isset( self::$logged[ $code ] ) ) {
			self::$logged[ $code ] = true;
			error_log( 'Cueflag: the Bunny API answered ' . $code . ' (HTTP ' . $status . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $code;
	}

	private static function error( string $code ): \WP_Error {
		self::$error = $code;
		return new \WP_Error( $code, self::message( $code ) );
	}

	/** The fixed message for a code; bad_response's for any other. Never Bunny's words. */
	public static function message( string $code ): string {
		$messages = array(
			'unauthorized'   => __( 'Bunny refused the API key for this library.', 'cueflag' ),
			'not_found'      => __( 'Bunny has no such video in this library.', 'cueflag' ),
			'rate_limited'   => __( 'Bunny is busy. Try again in a minute.', 'cueflag' ),
			'unavailable'    => __( 'Bunny didn’t answer. Try again later.', 'cueflag' ),
			'bad_response'   => __( 'Bunny’s answer couldn’t be read.', 'cueflag' ),
			'not_configured' => __( 'The Bunny library isn’t set up on this site.', 'cueflag' ),
			'read_only'      => __( 'The Bunny API key can only read. To upload videos from WordPress, use the library’s full API key.', 'cueflag' ),
			'rejected'       => __( 'Bunny didn’t accept that change.', 'cueflag' ),
		);
		return $messages[ $code ] ?? $messages['bad_response'];
	}
}
