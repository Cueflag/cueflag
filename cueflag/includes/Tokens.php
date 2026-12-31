<?php
namespace Cueflag;

use Cueflag\Mux\Signer;

defined( 'ABSPATH' ) || exit;

/**
 * Playback tokens for a signed resource (design §6 "Tokens"; §13 R1, R2). One per audience, all
 * with the same expiry. Never cached: minted per render and per token request, after Access has
 * allowed the viewer. Mux rejects an expired URL even mid-playback, so a token outlives a
 * typical session and the client refreshes it ten minutes ahead (Phase 4 plan, Q3).
 *
 * Tokens are never logged, and never put in a debug comment, a Sources descriptor or an error.
 *
 * Mux gives one token per audience. Bunny's one token opens the video's whole folder: it is `video`,
 * and the other two are ''.
 */
final class Tokens {
	public const VOD_TTL  = 4 * HOUR_IN_SECONDS;
	public const LIVE_TTL = 6 * HOUR_IN_SECONDS;
	public const MIN_TTL  = 5 * MINUTE_IN_SECONDS;
	public const MAX_TTL  = DAY_IN_SECONDS;
	private const MUX     = '/^mux:([A-Za-z0-9]{1,128})$/D';

	/** Whether issue() or signer() has logged a failure in this request. */
	private static bool $logged = false;

	/** Test hook: a new request. */
	public static function reset(): void {
		self::$logged = false;
	}

	/**
	 * Seconds the tokens for $r last, for $user_id: the default, or the filter's answer clamped to
	 * 5 minutes–24 hours. A callback that throws isn't caught here: issue() catches it and fails
	 * closed.
	 */
	public static function ttl( Resource $r, int $user_id ): int {
		$default = $r->live ? self::LIVE_TTL : self::VOD_TTL;
		/**
		 * How long a signed video's tokens last, in seconds (5 minutes to 24 hours). Longer means
		 * fewer refreshes and reloads; a revoked viewer keeps their current token until it expires.
		 * A non-numeric answer keeps the default.
		 *
		 * @param int      $ttl      4 hours on demand, 6 hours live
		 * @param Resource $resource
		 * @param int      $user_id  0 for a visitor
		 */
		$ttl = apply_filters( 'cueflag_token_ttl', $default, $r, $user_id );
		return is_numeric( $ttl ) ? max( self::MIN_TTL, min( self::MAX_TTL, (int) $ttl ) ) : $default;
	}

	/**
	 * The tokens for a signed Mux resource or a private Bunny one, or null: unsigned, neither, no
	 * signer, or a failure (signing, or a cueflag_signer or cueflag_token_ttl callback that threw:
	 * logged once per request, the exception's class only). Fails closed: nothing here throws. Call only once
	 * Access has allowed this viewer.
	 *
	 * @return array{video: string, thumbnail: string, storyboard: string, exp: int, ttl: int}|null
	 *         `storyboard` is '' for live (Mux has none), `thumbnail` and `storyboard` for Bunny.
	 */
	public static function issue( Resource $r, int $user_id, ?int $now = null ): ?array {
		if ( ! $r->signed ) {
			return null;
		}
		if ( str_starts_with( $r->media, 'bunny:' ) ) {
			return self::issue_bunny( $r, $user_id, $now );
		}
		if ( 1 !== preg_match( self::MUX, $r->media, $m ) ) {
			return null;
		}
		try {
			$signer = Signer::from_config(); // runs cueflag_signer
			if ( null === $signer ) {
				return null;
			}
			$ttl = self::ttl( $r, $user_id ); // runs cueflag_token_ttl
			$exp = ( $now ?? time() ) + $ttl;
			return array(
				'video'      => $signer->token( $m[1], 'v', $exp ),
				'thumbnail'  => $signer->token( $m[1], 't', $exp ),
				'storyboard' => $r->live ? '' : $signer->token( $m[1], 's', $exp ), // live has no storyboard
				'exp'        => $exp,
				'ttl'        => $ttl,
			);
		} catch ( \Throwable $e ) {
			self::log( $e );
			return null;
		}
	}

	/** issue(), for a video of the private Bunny library. Another library's has no key here: null. */
	private static function issue_bunny( Resource $r, int $user_id, ?int $now ): ?array {
		try {
			$signer = Bunny\Signer::is_private( $r->media ) ? Bunny\Signer::from_config() : null;
			if ( null === $signer ) {
				return null;
			}
			$ttl = self::ttl( $r, $user_id ); // runs cueflag_token_ttl
			$exp = ( $now ?? time() ) + $ttl;
			return array( 'video' => $signer->token( $r->media, $exp ), 'thumbnail' => '', 'storyboard' => '', 'exp' => $exp, 'ttl' => $ttl );
		} catch ( \Throwable $e ) {
			self::log( $e );
			return null;
		}
	}

	/** Whether there is a key to sign this media key's tokens with: the private Bunny library's, or Mux's. */
	public static function can_sign( string $media_key ): bool {
		return str_starts_with( $media_key, 'bunny:' )
			? Bunny\Signer::is_private( $media_key ) && null !== Bunny\Signer::from_config()
			: null !== self::signer();
	}

	/**
	 * The site's Mux signer, or null: none set up, or a cueflag_signer callback that threw (logged
	 * once per request, the class only). For callers that only ask whether there is one.
	 */
	public static function signer(): ?Signer {
		try {
			return Signer::from_config();
		} catch ( \Throwable $e ) {
			self::log( $e );
			return null;
		}
	}

	/** Whether a failure has been logged in this request: Render then points editors at the log. */
	public static function failed(): bool {
		return self::$logged;
	}

	private static function log( \Throwable $e ): void {
		if ( ! self::$logged ) {
			self::$logged = true;
			// The class only: never a message, a playback ID or anything about the key. An
			// anonymous class's name holds a NUL and its file's path after it: cut there.
			error_log( 'Cueflag: playback tokens could not be issued (' . strtok( get_class( $e ), "\0" ) . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
