<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * A media item's caption cues, for search and for a captions-based transcript: an explicit
 * captions file first, then the providers. Parsed cues are cached; URLs never are (a provider's
 * are signed and expire).
 *
 * A signed video's captions (Phase 4, Q11) are cached apart from the unsigned namespace, so cues
 * fetched with the signing key never answer a resource that isn't marked signed (one that an
 * integration refusing signed media wouldn't refuse). Without a signer, a signed video has no
 * captions: no unsigned fallback (R2).
 */
final class Captions {
	public const TTL        = WEEK_IN_SECONDS;
	public const BUNNY_TTL  = DAY_IN_SECONDS;      // edited at Bunny, where nothing tells WordPress
	public const NONE_TTL   = 6 * HOUR_IN_SECONDS; // captions added after upload (Mux's auto-captions) show up within hours
	public const MISS_TTL   = 5 * MINUTE_IN_SECONDS;
	public const LOCK_TTL   = 40;                  // seconds: Fetch::BUDGET (20) for the segments, plus the manifest and playlist
	private const MAX_CACHE = 4194304;             // bytes of one cached value (decision 38)
	private const SCHEMA    = 'v1';                // bump when the cached shape changes

	/**
	 * @param string $media_key       "mux:<playback id>", "bunny:<zone>/<video id>", … ('' when the player names no media)
	 * @param string   $captions_source a Sources descriptor ('a:<id>' or 'u:<url>') naming a VTT or cue points JSON, or ''
	 * @param int|null $owner           the user a captions attachment must be readable by (Sources::document())
	 * @param bool     $signed          the resource is signed (Resource::$signed): its own cache, and
	 *                                  a provider that can sign (SignedProvider) is asked to
	 * @return array{status: 'ok'|'none'|'busy'|'error', provider?: string, language?: string, cues?: list<array>, error?: string}
	 *         error 'no_signer': signed, and no signing key (nothing fetched or cached)
	 */
	public static function for_media( string $media_key, string $captions_source = '', ?int $owner = null, bool $signed = false ): array {
		if ( '' !== $captions_source ) {
			$file = Sources::cues( $captions_source, $owner );
			if ( 'ok' === $file['status'] ) {
				return $file + array( 'provider' => 'file' );
			}
		}
		$provider = self::provider( $media_key );
		if ( ! $provider ) {
			return array( 'status' => 'none' );
		}
		if ( $signed && ! Tokens::can_sign( $media_key ) ) {
			// Checked before the cache, and not remembered: cues fetched while there was a key
			// aren't served once it's gone, and adding one works at once. A lasting answer.
			return array( 'provider' => self::name_of( $provider ), 'status' => 'error', 'error' => 'no_signer' );
		}
		$key = self::cache_key( $media_key, $signed );
		$hit = get_transient( $key );
		if ( self::valid( $hit ) ) {
			return $hit;
		}
		if ( ! self::lock( $key ) ) {
			return array( 'status' => 'busy' );
		}
		$name = self::name_of( $provider );
		try {
			$raw    = $signed && $provider instanceof Captions\SignedProvider
				? $provider->signed_cues( $media_key, (string) get_locale() )
				: $provider->cues( $media_key, (string) get_locale() );
			$result = self::normalise( $raw, $name );
		} catch ( \Throwable $e ) {
			self::log( $e );
			// The message may carry a URL or a path: name only that it failed.
			$result = array( 'provider' => $name, 'status' => 'error', 'error' => 'exception' );
		} finally {
			self::unlock( $key );
		}
		return self::store( $key, $result, str_starts_with( $media_key, 'bunny:' ) ? self::BUNNY_TTL : self::TTL );
	}

	/** Whether some provider looks up captions for this media key. Fetches nothing. */
	public static function has_provider( string $media_key ): bool {
		return null !== self::provider( $media_key );
	}

	/**
	 * What the cache already knows about a media item's captions, without fetching, locking or
	 * reading the cue list (a small status entry sits beside it): 'cues', 'none' (a provider found
	 * no captions), or 'unknown' (not cached, failed, or no provider).
	 *
	 * @return 'cues'|'none'|'unknown'
	 */
	public static function cached_state( string $media_key, bool $signed = false ): string {
		return self::offer_state( $media_key, $signed ) ?? 'unknown';
	}

	/**
	 * @internal Render's one question: cached_state(), or null when no provider looks this media
	 * key up (has_provider() is false). One pass over `cueflag_caption_providers`, not two.
	 *
	 * @return 'cues'|'none'|'unknown'|null
	 */
	public static function offer_state( string $media_key, bool $signed = false ): ?string {
		if ( ! self::provider( $media_key ) ) {
			return null;
		}
		return match ( get_transient( self::cache_key( $media_key, $signed ) . '_s' ) ) {
			'ok'    => 'cues',
			'none'  => 'none',
			default => 'unknown',
		};
	}

	/**
	 * Namespaced by environment, policy and schema (R2), so staging and production never share
	 * entries, and a signed resource's cues never answer an unsigned one (or the other way round);
	 * by locale, because the provider picks the track for it; and by the media item's generation,
	 * which flush() advances to retire every locale at once. Never by a token: none is kept.
	 */
	public static function cache_key( string $media_key, bool $signed = false ): string {
		$policy = $signed ? 'signed' : 'public';
		return 'cueflag_cc_' . substr( md5( wp_get_environment_type() . '|' . $policy . '|' . self::SCHEMA . '|' . get_locale() . '|' . self::generation( $media_key ) . '|' . $media_key ), 0, 24 );
	}

	/** Forgets what is cached for a media item, signed or not, in every locale. */
	public static function flush( string $media_key ): void {
		foreach ( array( false, true ) as $signed ) {
			$key = self::cache_key( $media_key, $signed );
			delete_transient( $key );
			delete_transient( $key . '_s' );
		}
		// A time, not a counter: after an eviction a counter would revive retired entries. It expires after TTL, the longest an entry lives, so every entry it retired has expired too, and it isn't autoloaded forever.
		set_transient( self::generation_key( $media_key ), sprintf( '%.6F', microtime( true ) ), self::TTL );
	}

	private static function generation_key( string $media_key ): string {
		return 'cueflag_cg_' . substr( md5( $media_key ), 0, 24 );
	}

	private static function generation( string $media_key ): string {
		return (string) get_transient( self::generation_key( $media_key ) );
	}

	/** Caches a result (and its small status entry) and returns what was cached. */
	private static function store( string $key, array $result, int $ok_ttl = self::TTL ): array {
		$ttl = match ( $result['status'] ) {
			'ok'    => $ok_ttl,
			'none'  => self::NONE_TTL,
			default => self::MISS_TTL,
		};
		// One serialization to measure; WordPress serializes again to store. A value too big for
		// us, or one the store silently refuses (Memcached's 1 MB, MySQL's max_allowed_packet), is
		// remembered as an error, so it isn't rebuilt on every request.
		$size = strlen( serialize( $result ) );
		// set_transient() returns false, too, when the value is unchanged (update_option in database
		// mode), as when a second builder stores what the first did: only a value that didn't land is a refusal.
		if ( $size > self::MAX_CACHE || ( ! set_transient( $key, $result, $ttl ) && get_transient( $key ) !== $result ) ) {
			$result = array( 'provider' => $result['provider'], 'status' => 'error', 'error' => 'too_large' );
			$ttl    = self::NONE_TTL;
			set_transient( $key, $result, $ttl );
		}
		set_transient( $key . '_s', $result['status'], $ttl );
		return $result;
	}

	/** One request builds a media item's captions at a time; a short TTL means a crash can't strand the lock. */
	private static function lock( string $key ): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key . '_lock', 1, 'cueflag', self::LOCK_TTL ); // atomic in Redis and Memcached
		}
		// Transients aren't atomic: two requests can pass together, which bounds the stampede, not prevents it.
		if ( get_transient( $key . '_lock' ) ) {
			return false;
		}
		set_transient( $key . '_lock', 1, self::LOCK_TTL );
		return true;
	}

	private static function unlock( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key . '_lock', 'cueflag' );
			return;
		}
		delete_transient( $key . '_lock' );
	}

	/** A result worth returning from the cache: a known status, and cues for 'ok'. */
	private static function valid( mixed $r ): bool {
		return is_array( $r )
			&& isset( $r['status'] ) && in_array( $r['status'], array( 'ok', 'none', 'error' ), true )
			&& ( 'ok' !== $r['status'] || ( isset( $r['cues'] ) && is_array( $r['cues'] ) && $r['cues'] ) );
	}

	/**
	 * Only what Cueflag defines survives: known keys, an error code that can't carry a URL, a
	 * language tag, and well-formed cues (at most Vtt::MAX_CUES).
	 *
	 * @param mixed $raw whatever a provider returned
	 */
	private static function normalise( mixed $raw, string $name ): array {
		$fail = array( 'provider' => $name, 'status' => 'error', 'error' => 'bad_result' );
		if ( ! is_array( $raw ) ) {
			return $fail;
		}
		$status = $raw['status'] ?? '';
		if ( 'none' === $status ) {
			return array( 'provider' => $name, 'status' => 'none' );
		}
		if ( 'error' === $status ) {
			$error = $raw['error'] ?? '';
			return array( 'provider' => $name, 'status' => 'error', 'error' => is_string( $error ) && preg_match( '/^[a-z0-9_:]{1,64}$/D', $error ) ? $error : 'unknown' );
		}
		if ( 'ok' !== $status || ! is_array( $raw['cues'] ?? null ) ) {
			return $fail;
		}
		$cues = array();
		foreach ( $raw['cues'] as $cue ) {
			if ( count( $cues ) >= Vtt::MAX_CUES ) {
				break;
			}
			if ( is_array( $cue ) && isset( $cue[0], $cue[1], $cue[2] ) && is_numeric( $cue[0] ) && is_numeric( $cue[1] ) && is_string( $cue[2] )
				&& is_finite( (float) $cue[0] ) && is_finite( (float) $cue[1] ) ) { // INF and NaN break json_encode
				$cues[] = array( (float) $cue[0], (float) $cue[1], mb_substr( $cue[2], 0, Vtt::MAX_TEXT ), is_string( $cue[3] ?? null ) ? mb_substr( $cue[3], 0, Vtt::MAX_TEXT ) : '' );
			}
		}
		if ( ! $cues ) {
			return $fail;
		}
		$language = $raw['language'] ?? '';
		return array(
			'provider' => $name,
			'status'   => 'ok',
			'language' => is_string( $language ) && preg_match( '/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8}){0,4}$/D', $language ) ? $language : 'und',
			'cues'     => $cues,
		);
	}

	private static function name_of( Captions\Provider $provider ): string {
		try {
			$name = sanitize_key( $provider->name() );
		} catch ( \Throwable $e ) {
			self::log( $e );
			$name = '';
		}
		return '' === $name ? 'unknown' : substr( $name, 0, 32 );
	}

	/** Only the class: a message can carry a URL, a path or a signature. */
	private static function log( \Throwable $e ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'Cueflag captions provider failed: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	private static function provider( string $media_key ): ?Captions\Provider {
		if ( '' === $media_key ) {
			return null;
		}
		/**
		 * Caption providers, tried in order: the first that handles the media key answers.
		 *
		 * @param list<Captions\Provider>|Captions\Provider $providers
		 */
		$providers = apply_filters( 'cueflag_caption_providers', array( new Captions\MuxHls(), new Captions\BunnyStream() ) );
		if ( $providers instanceof Captions\Provider ) {
			$providers = array( $providers );
		}
		foreach ( is_array( $providers ) ? $providers : array() as $p ) {
			try {
				if ( $p instanceof Captions\Provider && $p->handles( $media_key ) ) {
					return $p;
				}
			} catch ( \Throwable $e ) {
				self::log( $e ); // a broken provider mustn't take a render down: skip it
			}
		}
		return null;
	}
}
