<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Resolver {
	/**
	 * A Mux playback ID or stream.mux.com URL, or the address of a video that isn't on Mux: a Bunny
	 * Stream, YouTube or Vimeo link, a video file or an HLS stream (VideoSource).
	 * `cueflag_resolve_media` lets a caller (another plugin, a CPT) fill in fields, the
	 * transcript and captions sources included. It may also set `signed`, but only to turn it on:
	 * the caller's value and the filter's are ORed, so neither unsigns what the other signed.
	 * An unrecognised word counts as signed (fail closed).
	 *
	 * Mux's own answer settles it, whatever those say: a playback ID the cache (Mux\Client::cached(),
	 * never the network) knows as `signed`, or `drm`, is signed, and one it knows as `public` isn't.
	 * Mux refuses a token on a public ID (HTTP 400), so signing one only breaks it, and anyone can
	 * play it without. An ID's policy never changes at Mux. A cache miss changes nothing (one
	 * background lookup is scheduled). $detect = false skips that (media_key() only wants the ID).
	 *
	 * `signed` is a Mux playback policy, so for any other video it means nothing and is ignored. A
	 * video of the site's private Bunny library is signed by that alone (Bunny\Signer::is_private()).
	 */
	public static function resolve( array $args, bool $detect = true ): ?Media {
		$before = self::signed_flag( $args['signed'] ?? null );
		$args   = (array) apply_filters( 'cueflag_resolve_media', $args );
		$signed = $before || self::signed_flag( $args['signed'] ?? null );
		$id   = self::field( $args, 'playback_id' );
		$src  = self::field( $args, 'src' );

		$url = preg_match( '#^https?://#i', $id ) ? $id : ( '' === $id ? $src : '' ); // a URL pasted into the ID field, or `src`
		if ( '' !== $url ) {
			$id = self::playback_id_from_url( $url );
			if ( null === $id ) {
				return self::elsewhere( $url, $args );
			}
		}
		if ( '' === $id || ! preg_match( '/^[A-Za-z0-9]+$/D', $id ) ) {
			return null;
		}
		$drm     = false;
		$pending = false;
		if ( $detect ) {
			$policy  = Mux\Client::policy( $id );
			$drm     = 'drm' === $policy;
			$signed  = 'public' !== $policy && ( $signed || 'signed' === $policy || $drm ); // a live stream's policy is read the same way
			$pending = ! $signed && null === $policy && ( Mux\Client::pending( $id ) || Keys::LOCKED === Mux\Credentials::problem() );
		}
		return new Media(
			$id,
			'https://stream.mux.com/' . $id . '.m3u8',
			self::field( $args, 'poster' ),
			self::field( $args, 'title' ),
			// Read after cueflag_resolve_media, so another plugin or a CPT can supply them from post fields.
			self::field( $args, 'transcript' ),
			self::field( $args, 'captions' ),
			'mux',
			$signed,
			$drm,
			$pending,
		);
	}

	/** A video that isn't on Mux, by its address; null when it isn't one Cueflag plays. */
	private static function elsewhere( string $url, array $args ): ?Media {
		$video = self::video_source( $url );
		if ( null === $video ) {
			return null;
		}
		$private = 'bunny' === $video['provider'] && Bunny\Signer::is_private( 'bunny:' . $video['id'] );
		return new Media(
			$video['id'],
			$video['src'],
			self::field( $args, 'poster' ),
			self::field( $args, 'title' ),
			self::field( $args, 'transcript' ),
			self::field( $args, 'captions' ),
			$video['provider'],
			$private,
			hls: $video['hls'],
			thumbnail: $private ? '' : $video['thumbnail'], // a private one needs a token (Render)
		);
	}

	/** VideoSource::parse(), with the site's Bunny pull zone for the links that don't name one. */
	private static function video_source( string $url ): ?array {
		return VideoSource::parse( $url, VideoSource::is_bunny_embed( $url ) ? Settings::get()['bunny_zone'] : '' );
	}

	/** The media key of the video an address names, or '': what is in the text, whatever cueflag_resolve_media says. */
	public static function url_key( string $url ): string {
		$id = self::playback_id_from_url( $url );
		if ( null !== $id ) {
			return 'mux:' . $id;
		}
		$video = self::video_source( $url );
		return null === $video ? '' : $video['provider'] . ':' . $video['id'];
	}

	/** The media key Captions and references use (Media::key()), or '' when $args name no media. */
	public static function media_key( array $args ): string {
		return self::resolve( $args, false )?->key() ?? '';
	}

	/**
	 * Whether a `signed` value says signed: true, or any word that isn't clearly "off"
	 * (unrecognised fails closed). '' and null are off. Render reads a lone transcript's `signed`
	 * with it when there is no video to resolve.
	 */
	public static function signed_flag( mixed $value ): bool {
		if ( null === $value || '' === $value ) {
			return false;
		}
		return false !== Settings::override_bool( $value );
	}

	/** Filters can return anything; only scalars become strings. */
	private static function field( array $args, string $key ): string {
		return is_scalar( $args[ $key ] ?? null ) ? trim( (string) $args[ $key ] ) : '';
	}

	/**
	 * https only, in any case ("HTTPS://STREAM.MUX.COM/…"), as a browser reads it. The block
	 * editor's helpers.js mirrors this; tests/fixtures/editor-parity.json keeps the two in step.
	 */
	public static function playback_id_from_url( string $url ): ?string {
		return preg_match( '#^(?i:https://stream\.mux\.com)/([A-Za-z0-9]+)(?:\.m3u8)?(?:[/?\#].*)?$#D', $url, $m ) ? $m[1] : null;
	}
}
