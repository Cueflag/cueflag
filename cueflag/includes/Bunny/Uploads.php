<?php
namespace Cueflag\Bunny;

use Cueflag\Mux\UploadPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Uploads to the Bunny library, as Mux\Uploads does for Mux: start() makes an empty video and signs
 * permission to fill it; the browser then sends the file straight to Bunny (TUS). Who may upload,
 * and the size limit, are Mux's rules and setting.
 *
 * Cueflag remembers each upload it starts, keyed by the video's ID, with its user. status() and
 * cancel() answer only that user; anyone else gets not_found. cancel() deletes at Bunny, so it takes
 * only such a video, and only while Bunny says its file never arrived.
 */
final class Uploads {
	public const ENDPOINT     = 'https://video.bunnycdn.com/tusupload';
	public const TIMEOUT      = 6 * HOUR_IN_SECONDS;
	public const KEEP         = 2 * DAY_IN_SECONDS;
	public const OWNER_PREFIX = 'cueflag_bunny__upload_';
	private const CLAIM_PREFIX = 'cueflag_bunny__asking_';
	/** Checks that a video has finished encoding, to ask for its captions when nobody is watching the editor. */
	public const HOOK         = 'cueflag_bunny_captions';
	/** Deletes the empty video of an upload that was abandoned: a closed laptop, a crash, a lost connection. */
	public const TIDY_HOOK    = 'cueflag_bunny_tidy';
	private const TIDY_AFTER  = 20 * HOUR_IN_SECONDS; // long after TIMEOUT, and while the record is kept
	private const CHECKS      = array( 10 * MINUTE_IN_SECONDS, 20 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 2 * HOUR_IN_SECONDS, 4 * HOUR_IN_SECONDS, 8 * HOUR_IN_SECONDS );

	/**
	 * @param array<string, int> $where    `['post' => ID]` or `['lesson' => ID]`
	 * @param string             $captions '' for none, else the language of the captions to generate
	 * @return array{id: string, address: string, endpoint: string, library: string, signature: string, expires: int}|\WP_Error
	 */
	public static function start( array $where, int $size, string $title, string $captions ): array|\WP_Error {
		if ( ! UploadPolicy::can_upload( $where ) ) {
			return self::error( 'not_allowed' );
		}
		if ( $size < 1 || $size > \Cueflag\Mux\Uploads::max_bytes() ) {
			return self::error( 'too_large' );
		}
		if ( '' !== $captions && 1 !== preg_match( Client::LANGUAGE, $captions ) ) {
			return self::error( 'rejected' );
		}
		$credentials = Credentials::from_config();
		if ( ! $credentials ) {
			return self::error( 'not_configured' );
		}
		if ( Client::read_only() ) {
			return self::error( 'read_only' );
		}
		$title = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $title ) ) );
		$title = '' === $title ? __( 'Untitled video', 'cueflag' ) : mb_substr( $title, 0, Client::TITLE_MAX );
		$id    = Client::create( $title );
		if ( $id instanceof \WP_Error ) {
			return self::error( (string) $id->get_error_code() );
		}
		$now = time();
		$row = array( 'id' => $id, 'user' => get_current_user_id(), 'created' => $now, 'captions' => $captions );
		if ( ! set_transient( self::OWNER_PREFIX . $id, $row, self::KEEP ) ) {
			Client::delete( $id ); // empty, and made a moment ago: no one could follow or cancel it
			return self::error( 'not_kept' );
		}
		if ( '' !== $captions ) {
			wp_schedule_single_event( $now + self::CHECKS[0], self::HOOK, array( $id, 0 ) );
		}
		wp_schedule_single_event( $now + self::TIDY_AFTER, self::TIDY_HOOK, array( $id ) );
		$expires = $now + self::TIMEOUT;
		return array(
			'id'        => $id,
			'address'   => Client::address( $id ),
			'endpoint'  => self::ENDPOINT,
			'library'   => $credentials->library,
			'signature' => $credentials->upload_signature( $id, $expires ),
			'expires'   => $expires,
		);
	}

	/**
	 * Where one of the current user's uploads is, asked afresh.
	 *
	 * @return array{status: string, progress: int, address: string, captions: ''|'refused'|'unsure'}|\WP_Error captions: Bunny wouldn't make the ones asked for, or never confirmed them
	 */
	public static function status( string $id ): array|\WP_Error {
		$row = self::owned( $id );
		if ( null === $row ) {
			return self::error( 'not_found' );
		}
		$video = Client::lookup( $id, true );
		if ( null === $video ) {
			return self::error( Client::last_error() );
		}
		if ( 'ready' === $video['status'] ) {
			self::captions( $id );
			$row = self::owned( $id ) ?? $row;
		}
		return array(
			'status'   => $video['status'],
			'progress' => $video['progress'],
			'address'  => Client::address( $id ),
			'captions' => $row['trouble'] ?? '',
		);
	}

	/** Deletes the empty video of an upload that didn't finish. Once its file is in, too_late: the video stays. */
	public static function cancel( string $id ): true|\WP_Error {
		if ( null === self::owned( $id ) ) {
			return self::error( 'not_found' );
		}
		$video = Client::lookup( $id, true );
		if ( null === $video ) {
			return self::error( Client::last_error() );
		}
		if ( 'waiting' !== $video['status'] ) {
			return self::error( 'too_late' );
		}
		$done = Client::delete( $id );
		if ( $done instanceof \WP_Error ) {
			return self::error( (string) $done->get_error_code() );
		}
		self::drop( $id );
		return true;
	}

	/** Forgets an upload whose video is gone, and its later checks. */
	private static function drop( string $id ): void {
		delete_transient( self::OWNER_PREFIX . $id );
		wp_clear_scheduled_hook( self::TIDY_HOOK, array( $id ) );
	}

	/** The cueflag_bunny_tidy event. Only a video Cueflag made, and only while Bunny says no file ever arrived. No answer: again later, while the record lasts. */
	public static function tidy( mixed $id = null ): void {
		if ( null === self::record( $id ) ) {
			return; // cancelled, or not ours
		}
		$video = Client::lookup( $id, true );
		$error = null === $video ? Client::last_error() : '';
		if ( 'waiting' === ( $video['status'] ?? '' ) ) {
			$done  = Client::delete( $id );
			$error = $done instanceof \WP_Error ? $done->get_error_code() : '';
			if ( '' === $error ) {
				delete_transient( self::OWNER_PREFIX . $id );
			}
		}
		if ( in_array( $error, array( 'unavailable', 'rate_limited', 'bad_response' ), true ) ) {
			wp_schedule_single_event( time() + 3 * HOUR_IN_SECONDS, self::TIDY_HOOK, array( $id ) );
		}
	}

	/** The cueflag_bunny_captions event: asks for the captions once the video is ready, else looks again later. */
	public static function scheduled( mixed $id = null, mixed $try = 0 ): void {
		$row = self::record( $id );
		if ( null === $row || ! is_int( $try ) || '' === ( $row['captions'] ?? '' ) ) {
			return; // cancelled, forgotten, or asked for already
		}
		$status = Client::lookup( $id, true )['status'] ?? '';
		if ( 'failed' === $status || 'not_found' === Client::last_error() ) {
			return;
		}
		if ( 'ready' === $status && self::captions( $id ) ) {
			return;
		}
		$next = self::CHECKS[ $try + 1 ] ?? null;
		if ( null !== $next ) {
			wp_schedule_single_event( time() + $next, self::HOOK, array( $id, $try + 1 ) );
		}
	}

	/**
	 * Asks for the captions, at most once per upload: Bunny charges for each request, and the open
	 * editor and the cron check may both see the video ready at once. So one of them claims it, then
	 * reads the record again and changes it before asking. The record is put back only when Bunny was
	 * busy; when it refused, the record says so.
	 *
	 * @return bool whether there is nothing left to ask for
	 */
	private static function captions( string $id ): bool {
		if ( '' === ( self::record( $id )['captions'] ?? '' ) ) {
			return true;
		}
		if ( ! self::claim( $id ) ) {
			return false; // the other one is asking; a later check sees what came of it
		}
		$row      = self::record( $id );
		$language = $row['captions'] ?? '';
		if ( ! is_string( $language ) || '' === $language ) {
			return true;
		}
		$left = max( 1, $row['created'] + self::KEEP - time() );
		if ( ! set_transient( self::OWNER_PREFIX . $id, array( 'captions' => '' ) + $row, $left ) ) {
			self::release( $id );
			return false;
		}
		$asked = Client::transcribe( $id, $language );
		$error = $asked instanceof \WP_Error ? $asked->get_error_code() : '';
		if ( 'rate_limited' === $error ) {
			set_transient( self::OWNER_PREFIX . $id, $row, $left );
			self::release( $id );
			return false;
		}
		if ( '' !== $error ) { // never asked for again: without an answer, Bunny may be making them, and charging
			$trouble = in_array( $error, array( 'rejected', 'unauthorized', 'read_only', 'not_found' ), true ) ? 'refused' : 'unsure';
			set_transient( self::OWNER_PREFIX . $id, array( 'captions' => '', 'trouble' => $trouble ) + $row, $left );
		}
		return true;
	}

	/**
	 * One caller's right to ask for a video's captions; kept as long as its record. Atomic: in an object
	 * cache by wp_cache_add(), in the database because a second INSERT of the same row changes nothing
	 * and add_option() then says false. Stored as a transient, so WordPress clears it when it expires.
	 */
	private static function claim( string $id ): bool {
		$name = self::CLAIM_PREFIX . $id;
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $name, 1, 'cueflag', self::KEEP );
		}
		if ( ! add_option( '_transient_' . $name, '1', '', false ) ) {
			return false;
		}
		add_option( '_transient_timeout_' . $name, time() + self::KEEP, '', false );
		return true;
	}

	private static function release( string $id ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( self::CLAIM_PREFIX . $id, 'cueflag' );
			return;
		}
		delete_transient( self::CLAIM_PREFIX . $id );
	}

	/** The record of an upload Cueflag started, whoever started it: for cron, whose ID comes back from an option. */
	private static function record( mixed $id ): ?array {
		$row = is_string( $id ) && 1 === preg_match( Client::ID, $id ) ? get_transient( self::OWNER_PREFIX . $id ) : null;
		return is_array( $row ) && ( $row['id'] ?? null ) === $id && is_int( $row['created'] ?? null ) ? $row : null;
	}

	/** The upload's record, when the current user started it. */
	private static function owned( string $id ): ?array {
		$user = get_current_user_id();
		$row  = self::record( $id );
		return $user > 0 && null !== $row && ( $row['user'] ?? null ) === $user ? $row : null;
	}

	public static function message( string $code ): string {
		$messages = array(
			'not_allowed' => __( 'You can’t upload videos to Bunny here.', 'cueflag' ),
			'too_large'   => __( 'That file is larger than this site allows for a video upload.', 'cueflag' ),
			'not_kept'    => __( 'Cueflag couldn’t keep track of the upload, so it was cancelled. Try again.', 'cueflag' ),
			'not_found'   => __( 'Cueflag can’t find that upload.', 'cueflag' ),
			'too_late'    => __( 'That upload has finished, so it can no longer be cancelled.', 'cueflag' ),
		);
		return $messages[ $code ] ?? Client::message( $code );
	}

	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, self::message( $code ) );
	}
}
