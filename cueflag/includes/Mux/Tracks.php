<?php
namespace Cueflag\Mux;

use Cueflag\Captions;

defined( 'ABSPATH' ) || exit;

/**
 * A Mux video's caption tracks, for the block editor's Captions panel (captions plan Task 3; the
 * owner's answers Q3, Q4, Q7 and Q8): list them, add captions files, delete one.
 *
 * - Mux's list is the truth. Cueflag marks a track it sent with Client::PASSTHROUGH
 *   (cueflag:<attachment ID>:<the file's fingerprint>) and keeps nothing about tracks in WordPress
 *   but the pending checks: a transient per asset holding the IDs of tracks it added that may
 *   still be processing (Task 4's checks read it). A track it deletes leaves that list.
 * - Nothing is deleted that the request didn't name, that isn't one of this asset's text tracks in
 *   the file's language (read afresh, past Client's 20 s hold), or before every other check for
 *   that file has passed. A track in the file's language that the request didn't name is a
 *   conflict, unless it asked to keep both: the dialog's choice was made on a list that may have
 *   changed since.
 * - One edit per asset at a time: a lock that only its holder lets go, taken atomically (an
 *   object cache's add, or an INSERT IGNORE of an options row) and held at most LOCK_TTL. An add()
 *   starts no file after BUDGET seconds, so it ends well inside that. add() and delete() run
 *   TrackPolicy::can_edit() themselves, whatever their callers checked.
 * - Whenever a DELETE has been sent (even one that timed out), the video's cached captions are
 *   cleared at once (Q8), so search and the transcript never keep a track that may be gone.
 * - The pending checks (Task 4, Q8): check() reads the tracks afresh and takes every pending track
 *   that is done (ready, errored, skipped, deleted, or no longer listed) off the list; when one
 *   turned ready or went, the video's cached captions are cleared, once, and once more a few
 *   minutes on (a flush that lands before Mux's manifest lists the track would be cached again,
 *   stale, for a week). A WP-Cron chain per asset (HOOK, with the asset and the try) runs it at 1,
 *   5 and 15 minutes after an add (and once more after the last, for a second flush still waiting),
 *   and stops when nothing is pending. Each add restarts its asset's chain; a try never schedules
 *   a second one.
 * - Answers are built from allow-lists and fixed codes: never Mux's words.
 */
final class Tracks {
	/** Tracks' own codes: for a whole request, or (conflict to not_tried) for one file of an add(). */
	public const ERRORS = array( 'not_allowed', 'bad_request', 'busy', 'live_stream', 'not_ready', 'asset_errored', 'conflict', 'name_taken', 'track_not_found', 'deleted_not_added', 'deleted_unconfirmed', 'not_tried' );
	/** At most this many files in one add(). */
	public const MAX_FILES = 10;
	/** At most this many tracks replaced by one file. */
	public const MAX_REPLACE = 5;
	/** A track name's longest, in characters. */
	public const NAME_MAX = 64;
	/** Seconds an edit holds its asset's lock: a crash can't strand it longer. */
	public const LOCK_TTL = 120;
	/** Seconds after which an add() starts no more files (one file's requests take at most about 35 more). */
	public const BUDGET = 25;

	/** The pending checks' cron hook: (asset ID, try). */
	public const HOOK = 'cueflag_mux_track_check';
	/** Each try of the pending checks, and when it runs: seconds after the add (Q8). */
	public const TRIES = array(
		1 => MINUTE_IN_SECONDS,
		2 => 5 * MINUTE_IN_SECONDS,
		3 => 15 * MINUTE_IN_SECONDS,
	);
	/** Seconds until a try that met a rate-limit hold or a busy lock runs again, as the same try (a hold lasts at least 20 s). */
	public const HELD_RETRY = MINUTE_IN_SECONDS;
	/** Seconds after a flush that the second flush is due: less than the shortest gap between tries, so the next try makes it. */
	public const REFRESH_AFTER = 3 * MINUTE_IN_SECONDS;
	/** Seconds after the last try that one extra run makes a second flush still waiting. */
	public const REFRESH_LAST = 5 * MINUTE_IN_SECONDS;

	/** @var null|callable(): float Test hook: replaces the clock, in seconds. */
	public static $clock = null;
	/** @var null|callable(float): void Test hook: replaces the half-second pauses while waiting for a lock. */
	public static $sleep = null;
	/** @var array<string, true> problems logged in this request: each once */
	private static array $logged = array();

	private const PENDING_TTL = HOUR_IN_SECONDS; // the checks run at 1, 5 and 15 minutes (TRIES); it also bounds a chain held by rate limits
	/** A track's statuses that end its pending check. */
	private const DONE = array( 'ready', 'errored', 'skipped', 'deleted' );
	private const PENDING_MAX = 50;
	/** A failure that every later write of the same add() would meet too: they aren't tried. */
	private const STOP = array( 'read_only', 'unauthorized', 'forbidden', 'rate_limited', 'not_configured', 'unavailable' );
	/** A create that failed so: Mux may have made the track all the same. */
	private const UNCONFIRMED = array( 'unavailable', 'bad_response' );
	/** Controls and bidi overrides or isolates, which a track name may not hold (as Client::title() strips them). */
	private const CONTROLS = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

	/**
	 * A video's text tracks, each with where it came from (`origin`: cueflag, generated, embedded or
	 * other); whether a track can be added (`can_add`: the asset is ready); whether it's a live
	 * stream, which has no asset and so no tracks here (`live`); and whether the token may write
	 * (`write`: Client::write_access(), which may ask Mux once). Through Client's 20 s hold: for
	 * showing, not for deciding a write. Never during a page render.
	 *
	 * @return array{tracks: list<array{id: string, name: string, language_code: string, closed_captions: bool, status: string, origin: string, passthrough?: string}>, can_add: bool, live: bool, write: string}|\WP_Error
	 */
	public static function list( string $playback_id ): array|\WP_Error {
		$asset = self::asset( $playback_id );
		if ( $asset instanceof \WP_Error ) {
			return $asset;
		}
		if ( null === $asset ) {
			return array(
				'tracks'  => array(),
				'can_add' => false,
				'live'    => true,
				'write'   => Client::write_access(),
			);
		}
		$data = Client::asset_tracks( $asset );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		return array(
			'tracks'  => array_map( array( self::class, 'shape' ), self::listed( $data['tracks'] ) ),
			'can_add' => 'ready' === $data['status'],
			'live'    => false,
			'write'   => Client::write_access(),
		);
	}

	/**
	 * Sends captions files to a video, each as a subtitles track, for the current user editing
	 * $post_id. $files is a list (at most MAX_FILES) of {attachment: int, language: string
	 * (Client::LANGUAGE), name: string (1 to NAME_MAX characters of plain text), sdh?: bool,
	 * replace?: list<track ID> (at most MAX_REPLACE), keep_both?: bool}. A request that can't be
	 * read is refused whole, before anything is asked.
	 *
	 * Each file, in order, and any refusal stops that file only (a read-only or refused token, a
	 * rate limit, or Mux not answering stops the rest too: they'd meet it as well). No file starts
	 * after BUDGET seconds (not_tried); one that has started finishes. Languages match on their
	 * primary subtag: "en" meets "en-US".
	 * 1. TrackPolicy::file(): TrackPolicy's code.
	 * 2. The asset's tracks, read afresh. A replace ID that isn't one of its text tracks in this
	 *    language: track_not_found. A track in this language not named in replace, unless
	 *    keep_both: conflict, answered with every track in this language.
	 * 3. The name already taken (any case) by a track not being replaced: name_taken.
	 * 4. Each replace ID deleted; then, whatever the answers, the video's cached captions cleared
	 *    and the deleted IDs taken off the pending list.
	 * 5. The track created, with Cueflag's passthrough.
	 * 6. Its ID kept for the pending checks.
	 * A failure in 4 or 5 is Client's code; after a delete, deleted_not_added (with `deleted` and
	 * the `cause`): the old track is gone and the new one wasn't added; or deleted_unconfirmed when
	 * the create got no clear answer (unavailable, bad_response), so Mux may have made it.
	 *
	 * @return array{results: list<array{attachment: int, ok: bool, code: string, message: string, track?: array{id: string, status: string}, deleted?: list<string>, tracks?: list<array>, cause?: string}>}|\WP_Error
	 */
	public static function add( int $post_id, string $playback_id, array $files ): array|\WP_Error {
		if ( ! TrackPolicy::can_edit( $post_id ) ) {
			return self::error( 'not_allowed' );
		}
		$files = self::files( $files );
		if ( null === $files ) {
			return self::error( 'bad_request' );
		}
		$asset = self::asset( $playback_id );
		if ( $asset instanceof \WP_Error ) {
			return $asset;
		}
		if ( null === $asset ) {
			return self::error( 'live_stream' );
		}
		if ( 'no' === Client::known_write_access() ) {
			return self::error( 'read_only' );
		}
		$lock = self::lock_waiting( $asset );
		if ( null === $lock ) {
			return self::error( 'busy' );
		}
		try {
			return self::add_locked( $asset, $playback_id, $files );
		} finally {
			self::unlock( $asset, $lock );
		}
	}

	/**
	 * Deletes one of a video's text tracks, for the current user editing $post_id: it must be one
	 * of the asset's text tracks, read afresh. Then clears the video's cached captions. A track
	 * Mux has just deleted (a 404) counts as deleted.
	 */
	public static function delete( int $post_id, string $playback_id, string $track_id ): true|\WP_Error {
		if ( ! TrackPolicy::can_edit( $post_id ) ) {
			return self::error( 'not_allowed' );
		}
		if ( 1 !== preg_match( Client::ID, $track_id ) ) {
			return self::error( 'track_not_found' );
		}
		$asset = self::asset( $playback_id );
		if ( $asset instanceof \WP_Error ) {
			return $asset;
		}
		if ( null === $asset ) {
			return self::error( 'live_stream' );
		}
		if ( 'no' === Client::known_write_access() ) {
			return self::error( 'read_only' );
		}
		$lock = self::lock_waiting( $asset );
		if ( null === $lock ) {
			return self::error( 'busy' );
		}
		try {
			$data = Client::asset_tracks( $asset, true );
			if ( $data instanceof \WP_Error ) {
				return $data;
			}
			if ( ! in_array( $track_id, array_column( $data['tracks'], 'id' ), true ) ) {
				return self::error( 'track_not_found' );
			}
			$done = Client::delete_track( $asset, $track_id );
			self::flush( $playback_id, $data['playback_ids'] ); // even a timeout may have deleted it
			if ( $done instanceof \WP_Error ) {
				return $done;
			}
			self::unpend( $asset, array( $track_id ) );
			self::refresh_later( $asset, array_merge( array( $playback_id ), array_column( $data['playback_ids'], 'id' ) ) );
			return true;
		} finally {
			self::unlock( $asset, $lock );
		}
	}

	/**
	 * The pending checks of one asset (Task 4, Q8), under the asset's lock, with its pending row
	 * read afresh under it:
	 * - The tracks, read once, afresh (past Client's 20 s hold), when any is pending. Each pending
	 *   track that is ready, errored, skipped or deleted, or that Mux no longer lists (gone), leaves
	 *   the list. When any turned ready or went, the cached captions of every playback ID of the
	 *   asset are cleared, once, and a second flush is kept in the row, due REFRESH_AFTER on.
	 * - A second flush that is due (and not just overtaken by a first) is made, without asking Mux.
	 * The flushes come before the row is written, so nothing can lose one. It asks Mux: for the cron
	 * hook and the Captions panel's routes only, never during a page render.
	 *
	 * - none: nothing pending and no second flush waiting (or no API, or an ID that can't be one).
	 * - busy: an edit holds the asset's lock: nothing done.
	 * - held: a rate limit holds Mux's GETs, or this read met one (code rate_limited): the list kept.
	 * - failed: the read failed (code: Client's): the list kept.
	 * - checked: `pending` is what's left; `done` maps each track that left to its last status
	 *   (a track no longer listed is `deleted`).
	 * `refresh`: a second flush is still waiting.
	 *
	 * @return array{state: 'none'|'busy'|'held'|'failed'|'checked', pending: list<string>, done: array<string, string>, refresh: bool, code?: string}
	 */
	public static function check( string $asset ): array {
		$none = array(
			'state'   => 'none',
			'pending' => array(),
			'done'    => array(),
			'refresh' => false,
		);
		$key  = 1 === preg_match( Client::ID, $asset ) ? self::pending_key( $asset ) : null;
		if ( null === $key ) {
			return $none;
		}
		$lock = self::lock( $asset );
		if ( null === $lock ) {
			return array( 'state' => 'busy' ) + $none;
		}
		try {
			self::forget_local( $key );
			$row = self::pending( $key, $asset );
			if ( ! $row['tracks'] && null === $row['refresh'] ) {
				return $none;
			}
			$out     = array( 'state' => 'checked' ) + $none;
			$refresh = $row['refresh'];
			$left    = $row['tracks'];
			$flushed = false;
			if ( $left ) {
				$data = Client::asset_tracks( $asset, true );
				if ( $data instanceof \WP_Error ) {
					$out['code']  = $data->get_error_code();
					$out['state'] = 'rate_limited' === $out['code'] ? 'held' : 'failed';
				} else {
					$status = array_column( $data['tracks'], 'status', 'id' );
					$left   = array();
					foreach ( $row['tracks'] as $id ) {
						$now = $status[ $id ] ?? 'deleted'; // no longer listed: gone
						if ( in_array( $now, self::DONE, true ) ) {
							$out['done'][ $id ] = $now;
						} else {
							$left[] = $id;
						}
					}
					if ( array_intersect( $out['done'], array( 'ready', 'deleted' ) ) ) {
						$ids = array_values( array_unique( array_merge( array_column( $data['playback_ids'], 'id' ), $refresh['ids'] ?? array() ) ) );
						self::flush_ids( $ids );
						$flushed = true;
						$refresh = array(
							'at'  => time() + self::REFRESH_AFTER,
							'ids' => $ids,
						);
					}
				}
			}
			if ( ! $flushed && null !== $refresh && time() >= $refresh['at'] ) {
				self::flush_ids( $refresh['ids'] ); // the second flush: the manifest lists the track by now
				$refresh = null;
			}
			if ( $left !== $row['tracks'] || $refresh !== $row['refresh'] ) {
				self::store_pending( $key, $asset, $left, $refresh );
			}
			$out['pending'] = $left;
			$out['refresh'] = null !== $refresh;
			return $out;
		} finally {
			self::unlock( $asset, $lock );
		}
	}

	/**
	 * Whether check( $asset ) has anything to do: a track on the asset's pending list, or a second
	 * flush that is due. Reads the stored row only: no lock, no request to Mux. So the Captions
	 * panel's list route runs check() (which asks Mux) only when this says so. The row may change
	 * meanwhile: check() reads it again under the lock.
	 */
	public static function has_pending( string $asset ): bool {
		$key = 1 === preg_match( Client::ID, $asset ) ? self::pending_key( $asset ) : null;
		if ( null === $key ) {
			return false;
		}
		$row = self::pending( $key, $asset );
		return array() !== $row['tracks'] || ( null !== $row['refresh'] && time() >= $row['refresh']['at'] );
	}

	/**
	 * The cueflag_mux_track_check event: one try of an asset's pending checks. Its arguments come
	 * back from the cron option, so they're checked again. Then the next try, unless nothing is
	 * pending or waiting, or this was the last: after the last, one extra run REFRESH_LAST on when
	 * a second flush is still waiting. A try a rate limit held, or that found the asset's lock busy,
	 * runs again (as the same try) a minute on: a hold lasts at most an hour, a lock LOCK_TTL, and
	 * the pending row expires PENDING_TTL after its last write. A failed try is spent.
	 */
	public static function scheduled( mixed $asset = null, mixed $try = null ): void {
		if ( ! is_string( $asset ) || 1 !== preg_match( Client::ID, $asset ) || ! is_int( $try ) || ! isset( self::TRIES[ $try ] ) ) {
			return;
		}
		$result = self::check( $asset );
		if ( 'held' === $result['state'] || 'busy' === $result['state'] ) {
			self::schedule( $asset, $try, self::HELD_RETRY );
			return;
		}
		if ( 'none' === $result['state'] || ( ! $result['pending'] && ! $result['refresh'] ) ) {
			return;
		}
		if ( isset( self::TRIES[ $try + 1 ] ) ) {
			self::schedule( $asset, $try + 1, self::TRIES[ $try + 1 ] - self::TRIES[ $try ] );
		} elseif ( $result['refresh'] ) {
			self::schedule( $asset, $try, self::REFRESH_LAST );
		}
	}

	/** The fixed message for one of ERRORS (deleted_not_added's and deleted_unconfirmed's without the track's name), or Client's for any other code. */
	public static function message( string $code ): string {
		$messages = array(
			'added'             => __( 'Sent to Mux. The captions will be ready in a minute or two.', 'cueflag' ),
			'not_allowed'       => __( 'You can’t add or delete captions on this video.', 'cueflag' ),
			'bad_request'       => __( 'Those captions details can’t be read, so nothing was sent.', 'cueflag' ),
			'busy'              => __( 'This video’s captions are being changed. Try again in a minute.', 'cueflag' ),
			'live_stream'       => __( 'Captions can’t be added to a live stream here.', 'cueflag' ),
			'not_ready'         => __( 'Mux is still processing this video. Add captions once it’s ready.', 'cueflag' ),
			'asset_errored'     => __( 'Mux couldn’t process this video, so captions can’t be added.', 'cueflag' ),
			'conflict'          => __( 'This video already has captions in that language.', 'cueflag' ),
			'name_taken'        => __( 'This video already has a captions track with that name.', 'cueflag' ),
			'track_not_found'   => __( 'That captions track isn’t on this video any more.', 'cueflag' ),
			'deleted_not_added' => __( 'The old track was deleted, and Mux didn’t accept the new file.', 'cueflag' ),
			'deleted_unconfirmed' => __( 'The old track was deleted. Mux didn’t confirm the new file: refresh the list to check.', 'cueflag' ),
			'not_tried'         => __( 'Not sent: try this file again.', 'cueflag' ),
		);
		return $messages[ $code ] ?? Client::message( $code );
	}

	/**
	 * The files of an add(), checked and with their defaults; null when any can't be read. Public
	 * so TrackRoutes validates its `files` argument by the same rules add() applies.
	 */
	public static function files( array $files ): ?array {
		if ( array() === $files || ! array_is_list( $files ) || count( $files ) > self::MAX_FILES ) {
			return null;
		}
		$out = array();
		foreach ( $files as $file ) {
			if ( ! is_array( $file ) ) {
				return null;
			}
			$attachment = $file['attachment'] ?? null;
			$language   = $file['language'] ?? null;
			$name       = self::name( $file['name'] ?? null );
			$sdh        = $file['sdh'] ?? false;
			$keep_both  = $file['keep_both'] ?? false;
			$replace    = $file['replace'] ?? array();
			if ( ! is_int( $attachment ) || $attachment <= 0 || ! is_string( $language ) || 1 !== preg_match( Client::LANGUAGE, $language )
				|| null === $name || ! is_bool( $sdh ) || ! is_bool( $keep_both )
				|| ! is_array( $replace ) || ! array_is_list( $replace ) || count( $replace ) > self::MAX_REPLACE ) {
				return null;
			}
			foreach ( $replace as $id ) {
				if ( ! is_string( $id ) || 1 !== preg_match( Client::ID, $id ) ) {
					return null;
				}
			}
			$out[] = array(
				'attachment' => $attachment,
				'language'   => $language,
				'name'       => $name,
				'sdh'        => $sdh,
				'replace'    => array_values( array_unique( $replace ) ),
				'keep_both'  => $keep_both,
			);
		}
		return $out;
	}

	/** A track name as sent: plain UTF-8 text without controls, trimmed, 1 to NAME_MAX characters; null otherwise. */
	private static function name( mixed $name ): ?string {
		if ( ! is_string( $name ) || ! mb_check_encoding( $name, 'UTF-8' ) || 1 === preg_match( self::CONTROLS, $name ) ) {
			return null;
		}
		$name = trim( $name );
		return '' === $name || mb_strlen( $name ) > self::NAME_MAX ? null : $name;
	}

	/** The add(), under the asset's lock. */
	private static function add_locked( string $asset, string $playback_id, array $files ): array|\WP_Error {
		$deadline = self::now() + self::BUDGET;
		$data     = Client::asset_tracks( $asset, true );
		if ( $data instanceof \WP_Error ) {
			return $data;
		}
		if ( 'ready' !== $data['status'] ) {
			return self::error( 'preparing' === $data['status'] ? 'not_ready' : 'asset_errored' );
		}
		$playback_ids = array_merge( array( $playback_id ), array_column( $data['playback_ids'], 'id' ) );
		$user         = get_current_user_id();
		$results      = array();
		$added        = array(); // tracks this request added, in case Mux's list lags
		$gone         = array(); // IDs this request deleted, likewise
		$stop         = '';
		foreach ( $files as $file ) {
			if ( '' !== $stop ) {
				$results[] = self::refused( $file, $stop, Client::message( $stop ) );
				continue;
			}
			// Checked only before a file starts: never between its deletes and its create.
			if ( self::now() >= $deadline ) {
				$results[] = self::refused( $file, 'not_tried', self::message( 'not_tried' ) );
				continue;
			}
			$results[] = self::add_one( $asset, $playback_ids, $file, $user, $data, $added, $gone, $stop );
		}
		return array( 'results' => $results );
	}

	/**
	 * One file of an add(): every check, then the deletes, then the create.
	 *
	 * @param list<string> $playback_ids the asset's, whose cached captions a delete clears
	 * @param array|null $data   the asset's tracks read afresh, or null to read them (set to null: the next file reads again)
	 * @param list<array> $added tracks this request added
	 * @param array<string, string> $gone IDs this request deleted => their names
	 * @param string $stop       set to a code every later file would meet too
	 */
	private static function add_one( string $asset, array $playback_ids, array $file, int $user, ?array &$data, array &$added, array &$gone, string &$stop ): array {
		$policy = TrackPolicy::file( $file['attachment'], $user );
		if ( ! $policy['ok'] ) {
			return self::refused( $file, $policy['error'], TrackPolicy::message( $policy['error'] ) );
		}
		$passthrough = 'cueflag:' . $file['attachment'] . ':' . $policy['fingerprint'];
		if ( 1 !== preg_match( Client::PASSTHROUGH, $passthrough ) ) {
			return self::refused( $file, 'bad_track', Client::message( 'bad_track' ) );
		}

		if ( null === $data ) {
			$data = Client::asset_tracks( $asset, true );
			if ( $data instanceof \WP_Error ) {
				$code = $data->get_error_code();
				$data = null;
				$stop = in_array( $code, self::STOP, true ) ? $code : '';
				return self::refused( $file, $code, Client::message( $code ) );
			}
		}
		$tracks = self::listed( $data['tracks'], $added, $gone );
		$data   = null;

		$same = array_values( array_filter( $tracks, static fn( array $t ): bool => self::same_language( $t['language_code'], $file['language'] ) ) );
		$ids  = array_column( $same, 'id' );
		foreach ( $file['replace'] as $id ) {
			if ( ! in_array( $id, $ids, true ) ) {
				return self::refused( $file, 'track_not_found', self::message( 'track_not_found' ) );
			}
		}
		if ( ! $file['keep_both'] && array_diff( $ids, $file['replace'] ) ) {
			return self::refused( $file, 'conflict', self::message( 'conflict' ) ) + array( 'tracks' => array_map( array( self::class, 'shape' ), $same ) );
		}
		foreach ( $tracks as $track ) {
			if ( ! in_array( $track['id'], $file['replace'], true ) && mb_strtolower( $track['name'] ) === mb_strtolower( $file['name'] ) ) {
				return self::refused( $file, 'name_taken', self::message( 'name_taken' ) );
			}
		}

		$deleted = array();
		$names   = array_column( $same, 'name', 'id' );
		$failed  = null;
		foreach ( $file['replace'] as $id ) {
			$done = Client::delete_track( $asset, $id );
			if ( $done instanceof \WP_Error ) {
				$failed = $done->get_error_code();
				break;
			}
			$deleted[]   = $id;
			$gone[ $id ] = $names[ $id ] ?? '';
		}
		if ( $file['replace'] ) {
			// A DELETE may have gone out (even one that timed out may have worked): clear the captions now.
			self::flush_ids( $playback_ids );
			self::unpend( $asset, $deleted );
		}
		if ( null !== $failed ) {
			return self::not_added( $file, $failed, $deleted, $names, $stop, false );
		}
		$track = Client::create_text_track(
			$asset,
			array(
				'url'             => $policy['url'],
				'language_code'   => $file['language'],
				'name'            => $file['name'],
				'closed_captions' => $file['sdh'],
				'passthrough'     => $passthrough,
			)
		);
		if ( $track instanceof \WP_Error ) {
			return self::not_added( $file, $track->get_error_code(), $deleted, $names, $stop, true );
		}
		$added[] = array(
			'id'              => $track['id'],
			'text_type'       => 'subtitles',
			'text_source'     => 'uploaded',
			'language_code'   => $file['language'],
			'name'            => $file['name'],
			'closed_captions' => $file['sdh'],
			'status'          => $track['status'],
			'passthrough'     => $passthrough,
		);
		self::pend( $asset, $track['id'] );
		return array(
			'attachment' => $file['attachment'],
			'ok'         => true,
			'code'       => 'added',
			'message'    => self::message( 'added' ),
			'track'      => array(
				'id'     => $track['id'],
				'status' => $track['status'],
			),
			'deleted'    => $deleted,
		);
	}

	/**
	 * A delete or the create failed with $code. Before any delete, that's the file's code; after
	 * one, deleted_not_added, naming the old track when there was one, or deleted_unconfirmed when
	 * the create got no clear answer (Mux may have made the track all the same).
	 *
	 * @param array<string, string> $names the tracks in this language, ID => name
	 * @param bool $creating the create failed (not a delete)
	 */
	private static function not_added( array $file, string $code, array $deleted, array $names, string &$stop, bool $creating ): array {
		$stop = in_array( $code, self::STOP, true ) ? $code : '';
		if ( ! $deleted ) {
			return self::refused( $file, $code, Client::message( $code ) );
		}
		$outcome = $creating && in_array( $code, self::UNCONFIRMED, true ) ? 'deleted_unconfirmed' : 'deleted_not_added';
		$name    = 1 === count( $deleted ) ? (string) ( $names[ $deleted[0] ] ?? '' ) : '';
		if ( '' === $name ) {
			$message = self::message( $outcome );
		} elseif ( 'deleted_unconfirmed' === $outcome ) {
			/* translators: %s: the name of the captions track that was deleted, such as "English" */
			$message = sprintf( __( 'The old %s track was deleted. Mux didn’t confirm the new file: refresh the list to check.', 'cueflag' ), $name );
		} else {
			/* translators: %s: the name of the captions track that was deleted, such as "English" */
			$message = sprintf( __( 'The old %s track was deleted, and Mux didn’t accept the new file.', 'cueflag' ), $name );
		}
		return self::refused( $file, $outcome, $message ) + array(
			'deleted' => $deleted,
			'cause'   => $code,
		);
	}

	private static function refused( array $file, string $code, string $message ): array {
		return array(
			'attachment' => $file['attachment'],
			'ok'         => false,
			'code'       => $code,
			'message'    => $message,
		);
	}

	/**
	 * The asset's text tracks as they are now: as Mux listed them, without any it has marked deleted
	 * or this request deleted, and with any this request added that the list doesn't show yet.
	 *
	 * @param array<string, string> $gone
	 */
	private static function listed( array $tracks, array $added = array(), array $gone = array() ): array {
		$out = array();
		foreach ( $tracks as $track ) {
			if ( 'deleted' !== $track['status'] && ! isset( $gone[ $track['id'] ] ) ) {
				$out[] = $track;
			}
		}
		$ids = array_column( $out, 'id' );
		foreach ( $added as $track ) {
			if ( ! in_array( $track['id'], $ids, true ) ) {
				$out[] = $track;
			}
		}
		return $out;
	}

	/** One track as the editor gets it: the allow-list, with its origin. */
	private static function shape( array $track ): array {
		$out = array(
			'id'              => $track['id'],
			'name'            => $track['name'],
			'language_code'   => $track['language_code'],
			'closed_captions' => $track['closed_captions'],
			'status'          => $track['status'],
			'origin'          => self::origin( $track ),
		);
		if ( isset( $track['passthrough'] ) ) {
			$out['passthrough'] = $track['passthrough']; // Cueflag's own mark: Client returns no other
		}
		if ( isset( $track['problem'] ) ) {
			$out['problem'] = $track['problem']; // why Mux failed it, in Mux's one word
		}
		return $out;
	}

	/** Where a track came from: Cueflag (its passthrough), Mux's auto-captions, the video file, or elsewhere. */
	private static function origin( array $track ): string {
		return match ( true ) {
			isset( $track['passthrough'] ) && 1 === preg_match( Client::PASSTHROUGH, $track['passthrough'] ) => 'cueflag',
			str_starts_with( $track['text_source'], 'generated' ) => 'generated',
			'embedded' === $track['text_source']                  => 'embedded',
			default                                               => 'other',
		};
	}

	/** Whether two language tags share their primary language: "en" and "en-US" do, "en" and "es" don't. */
	private static function same_language( string $a, string $b ): bool {
		return '' !== $a && '' !== $b && strtok( strtolower( $a ), '-' ) === strtok( strtolower( $b ), '-' );
	}

	/**
	 * The asset a playback ID plays: its ID, null for a live stream, or an error (Client's code).
	 * Through Client's lookup cache: a playback ID's asset never changes.
	 */
	private static function asset( string $playback_id ): string|null|\WP_Error {
		if ( 1 !== preg_match( Client::ID, $playback_id ) ) {
			return self::error( 'not_found' );
		}
		$info = Client::lookup( $playback_id );
		if ( null === $info ) {
			$code = Client::last_error();
			return self::error( '' === $code ? 'not_found' : $code );
		}
		if ( 'live_stream' === $info['type'] ) {
			return null;
		}
		$asset = $info['asset_id'] ?? null;
		return is_string( $asset ) && 1 === preg_match( Client::ID, $asset ) ? $asset : self::error( 'bad_response' );
	}

	/** Clears the cached captions of every playback ID of the asset (Q8): search and the transcript read the tracks afresh. */
	private static function flush( string $playback_id, array $playback_ids ): void {
		self::flush_ids( array_merge( array( $playback_id ), array_column( $playback_ids, 'id' ) ) );
	}

	/** @param list<string> $ids playback IDs */
	private static function flush_ids( array $ids ): void {
		foreach ( array_unique( $ids ) as $id ) {
			Captions::flush( 'mux:' . $id );
		}
	}

	/**
	 * Keeps a track this request added for the pending checks (Task 4): a transient per asset and
	 * environment, of at most PENDING_MAX IDs, read afresh (under the asset's lock). Then (re)starts
	 * the asset's chain of checks.
	 */
	private static function pend( string $asset, string $track_id ): void {
		$key = self::pending_key( $asset );
		if ( null === $key ) {
			return;
		}
		self::forget_local( $key );
		$row   = self::pending( $key, $asset );
		$ids   = array_values( array_diff( $row['tracks'], array( $track_id ) ) );
		$ids[] = $track_id;
		self::store_pending( $key, $asset, array_slice( $ids, -self::PENDING_MAX ), $row['refresh'] );
		self::restart( $asset );
	}

	/**
	 * Starts the asset's chain of checks again from its first try, so a new track gets all three:
	 * any try already waiting is cleared, so there's one chain per asset. Under the asset's lock. A
	 * cron that fails or throws leaves the checks to the editor's list (the track was added): logged,
	 * once a request, in fixed words.
	 */
	private static function restart( string $asset ): void {
		try {
			foreach ( array_keys( self::TRIES ) as $try ) {
				wp_clear_scheduled_hook( self::HOOK, array( $asset, $try ) );
			}
			$done = wp_schedule_single_event( time() + self::TRIES[1], self::HOOK, array( $asset, 1 ) );
		} catch ( \Throwable ) {
			$done = false;
		}
		if ( true !== $done ) {
			self::log_once( 'schedule', 'Cueflag: a captions track check could not be scheduled; the editor\'s list still checks.' );
		}
	}

	/**
	 * Schedules a try of the asset's checks $delay seconds on, unless any try of it is already
	 * waiting (an add restarted the chain meanwhile): tries never stack a second chain. (Outside
	 * the lock: an add that restarts the chain between the look and the schedule can leave two
	 * for a while, each ending by its last try.)
	 */
	private static function schedule( string $asset, int $try, int $delay ): void {
		foreach ( array_keys( self::TRIES ) as $t ) {
			if ( false !== wp_next_scheduled( self::HOOK, array( $asset, $t ) ) ) {
				return;
			}
		}
		try {
			$done = wp_schedule_single_event( time() + $delay, self::HOOK, array( $asset, $try ) );
		} catch ( \Throwable ) {
			$done = false;
		}
		if ( true !== $done ) {
			self::log_once( 'schedule', 'Cueflag: a captions track check could not be scheduled; the editor\'s list still checks.' );
		}
	}

	/** Logs a problem once a request, in fixed words: never an ID, a URL or anything Mux said. */
	private static function log_once( string $problem, string $line ): void {
		if ( ! isset( self::$logged[ $problem ] ) ) {
			self::$logged[ $problem ] = true;
			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Drops this request's own copy of the pending row, so the next read is the stored one: a copy
	 * read before the lock was taken may be stale. In the options table, the row and its expiry (and
	 * "doesn't exist" notes); with a persistent object cache, its copy refetched.
	 */
	private static function forget_local( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_get( $key, 'transient', true );
			return;
		}
		$names = array( '_transient_' . $key, '_transient_timeout_' . $key );
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && array_intersect_key( $missing, array_flip( $names ) ) ) {
			wp_cache_set( 'notoptions', array_diff_key( $missing, array_flip( $names ) ), 'options' );
		}
	}

	/**
	 * After a delete, the second flush an add gets (REFRESH_AFTER on, for the asset's playback IDs): a
	 * manifest that still lists the deleted track for a moment mustn't be cached for a week. Under the
	 * asset's lock; the pending row's tracks are kept, and the chain of checks starts again.
	 *
	 * @param list<string> $playback_ids
	 */
	private static function refresh_later( string $asset, array $playback_ids ): void {
		$key = self::pending_key( $asset );
		if ( null === $key ) {
			return;
		}
		self::forget_local( $key );
		$row = self::pending( $key, $asset );
		$ids = array_values( array_unique( array_merge( $row['refresh']['ids'] ?? array(), $playback_ids ) ) );
		self::store_pending(
			$key,
			$asset,
			$row['tracks'],
			array(
				'at'  => time() + self::REFRESH_AFTER,
				'ids' => $ids,
			)
		);
		self::restart( $asset );
	}

	/** Takes tracks this request deleted off the pending list, read afresh (under the asset's lock). */
	private static function unpend( string $asset, array $track_ids ): void {
		$key = $track_ids ? self::pending_key( $asset ) : null;
		if ( null === $key ) {
			return;
		}
		self::forget_local( $key );
		$row  = self::pending( $key, $asset );
		$left = array_values( array_diff( $row['tracks'], $track_ids ) );
		if ( $left !== $row['tracks'] ) {
			self::store_pending( $key, $asset, $left, $row['refresh'] );
		}
	}

	/**
	 * The pending list's transient: hashed, as lock_key(), so asset IDs that differ only in case
	 * (option names compare without it) don't share a row. 12 + 12 + 9 + 24 characters, under
	 * WordPress's 172. Null without credentials.
	 */
	private static function pending_key( string $asset ): ?string {
		$credentials = Credentials::from_config();
		return $credentials ? 'cueflag_mux_' . $credentials->environment() . '__checks_' . substr( md5( $asset ), 0, 24 ) : null;
	}

	/**
	 * An asset's pending row: the IDs on its list, and the second flush waiting (when it's due, and
	 * the playback IDs it clears), if any. Nothing for a row another asset wrote, or a part that
	 * can't be read.
	 *
	 * @return array{tracks: list<string>, refresh: ?array{at: int, ids: list<string>}}
	 */
	private static function pending( string $key, string $asset ): array {
		$row = get_transient( $key );
		$out = array(
			'tracks'  => array(),
			'refresh' => null,
		);
		if ( ! is_array( $row ) || ( $row['id'] ?? null ) !== $asset ) {
			return $out;
		}
		foreach ( is_array( $row['tracks'] ?? null ) ? $row['tracks'] : array() as $id ) {
			if ( is_string( $id ) && 1 === preg_match( Client::ID, $id ) && ! in_array( $id, $out['tracks'], true ) ) {
				$out['tracks'][] = $id;
			}
		}
		$refresh = $row['refresh'] ?? null;
		if ( is_array( $refresh ) && is_int( $refresh['at'] ?? null ) && is_array( $refresh['ids'] ?? null ) ) {
			$ids = array_values( array_unique( array_filter( $refresh['ids'], static fn( $id ) => is_string( $id ) && 1 === preg_match( Client::ID, $id ) ) ) );
			if ( $ids ) {
				$out['refresh'] = array(
					'at'  => $refresh['at'],
					'ids' => $ids,
				);
			}
		}
		return $out;
	}

	/** Writes the pending row; deletes it when nothing is pending and no second flush waits. */
	private static function store_pending( string $key, string $asset, array $ids, ?array $refresh = null ): void {
		if ( ! $ids && null === $refresh ) {
			delete_transient( $key );
			return;
		}
		$row = array(
			'id'     => $asset,
			'tracks' => $ids,
		);
		if ( null !== $refresh ) {
			$row['refresh'] = $refresh;
		}
		set_transient( $key, $row, self::PENDING_TTL );
	}

	/**
	 * One edit of an asset's tracks at a time. Returns what only this holder knows (a random token,
	 * kept in the lock), for unlock(); null when someone else holds it.
	 *
	 * With a persistent object cache: its add, atomic in Redis and Memcached. Otherwise an options
	 * row, by INSERT IGNORE, which only one of two racing requests can make (add_option() can't
	 * serve: it inserts with ON DUPLICATE KEY UPDATE, so both would "add" it). Its value is
	 * "<expiry>:<token>"; a row past its expiry (a crashed holder) is taken over once, deleted only
	 * if it still holds the value read.
	 */
	private static function lock( string $asset ): ?string {
		$key   = self::lock_key( $asset );
		$token = bin2hex( random_bytes( 16 ) );
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, $token, 'cueflag', self::LOCK_TTL ) ? $token : null;
		}
		global $wpdb;
		$value = ( time() + self::LOCK_TTL ) . ':' . $token;
		for ( $try = 0; $try < 2; $try++ ) {
			$made = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $key, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an atomic lock: add_option() isn't
			if ( 1 === $made ) {
				return $value;
			}
			if ( $try > 0 ) {
				break;
			}
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the lock's row, never cached
			if ( is_string( $held ) && (int) strtok( $held, ':' ) > time() ) {
				return null; // held, and not expired
			}
			if ( is_string( $held ) ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- only the expired row read
			}
		}
		return null;
	}

	/** Lets go of the lock if this holder still has it: one that expired and was taken over is the new holder's. */
	private static function unlock( string $asset, string $held ): void {
		$key = self::lock_key( $asset );
		if ( wp_using_ext_object_cache() ) {
			if ( wp_cache_get( $key, 'cueflag' ) === $held ) {
				wp_cache_delete( $key, 'cueflag' );
			}
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $key, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- compare and delete in one statement
	}

	/**
	 * lock(), tried again for about 6 seconds (12 pauses of half a second) before giving up: the
	 * pending checks (check()) hold the lock for one Mux read, at most about 5 seconds, and an
	 * editor clicking Add or Delete just then shouldn't be told to try again in a minute.
	 */
	private static function lock_waiting( string $asset ): ?string {
		for ( $try = 0; $try <= 12; $try++ ) {
			$lock = self::lock( $asset );
			if ( null !== $lock ) {
				return $lock;
			}
			if ( $try < 12 ) {
				if ( self::$sleep ) {
					( self::$sleep )( 0.5 );
				} elseif ( ! self::$clock ) { // a test with a clock and no sleep hook never waits
					usleep( 500000 );
				}
			}
		}
		return null;
	}

	/** A hash, so asset IDs that differ only in case (option names compare without it) don't share a lock. */
	private static function lock_key( string $asset ): string {
		return 'cueflag_mux_lock_' . substr( md5( $asset ), 0, 24 );
	}

	/** Test hook: forgets the clock and what was logged. */
	public static function reset(): void {
		self::$clock  = null;
		self::$sleep  = null;
		self::$logged = array();
	}

	private static function now(): float {
		return self::$clock ? (float) ( self::$clock )() : microtime( true );
	}

	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, self::message( $code ) );
	}
}
