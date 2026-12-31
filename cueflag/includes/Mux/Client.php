<?php
namespace Cueflag\Mux;

use Cueflag\Progress\Policy;
use Cueflag\Progress\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Mux API access (plan Task 7, design §7, R2, R7): what a playback ID is (policy, asset,
 * duration, title, status) and, for the editor's picker, pages of the environment's assets. For
 * the block editor's Captions panel (captions plan Task 1): an asset's text tracks, adding and
 * deleting one, and whether the token may write at all. For the editor's upload button (upload
 * plan Task 1): Mux direct uploads, created, read and cancelled, and forget() to drop a lookup.
 *
 * - One HTTP helper, request(), to a fixed host (https://api.mux.com) with paths built from
 *   validated IDs only, no redirects, a 1 MiB cap and a 5 s timeout. It is the only place the
 *   token's Authorization header goes anywhere.
 * - Everything is cached in transients named cueflag_mux_<environment>_…, so what one token learns
 *   is never served under another (R2). Render and the progress route read the cache only
 *   (cached()); a miss schedules one background lookup. Nothing that writes, or asks whether the
 *   token may write, ever runs during a page render.
 * - Failures become fixed codes (ERRORS). The log gets the code and the HTTP status: never a
 *   body, a header, a URL, an ID or anything about the token.
 * - A direct upload's URL is the permission to upload: it's only ever in create_upload()'s return
 *   value. It's never cached, logged or kept in last_error(), and upload() never returns it.
 */
final class Client {
	public const HOOK   = 'cueflag_mux_lookup';
	public const ERRORS = array( 'unauthorized', 'forbidden', 'not_found', 'rate_limited', 'unavailable', 'bad_response', 'read_only', 'rejected', 'bad_track', 'bad_upload', 'too_late' );

	/** A playback or asset ID, as Mux makes them (PickerRoutes validates its route's ID with it). */
	public const ID = '/^[A-Za-z0-9]{1,128}$/D';
	/** An asset-list cursor: base64 or base64url; rawurlencode()d into the query (PickerRoutes validates with it). */
	public const CURSOR = '/^[A-Za-z0-9_=+\/-]{1,512}$/D';
	/** A language a text track may be sent in: a BCP 47 language with at most one subtag ("en", "pt-BR", "es-419"). */
	public const LANGUAGE = '/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/D';
	/**
	 * How Cueflag marks a track it sent: cueflag:<attachment ID>:<first 12 hex of the file's sha1>.
	 * Tracks sent before 0.11.0 say cuemark, the plugin's name then. They are still its own; new ones never say it.
	 */
	public const PASSTHROUGH = '/^(?:cueflag|cuemark):[1-9][0-9]{0,19}:[0-9a-f]{12}$/D';
	/** The languages Mux can generate captions in for a new asset, and "auto" (Mux detects it). */
	public const UPLOAD_CAPTION_LANGUAGES = array( 'en', 'es', 'it', 'pt', 'de', 'fr', 'pl', 'ru', 'nl', 'ca', 'tr', 'sv', 'uk', 'no', 'fi', 'sk', 'el', 'cs', 'hr', 'da', 'ro', 'bg', 'auto' );

	/** What an uploaded video may be played as (no DRM): the one list Settings, Uploads and UploadRoutes read. */
	public const UPLOAD_POLICIES = array( 'public', 'signed' );
	/** An uploaded video's quality (premium isn't offered): the one list Settings and UploadRoutes read. */
	public const UPLOAD_QUALITIES = array( 'basic', 'plus' );
	/** A direct upload's statuses as Mux gives them (UploadRoutes reads it too). */
	public const UPLOAD_STATUSES = array( 'waiting', 'asset_created', 'errored', 'cancelled', 'timed_out' );
	/** Mux's limit for an asset's meta.creator_id and meta.external_id, in code points (Uploads::TEXT_MAX reads it). */
	public const META_ID_MAX = 128;
	/** Mux's own limit for an asset's meta.title, in code points (Uploads::TEXT_MAX reads it). */
	public const TITLE_MAX = 512;

	private const API       = 'https://api.mux.com';
	private const MAX_BYTES = 1048576; // 1 MiB: a page of 100 assets is well under
	private const POLICIES  = array( 'public', 'signed', 'drm' );
	private const TYPES     = array( 'asset', 'live_stream' );
	private const STATUS    = '/^[a-z_]{1,32}$/D';
	private const NAME_MAX  = 255; // a track name we send
	private const URL_MAX   = 2048; // a captions file's URL we send
	private const TAG       = '/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8}){0,3}$/D'; // a language tag as Mux lists it
	private const PROBE_URL = 'https://example.invalid/cueflag-probe.vtt'; // never fetched: the probe's asset can't exist
	private const ACCESS    = array( 'yes', 'no', 'unknown' );

	private const UPLOAD_TIMEOUT   = array( 60, 604800 ); // Mux's range for an upload's timeout, in seconds
	private const UPLOAD_URL_MAX   = 4096; // the upload URL Mux answers with
	private const ASSET_PASS_MAX   = 255; // Mux's limit for an asset's passthrough
	/** An origin as a browser's location.origin gives it: a scheme, a host, maybe a port; no path, user, query or fragment. */
	private const ORIGIN = '#^https?://(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]{2,45}\])(?::(?<port>[0-9]{1,5}))?$#D';

	private const TTL_GOOD      = 12 * HOUR_IN_SECONDS;
	private const TTL_NOT_FOUND = 6 * HOUR_IN_SECONDS;
	private const TTL_FAILED    = 5 * MINUTE_IN_SECONDS;
	private const TTL_LAST_GOOD = 7 * DAY_IN_SECONDS;
	private const TTL_PAGE      = 5 * MINUTE_IN_SECONDS;
	private const TTL_QUEUED    = 5 * MINUTE_IN_SECONDS;
	private const TTL_TRACKS    = 20; // asset_tracks(): a list and the add right after it cost one request
	private const TTL_ACCESS    = 12 * HOUR_IN_SECONDS; // write_access()'s yes or no (an unknown: TTL_FAILED)
	private const MAX_PENDING   = 50; // background lookups scheduled per environment per TTL_QUEUED window
	private const RETRY_MAX     = HOUR_IN_SECONDS; // a Retry-After longer than this is capped
	private const HOLD_MIN      = 20; // Mux refills its bucket of 100 at 5 a second, and of 20 POSTs at 1 a second: 20 s fills either

	/** The fixed code of this request's last failure, or ''. */
	private static string $error = '';
	private static bool $refused = false;
	/** @var array<string, true> codes logged in this request: each once */
	private static array $logged = array();
	/** True while write_access()'s probe runs: the 400 it expects isn't a failure worth logging. */
	private static bool $probing = false;

	/**
	 * What Mux says a playback ID is, asking Mux when the cache doesn't know: null for an invalid
	 * ID, no credentials, an ID Mux doesn't have, or a failure with no last good answer.
	 * last_error() says which failure; an invalid ID is null with last_error() ''. Titles are
	 * plain text, unescaped: escape them where they're printed. For the background lookup and the editor's single-ID
	 * lookup (Task 9); render and the progress route use cached() instead.
	 *
	 * A live stream's answer and a ready asset's are cached 12 hours, with a 7-day last good copy.
	 * An asset that isn't ready (preparing, or errored) is cached 5 minutes and never becomes the
	 * last good copy (an older one is left as it is): a just-uploaded video looked up while Mux
	 * prepares it is asked about again soon, and gets its duration once it's ready.
	 *
	 * An asset's answer also lists its Mux-generated text tracks (`generated`: language and name,
	 * from the asset Mux already sends for the duration, so it costs no request): search and the
	 * transcript prefer an uploaded track to these (generated_tracks(), Hls::pick()).
	 *
	 * @return array{policy: string, type: string, asset_id: ?string, duration_ds: ?int, title: string, status: string, generated?: list<array{language: string, name: string}>}|null
	 */
	public static function lookup( string $playback_id ): ?array {
		self::$error = '';
		$credentials = self::ready( $playback_id );
		if ( ! $credentials ) {
			return null;
		}
		$key   = self::key( $credentials, $playback_id );
		$entry = self::entry( $key, $playback_id );
		if ( null !== $entry ) {
			return self::answer( $key, $playback_id, $entry );
		}
		if ( self::held( $credentials ) ) {
			self::$error = 'rate_limited';
			return self::last_good( $key, $playback_id );
		}

		$ttl    = self::TTL_FAILED;
		$result = self::fetch( $credentials, $playback_id, $ttl );
		if ( is_array( $result ) ) {
			if ( self::settled( $result ) ) {
				set_transient( $key, array( 'id' => $playback_id, 'data' => $result ), self::TTL_GOOD );
				set_transient( $key . '_good', array( 'id' => $playback_id, 'data' => $result ), self::TTL_LAST_GOOD );
			} else {
				// An asset Mux is still preparing (or has errored on) changes soon: kept 5 minutes,
				// and never as the last good answer, so a "preparing" with no duration can't outlive it.
				set_transient( $key, array( 'id' => $playback_id, 'data' => $result ), self::TTL_FAILED );
			}
			return $result;
		}
		$code        = $result;
		self::$error = $code;
		if ( 'not_found' === $code ) {
			// Mux has no such ID: its old answer is no use either.
			set_transient( $key, array( 'id' => $playback_id, 'error' => $code ), self::TTL_NOT_FOUND );
			delete_transient( $key . '_good' );
			return null;
		}
		set_transient( $key, array( 'id' => $playback_id, 'error' => $code ), $ttl );
		return self::last_good( $key, $playback_id );
	}

	/**
	 * What the cache knows about a playback ID, never asking Mux (render and the progress route
	 * use this). On a miss: the last good answer if there is one, and one background lookup per
	 * ID per 5 minutes. It leaves last_error() as the last lookup() or assets() set it.
	 *
	 * @return array{policy: string, type: string, asset_id: ?string, duration_ds: ?int, title: string, status: string, generated?: list<array{language: string, name: string}>}|null
	 */
	public static function cached( string $playback_id ): ?array {
		$error = self::$error;
		try {
			$credentials = self::ready( $playback_id );
			if ( ! $credentials ) {
				return null;
			}
			$key   = self::key( $credentials, $playback_id );
			$entry = self::entry( $key, $playback_id );
			if ( null !== $entry ) {
				return self::answer( $key, $playback_id, $entry );
			}
			if ( false === get_transient( $key . '_q' ) && ! wp_next_scheduled( self::HOOK, array( $playback_id ) ) && self::reserve( $credentials ) ) {
				set_transient( $key . '_q', 1, self::TTL_QUEUED );
				wp_schedule_single_event( time(), self::HOOK, array( $playback_id ) );
			}
			return self::last_good( $key, $playback_id );
		} finally {
			self::$error = $error;
		}
	}

	/**
	 * The `cueflag_progress_mux_duration` filter (Progress\Routes::mux_duration()): the cached Mux
	 * duration of "mux:<playback ID>" in deciseconds, or $duration unchanged for any other key, an
	 * ID the cache doesn't know, a live stream, or a duration outside 1 s to 12 h. Reads the cache only.
	 */
	public static function progress_duration( mixed $duration = null, mixed $media_key = null ): mixed {
		if ( ! is_string( $media_key ) || 1 !== preg_match( Store::MUX_KEY, $media_key ) ) {
			return $duration;
		}
		$ds = self::cached( substr( $media_key, 4 ) )['duration_ds'] ?? null;
		return is_int( $ds ) && $ds >= Policy::MIN_DURATION_DS && $ds <= Policy::MAX_DURATION_DS ? $ds : $duration;
	}

	/**
	 * The cached Mux policy of a playback ID ('public', 'signed' or 'drm'), or null when the cache
	 * doesn't know it. Cache only. Anything that goes wrong (a throwing cron or cache drop-in) is
	 * a miss: render and access checks must never fail on it.
	 */
	public static function policy( string $playback_id ): ?string {
		try {
			$policy = self::cached( $playback_id )['policy'] ?? null;
			return is_string( $policy ) ? $policy : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * The language and name of each Mux-generated text track (text_source generated_*) of the
	 * asset behind this playback ID, from the cache only (cached()): null when the cache doesn't
	 * know (no API, no answer yet, a live stream, or an answer cached before 0.7.0 listed them).
	 * Mux names its English one "English CC", so a name can't tell it apart; the manifest's
	 * subtitle NAME is the track's name (Mux's API reference), which is how Hls::pick() matches.
	 *
	 * @return list<array{language: string, name: string}>|null
	 */
	public static function generated_tracks( string $playback_id ): ?array {
		try {
			$list = self::cached( $playback_id )['generated'] ?? null;
		} catch ( \Throwable ) {
			return null;
		}
		return is_array( $list ) ? $list : null;
	}

	/**
	 * Whether cached() queued a background lookup of this ID in the last TTL_QUEUED (5 minutes)
	 * that hasn't answered yet. Reads the cache only. If WP-Cron never runs, it turns false once
	 * that window passes, as cached() won't queue again while the event waits.
	 */
	public static function queued( string $playback_id ): bool {
		$error = self::$error;
		try {
			$credentials = self::ready( $playback_id );
			return $credentials && false !== get_transient( self::key( $credentials, $playback_id ) . '_q' );
		} catch ( \Throwable ) {
			return false;
		} finally {
			self::$error = $error;
		}
	}

	/**
	 * Whether the API is set up and the cache knows nothing yet about this ID: no entry (not even
	 * a cached failure or "not found") and no last good answer. Such a render can't know whether
	 * the video is signed, so it mustn't be page-cached. Reads the cache only.
	 */
	public static function pending( string $playback_id ): bool {
		$error = self::$error;
		try {
			$credentials = self::ready( $playback_id );
			if ( ! $credentials ) {
				return false;
			}
			$key = self::key( $credentials, $playback_id );
			return null === self::entry( $key, $playback_id ) && null === self::last_good( $key, $playback_id );
		} catch ( \Throwable ) {
			return false;
		} finally {
			self::$error = $error;
		}
	}

	/**
	 * Whether Mux may yet say that this ID is signed: as pending(), and after a failed lookup too. Not once
	 * Mux has said it doesn't know the ID. Reads the cache only.
	 */
	public static function undecided( string $playback_id ): bool {
		$error = self::$error;
		try {
			$credentials = self::ready( $playback_id );
			if ( ! $credentials ) {
				return \Cueflag\Keys::LOCKED === Credentials::problem();
			}
			$key   = self::key( $credentials, $playback_id );
			$entry = self::entry( $key, $playback_id );
			return ! isset( $entry['data'] ) && 'not_found' !== ( $entry['error'] ?? '' ) && null === self::last_good( $key, $playback_id );
		} catch ( \Throwable ) {
			return true;
		} finally {
			self::$error = $error;
		}
	}

	/**
	 * Whether lookup( $playback_id ) would ask Mux now: a valid ID, the API set up, nothing in the
	 * cache for it (not even a failure or "not found") and no 429 hold. Reads the cache only and,
	 * unlike cached(), schedules nothing. The picker's lookup route counts only these against a
	 * user's limit (PickerRoutes).
	 */
	public static function would_request( string $playback_id ): bool {
		$error = self::$error;
		try {
			$credentials = self::ready( $playback_id );
			return $credentials && null === self::entry( self::key( $credentials, $playback_id ), $playback_id ) && ! self::held( $credentials );
		} finally {
			self::$error = $error;
		}
	}

	/** Whether assets( $cursor ) would ask Mux now: a usable cursor, the API set up, the page not cached, no hold. Cache only. */
	public static function would_request_page( string $cursor ): bool {
		if ( '' !== $cursor && 1 !== preg_match( self::CURSOR, $cursor ) ) {
			return false;
		}
		$credentials = Credentials::from_config();
		return $credentials && null === self::page( self::page_key( $credentials, $cursor ) ) && ! self::held( $credentials );
	}

	/**
	 * Whether one more background lookup may be scheduled now: at most MAX_PENDING per
	 * TTL_QUEUED window (a fixed window, kept in one transient per environment). Content that
	 * names playback IDs can come from many hands, so cached() on render must not grow the cron
	 * queue without limit. Not atomic: a race may let a few extra through, which is harmless.
	 */
	private static function reserve( Credentials $credentials ): bool {
		$key    = 'cueflag_mux_' . $credentials->environment() . '__pending';
		$now    = time();
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! is_int( $window['until'] ?? null ) || ! is_int( $window['n'] ?? null ) || $window['until'] <= $now ) {
			$window = array( 'n' => 0, 'until' => $now + self::TTL_QUEUED );
		}
		if ( $window['n'] >= self::MAX_PENDING ) {
			return false;
		}
		++$window['n'];
		set_transient( $key, $window, max( 1, $window['until'] - $now ) );
		return true;
	}

	/**
	 * The cueflag_mux_lookup event: the ID comes back from the cron option, so it is checked
	 * again before anything is built from it.
	 */
	public static function scheduled( mixed $playback_id = null ): void {
		if ( is_string( $playback_id ) && 1 === preg_match( self::ID, $playback_id ) ) {
			self::lookup( $playback_id );
		}
	}

	/**
	 * A page of the environment's assets, 100 at a time, newest first (Mux's order), trimmed to
	 * what the picker shows. Each page is cached 5 minutes per environment and cursor. For the
	 * picker's browse route only.
	 *
	 * @return array{items: list<array{asset_id: string, title: string, duration: ?float, status: string, created_at: int, playback_ids: list<array{id: string, policy: string}>}>, next: string}|\WP_Error
	 */
	public static function assets( string $cursor = '' ): array|\WP_Error {
		self::$error = '';
		if ( '' !== $cursor && 1 !== preg_match( self::CURSOR, $cursor ) ) {
			return self::error( 'bad_cursor' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		$key  = self::page_key( $credentials, $cursor );
		$page = self::page( $key );
		if ( null !== $page ) {
			return $page;
		}
		if ( self::held( $credentials ) ) {
			return self::error( 'rate_limited' );
		}
		$path = '/video/v1/assets?limit=100' . ( '' === $cursor ? '' : '&cursor=' . rawurlencode( $cursor ) );
		$data = self::request( $credentials, 'GET', $path, null, $raw );
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		if ( ! array_is_list( $data ) ) {
			return self::error( self::fail( 'bad_response', 200 ) );
		}
		$items = array();
		foreach ( $data as $asset ) {
			$item = is_array( $asset ) ? self::item( $asset ) : null;
			if ( $item ) {
				$items[] = $item;
			}
		}
		$next = $raw['next_cursor'] ?? null;
		if ( null !== $next && ( ! is_string( $next ) || 1 !== preg_match( self::CURSOR, $next ) ) ) {
			self::fail( 'bad_response', 200 ); // a cursor we can't send back: the list ends here
			$next = null;
		}
		$page = array(
			'items' => $items,
			'next'  => $next ?? '',
		);
		set_transient( $key, $page, self::TTL_PAGE );
		return $page;
	}

	private static function page_key( Credentials $credentials, string $cursor ): string {
		return 'cueflag_mux_' . $credentials->environment() . '__assets_' . md5( $cursor );
	}

	/** A cached page of assets, or null. */
	private static function page( string $key ): ?array {
		$page = get_transient( $key );
		return is_array( $page ) && isset( $page['items'], $page['next'] ) ? $page : null;
	}

	/**
	 * An asset's status, playback IDs and text tracks, asked of Mux afresh (never through the
	 * 12-hour lookup cache) and held 20 s, so the editor's list and the add right after it cost one
	 * request. Each track is trimmed to an allow-list, and its passthrough comes back only when
	 * it's Cueflag's own mark (PASSTHROUGH): another system's notes never leave this class. Names
	 * are plain text, unescaped. For the Captions panel's routes: never during a page render.
	 *
	 * $fresh skips the held list (and holds what it reads): the checks before a write use it, since
	 * a list GET that was under way when a write cleared the hold can have stored a stale list.
	 *
	 * @return array{status: string, playback_ids: list<array{id: string, policy: string}>, tracks: list<array{id: string, text_type: string, text_source: string, language_code: string, name: string, closed_captions: bool, status: string, passthrough?: string, problem?: string}>}|\WP_Error
	 */
	public static function asset_tracks( string $asset_id, bool $fresh = false ): array|\WP_Error {
		self::$error = '';
		if ( 1 !== preg_match( self::ID, $asset_id ) ) {
			return self::error( 'not_found' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		$key  = self::tracks_key( $credentials, $asset_id );
		$held = $fresh ? false : get_transient( $key );
		// As in entry(): a row another ID wrote (the same but for case) is a miss.
		if ( is_array( $held ) && ( $held['id'] ?? null ) === $asset_id && is_array( $held['data'] ?? null ) ) {
			return $held['data'];
		}
		if ( self::held( $credentials ) ) {
			return self::error( 'rate_limited' );
		}
		$asset = self::request( $credentials, 'GET', '/video/v1/assets/' . $asset_id );
		if ( is_string( $asset ) ) {
			return self::error( $asset );
		}
		$status = $asset['status'] ?? null;
		if ( ! is_string( $status ) || 1 !== preg_match( self::STATUS, $status ) ) {
			return self::error( self::fail( 'bad_response', 200 ) );
		}
		$tracks = array();
		foreach ( is_array( $asset['tracks'] ?? null ) ? $asset['tracks'] : array() as $track ) {
			$item = is_array( $track ) ? self::text_track( $track ) : null;
			if ( $item ) {
				$tracks[] = $item;
			}
		}
		$data = array(
			'status'       => $status,
			'playback_ids' => self::playback_ids( $asset['playback_ids'] ?? null ),
			'tracks'       => $tracks,
		);
		set_transient( $key, array( 'id' => $asset_id, 'data' => $data ), self::TTL_TRACKS );
		return $data;
	}

	/**
	 * Adds a subtitles track to a ready asset: Mux downloads the file (WebVTT or SRT) from
	 * $track['url'], an https URL. $track holds url and language_code (LANGUAGE), and optionally
	 * name (plain text, unique among the asset's text tracks: the caller sees to that),
	 * closed_captions (a bool) and passthrough (PASSTHROUGH). Anything else in it, a type
	 * included, is ignored: this only ever sends a text track of subtitles. A track that can't be
	 * sent as given is `bad_track` without asking Mux (`rejected` is Mux's own refusal).
	 *
	 * @param array{url: string, language_code: string, name?: string, closed_captions?: bool, passthrough?: string} $track
	 * @return array{id: string, status: string}|\WP_Error the new track (its status is usually "preparing")
	 */
	public static function create_text_track( string $asset_id, array $track ): array|\WP_Error {
		self::$error = '';
		if ( 1 !== preg_match( self::ID, $asset_id ) ) {
			return self::error( 'not_found' );
		}
		$body = self::track_body( $track );
		if ( null === $body ) {
			return self::error( 'bad_track' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( self::held( $credentials, 'POST' ) ) {
			return self::error( 'rate_limited' );
		}
		$ttl  = self::TTL_FAILED;
		$http = 0;
		$data = self::request( $credentials, 'POST', '/video/v1/assets/' . $asset_id . '/tracks', $body, $raw, $ttl, $http );
		delete_transient( self::tracks_key( $credentials, $asset_id ) ); // the held list is stale (even a timeout may have added it)
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		$id     = $data['id'] ?? null;
		$status = $data['status'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID, $id ) || ! is_string( $status ) || 1 !== preg_match( self::STATUS, $status ) ) {
			return self::error( self::fail( 'bad_response', $http ) );
		}
		return array(
			'id'     => $id,
			'status' => $status,
		);
	}

	/**
	 * Deletes one of an asset's tracks. A track Mux doesn't have (a 404) is already gone: done.
	 * This checks only the IDs' shape: the caller checks the track is one it may delete.
	 */
	public static function delete_track( string $asset_id, string $track_id ): true|\WP_Error {
		self::$error = '';
		if ( 1 !== preg_match( self::ID, $asset_id ) || 1 !== preg_match( self::ID, $track_id ) ) {
			return self::error( 'not_found' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( self::held( $credentials ) ) { // a DELETE draws on the same bucket as a GET
			return self::error( 'rate_limited' );
		}
		$result = self::request( $credentials, 'DELETE', '/video/v1/assets/' . $asset_id . '/tracks/' . $track_id );
		delete_transient( self::tracks_key( $credentials, $asset_id ) ); // the held list is stale
		if ( is_array( $result ) || 'not_found' === $result ) {
			return true;
		}
		return self::error( $result );
	}

	/**
	 * Whether the token may write (add and delete tracks, upload videos): 'yes', 'no' (a read-only
	 * token) or 'unknown'.
	 * Mux has no way to ask a token what it may do, so this asks to add a track to an asset that
	 * can't exist (40 random letters), with an otherwise complete, valid body, so nothing can be
	 * created. Mux checks the token's permission first: a read-only token gets 403, "no". A Read
	 * and Write token gets past that check and then fails on the ID: Mux answers 400 ("Failed to
	 * parse ID", because its IDs carry a check that no made-up ID passes; seen with a real token
	 * on 2026-12-14), or 404 if it ever looks the asset up instead. A 400, 404 or 422 is "yes";
	 * anything else is "unknown".
	 *
	 * The answer is kept 12 hours per environment (an unknown, 5 minutes). A real write's 403
	 * makes it "no" at once, and forget_write_access() (Settings' "Check again") clears it. No
	 * credentials, or a POST hold, is "unknown" without asking. It's a POST to Mux: never call it
	 * during a page render (a test holds its callers to a list).
	 *
	 * @return 'yes'|'no'|'unknown'
	 */
	public static function write_access(): string {
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return 'unknown';
		}
		$key   = self::access_key( $credentials );
		$known = get_transient( $key );
		if ( in_array( $known, self::ACCESS, true ) ) {
			return $known;
		}
		if ( self::held( $credentials, 'POST' ) ) {
			return 'unknown';
		}
		$probe  = array(
			'url'           => self::PROBE_URL,
			'type'          => 'text',
			'text_type'     => 'subtitles',
			'language_code' => 'en',
		);
		self::$probing = true;
		try {
			$answer = self::request( $credentials, 'POST', '/video/v1/assets/' . self::probe_id() . '/tracks', $probe );
		} finally {
			self::$probing = false;
		}
		$access = match ( $answer ) {
			'read_only'             => 'no',
			'not_found', 'rejected' => 'yes', // past the permission check: the made-up asset ID was refused
			default                 => 'unknown',
		};
		self::$refused = 'unauthorized' === $answer;
		set_transient( $key, $access, 'unknown' === $access ? self::TTL_FAILED : self::TTL_ACCESS );
		return $access;
	}

	/**
	 * What write_access() last learned for this environment, never asking Mux: 'unknown' when
	 * nothing is cached (or there are no credentials). Safe anywhere, a page render included (the
	 * block editor's data reads it).
	 *
	 * @return 'yes'|'no'|'unknown'
	 */
	public static function known_write_access(): string {
		$credentials = Credentials::from_config();
		$known       = $credentials ? get_transient( self::access_key( $credentials ) ) : false;
		return in_array( $known, self::ACCESS, true ) ? $known : 'unknown';
	}

	/** Whether Mux refused the token itself (a 401) when write_access() asked in this request. */
	public static function refused(): bool {
		return self::$refused;
	}

	/** Settings' "Check again": forgets what write_access() learned, so its next call asks Mux. */
	public static function forget_write_access(): void {
		$credentials = Credentials::from_config();
		if ( $credentials ) {
			delete_transient( self::access_key( $credentials ) );
		}
	}

	/**
	 * Asks Mux for a direct upload: a URL the browser sends one video file to, from which Mux makes
	 * a new asset. $upload holds cors_origin (the editor page's origin: http or https, no path),
	 * timeout (seconds, 60 to 604800), policy ('public' or 'signed'), quality ('basic' or 'plus'),
	 * mp4 (a bool: a static rendition at the highest resolution), captions (null, or one of
	 * UPLOAD_CAPTION_LANGUAGES: Mux generates a track), title, creator_id and external_id (plain
	 * text, the caller trims them; blank ones are left out) and passthrough. The body is built from
	 * these keys alone: anything else in $upload is ignored. A value that can't be sent as given (a
	 * title over 512 code points, an ID over 128, a passthrough over 255, an unknown policy, quality
	 * or language, an origin with a path) is `bad_upload` without asking Mux.
	 *
	 * The answer's url is the permission to upload one file into the account until the upload times
	 * out: it goes back to the caller and nowhere else (never cached, logged or in last_error()). It
	 * must be https and at most 4096 characters, and the id must match ID, or it's `bad_response`
	 * (as is a 404: this POST names nothing that could be missing).
	 * timeout is Mux's, or the one asked for when Mux's answer has none in range.
	 *
	 * @param array{cors_origin: string, timeout: int, policy: string, quality: string, mp4?: bool, captions?: ?string, title?: string, creator_id?: string, external_id?: string, passthrough?: string} $upload
	 * @return array{id: string, url: string, timeout: int}|\WP_Error
	 */
	public static function create_upload( array $upload ): array|\WP_Error {
		self::$error = '';
		$body        = self::upload_body( $upload );
		if ( null === $body ) {
			return self::error( 'bad_upload' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( self::held( $credentials, 'POST' ) ) {
			return self::error( 'rate_limited' );
		}
		$ttl  = self::TTL_FAILED;
		$http = 0;
		$data = self::request( $credentials, 'POST', '/video/v1/uploads', $body, $raw, $ttl, $http );
		unset( $raw ); // it holds the URL too
		if ( is_string( $data ) ) {
			return self::error(
				match ( $data ) {
					'bad_track' => 'bad_upload', // the body couldn't be encoded: nothing was sent
					'not_found' => self::fail( 'bad_response', $http ), // a POST here has nothing to miss: the path moved, or something else answered
					default     => $data,
				}
			);
		}
		$id  = $data['id'] ?? null;
		$url = $data['url'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID, $id )
			|| ! is_string( $url ) || strlen( $url ) > self::UPLOAD_URL_MAX || 1 !== preg_match( '#^https://[\x21-\x7E]+$#D', $url )
			|| '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return self::error( self::fail( 'bad_response', $http ) );
		}
		$timeout = $data['timeout'] ?? null;
		return array(
			'id'      => $id,
			'url'     => $url,
			'timeout' => is_int( $timeout ) && $timeout >= self::UPLOAD_TIMEOUT[0] && $timeout <= self::UPLOAD_TIMEOUT[1] ? $timeout : $body['timeout'],
		);
	}

	/**
	 * Where a direct upload is: status (waiting, asset_created, errored, cancelled or timed_out),
	 * asset_id (for asset_created only, when Mux has made the asset) and error_type (for errored
	 * only, a lower-case word, when Mux gave one; null otherwise). Asked of Mux every time; nothing
	 * is kept. Never the upload's URL, and never Mux's error message.
	 *
	 * @return array{status: string, asset_id: ?string, error_type: ?string}|\WP_Error
	 */
	public static function upload( string $upload_id ): array|\WP_Error {
		self::$error = '';
		if ( 1 !== preg_match( self::ID, $upload_id ) ) {
			return self::error( 'not_found' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( self::held( $credentials ) ) {
			return self::error( 'rate_limited' );
		}
		$data = self::request( $credentials, 'GET', '/video/v1/uploads/' . $upload_id );
		if ( is_string( $data ) ) {
			return self::error( $data );
		}
		$status = $data['status'] ?? null;
		if ( ! in_array( $status, self::UPLOAD_STATUSES, true ) ) {
			return self::error( self::fail( 'bad_response', 200 ) );
		}
		$asset_id = null;
		if ( 'asset_created' === $status ) {
			$asset_id = $data['asset_id'] ?? null;
			if ( ! is_string( $asset_id ) || 1 !== preg_match( self::ID, $asset_id ) ) {
				return self::error( self::fail( 'bad_response', 200 ) );
			}
		}
		$type = 'errored' === $status ? ( $data['error']['type'] ?? null ) : null;
		return array(
			'status'     => $status,
			'asset_id'   => $asset_id,
			'error_type' => is_string( $type ) && 1 === preg_match( self::STATUS, $type ) ? $type : null,
		);
	}

	/**
	 * Cancels a direct upload that's still waiting, so Mux never makes its asset. Done on a 200, and
	 * on a 404 (Mux has no such upload). Mux answers 403 once the upload is past waiting (its asset
	 * made, or the upload cancelled, timed out or errored): that's `too_late`, and says nothing about
	 * the token (write_access() learns nothing from it). Like a 404, it's an expected race, not logged.
	 */
	public static function cancel_upload( string $upload_id ): true|\WP_Error {
		self::$error = '';
		if ( 1 !== preg_match( self::ID, $upload_id ) ) {
			return self::error( 'not_found' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( self::held( $credentials ) ) { // a PUT draws on the same bucket as a GET
			return self::error( 'rate_limited' );
		}
		$result = self::request( $credentials, 'PUT', '/video/v1/uploads/' . $upload_id . '/cancel', forbidden: 'too_late' );
		if ( is_array( $result ) || 'not_found' === $result ) {
			return true;
		}
		return self::error( $result );
	}

	/**
	 * Drops what the lookup cache knows about a playback ID in this environment (its 12-hour entry,
	 * its last good answer, and the mark that a background lookup was queued), so the next lookup()
	 * or render asks Mux. For an uploaded video once Mux has made it ready. Asks Mux nothing.
	 */
	public static function forget( string $playback_id ): void {
		if ( 1 !== preg_match( self::ID, $playback_id ) ) {
			return;
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return;
		}
		$key = self::key( $credentials, $playback_id );
		delete_transient( $key );
		delete_transient( $key . '_good' );
		delete_transient( $key . '_q' );
	}

	/** The body create_upload() sends, from the allowed keys only; null when one can't be sent. */
	private static function upload_body( array $upload ): ?array {
		$origin   = $upload['cors_origin'] ?? null;
		$timeout  = $upload['timeout'] ?? null;
		$policy   = $upload['policy'] ?? null;
		$quality  = $upload['quality'] ?? null;
		$mp4      = $upload['mp4'] ?? false;
		$captions = $upload['captions'] ?? null;
		if ( ! is_string( $origin ) || 1 !== preg_match( self::ORIGIN, $origin, $parts ) || ( '' !== ( $parts['port'] ?? '' ) && ( (int) $parts['port'] < 1 || (int) $parts['port'] > 65535 ) )
			|| ! is_int( $timeout ) || $timeout < self::UPLOAD_TIMEOUT[0] || $timeout > self::UPLOAD_TIMEOUT[1]
			|| ! in_array( $policy, self::UPLOAD_POLICIES, true ) || ! in_array( $quality, self::UPLOAD_QUALITIES, true )
			|| ! is_bool( $mp4 ) || ( null !== $captions && ! in_array( $captions, self::UPLOAD_CAPTION_LANGUAGES, true ) ) ) {
			return null;
		}
		$settings = array(
			'playback_policies' => array( $policy ),
			'video_quality'     => $quality,
		);
		if ( $mp4 ) {
			$settings['static_renditions'] = array( array( 'resolution' => 'highest' ) );
		}
		if ( null !== $captions ) {
			$settings['inputs'] = array( array( 'generated_subtitles' => array( array( 'language_code' => $captions ) ) ) );
		}
		$meta = array();
		foreach ( array( 'title' => self::TITLE_MAX, 'creator_id' => self::META_ID_MAX, 'external_id' => self::META_ID_MAX ) as $field => $max ) {
			$text = self::plain( $upload[ $field ] ?? null, $max );
			if ( null === $text ) {
				return null;
			}
			if ( '' !== $text ) {
				$meta[ $field ] = $text;
			}
		}
		if ( $meta ) {
			$settings['meta'] = $meta;
		}
		$passthrough = self::plain( $upload['passthrough'] ?? null, self::ASSET_PASS_MAX );
		if ( null === $passthrough ) {
			return null;
		}
		if ( '' !== $passthrough ) {
			$settings['passthrough'] = $passthrough;
		}
		return array(
			'cors_origin'        => $origin,
			'timeout'            => $timeout,
			'new_asset_settings' => $settings,
		);
	}

	/**
	 * Text Cueflag sends to Mux: '' for none (null or blank), the text without controls and bidi
	 * overrides (as title() cleans it) when it's at most $max code points, and null when it can't be
	 * sent (not a string, not UTF-8, or too long).
	 */
	private static function plain( mixed $value, int $max ): ?string {
		if ( null === $value ) {
			return '';
		}
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}
		$text = trim( self::strip( $value ) );
		return mb_strlen( $text ) > $max ? null : $text;
	}

	private static function tracks_key( Credentials $credentials, string $asset_id ): string {
		// Under 172 characters (WordPress's limit for a transient name): 12 + 12 + 9 + 128.
		return 'cueflag_mux_' . $credentials->environment() . '__tracks_' . $asset_id;
	}

	private static function access_key( Credentials $credentials ): string {
		return 'cueflag_mux_' . $credentials->environment() . '__write';
	}

	/** 40 random letters: no asset Mux made has this ID. */
	private static function probe_id(): string {
		$letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
		$id      = '';
		for ( $i = 0; $i < 40; $i++ ) {
			$id .= $letters[ random_int( 0, 51 ) ];
		}
		return $id;
	}

	/** One of an asset's tracks, trimmed to the allow-list, when it's a text track; null otherwise. */
	private static function text_track( array $track ): ?array {
		$id     = $track['id'] ?? null;
		$status = $track['status'] ?? null;
		if ( 'text' !== ( $track['type'] ?? null ) || ! is_string( $id ) || 1 !== preg_match( self::ID, $id )
			|| ! is_string( $status ) || 1 !== preg_match( self::STATUS, $status ) ) {
			return null;
		}
		$language = $track['language_code'] ?? null;
		$item     = array(
			'id'              => $id,
			'text_type'       => self::word( $track['text_type'] ?? null ),
			'text_source'     => self::word( $track['text_source'] ?? null ),
			'language_code'   => is_string( $language ) && 1 === preg_match( self::TAG, $language ) ? $language : '',
			'name'            => self::title( $track['name'] ?? null ),
			'closed_captions' => true === ( $track['closed_captions'] ?? null ),
			'status'          => $status,
		);
		$passthrough = $track['passthrough'] ?? null;
		if ( is_string( $passthrough ) && 1 === preg_match( self::PASSTHROUGH, $passthrough ) ) {
			$item['passthrough'] = $passthrough; // Cueflag's own mark only: anyone else's notes stay at Mux
		}
		$problem = 'errored' === $status && is_array( $track['error'] ?? null ) ? self::word( $track['error']['type'] ?? null ) : '';
		if ( '' !== $problem ) {
			$item['problem'] = $problem; // such as download_failed; Mux's message names the file's address, and stays here
		}
		return $item;
	}

	/** One of Mux's lower-case words (a status, a source, a text type), or '' when it isn't one. */
	private static function word( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( self::STATUS, $value ) ? $value : '';
	}

	/** The body create_text_track() sends, from the allowed keys only; null when one can't be sent. */
	private static function track_body( array $track ): ?array {
		$url      = $track['url'] ?? null;
		$language = $track['language_code'] ?? null;
		if ( ! is_string( $url ) || strlen( $url ) > self::URL_MAX || 1 !== preg_match( '#^https://[\x21-\x7E]+$#D', $url )
			|| '' === (string) wp_parse_url( $url, PHP_URL_HOST )
			|| ! is_string( $language ) || 1 !== preg_match( self::LANGUAGE, $language ) ) {
			return null;
		}
		$body = array(
			'url'           => $url,
			'type'          => 'text',
			'text_type'     => 'subtitles',
			'language_code' => $language,
		);
		$name = $track['name'] ?? null;
		if ( null !== $name ) {
			$name = is_string( $name ) ? self::title( $name ) : '';
			if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
				return null;
			}
			$body['name'] = $name;
		}
		$sdh = $track['closed_captions'] ?? false;
		if ( ! is_bool( $sdh ) ) {
			return null;
		}
		$body['closed_captions'] = $sdh;
		$passthrough             = $track['passthrough'] ?? null;
		if ( null !== $passthrough ) {
			if ( ! is_string( $passthrough ) || 1 !== preg_match( self::PASSTHROUGH, $passthrough ) ) {
				return null;
			}
			$body['passthrough'] = $passthrough;
		}
		return $body;
	}

	/** The fixed code of this request's last failure of lookup(), assets(), asset_tracks(), create_text_track(), delete_track(), create_upload(), upload() or cancel_upload(), or ''. */
	public static function last_error(): string {
		return self::$error;
	}

	/** Test hook: forget this request's last error and what was logged. */
	public static function reset(): void {
		self::$error   = '';
		self::$refused = false;
		self::$logged = array();
	}

	/** The credentials, when the ID is valid and the API is set up; null otherwise. */
	private static function ready( string $playback_id ): ?Credentials {
		if ( 1 !== preg_match( self::ID, $playback_id ) ) {
			return null;
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			self::$error = 'not_configured';
		}
		return $credentials;
	}

	private static function key( Credentials $credentials, string $playback_id ): string {
		// Under 172 characters (WordPress's limit for a transient name): 12 + 12 + 1 + 128 + 5.
		return 'cueflag_mux_' . $credentials->environment() . '_' . $playback_id;
	}

	/**
	 * The cache entry for this ID, or null. options.option_name compares without case, so the row
	 * for "abc" can be the one "ABC" wrote: an entry for another ID is a miss.
	 */
	private static function entry( string $key, string $playback_id ): ?array {
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || ( $entry['id'] ?? null ) !== $playback_id ) {
			return null;
		}
		if ( isset( $entry['data'] ) && is_array( $entry['data'] ) ) {
			return $entry;
		}
		return isset( $entry['error'] ) && in_array( $entry['error'], self::ERRORS, true ) ? $entry : null;
	}

	/** A cache entry's answer: its data; null for not_found; the last good answer for a failure. */
	private static function answer( string $key, string $playback_id, array $entry ): ?array {
		if ( isset( $entry['data'] ) ) {
			return $entry['data'];
		}
		self::$error = $entry['error'];
		return 'not_found' === $entry['error'] ? null : self::last_good( $key, $playback_id );
	}

	private static function last_good( string $key, string $playback_id ): ?array {
		$good = get_transient( $key . '_good' );
		return is_array( $good ) && ( $good['id'] ?? null ) === $playback_id && is_array( $good['data'] ?? null ) ? $good['data'] : null;
	}

	/** Whether a 429 has paused this environment's requests of this method: POST, or the rest. */
	private static function held( Credentials $credentials, string $method = 'GET' ): bool {
		return false !== get_transient( self::hold_key( $credentials, $method ) );
	}

	/**
	 * Mux has two buckets per environment: POSTs (20, refilled at 1 a second), and everything else
	 * (100, at 5 a second). Each has its own hold, so a burst of adds never stops playback lookups.
	 */
	private static function hold_key( Credentials $credentials, string $method ): string {
		return 'cueflag_mux_' . $credentials->environment() . ( 'POST' === $method ? '__hold_post' : '__hold' );
	}

	/** Whether an answer is worth keeping 12 hours: a live stream's, or a ready asset's. */
	private static function settled( array $answer ): bool {
		return 'asset' !== ( $answer['type'] ?? null ) || 'ready' === ( $answer['status'] ?? null );
	}

	/**
	 * The playback ID, then its asset for an asset (a live stream: policy and type only).
	 *
	 * @param int $ttl set to how long a failure is cached
	 * @return array|string the answer, or a failure's code
	 */
	private static function fetch( Credentials $credentials, string $playback_id, int &$ttl ): array|string {
		$ttl  = self::TTL_FAILED;
		$data = self::request( $credentials, 'GET', '/video/v1/playback-ids/' . $playback_id, null, $raw, $ttl );
		if ( is_string( $data ) ) {
			return $data;
		}
		$policy = $data['policy'] ?? null;
		$type   = $data['object']['type'] ?? null;
		$object = $data['object']['id'] ?? null;
		if ( ! in_array( $policy, self::POLICIES, true ) || ! in_array( $type, self::TYPES, true )
			|| ! is_string( $object ) || 1 !== preg_match( self::ID, $object ) ) {
			return self::fail( 'bad_response', 200 );
		}
		if ( 'live_stream' === $type ) {
			return array( 'policy' => $policy, 'type' => $type, 'asset_id' => null, 'duration_ds' => null, 'title' => '', 'status' => '' );
		}

		$asset = self::request( $credentials, 'GET', '/video/v1/assets/' . $object, null, $raw, $ttl );
		if ( is_string( $asset ) ) {
			return $asset;
		}
		$status = $asset['status'] ?? null;
		if ( ! is_string( $status ) || 1 !== preg_match( self::STATUS, $status ) ) {
			return self::fail( 'bad_response', 200 );
		}
		$seconds = self::seconds( $asset['duration'] ?? null );
		return array(
			'policy'      => $policy,
			'type'        => $type,
			'asset_id'    => $object,
			'duration_ds' => null === $seconds ? null : (int) round( $seconds * 10 ),
			'title'       => self::title( $asset['meta']['title'] ?? null ),
			'status'      => $status,
			'generated'   => self::generated( $asset['tracks'] ?? null ),
		);
	}

	/**
	 * An asset's Mux-generated text tracks (text_source generated_vod, generated_live…), as
	 * language (lower case, '' when unusable) and name (plain text), at most MAX_RENDITIONS.
	 *
	 * @return list<array{language: string, name: string}>
	 */
	private static function generated( mixed $tracks ): array {
		$out = array();
		foreach ( is_array( $tracks ) ? $tracks : array() as $track ) {
			if ( ! is_array( $track ) || 'text' !== ( $track['type'] ?? null ) || ! str_starts_with( self::word( $track['text_source'] ?? null ), 'generated' ) ) {
				continue;
			}
			$language = $track['language_code'] ?? null;
			$out[]    = array(
				'language' => is_string( $language ) && 1 === preg_match( self::TAG, $language ) ? strtolower( $language ) : '',
				'name'     => self::title( $track['name'] ?? null ),
			);
			if ( count( $out ) >= \Cueflag\Hls::MAX_RENDITIONS ) {
				break;
			}
		}
		return $out;
	}

	/** One asset of a page, trimmed to the allow-list; null when its ID or status is unusable. */
	private static function item( array $asset ): ?array {
		$id     = $asset['id'] ?? null;
		$status = $asset['status'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID, $id ) || ! is_string( $status ) || 1 !== preg_match( self::STATUS, $status ) ) {
			return null;
		}
		$seconds = self::seconds( $asset['duration'] ?? null );
		$created = $asset['created_at'] ?? null;
		return array(
			'asset_id'     => $id,
			'title'        => self::title( $asset['meta']['title'] ?? null ),
			'duration'     => null === $seconds ? null : round( $seconds, 1 ),
			'status'       => $status,
			'created_at'   => ( is_string( $created ) && ctype_digit( $created ) ) || is_int( $created ) ? (int) $created : 0,
			'playback_ids' => self::playback_ids( $asset['playback_ids'] ?? null ),
		);
	}

	/**
	 * An asset's playback IDs with a known policy, trimmed to ID and policy.
	 *
	 * @return list<array{id: string, policy: string}>
	 */
	private static function playback_ids( mixed $list ): array {
		$ids = array();
		foreach ( is_array( $list ) ? $list : array() as $pb ) {
			if ( is_array( $pb ) && is_string( $pb['id'] ?? null ) && 1 === preg_match( self::ID, $pb['id'] ) && in_array( $pb['policy'] ?? null, self::POLICIES, true ) ) {
				$ids[] = array( 'id' => $pb['id'], 'policy' => $pb['policy'] );
			}
		}
		return $ids;
	}

	/** A duration in seconds: finite, positive, at most a week; null otherwise. */
	private static function seconds( mixed $value ): ?float {
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$value = (float) $value;
		return is_finite( $value ) && $value > 0 && $value <= WEEK_IN_SECONDS ? $value : null;
	}

	/**
	 * A title as plain UTF-8 text, at most 512 characters; '' for none. Without C0 and C1 controls
	 * and bidi overrides and isolates (U+202A–202E, U+2066–2069), which could reorder the text
	 * around it in the editor. Not HTML-escaped: escape it at output.
	 */
	private static function title( mixed $value ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}
		return trim( mb_substr( self::strip( $value ), 0, self::TITLE_MAX ) );
	}

	/** UTF-8 text without C0 and C1 controls and bidi overrides and isolates (title() says why). */
	private static function strip( string $value ): string {
		return (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $value );
	}

	/**
	 * The only request Cueflag makes with the token: $method (GET, POST, PUT or DELETE) to
	 * https://api.mux.com . $path, with $body sent as JSON. Success is a 200 for a GET or a PUT, a
	 * 200 or 201 for a POST, and a 200 or 204 for a DELETE. A DELETE's body, a PUT's and a 204's are
	 * never read (nothing in them is used); any other success's must hold `data`. Returns that
	 * `data` (an array; empty when unread), or a fixed code.
	 * $raw gets the whole decoded body; $ttl how long a failure is cached (longer for a 429 that
	 * says so); $status the HTTP status (0 when there was no answer), for the caller's log line.
	 *
	 * A write's 403 is `read_only` (and write_access() learns "no" at once), and its 400 or 422 is
	 * `rejected`: Mux's reasons are never read, kept or shown. $forbidden, when given, is a 403's
	 * code instead, for the one call whose 403 means something else (cancel_upload(): too late);
	 * write_access() learns nothing from it.
	 */
	private static function request( Credentials $credentials, string $method, string $path, ?array $body = null, mixed &$raw = null, int &$ttl = self::TTL_FAILED, int &$status = 0, string $forbidden = '' ): array|string {
		$raw    = array();
		$status = 0;
		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => $credentials->authorization(),
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			try {
				$args['body'] = json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				return 'bad_track'; // nothing was sent
			}
			$args['headers']['Content-Type'] = 'application/json';
		}
		$args += array(
			'timeout'             => 5,
			'redirection'         => 0, // a 3xx is a bad response, never followed with the header
			'limit_response_size' => self::MAX_BYTES + 1, // a body this long was cut off: too large
			'user-agent'          => 'Cueflag/' . CUEFLAG_VERSION,
		);
		try {
			$response = wp_remote_request( self::API . $path, $args );
		} catch ( \Throwable $e ) {
			// Another plugin's HTTP filter threw. Its trace holds these arguments, header and all:
			// it stops here, unlogged, so no error tracker ever sees it.
			unset( $e );
			return self::fail( 'unavailable', 0 );
		}
		if ( is_wp_error( $response ) ) {
			return self::fail( 'unavailable', 0 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$write  = 'GET' !== $method;
		$ok     = match ( $method ) {
			'POST'   => array( 200, 201 ),
			'DELETE' => array( 200, 204 ),
			default  => array( 200 ),
		};
		if ( ! in_array( $status, $ok, true ) ) {
			$code = match ( true ) {
				401 === $status                                  => 'unauthorized',
				403 === $status && '' !== $forbidden             => $forbidden,
				403 === $status                                  => $write ? 'read_only' : 'forbidden',
				404 === $status                                  => 'not_found',
				429 === $status                                  => 'rate_limited',
				$write && ( 400 === $status || 422 === $status ) => 'rejected',
				$status < 100 || $status >= 500                  => 'unavailable',
				default                                          => 'bad_response', // 1xx, other 2xx, 3xx, other 4xx
			};
			if ( 'rate_limited' === $code ) {
				$ttl = self::rate_limited( $credentials, $response, $method );
			} elseif ( 'read_only' === $code ) {
				set_transient( self::access_key( $credentials ), 'no', self::TTL_ACCESS );
			}
			// A 404, or the 403 a caller expects ($forbidden): an answer, not a failure to log.
			return 'not_found' === $code || ( '' !== $forbidden && $forbidden === $code ) ? $code : self::fail( $code, $status );
		}
		if ( 204 === $status || 'DELETE' === $method || 'PUT' === $method ) {
			return array(); // no content, or nothing in it to use
		}
		$text = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return self::fail( 'bad_response', $status );
		}
		$json = json_decode( $text, true, 32 );
		if ( ! is_array( $json ) || ! is_array( $json['data'] ?? null ) ) {
			return self::fail( 'bad_response', $status );
		}
		$raw = $json;
		return $json['data'];
	}

	/**
	 * A 429: one of Mux's buckets for this environment is empty (hold_key()). Every request that
	 * draws on it waits (a "hold") for Retry-After, at least 20 s (a full refill), at most an
	 * hour; a lookup that got the 429 is cached as failed for the longer of that and the usual
	 * 5 minutes.
	 *
	 * @return int how long to cache the failure
	 */
	private static function rate_limited( Credentials $credentials, array|object $response, string $method ): int {
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		$header = is_array( $header ) ? (string) reset( $header ) : (string) $header;
		$wait   = 0;
		if ( 1 === preg_match( '/^\d{1,10}$/D', trim( $header ) ) ) {
			$wait = (int) $header;
		} elseif ( 1 === preg_match( '/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', trim( $header ) ) ) {
			$when = strtotime( $header ); // an HTTP-date
			$wait = false === $when ? 0 : $when - time();
		}
		$wait = min( max( $wait, 0 ), self::RETRY_MAX );
		set_transient( self::hold_key( $credentials, $method ), 1, max( $wait, self::HOLD_MIN ) );
		return max( $wait, self::TTL_FAILED );
	}

	/** Logs a failure once per request per code, with its HTTP status only, and returns the code. */
	private static function fail( string $code, int $status ): string {
		if ( ! isset( self::$logged[ $code ] ) && ! ( self::$probing && 'rejected' === $code ) ) {
			self::$logged[ $code ] = true;
			error_log( 'Cueflag: the Mux API answered ' . $code . ' (HTTP ' . $status . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $code;
	}

	private static function error( string $code ): \WP_Error {
		self::$error = $code;
		return new \WP_Error( $code, self::message( $code ) );
	}

	/** The fixed message for one of last_error()'s codes; bad_response's for any other. Never Mux's words. */
	public static function message( string $code ): string {
		$messages = array(
			'unauthorized'   => __( 'The Mux API token was refused.', 'cueflag' ),
			'forbidden'      => __( 'The Mux API access token isn’t allowed to read videos.', 'cueflag' ),
			'not_found'      => __( 'Mux has no such video.', 'cueflag' ),
			'rate_limited'   => __( 'Mux is busy. Try again in a minute.', 'cueflag' ),
			'unavailable'    => __( 'Mux didn’t answer. Try again later.', 'cueflag' ),
			'bad_response'   => __( 'Mux’s answer couldn’t be read.', 'cueflag' ),
			'bad_cursor'     => __( 'That page of the Mux library can’t be loaded.', 'cueflag' ),
			'not_configured' => __( 'The Mux API isn’t set up.', 'cueflag' ),
			'read_only'      => __( 'The Mux API token can only read. To upload videos or add or delete captions from WordPress, replace it with one that has Read and Write permission.', 'cueflag' ),
			'rejected'       => __( 'Mux didn’t accept that change.', 'cueflag' ),
			'bad_track'      => __( 'Those caption track details aren’t valid, so nothing was sent.', 'cueflag' ),
			'bad_upload'     => __( 'Those upload details aren’t valid, so nothing was sent.', 'cueflag' ),
			'too_late'       => __( 'That upload can no longer be cancelled.', 'cueflag' ),
		);
		return $messages[ $code ] ?? $messages['bad_response'];
	}
}
