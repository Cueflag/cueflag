<?php
namespace Cueflag;

use Cueflag\Progress\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * What YouTube and Vimeo say publicly about a video (their oEmbed answers, which need no key): its
 * title and, at Vimeo, its length, its picture and whether its owner's plan lets a site use its own
 * controls.
 *
 * A page render reads the cache only: a miss schedules one background lookup, as Bunny\Client's do.
 * Cached under the media key in transients named cueflag_embed_…: a failure for minutes, an answer
 * for a day, and the last good one for 28 days.
 */
final class Embed {
	public const HOOK = 'cueflag_embed_lookup';

	private const MAX_BYTES   = 65536;
	private const TITLE_MAX   = 255;
	private const TTL_READY   = DAY_IN_SECONDS;
	private const TTL_MISSING = HOUR_IN_SECONDS;
	private const TTL_FAILED  = 5 * MINUTE_IN_SECONDS;
	private const TTL_GOOD    = 28 * DAY_IN_SECONDS; // YouTube's terms keep such data to 30 days
	private const MAX_PENDING = 50; // background lookups scheduled per TTL_FAILED
	/** Vimeo's free plans, whose player keeps its own controls whatever a site asks. */
	private const FREE        = array( '', 'basic', 'free' );

	/**
	 * What the cache knows about a YouTube or Vimeo video, by its media key; null for nothing. With its
	 * address, a miss schedules one background lookup. Never throws.
	 *
	 * @param string $src its address (Media::$src). '' reads the cache only: the key alone doesn't have an
	 *                    unlisted Vimeo video's code, and asking without it is told there's no such video
	 * @return array{title: string, thumbnail: string, length: ?int, controls: bool}|null `controls`: the site may use its own
	 */
	public static function known( string $media_key, string $src = '' ): ?array {
		if ( 1 !== preg_match( '~^(?:youtube|vimeo):~', $media_key ) || 1 !== preg_match( '~^(?:' . VideoSource::KEY . ')$~D', $media_key ) ) {
			return null;
		}
		try {
			$key   = self::key( $media_key );
			$entry = self::entry( $key, $src );
			if ( '' !== $src && null === $entry && false === get_transient( $key . '_q' ) && ! wp_next_scheduled( self::HOOK, array( $src ) ) && self::reserve() ) {
				set_transient( $key . '_q', 1, self::TTL_FAILED );
				wp_schedule_single_event( time(), self::HOOK, array( $src ) );
			}
			if ( is_array( $entry['data'] ?? null ) ) {
				return $entry['data'];
			}
			$good = 'not_found' === ( $entry['error'] ?? '' ) ? null : get_transient( $key . '_good' );
			return is_array( $good['data'] ?? null ) ? $good['data'] : null;
		} catch ( \Throwable ) { // a cron or cache drop-in: a page render must never fail on it
			return null;
		}
	}

	/**
	 * Whether the service has yet to answer about this video (a lookup that failed is no answer): a render
	 * without its title, or with controls that may change, isn't one for a page cache to keep.
	 */
	public static function pending( Media $media ): bool {
		return $media->is_embed() && null === self::known( $media->key(), $media->src )
			&& 'not_found' !== ( self::entry( self::key( $media->key() ), $media->src )['error'] ?? '' );
	}

	/**
	 * Whether the player shows the service's own controls, with nothing of Cueflag's over them. Always
	 * at YouTube, whose rules forbid anything in front of its player. At Vimeo, unless its owner's plan
	 * is known to allow others: a free one's would show under Cueflag's.
	 */
	public static function own_controls( Media $media ): bool {
		return $media->is_embed() && ( 'youtube' === $media->provider || true !== ( self::known( $media->key(), $media->src )['controls'] ?? null ) );
	}

	/** The cueflag_embed_lookup event. The address comes back from the cron option, so it is read again. */
	public static function scheduled( mixed $src = null ): void {
		$video = is_string( $src ) ? VideoSource::parse( $src ) : null;
		if ( null === $video || $src !== $video['src'] || ! in_array( $video['provider'], array( 'youtube', 'vimeo' ), true ) ) {
			return;
		}
		$key = self::key( $video['provider'] . ':' . $video['id'] );
		if ( null !== self::entry( $key, $src ) ) {
			return;
		}
		$answer = self::request( $video );
		$found  = is_array( $answer );
		if ( $found ) {
			set_transient( $key . '_good', array( 'src' => $src, 'data' => $answer ), self::TTL_GOOD );
		} elseif ( 'not_found' === $answer && $src === ( get_transient( $key . '_good' )['src'] ?? $src ) ) {
			delete_transient( $key . '_good' ); // not for an unlisted video asked for without its code
		}
		set_transient( $key, array( 'src' => $src ) + ( $found ? array( 'data' => $answer ) : array( 'error' => $answer ) ), $found ? self::TTL_READY : ( 'not_found' === $answer ? self::TTL_MISSING : self::TTL_FAILED ) );
	}

	/**
	 * The `cueflag_progress_mux_duration` filter, for a Vimeo video: its length in deciseconds, from the
	 * cache. In whole seconds, so one is taken off: nobody must need a second the video doesn't have.
	 */
	public static function progress_duration( mixed $duration = null, mixed $media_key = null ): mixed {
		$length = is_string( $media_key ) && str_starts_with( $media_key, 'vimeo:' ) ? self::known( $media_key )['length'] ?? null : null;
		if ( ! is_int( $length ) ) {
			return $duration;
		}
		$ds = max( Policy::MIN_DURATION_DS, ( $length - 1 ) * 10 );
		return $ds <= Policy::MAX_DURATION_DS ? $ds : $duration;
	}

	private static function key( string $media_key ): string {
		return 'cueflag_embed_' . strtr( $media_key, ':', '_' );
	}

	/** The cached answer, or null. "Not found" for an unlisted video asked for without its hash says nothing about it with one. */
	private static function entry( string $key, string $src ): ?array {
		$entry = get_transient( $key );
		return is_array( $entry ) && ( isset( $entry['data'] ) || $src === ( $entry['src'] ?? '' ) ) ? $entry : null;
	}

	/** At most MAX_PENDING background lookups per five minutes: content can name any number of videos. */
	private static function reserve(): bool {
		$now    = time();
		$window = get_transient( 'cueflag_embed__pending' );
		if ( ! is_array( $window ) || ! is_int( $window['until'] ?? null ) || ! is_int( $window['n'] ?? null ) || $window['until'] <= $now ) {
			$window = array( 'n' => 0, 'until' => $now + self::TTL_FAILED );
		}
		if ( $window['n'] >= self::MAX_PENDING ) {
			return false;
		}
		++$window['n'];
		set_transient( 'cueflag_embed__pending', $window, max( 1, $window['until'] - $now ) );
		return true;
	}

	/** Asks the service. @return array|string the data, or a fixed code: not_found, failed */
	private static function request( array $video ): array|string {
		$url    = 'youtube' === $video['provider']
			? 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode( 'https://www.youtube.com/watch?v=' . $video['id'] )
			: 'https://vimeo.com/api/oembed.json?width=1280&url=' . rawurlencode( $video['src'] );
		$answer = Fetch::get( $url, self::MAX_BYTES, home_url( '/' ) ); // Vimeo asks which site, for a video kept to some
		if ( ! $answer['ok'] ) {
			return in_array( $answer['status'], array( 400, 401, 403, 404 ), true ) ? 'not_found' : 'failed'; // private, or no such video
		}
		$data = json_decode( $answer['body'], true );
		if ( ! is_array( $data ) || ! is_string( $data['title'] ?? null ) ) {
			return 'failed';
		}
		$picture = $data['thumbnail_url'] ?? '';
		$length  = $data['duration'] ?? null;
		$plan    = $data['account_type'] ?? '';
		return array(
			'title'     => mb_substr( trim( wp_strip_all_tags( $data['title'] ) ), 0, self::TITLE_MAX, 'UTF-8' ),
			'thumbnail' => 'vimeo' === $video['provider'] && is_string( $picture ) && 'i.vimeocdn.com' === Fetch::host( $picture ) ? $picture : '',
			'length'    => is_int( $length ) && $length > 0 ? $length : null,
			'controls'  => 'vimeo' === $video['provider'] && is_string( $plan ) && ! in_array( strtolower( $plan ), self::FREE, true ),
		);
	}
}
