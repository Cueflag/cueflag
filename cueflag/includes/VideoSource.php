<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Videos that aren't on Mux, named by their address: a video file or HLS stream on any host, Bunny
 * Stream, YouTube and Vimeo. Nothing is fetched here. The block editor's helpers.js mirrors parse()
 * (videoSource()); tests/fixtures/editor-parity.json keeps the two in step.
 *
 * A Bunny video has one key whichever of its links the author pastes. A file's key is a hash of its
 * address without the query string and fragment, so a link whose token or version changes keeps the
 * viewers' progress and their completed lessons; moving the file to another address doesn't.
 *
 * A YouTube or Vimeo link names one video: a playlist, a channel, a showcase or a live event has none.
 * A time in it ("t=90") isn't read: every player starts at the start, or where the viewer left off.
 */
final class VideoSource {
	/** An https address: host, port, path, query. No user info, and no character HTML or a URL parser could read differently. */
	private const URL = '~^https://([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(:[0-9]{1,5})?(/[^\x00-\x20"\'<>\\\\?#`{}|^\[\]]*)(\?[^\x00-\x20"\'<>\\\\#`{}|^\[\]]*)?(?:#[^\x00-\x20]*)?$~iD';
	/** What may be played: files every current browser plays, and HLS. */
	private const PLAYABLE = '~\.(mp4|m4v|mov|webm|m3u8)$~iD';
	private const UUID     = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';
	/** A video's folder on a Stream pull zone, or one of the files Bunny puts in it. Bunny's storage zones share the host name: any other file there is the author's own. */
	private const BUNNY_PATH = '~^/(' . self::UUID . ')(?:/(?:playlist\.m3u8|play_[0-9]+p\.mp4|original|preview\.webp|thumbnail[^/]*|(?:captions|seek|[0-9]+x[0-9]+)/.*)?)?$~iD';
	/** A Bunny pull zone's name: the part before .b-cdn.net. */
	public const ZONE      = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';
	/** The media keys parse() makes (Media::key()): "file:<32 hex>", "bunny:<zone>/<video ID>", "youtube:<ID>" and "vimeo:<ID>". */
	public const KEY       = '(?:file:[0-9a-f]{32}|bunny:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?/' . self::UUID . '|youtube:[A-Za-z0-9_-]{11}|vimeo:[0-9]{1,12})';
	private const YOUTUBE_HOST = '/^(?:(?:www\.|m\.|music\.)?youtube\.com|(?:www\.)?youtube-nocookie\.com)$/D';
	/** In a path. "videoseries" and "live_stream" are 11 characters too, but name a playlist and a channel. */
	private const YOUTUBE_PATH = '~^/(?:embed|shorts|live|v)/(?!(?:videoseries|live_stream)(?:/|$))([A-Za-z0-9_-]{11})/?$~D';
	private const YOUTUBE_V    = '/[?&]v=([A-Za-z0-9_-]{11})(?:&|$)/D';
	/** A video's page, with an unlisted one's hash; also as a channel, group or showcase links to it. */
	private const VIMEO_PATH   = '~^/(?:channels/[^/]+/|groups/[^/]+/videos/|(?:album|showcase)/[0-9]+/video/)?([0-9]{1,12})(?:/([0-9a-f]{6,20}))?/?$~D';
	private const VIMEO_PLAYER = '~^/video/([0-9]{1,12})/?$~D';
	private const VIMEO_HASH   = '/[?&]h=([0-9a-f]{6,20})(?:&|$)/D';
	private const MAX      = 2000; // characters, as Sources' URLs

	/**
	 * The video an address names, or null when it isn't one of these.
	 *
	 * @param string $zone the pull zone for a Bunny embed or play link, which doesn't name its own ('' = none)
	 * @return array{provider: 'file'|'bunny'|'youtube'|'vimeo', id: string, src: string, hls: bool, thumbnail: string}|null
	 */
	public static function parse( string $url, string $zone = '' ): ?array {
		if ( strlen( $url ) > self::MAX || 1 !== preg_match( self::URL, $url, $m ) ) {
			return null;
		}
		$host = strtolower( $m[1] );
		$port = ':443' === ( $m[2] ?? '' ) ? '' : $m[2] ?? '';
		$path = $m[3];
		if ( '' === $port ) {
			if ( str_ends_with( $host, '.b-cdn.net' ) && 1 === preg_match( self::BUNNY_PATH, $path, $v ) ) {
				return self::bunny( substr( $host, 0, -strlen( '.b-cdn.net' ) ), $v[1] );
			}
			if ( self::is_bunny_embed( $url ) && 1 === preg_match( '~^/(?:embed|play)/[0-9]+/(' . self::UUID . ')/?$~iD', $path, $v ) ) {
				return self::bunny( $zone, $v[1] );
			}
			$embed = self::embed( $host, $path, $m[4] ?? '' );
			if ( null !== $embed ) {
				return $embed;
			}
		}
		// Mux has its own rules (Resolver): what they refuse there isn't a plain file.
		if ( 'mux.com' === $host || str_ends_with( $host, '.mux.com' ) || 1 !== preg_match( self::PLAYABLE, $path, $v ) ) {
			return null;
		}
		return array(
			'provider'  => 'file',
			'id'        => substr( hash( 'sha256', $host . $port . $path ), 0, 32 ),
			'src'       => $url,
			'hls'       => 'm3u8' === strtolower( $v[1] ),
			'thumbnail' => '',
		);
	}

	/**
	 * A YouTube or Vimeo video, played in the service's own frame. YouTube's is its "privacy-enhanced"
	 * address. An unlisted Vimeo video's hash is in the address only: the video is the same without it.
	 */
	private static function embed( string $host, string $path, string $query ): ?array {
		$id = '';
		if ( 1 === preg_match( self::YOUTUBE_HOST, $host ) ) {
			$id = 1 === preg_match( self::YOUTUBE_PATH, $path, $v ) || ( 1 === preg_match( '~^/watch/?$~D', $path ) && 1 === preg_match( self::YOUTUBE_V, $query, $v ) ) ? $v[1] : '';
		} elseif ( 'youtu.be' === $host ) {
			$id = 1 === preg_match( '~^/([A-Za-z0-9_-]{11})/?$~D', $path, $v ) ? $v[1] : '';
		}
		if ( '' !== $id ) {
			return array(
				'provider'  => 'youtube',
				'id'        => $id,
				'src'       => 'https://www.youtube-nocookie.com/embed/' . $id,
				'hls'       => false,
				'thumbnail' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
			);
		}
		$vimeo = 'player.vimeo.com' === $host ? self::VIMEO_PLAYER : ( in_array( $host, array( 'vimeo.com', 'www.vimeo.com' ), true ) ? self::VIMEO_PATH : '' );
		if ( '' === $vimeo || 1 !== preg_match( $vimeo, $path, $v ) ) {
			return null;
		}
		$hash = $v[2] ?? ( 1 === preg_match( self::VIMEO_HASH, $query, $h ) ? $h[1] : '' );
		return array(
			'provider'  => 'vimeo',
			'id'        => $v[1],
			'src'       => 'https://vimeo.com/' . $v[1] . ( '' !== $hash ? '/' . $hash : '' ),
			'hls'       => false,
			'thumbnail' => '', // Embed knows it
		);
	}

	/** Whether an address is Bunny's own player, whose links need the pull zone from the settings. */
	public static function is_bunny_embed( string $url ): bool {
		return 1 === preg_match( '~^https://(?:iframe|player)\.mediadelivery\.net/(?:embed|play)/~i', $url );
	}

	/** A pull zone's name from what was typed: "vz-abc", "vz-abc.b-cdn.net" or any address on it; '' when there is none in it. */
	public static function zone( string $typed ): string {
		$typed = strtolower( trim( $typed ) );
		$typed = (string) preg_replace( '~^https?://|[/?#].*$|\.b-cdn\.net\.?(?=$|[/?#])~', '', $typed );
		return 1 === preg_match( self::ZONE, $typed ) ? $typed : '';
	}

	/** @return array{provider: 'bunny', id: string, src: string, hls: true, thumbnail: string}|null */
	private static function bunny( string $zone, string $video ): ?array {
		if ( 1 !== preg_match( self::ZONE, $zone ) ) {
			return null;
		}
		$id   = $zone . '/' . strtolower( $video );
		$base = 'https://' . $zone . '.b-cdn.net/' . strtolower( $video );
		return array(
			'provider'  => 'bunny',
			'id'        => $id,
			'src'       => $base . '/playlist.m3u8',
			'hls'       => true,
			'thumbnail' => $base . '/thumbnail.jpg',
		);
	}
}
