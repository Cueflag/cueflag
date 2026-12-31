<?php
namespace Cueflag\Captions;

use Cueflag\Fetch;
use Cueflag\Hls;
use Cueflag\Mux\Client;
use Cueflag\Tokens;
use Cueflag\Vtt;

defined( 'ABSPATH' ) || exit;

/**
 * Captions of a public Mux playback ID, without API credentials: the public master manifest
 * names a SUBTITLES rendition, whose playlist lists ~30 s VTT segments (verified 2026-11-28 on
 * SiHX00Vw…: 166 segments, 1,136 unique cues). Every URL Mux hands back is signed for about a
 * week, so only the parsed cues are cached (by Captions).
 *
 * A signed playback ID (Phase 4, Q11) answers the bare master with 403: then the same master is
 * fetched once more with a five-minute video token (`aud` v covers its captions), made for that one
 * request and forgotten. The playlist and segments are the manifest's own URLs, as for a public ID.
 */
final class MuxHls implements SignedProvider {
	public const TOKEN_TTL     = 5 * MINUTE_IN_SECONDS;
	public const HOSTS         = array( '.mux.com' ); // covers stream.mux.com too
	private const MAX_MASTER   = 262144;
	private const MAX_PLAYLIST = 1048576;
	private const MAX_SEGMENT  = 262144;
	private const MAX_TOTAL    = 8388608;

	public function name(): string {
		return 'mux-hls';
	}

	public function handles( string $media_key ): bool {
		return str_starts_with( $media_key, 'mux:' );
	}

	/** A public playback ID's captions. Never signs: a 403 is an error, as in Phase 1. */
	public function cues( string $media_key, string $locale ): array {
		return $this->read( $media_key, $locale, false );
	}

	/**
	 * A signed playback ID's captions: the bare master first (an ID marked signed may still be
	 * public, and then no token is made), then, on 403, with a short video token. Without a
	 * signer, the 403 stands: the same error as cues().
	 */
	public function signed_cues( string $media_key, string $locale ): array {
		return $this->read( $media_key, $locale, true );
	}

	private function read( string $media_key, string $locale, bool $signed ): array {
		$id = substr( $media_key, 4 );
		if ( ! preg_match( '/^[A-Za-z0-9]{1,128}$/D', $id ) ) {
			return array( 'status' => 'error', 'error' => 'bad_id' );
		}
		$master_url = 'https://stream.mux.com/' . $id . '.m3u8';
		$master     = Fetch::get( $master_url, self::MAX_MASTER );
		if ( $signed && 'http_403' === $master['error'] && null !== ( $signer = Tokens::signer() ) ) {
			// Fetched now and forgotten: the tokened URL is never returned, cached, logged or put in
			// an error code (Fetch's are codes only). Only the parsed cues are cached (P1-38), in the
			// signed namespace, and the routes that serve them check the viewer against the signed
			// resource. A signer that throws here is Captions' 'exception', class only.
			$master = Fetch::get( $master_url . '?token=' . rawurlencode( $signer->token( $id, 'v', time() + self::TOKEN_TTL ) ), self::MAX_MASTER );
		}
		if ( ! $master['ok'] ) {
			return array( 'status' => 'error', 'error' => 'master:' . $master['error'] );
		}
		$tracks    = Hls::subtitles( $master['body'], $master_url );
		$generated = Client::generated_tracks( $id ); // the cache only: no request to Mux
		$track     = Hls::pick( $tracks, $locale, $generated ?? array() );
		if ( ! $track ) {
			return array( 'status' => 'none' );
		}
		if ( null === $generated && Hls::shares_language( $tracks, $track ) && Client::pending( $id ) && Client::queued( $id ) ) {
			// Two tracks in one language, and the Mux API will soon say which one Mux generated
			// (a background lookup was queued in the last 5 minutes): retry in a few minutes
			// rather than keep the wrong one for a week. Without the API, with an older answer, or
			// once the queued lookup is 5 minutes old (WP-Cron isn't running), the name rule decides.
			return array( 'status' => 'error', 'error' => 'tracks_pending' );
		}
		// The playlist is the manifest's word, not ours: it must stay on Mux (Fetch::many() checks the segments).
		$host = Fetch::host( $track['uri'] );
		if ( null === $host || ! Fetch::host_allowed( $host, self::HOSTS ) ) {
			return array( 'status' => 'error', 'error' => 'playlist_host' );
		}
		$playlist = Fetch::get( $track['uri'], self::MAX_PLAYLIST );
		$segments = $playlist['ok'] ? Hls::segments( $playlist['body'], $track['uri'] ) : null;
		if ( ! $segments ) {
			return array( 'status' => 'error', 'error' => 'playlist:' . ( $playlist['error'] ?: 'unreadable' ) );
		}
		$bodies = Fetch::many( $segments, self::HOSTS, self::MAX_SEGMENT, self::MAX_TOTAL );
		if ( null === $bodies ) {
			return array( 'status' => 'error', 'error' => 'segments' );
		}
		// Parse and merge one segment at a time, freeing each body, so memory stays near one
		// segment plus the merged list (holding every parsed list at once cost ~243 MB).
		$acc = array();
		foreach ( array_keys( $bodies ) as $i ) {
			$more = Vtt::merge_into( $acc, Vtt::parse( $bodies[ $i ] ) );
			unset( $bodies[ $i ] );
			if ( ! $more ) {
				break; // MERGE_LIMIT reached
			}
		}
		$cues = Vtt::finish( $acc );
		// Segments that yield no cues are a fault (an empty or unreadable transcript), not "no
		// captions": report it, and retry soon.
		return $cues
			? array( 'status' => 'ok', 'language' => $track['language'], 'cues' => $cues )
			: array( 'status' => 'error', 'error' => 'no_cues' );
	}
}
