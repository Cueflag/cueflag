<?php
namespace Cueflag\Captions;

use Cueflag\Bunny\Client;
use Cueflag\Bunny\Signer;
use Cueflag\Fetch;
use Cueflag\Progress\Store;
use Cueflag\Vtt;

defined( 'ABSPATH' ) || exit;

/**
 * Captions of a Bunny Stream video, without API credentials: one VTT file per language beside the
 * stream, at a documented address (bunny.net/docs/stream/storage-structure), with "-auto" after the
 * language for the ones Bunny transcribed. Nothing public lists a video's languages, and the HLS
 * playlist doesn't name them either (checked 2026-12-23 on Bunny's demo video), so this asks for the
 * site's language, then English, until one is there. When the library's API has named languages,
 * those are asked for, and any other rather than none. Its "none" isn't believed: that answer can be
 * a week old, and Bunny adds captions long after the video is ready.
 *
 * A private library's files are the same ones behind a five-minute token, made for this and
 * forgotten: only the parsed cues are cached, in Captions' signed namespace.
 */
final class BunnyStream implements SignedProvider {
	public const TOKEN_TTL = 5 * MINUTE_IN_SECONDS;
	private const MAX_FILE = 4194304;

	public function name(): string {
		return 'bunny-stream';
	}

	public function handles( string $media_key ): bool {
		return str_starts_with( $media_key, 'bunny:' );
	}

	public function cues( string $media_key, string $locale ): array {
		return $this->read( $media_key, $locale, '' );
	}

	/** Captions asks this only with a key to sign with (Tokens::can_sign()). A signer that throws is its 'exception'. */
	public function signed_cues( string $media_key, string $locale ): array {
		$signer = Signer::from_config();
		return null === $signer
			? array( 'status' => 'error', 'error' => 'no_signer' )
			: $this->read( $media_key, $locale, $signer->token( $media_key, time() + self::TOKEN_TTL ) );
	}

	/** @param string $token Signer::token()'s, or '' for a public library */
	private function read( string $media_key, string $locale, #[\SensitiveParameter] string $token ): array {
		if ( ! $this->handles( $media_key ) || 1 !== preg_match( Store::KEY, $media_key ) ) {
			return array( 'status' => 'error', 'error' => 'bad_id' );
		}
		[ $zone, $video ] = explode( '/', substr( $media_key, strlen( 'bunny:' ) ), 2 );
		$names = self::names( $locale );
		$has   = Client::known( $media_key )['captions'] ?? null;
		if ( is_array( $has ) && $has ) {
			$names = self::listed( $has, $names );
		}
		foreach ( $names as $name ) {
			// With a Referer: a library that only plays on allowed domains refuses a request without one.
			$file = Fetch::get( 'https://' . $zone . '.b-cdn.net/' . ( '' === $token ? '' : $token . '/' ) . $video . '/captions/' . $name . '.vtt', self::MAX_FILE, home_url( '/' ) );
			if ( 'http_404' === $file['error'] ) {
				continue;
			}
			if ( ! $file['ok'] ) {
				return array( 'status' => 'error', 'error' => 'captions:' . $file['error'] );
			}
			$cues = Vtt::parse( $file['body'] );
			return $cues
				? array( 'status' => 'ok', 'language' => (string) preg_replace( '/-auto$/D', '', $name ), 'cues' => $cues )
				: array( 'status' => 'error', 'error' => 'no_cues' );
		}
		// An error is kept for minutes, "none" for hours; and a page rendered meanwhile still offers the captions.
		return Client::captions_coming( $media_key ) ? array( 'status' => 'error', 'error' => 'pending' ) : array( 'status' => 'none' );
	}

	/**
	 * The files of the languages Bunny lists, best first by $names. Each under its own name, spelled as
	 * Bunny does, then with "-auto": whether the list says "en" or "en-auto" for a transcribed one isn't documented.
	 *
	 * @param list<string> $has
	 * @param list<string> $names
	 * @return list<string>
	 */
	private static function listed( array $has, array $names ): array {
		$rank = static function ( string $language ) use ( $names ): int {
			$at = array_search( strtolower( $language ), array_map( 'strtolower', $names ), true );
			return false === $at ? count( $names ) : $at;
		};
		usort( $has, static fn( string $a, string $b ): int => $rank( $a ) <=> $rank( $b ) );
		$out = array();
		foreach ( $has as $language ) {
			$out[] = $language;
			if ( ! str_ends_with( strtolower( $language ), '-auto' ) ) {
				$out[] = $language . '-auto';
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 5 );
	}

	/**
	 * The file names to try, best first, for "pt_BR": pt-BR, pt, pt-auto, en, en-auto. At most five
	 * requests, inside the caption lock's time.
	 *
	 * @return list<string>
	 */
	private static function names( string $locale ): array {
		$names = array();
		if ( 1 === preg_match( '/^([a-z]{2,3})(?:[_-]([A-Za-z]{2}))?(?:[_-]|$)/D', $locale, $m ) ) {
			if ( isset( $m[2] ) && '' !== $m[2] ) {
				$names[] = $m[1] . '-' . strtoupper( $m[2] );
			}
			$names[] = $m[1];
			$names[] = $m[1] . '-auto';
		}
		return array_values( array_unique( array_merge( $names, array( 'en', 'en-auto' ) ) ) );
	}
}
