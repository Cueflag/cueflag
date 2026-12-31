<?php
namespace Cueflag\Mux;

use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Video uploads to Mux from the block editor (upload plan Task 3; the owner's answers Q1 to Q6):
 * start one, follow it, cancel it.
 *
 * - start() runs UploadPolicy::can_upload() itself, whatever its caller checked, and every check
 *   it can make without Mux, then asks Mux for a direct upload whose CORS origin is the editor page's own (the origin of admin_url() or of
 *   home_url(), never *). The upload's URL is the permission to upload: it goes back to the caller
 *   once, and is never stored, logged or answered again. An upload Cueflag can't remember is
 *   cancelled at once, and its URL never given.
 * - Cueflag remembers each upload it starts, in a transient keyed by its ID (OWNER_PREFIX): the
 *   user, the post or lesson, when, and until when. It lasts the upload's timeout (as Mux gave it)
 *   plus two hours. status() and
 *   cancel() answer only that user: anyone else gets not_found, as for an upload that doesn't
 *   exist, so they can't learn that it does.
 * - When status() first sees the upload's asset ready, it drops Client's cached lookup of each of
 *   its playback IDs, once, so the next render reads the duration rather than a cached "preparing".
 * - Answers are built from allow-lists and fixed codes: never Mux's words.
 */
final class Uploads {
	/** Uploads' own codes. Client's (not_found, read_only, too_late, …) come back as they are. */
	public const ERRORS = array( 'not_allowed', 'bad_origin', 'too_large', 'no_signing_key', 'too_long', 'not_kept' );
	/** Seconds a direct upload waits for its file: 6 hours (a 10 GB file at 5 Mbit/s takes about 4.5). */
	public const TIMEOUT = 6 * HOUR_IN_SECONDS;
	/** Seconds Cueflag remembers an upload after its timeout, to follow the asset. */
	public const FOLLOW = 2 * HOUR_IN_SECONDS;
	/** Seconds Cueflag remembers an upload when Mux's answer gives no timeout: TIMEOUT plus FOLLOW. */
	public const KEEP = self::TIMEOUT + self::FOLLOW;
	/** The transient that remembers an upload: this, then its ID. 20 + 128 characters, under WordPress's 172. */
	public const OWNER_PREFIX = 'cueflag_mux__upload_';

	/** The largest video upload, in gigabytes, when the setting is missing (Q4). */
	private const MAX_GB = array( 1, 10, 1000 ); // least, default, most
	/** Mux's limits for an asset's meta, in code points (UploadRoutes reads them too). */
	public const TEXT_MAX = array(
		'title'       => Client::TITLE_MAX,
		'creator_id'  => Client::META_ID_MAX,
		'external_id' => Client::META_ID_MAX,
	);
	/** An asset's statuses status() answers; anything else is bad_response (UploadRoutes reads it too). */
	public const ASSET_STATUSES = array( 'preparing', 'ready', 'errored' );
	/** Each scheme's port when an origin names none. */
	private const DEFAULT_PORTS = array(
		'http'  => 80,
		'https' => 443,
	);

	/**
	 * Starts a direct upload, for the current user editing $where (`['post' => ID]` or
	 * `['lesson' => ID]`). $request holds origin (the editor page's location.origin), size (the
	 * file's bytes, as the browser reports them), title, creator_id and external_id (plain text,
	 * each optional), policy (public or signed), quality (basic or plus), mp4 (a bool) and captions
	 * ('' or null for none, else one of Client::UPLOAD_CAPTION_LANGUAGES). In order:
	 * 1. UploadPolicy::can_upload( $where ), else not_allowed.
	 * 2. The origin must be admin_url()'s or home_url()'s (scheme, host and port; any case; a
	 *    default port written or not), else bad_origin. The size must be a whole number of bytes,
	 *    from 1 to the "Largest video upload" setting, else too_large. Signed playback needs a
	 *    signing key, else no_signing_key.
	 * 3. Each text field cleaned as plain text (tags out, whitespace folded and trimmed; a < stays a <); one still over Mux's limit is refused (not
	 *    cut) with too_long, the field's name in the error's data. One that isn't text is bad_upload.
	 * 4. Client::write_access(): a `no` is read_only. An `unknown` goes on: Mux refuses a read-only
	 *    token itself. It comes after the checks above, which are free: its probe is a POST, and
	 *    spends Mux's bucket of 20.
	 * 5. Client::create_upload(), timing out after TIMEOUT, its passthrough cueflag:upload:<user ID>.
	 *    Anything else it refuses is bad_upload, without asking Mux.
	 * 6. The upload remembered (never its URL), until Mux's timeout plus FOLLOW. When that can't be
	 *    stored, the upload is cancelled at Mux and the answer is not_kept: an upload no one can
	 *    follow or cancel is never handed out.
	 * Nothing is sent to Mux once a check has failed.
	 *
	 * @param array<string, mixed> $where
	 * @param array<string, mixed> $request
	 * @return array{id: string, url: string, timeout: int}|\WP_Error
	 */
	public static function start( array $where, array $request ): array|\WP_Error {
		if ( ! UploadPolicy::can_upload( $where ) ) {
			return self::error( 'not_allowed' );
		}
		$origin = self::origin( $request['origin'] ?? null );
		if ( null === $origin ) {
			return self::error( 'bad_origin' );
		}
		$size = $request['size'] ?? null;
		if ( ! is_int( $size ) || $size < 1 || $size > self::max_bytes() ) {
			return self::error( 'too_large' );
		}
		$policy = $request['policy'] ?? null;
		if ( 'signed' === $policy && null === Signer::from_config() ) {
			return self::error( 'no_signing_key' );
		}
		$text = array();
		foreach ( self::TEXT_MAX as $field => $max ) {
			$value = $request[ $field ] ?? '';
			if ( ! is_string( $value ) ) {
				return self::error( 'bad_upload' );
			}
			// Plain text, not sanitize_text_field(): that turns a lone < into &lt;, which Mux would show literally.
			$value = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
			if ( mb_strlen( $value ) > $max ) {
				return new \WP_Error( 'too_long', self::message( 'too_long' ), array( 'field' => $field ) );
			}
			$text[ $field ] = $value;
		}
		if ( 'no' === Client::write_access() ) {
			return self::error( 'read_only' );
		}
		$captions = $request['captions'] ?? null;
		$user     = get_current_user_id();
		$made     = Client::create_upload(
			array(
				'cors_origin' => $origin,
				'timeout'     => self::TIMEOUT,
				'policy'      => $policy,
				'quality'     => $request['quality'] ?? null,
				'mp4'         => $request['mp4'] ?? false,
				'captions'    => '' === $captions ? null : $captions,
				'passthrough' => 'cueflag:upload:' . $user,
			) + $text
		);
		if ( $made instanceof \WP_Error ) {
			return self::error( $made->get_error_code() );
		}
		$keep = is_int( $made['timeout'] ?? null ) ? $made['timeout'] + self::FOLLOW : self::KEEP;
		$now  = time();
		$row  = array(
			'id'      => $made['id'],
			'user'    => $user,
			'created' => $now,
			'until'   => $now + $keep,
		);
		if ( ! set_transient( self::OWNER_PREFIX . $made['id'], $row + $where, $keep ) ) { // never the URL
			Client::cancel_upload( $made['id'] ); // whatever it answers, the URL isn't given
			return self::error( 'not_kept' );
		}
		return $made;
	}

	/**
	 * Where one of the current user's uploads is. Another user's upload, one Cueflag didn't start
	 * (or has forgotten), and an ID that can't be one are all not_found, before asking Mux.
	 * - waiting, cancelled, timed_out: `status` alone.
	 * - errored: `status` and `error_type` (a lower-case word, or null).
	 * - asset_created: `status`; `asset_status` (preparing, ready or errored, read afresh); and
	 *   `playback_id` and `policy`, the asset's first playback ID played public or signed (both
	 *   null when it has none). The first time the asset is seen ready, Client::forget() for each
	 *   of its playback IDs, once.
	 * A failure is Client's code. Never the upload's URL, and never Mux's words.
	 *
	 * @return array{status: string, error_type?: ?string, asset_status?: string, playback_id?: ?string, policy?: ?string}|\WP_Error
	 */
	public static function status( string $upload_id ): array|\WP_Error {
		$row = self::owned( $upload_id );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		$upload = Client::upload( $upload_id );
		if ( $upload instanceof \WP_Error ) {
			return self::error( $upload->get_error_code() );
		}
		$status = $upload['status'];
		if ( 'errored' === $status ) {
			return array(
				'status'     => 'errored',
				'error_type' => $upload['error_type'],
			);
		}
		if ( 'asset_created' !== $status ) {
			return array( 'status' => $status ); // waiting, cancelled or timed_out
		}
		$asset = Client::asset_tracks( $upload['asset_id'], true );
		if ( $asset instanceof \WP_Error ) {
			// An asset Mux made and no longer has (deleted) isn't a lost upload: not the upload's not_found.
			return self::error( 'not_found' === $asset->get_error_code() ? 'bad_response' : $asset->get_error_code() );
		}
		if ( ! in_array( $asset['status'], self::ASSET_STATUSES, true ) ) {
			return self::error( 'bad_response' );
		}
		if ( 'ready' === $asset['status'] && true !== ( $row['forgot'] ?? null ) ) {
			foreach ( $asset['playback_ids'] as $playback ) {
				Client::forget( $playback['id'] );
			}
			$row['forgot'] = true;
			$until = is_int( $row['until'] ?? null ) ? $row['until'] : $row['created'] + self::KEEP;
			set_transient( self::OWNER_PREFIX . $upload_id, $row, max( 1, $until - time() ) );
		}
		$playback = null;
		foreach ( $asset['playback_ids'] as $candidate ) {
			if ( in_array( $candidate['policy'], Client::UPLOAD_POLICIES, true ) ) {
				$playback = $candidate;
				break;
			}
		}
		return array(
			'status'       => 'asset_created',
			'asset_status' => $asset['status'],
			'playback_id'  => $playback['id'] ?? null,
			'policy'       => $playback['policy'] ?? null,
		);
	}

	/**
	 * Cancels one of the current user's uploads that is still waiting, so Mux never makes its
	 * asset. Anyone else's is not_found, before asking Mux. Mux's too_late (the file is in, or the
	 * upload is over) comes back as it is: the editor then follows the asset instead.
	 */
	public static function cancel( string $upload_id ): true|\WP_Error {
		if ( null === self::owned( $upload_id ) ) {
			return self::error( 'not_found' );
		}
		$done = Client::cancel_upload( $upload_id );
		return $done instanceof \WP_Error ? self::error( $done->get_error_code() ) : true;
	}

	/** The fixed message for one of ERRORS, or for not_found (an upload's); Client's for any other code. */
	public static function message( string $code ): string {
		$messages = array(
			'not_allowed'    => __( 'You can’t upload videos to Mux here.', 'cueflag' ),
			'bad_origin'     => __( 'This page’s address isn’t the site’s own, so the upload wasn’t started.', 'cueflag' ),
			'too_large'      => __( 'That file is larger than this site allows for a video upload.', 'cueflag' ),
			'no_signing_key' => __( 'Signed playback needs a signing key, so the upload wasn’t started.', 'cueflag' ),
			'too_long'       => __( 'That text is longer than Mux allows. Shorten it and try again.', 'cueflag' ),
			'not_kept'       => __( 'Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.', 'cueflag' ),
			'not_found'      => __( 'Cueflag can’t find that upload.', 'cueflag' ),
		);
		return $messages[ $code ] ?? Client::message( $code );
	}

	/**
	 * The upload's row, when it's one the current user started: null for anyone else's, for one
	 * Cueflag didn't start or has forgotten, for a row another ID wrote (option names compare
	 * without case), and for an ID that can't be one.
	 *
	 * @return ?array{id: string, user: int, created: int, until?: int, post?: int, lesson?: int, forgot?: bool}
	 */
	private static function owned( string $upload_id ): ?array {
		if ( 1 !== preg_match( Client::ID, $upload_id ) ) {
			return null;
		}
		$user = get_current_user_id();
		$row  = get_transient( self::OWNER_PREFIX . $upload_id );
		if ( $user < 1 || ! is_array( $row ) || ( $row['id'] ?? null ) !== $upload_id || ( $row['user'] ?? null ) !== $user || ! is_int( $row['created'] ?? null ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * $origin as Mux's cors_origin (scheme://host, and :port when it isn't the scheme's default, all
	 * lower case: the form a browser sends), when it is the origin of admin_url() or of home_url();
	 * null otherwise. Only a bare origin is read: no path (not even "/"), user, query or fragment.
	 */
	private static function origin( mixed $origin ): ?string {
		if ( ! is_string( $origin ) || strlen( $origin ) > 255 ) {
			return null;
		}
		$asked = self::parts( $origin, true );
		if ( null === $asked ) {
			return null;
		}
		foreach ( array( admin_url(), home_url() ) as $site ) {
			if ( is_string( $site ) && self::parts( $site, false ) === $asked ) {
				[ $scheme, $host, $port ] = $asked;
				return $scheme . '://' . $host . ( self::DEFAULT_PORTS[ $scheme ] === $port ? '' : ':' . $port );
			}
		}
		return null;
	}

	/**
	 * A URL's origin as [scheme, host, port], lower case, the port always given; null when it isn't
	 * http or https with a host. $bare: nothing may follow the host and port (an origin as a browser
	 * gives it); otherwise a site URL's path and the rest are ignored.
	 *
	 * @return ?array{0: string, 1: string, 2: int}
	 */
	private static function parts( string $url, bool $bare ): ?array {
		$pattern = '#^(https?)://(\[[0-9a-f:.]{2,45}\]|[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::([0-9]{1,5}))?' . ( $bare ? '$#Di' : '(?:[/?\#]|$)#i' );
		if ( 1 !== preg_match( $pattern, $url, $m ) ) {
			return null;
		}
		$scheme = strtolower( $m[1] );
		$port   = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : self::DEFAULT_PORTS[ $scheme ];
		return $port >= 1 && $port <= 65535 ? array( $scheme, strtolower( $m[2] ), $port ) : null;
	}

	/**
	 * The largest video upload, in bytes: the "Largest video upload" setting (upload_max_gb, an int,
	 * upload plan Task 5) clamped to 1 to 1000 GB; 10 GB when it isn't set or isn't an int. start()
	 * checks the size against it, and the editor's data hands it to the browser (maxBytes).
	 */
	public static function max_bytes(): int {
		$gb = Settings::get()['upload_max_gb'] ?? self::MAX_GB[1];
		$gb = is_int( $gb ) ? $gb : self::MAX_GB[1];
		return max( self::MAX_GB[0], min( self::MAX_GB[2], $gb ) ) * 1024 * 1024 * 1024;
	}

	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, self::message( $code ) );
	}
}
