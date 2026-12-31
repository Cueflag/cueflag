<?php
namespace Cueflag\Bunny;

use Cueflag\Keys;
use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The Bunny Stream library's API key, for the library list, a video's title, length and captions,
 * and uploads. Playing never needs it. The key comes from wp-config.php
 * (CUEFLAG_BUNNY_API_KEY), from Settings when it isn't there (Keys, encrypted), or a cueflag_bunny_credentials filter; the library ID and pull zone aren't
 * secret, and are plain settings. Never stored but by Keys, nor echoed, logged, serialized or sent to the browser.
 */
final class Credentials implements \JsonSerializable {
	use Secret;

	public const KEY     = 'CUEFLAG_BUNNY_API_KEY';
	public const LIBRARY = '/^[1-9][0-9]{0,11}$/D';

	/** The site (its blog ID) this was read for, or 0: a saved key is one site's own. */
	private static int $loaded = 0;
	private static ?self $configured = null;
	/** Why there are none: '' (nothing set up), 'key', Keys::LOCKED, 'library', 'zone' or 'filter'. */
	private static string $problem = '';
	private static bool $filtered = false;

	public readonly string $library;

	// Not promoted: SensitiveParameter (which keeps the key out of stack traces) targets parameters only.
	public function __construct( string $library, #[\SensitiveParameter] string $key ) {
		if ( 1 !== preg_match( self::LIBRARY, $library ) || ! self::plausible( $key ) ) {
			throw new \InvalidArgumentException( 'Cueflag: Bunny credentials are a library ID and its API key.' );
		}
		$this->library = $library;
		$this->hide( $key );
	}

	/** The site's credentials, or null without all three parts (key, library, pull zone). Once per request; never throws. */
	public static function from_config(): ?self {
		if ( get_current_blog_id() === self::$loaded ) {
			return self::$configured;
		}
		self::reset();
		self::$loaded = get_current_blog_id();
		$settings     = Settings::get();
		$credentials  = null;
		if ( defined( self::KEY ) ) {
			$key = constant( self::KEY );
			if ( ! self::plausible( $key ) ) {
				self::$problem = 'key';
				self::log( 'api_key', 'Cueflag: the Bunny library is off: ' . self::KEY . ' is not a Bunny API key.' );
			} elseif ( '' === $settings['bunny_library'] ) {
				self::$problem = 'library';
			} else {
				$credentials = new self( $settings['bunny_library'], $key );
			}
			unset( $key );
		} else {
			$parts = Keys::read( Keys::BUNNY_API, $locked );
			if ( $locked || ( $parts && ! self::plausible( $parts['secret'] ) ) ) {
				self::$problem = Keys::LOCKED;
			} elseif ( $parts && '' === $settings['bunny_library'] ) {
				self::$problem = 'library';
			} elseif ( $parts ) {
				$credentials = new self( $settings['bunny_library'], $parts['secret'] );
			}
			unset( $parts );
		}
		try {
			// A secrets manager may supply its own. Anything but a Credentials is ignored.
			$filtered = apply_filters( 'cueflag_bunny_credentials', $credentials );
		} catch ( \Throwable $e ) {
			self::$problem = 'filter';
			self::log( 'credentials_filter', 'Cueflag: the Bunny library is off: a cueflag_bunny_credentials callback failed (' . strtok( get_class( $e ), "\0" ) . ').' );
			return null;
		}
		if ( $filtered instanceof self ) {
			self::$filtered = $filtered !== $credentials;
			$credentials   = $filtered;
			self::$problem = '';
		}
		if ( $credentials && '' === $settings['bunny_zone'] ) {
			self::$problem = 'zone'; // a video's address needs it
			$credentials   = null;
		}
		self::$configured = $credentials;
		return $credentials;
	}

	/** Whether a cueflag_bunny_credentials callback supplies the key, rather than wp-config.php or Settings. */
	public static function from_filter(): bool {
		self::from_config();
		return self::$filtered;
	}

	/** Why from_config() is null: 'key', Keys::LOCKED, 'library', 'zone', 'filter', or '' when nothing is set up. */
	public static function problem(): string {
		self::from_config();
		return self::$problem;
	}

	/** The cache namespace: what one library's answers say is never served for another. */
	public function environment(): string {
		return substr( hash( 'sha256', 'cueflag-bunny|' . $this->library ), 0, 12 );
	}

	/** The namespace of what Bunny said about this very key, so a new key isn't judged by the old one. */
	public function key_id(): string {
		return substr( hash_hmac( 'sha256', 'cueflag-bunny-key', $this->secret() ), 0, 12 );
	}

	/**
	 * The AccessKey header's value. For Client's request helper only.
	 *
	 * @internal
	 */
	public function access_key(): string {
		return $this->secret();
	}

	/**
	 * Permission to upload one file into one video, until $expires: Bunny's TUS signature. It holds
	 * nothing of the key that can be read back.
	 */
	public function upload_signature( string $video, int $expires ): string {
		return hash( 'sha256', $this->library . $this->secret() . $expires . $video );
	}

	/** Test hook: forget this request's credentials. */
	public static function reset(): void {
		self::$filtered = false;
		self::$loaded     = 0;
		self::$configured = null;
		self::$problem    = '';
	}
}
