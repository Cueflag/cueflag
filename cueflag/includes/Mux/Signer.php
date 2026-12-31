<?php
namespace Cueflag\Mux;

use Cueflag\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * Mux signed-playback tokens: RS256 JWTs with `kid` in the header and sub/aud/exp claims (design
 * §13 R1, R7). The key comes from wp-config.php (CUEFLAG_MUX_SIGNING_KEY_ID and
 * CUEFLAG_MUX_SIGNING_KEY, the base64 private key Mux shows once), from Settings when wp-config.php
 * has neither (Keys, encrypted), or from a cueflag_signer filter. It is never stored but by Keys, nor autoloaded, echoed, logged, serialized, or sent to the browser:
 * the object holds only an opaque OpenSSL key, never its text.
 */
final class Signer implements \JsonSerializable {
	public const AUDIENCES = array( 'v', 't', 's' ); // video (and its captions), thumbnail, storyboard
	public const KEY_ID    = 'CUEFLAG_MUX_SIGNING_KEY_ID';
	public const KEY       = 'CUEFLAG_MUX_SIGNING_KEY';
	private const KID      = '/^[A-Za-z0-9]{1,64}$/D';
	private const ID       = '/^[A-Za-z0-9]{1,128}$/D';
	private const MIN_BITS = 2048;
	private const MAX_RAW  = 16384; // a 4096-bit key's base64 PEM is about 4.4 KB

	/** The site (its blog ID) this was read for, or 0: a saved key is one site's own. */
	private static int $loaded = 0;
	private static ?self $configured = null;
	/** Where the configured signer came from: 'constants', 'saved', 'filter', or '' for none. */
	private static string $origin = '';
	/** The constant that stopped the constants from giving a signer, Keys::LOCKED, or ''. */
	private static string $problem = '';
	private static bool $failed = false;

	private readonly string $kid;
	private readonly \OpenSSLAsymmetricKey $key;

	// Not promoted: SensitiveParameter (which keeps the key out of stack traces) targets parameters only.
	public function __construct( string $kid, #[\SensitiveParameter] \OpenSSLAsymmetricKey $key ) {
		if ( 1 !== preg_match( self::KID, $kid ) ) {
			throw new \InvalidArgumentException( 'Cueflag: a signing key ID is letters and digits.' );
		}
		if ( ! self::usable( $key ) ) {
			throw new \InvalidArgumentException( 'Cueflag: a signing key is a private RSA key of 2048 bits or more.' );
		}
		$this->kid = $kid;
		$this->key = $key;
	}

	/** What is wrong with a key someone typed: 'id', 'secret', or '' for nothing. */
	public static function check( string $kid, #[\SensitiveParameter] string $raw ): string {
		return 1 !== preg_match( self::KID, $kid ) ? 'id' : ( self::parse_key( $raw ) ? '' : 'secret' );
	}

	/** The site's signer, or null when signed playback isn't set up. Once per request. */
	public static function from_config(): ?self {
		if ( get_current_blog_id() === self::$loaded ) {
			return self::$configured;
		}
		self::$configured = null; // another site's, until the filter below has run: it may throw
		self::$loaded  = get_current_blog_id();
		self::$origin  = '';
		self::$problem = '';

		$signer = self::from_constants();
		if ( $signer ) {
			self::$origin = 'constants';
		} elseif ( '' === self::$problem ) { // neither constant is defined: one that is there, even unusable, wins
			$signer       = self::from_saved();
			self::$origin = $signer ? 'saved' : '';
		}
		// A secrets manager (or the e2e signer) may supply its own. Anything but a Signer is ignored.
		self::$failed = true; // until it returns
		$filtered     = apply_filters( 'cueflag_signer', $signer );
		self::$failed = false;
		if ( $filtered instanceof self && $filtered !== $signer ) {
			$signer       = $filtered;
			self::$origin = 'filter';
		}
		self::$configured = $signer;
		return $signer;
	}

	/** Whether a cueflag_signer callback threw in this request. Never throws. */
	public static function failed(): bool {
		try {
			self::from_config();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return self::$failed;
	}

	/** 'constants', 'saved' or 'filter' for the configured signer; '' for none. Calls from_config(). */
	public static function origin(): string {
		self::from_config();
		return self::$origin;
	}

	/**
	 * The constant (KEY_ID or KEY) that is defined but can't be used, or that is missing while the
	 * other is defined; Keys::LOCKED when the one saved in Settings can't be opened; '' when both are usable or neither is defined. Calls from_config().
	 */
	public static function problem(): string {
		self::from_config();
		return self::$problem;
	}

	/**
	 * A private RSA key of 2048 bits or more, from Mux's base64 form or a PEM; null otherwise.
	 * Never warns, logs or throws, and leaves no OpenSSL error behind.
	 */
	public static function parse_key( #[\SensitiveParameter] string $raw ): ?\OpenSSLAsymmetricKey {
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > self::MAX_RAW ) {
			return null;
		}
		if ( ! str_starts_with( $raw, '-----BEGIN' ) ) {
			$decoded = base64_decode( (string) preg_replace( '/\s+/', '', $raw ), true );
			$raw     = false === $decoded ? '' : trim( $decoded );
		}
		// Only PEM text: never a file:// path or anything else OpenSSL would go looking for.
		if ( ! str_starts_with( $raw, '-----BEGIN' ) ) {
			return null;
		}
		set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- OpenSSL's warnings can quote the key
		try {
			$key = openssl_pkey_get_private( $raw );
		} finally {
			restore_error_handler();
			self::drain();
		}
		return $key instanceof \OpenSSLAsymmetricKey && self::usable( $key ) ? $key : null;
	}

	public function kid(): string {
		return $this->kid;
	}

	/** A signed token for one playback ID and one audience (v, t or s), good until $exp (a Unix time). */
	public function token( string $playback_id, string $aud, int $exp ): string {
		if ( 1 !== preg_match( self::ID, $playback_id ) || ! in_array( $aud, self::AUDIENCES, true ) || $exp <= 0 ) {
			throw new \InvalidArgumentException( 'Cueflag: a token needs a playback ID, an audience (v, t or s) and an expiry.' );
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
		$head  = self::b64( json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->kid ), $flags ) );
		$body  = self::b64( json_encode( array( 'sub' => $playback_id, 'aud' => $aud, 'exp' => $exp ), $flags ) );
		$sig   = '';
		set_error_handler( static fn(): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- OpenSSL's warnings can quote the key
		try {
			$ok = openssl_sign( $head . '.' . $body, $sig, $this->key, OPENSSL_ALGO_SHA256 );
		} finally {
			restore_error_handler();
			self::drain(); // never surface OpenSSL's text
		}
		if ( ! $ok || '' === $sig ) {
			throw new \RuntimeException( 'Cueflag: a playback token could not be signed.' );
		}
		return $head . '.' . $body . '.' . self::b64( $sig );
	}

	/** print_r() and var_dump() show the key ID only. */
	public function __debugInfo(): array {
		return array( 'kid' => $this->kid );
	}

	/** json_encode() shows the key ID only. */
	public function jsonSerialize(): array {
		return array( 'kid' => $this->kid );
	}

	public function __serialize(): array {
		throw new \LogicException( 'Cueflag: a signer is not serializable.' );
	}

	public function __unserialize( array $data ): void {
		throw new \LogicException( 'Cueflag: a signer is not serializable.' );
	}

	/** Test hook: forget this request's signer. */
	public static function reset(): void {
		self::$failed = false;
		self::$loaded     = 0;
		self::$configured = null;
		self::$origin     = '';
		self::$problem    = '';
	}

	/**
	 * The signer the two constants describe, or null. Neither defined: null, silently. Anything
	 * else that fails: null, and one log line naming the constant, never its value.
	 */
	private static function from_constants(): ?self {
		$has_kid = defined( self::KEY_ID );
		$has_key = defined( self::KEY );
		if ( ! $has_kid && ! $has_key ) {
			return null;
		}
		$kid = $has_kid ? constant( self::KEY_ID ) : null;
		if ( ! is_string( $kid ) || 1 !== preg_match( self::KID, $kid ) ) {
			return self::refuse( self::KEY_ID, 'is missing, or is not a Mux signing key ID (letters and digits)' );
		}
		$raw = $has_key ? constant( self::KEY ) : null;
		$key = is_string( $raw ) ? self::parse_key( $raw ) : null;
		unset( $raw );
		if ( ! $key ) {
			return self::refuse( self::KEY, 'is missing, or is not a private RSA key of 2048 bits or more (the base64 key Mux gives, or a PEM)' );
		}
		return new self( $kid, $key );
	}

	/** Settings' own, or null: none saved, or locked (Keys logs it). */
	private static function from_saved(): ?self {
		$parts = Keys::read( Keys::MUX_SIGNING, $locked );
		$key   = $parts ? self::parse_key( $parts['secret'] ) : null;
		$kid   = $parts['id'] ?? '';
		$bad   = $parts && ( ! $key || 1 !== preg_match( self::KID, $kid ) ); // saved by a version with other rules
		unset( $parts );
		self::$problem = $locked || $bad ? Keys::LOCKED : '';
		return $key && ! $bad ? new self( $kid, $key ) : null;
	}

	private static function refuse( string $constant, string $why ): null {
		self::$problem = $constant;
		error_log( 'Cueflag: signed playback is off: ' . $constant . ' ' . $why . '.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return null;
	}

	/** RSA, private (it has d), and at least MIN_BITS. */
	private static function usable( \OpenSSLAsymmetricKey $key ): bool {
		$details = openssl_pkey_get_details( $key );
		self::drain();
		return is_array( $details )
			&& OPENSSL_KEYTYPE_RSA === ( $details['type'] ?? null )
			&& (int) ( $details['bits'] ?? 0 ) >= self::MIN_BITS
			&& ! empty( $details['rsa']['d'] );
	}

	private static function drain(): void {
		while ( false !== openssl_error_string() ) {
			// Discard: OpenSSL's queue can hold text about the key.
		}
	}

	private static function b64( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
