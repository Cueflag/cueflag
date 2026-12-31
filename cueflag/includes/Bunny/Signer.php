<?php
namespace Cueflag\Bunny;

use Cueflag\Keys;
use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Bunny's CDN token authentication, for a private Bunny Stream library: HMAC-SHA256 over one
 * video's folder and an expiry (bunny.net/docs/cdn/security/token-authentication/advanced). The
 * token goes in the address's path, before the folder, so the relative addresses in the playlists
 * carry it by themselves, in hls.js and in the browser's own HLS alike.
 *
 * The key is the pull zone's "URL Token Authentication Key", from wp-config.php
 * (CUEFLAG_BUNNY_TOKEN_KEY), from Settings when it isn't there (Keys, encrypted), or a
 * cueflag_bunny_signer filter. Never stored but by Keys, nor echoed, logged,
 * serialized or sent to the browser.
 *
 * Bunny makes a whole library private, not one video, so there is no per-player switch: with a key
 * set, every video on the pull zone in Settings is private (is_private()).
 */
final class Signer implements \JsonSerializable {
	use Secret;

	public const KEY    = 'CUEFLAG_BUNNY_TOKEN_KEY';
	private const MEDIA = '~^bunny:([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)/([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$~D';

	/** The site (its blog ID) this was read for, or 0: a saved key is one site's own. */
	private static int $loaded = 0;
	private static ?self $configured = null;
	/** Where the signer came from: 'constants', 'saved', 'filter', or '' for none. */
	private static string $origin = '';
	/** Whether the constant is defined, or a key is saved, but can't be used. */
	private static bool $broken = false;
	/** Whether a cueflag_bunny_signer callback threw in this request. */
	private static bool $failed = false;

	// Not promoted: SensitiveParameter (which keeps the key out of stack traces) targets parameters only.
	public function __construct( #[\SensitiveParameter] string $key ) {
		if ( ! self::plausible( $key ) ) {
			throw new \InvalidArgumentException( 'Cueflag: a Bunny token authentication key is 16 to 256 printable characters.' );
		}
		$this->hide( $key );
	}

	/** The site's signer, or null when there is none. Once per request; never throws. */
	public static function from_config(): ?self {
		if ( get_current_blog_id() === self::$loaded ) {
			return self::$configured;
		}
		self::reset();
		self::$loaded = get_current_blog_id();

		$signer = null;
		if ( defined( self::KEY ) ) {
			$key = constant( self::KEY );
			if ( self::plausible( $key ) ) {
				$signer       = new self( $key );
				self::$origin = 'constants';
			} else {
				self::$broken = true;
				self::log( 'token_key', 'Cueflag: private Bunny videos can’t play: ' . self::KEY . ' is not a Bunny token authentication key.' );
			}
			unset( $key );
		} else {
			$parts = Keys::read( Keys::BUNNY_TOKEN, $locked );
			if ( $locked || ( $parts && ! self::plausible( $parts['secret'] ) ) ) {
				self::$broken = true; // the library is private: fail closed, as for an unusable constant
			} elseif ( $parts ) {
				$signer       = new self( $parts['secret'] );
				self::$origin = 'saved';
			}
			unset( $parts );
		}
		try {
			// A secrets manager may supply its own. Anything but a Signer is ignored.
			$filtered = apply_filters( 'cueflag_bunny_signer', $signer );
		} catch ( \Throwable $e ) {
			self::$failed = true;
			self::$origin = '';
			self::log( 'signer_filter', 'Cueflag: private Bunny videos can’t play: a cueflag_bunny_signer callback failed (' . strtok( get_class( $e ), "\0" ) . ').' );
			return null;
		}
		if ( $filtered instanceof self && $filtered !== $signer ) {
			$signer       = $filtered;
			self::$origin = 'filter';
		}
		self::$configured = $signer;
		return $signer;
	}

	/** 'constants', 'saved' or 'filter' for the configured signer; '' for none. */
	public static function origin(): string {
		self::from_config();
		return self::$origin;
	}

	/** Whether a cueflag_bunny_signer callback threw in this request. */
	public static function failed(): bool {
		self::from_config();
		return self::$failed;
	}

	/** Whether a key was meant to be there but can't be used: an unusable constant, a locked saved key, or a callback that threw. */
	public static function problem(): bool {
		$signer = self::from_config();
		return self::$failed || ( self::$broken && null === $signer );
	}

	/**
	 * Whether a media key names a video of the site's private library: one on the pull zone in
	 * Settings, once a key is set. A key that can't be used counts (fail closed): the player then
	 * says the video is unavailable, rather than printing an address Bunny refuses.
	 */
	public static function is_private( string $media_key ): bool {
		return 1 === preg_match( self::MEDIA, $media_key, $m )
			&& Settings::get()['bunny_zone'] === $m[1]
			&& ( null !== self::from_config() || self::problem() );
	}

	/**
	 * The token for a video's folder until $exp (a Unix time), as the path segment that goes before
	 * it. It opens everything in that folder and nothing else.
	 */
	public function token( string $media_key, int $exp ): string {
		if ( 1 !== preg_match( self::MEDIA, $media_key, $m ) || $exp <= 0 ) {
			throw new \InvalidArgumentException( 'Cueflag: a Bunny token needs a video and an expiry.' );
		}
		return self::segment( $this->secret(), '/' . $m[2] . '/', $exp );
	}

	/** The address of a file in a video's folder, carrying a token from token(). $file is ours, never input. */
	public static function url( string $media_key, string $token, string $file ): string {
		if ( 1 !== preg_match( self::MEDIA, $media_key, $m ) ) {
			return '';
		}
		return 'https://' . $m[1] . '.b-cdn.net/' . $token . '/' . $m[2] . '/' . $file;
	}

	/** Bunny's formula, for a directory token with no other parameter. */
	private static function segment( #[\SensitiveParameter] string $key, string $path, int $exp ): string {
		$mac = hash_hmac( 'sha256', $path . $exp . 'token_path=' . $path, $key, true );
		return 'bcdn_token=HS256-' . rtrim( strtr( base64_encode( $mac ), '+/', '-_' ), '=' ) . '&token_path=' . rawurlencode( $path ) . '&expires=' . $exp;
	}

	/** Test hook: forget this request's signer. */
	public static function reset(): void {
		self::$loaded     = 0;
		self::$configured = null;
		self::$origin     = '';
		self::$broken     = false;
		self::$failed     = false;
	}
}
