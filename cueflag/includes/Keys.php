<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Keys saved from Settings → Cueflag (owner, 2026-12-24, D3), for someone who can't or won't edit
 * wp-config.php. A key in wp-config.php always wins, and is the safer place: this is second best.
 *
 * Each service's parts are encrypted together (XChaCha20-Poly1305) in one option that isn't
 * autoloaded, under a key made from AUTH_KEY and AUTH_SALT as wp-config.php defines them. So a copy
 * of the database alone tells nothing. It doesn't protect against someone who can also read the
 * site's files, or run code on it. Without security keys of its own in wp-config.php WordPress keeps
 * them in the database, beside what they would protect: then nothing can be saved here.
 *
 * The service and the site are bound into each box, so one can't be moved to another's place. A box
 * that can't be opened (the security keys changed, or the database came from another site) is
 * "locked": Settings asks for the key again, and what depends on it says so rather than going on
 * without. Nothing here is ever printed, logged or sent to a browser but hint().
 */
final class Keys {
	public const OPTION = 'cueflag_keys';

	public const MUX_TOKEN   = 'mux_token';
	public const MUX_SIGNING = 'mux_signing';
	public const BUNNY_API   = 'bunny_api';
	public const BUNNY_TOKEN = 'bunny_token';

	/** What problem() says in the classes that read a key from here, when it is locked. */
	public const LOCKED = 'saved';

	/** Each service's parts, in order. An ID isn't secret; the last part always is. */
	public const PARTS = array(
		self::MUX_TOKEN   => array( 'id', 'secret' ),
		self::MUX_SIGNING => array( 'id', 'secret' ),
		self::BUNNY_API   => array( 'secret' ),
		self::BUNNY_TOKEN => array( 'secret' ),
	);

	private const VERSION  = 'v1:';
	/** What wp-config-sample.php has in place of a security key. */
	private const SAMPLE   = 'put your unique phrase here';
	private const MIN_SALT = 32;

	/** Why a key can't be saved here: 'salts' (wp-config.php has no security keys of its own), 'sodium' (no encryption), or '' when it can. */
	public static function unavailable(): string {
		if ( null === self::box_key() ) {
			return 'salts';
		}
		return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ? '' : 'sodium';
	}

	/** Whether something is saved for the service, whether or not it can be opened. */
	public static function saved( string $service ): bool {
		return null !== self::entry( $service );
	}

	/**
	 * The service's parts, or null: nothing saved, or locked ($locked then says true).
	 *
	 * @return array<string, string>|null
	 */
	public static function read( string $service, ?bool &$locked = null ): ?array {
		$locked = false;
		$box    = self::entry( $service );
		if ( null === $box ) {
			return null;
		}
		$parts = is_string( $box ) ? self::open( $service, $box ) : null; // damaged is locked, never "nothing saved"
		if ( null === $parts ) {
			$locked = true;
			self::log();
		}
		return $parts;
	}

	/**
	 * Saves the service's parts, in place of any before. The caller has checked who asks, and that the
	 * parts are what the service takes. False when nothing was saved.
	 *
	 * @param array<string, string> $parts
	 */
	public static function save( string $service, #[\SensitiveParameter] array $parts ): bool {
		if ( ! isset( self::PARTS[ $service ] ) || array_keys( $parts ) !== self::PARTS[ $service ] || '' !== self::unavailable() ) {
			return false;
		}
		try {
			$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
			$box   = self::VERSION . base64_encode( $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
				json_encode( $parts, JSON_THROW_ON_ERROR ),
				self::context( $service ),
				$nonce,
				(string) self::box_key()
			) );
		} catch ( \Throwable $e ) {
			unset( $e ); // its trace holds the parts
			return false;
		}
		$all             = self::all();
		$all[ $service ] = $box;
		update_option( self::OPTION, $all, false );
		return self::entry( $service ) === $box;
	}

	public static function remove( string $service ): void {
		$all = self::all();
		unset( $all[ $service ] );
		if ( $all ) {
			update_option( self::OPTION, $all, false );
		} else {
			delete_option( self::OPTION );
		}
	}

	/** The last four characters of what is saved, of its ID where it has one; '' when there is nothing to show. */
	public static function hint( string $service ): string {
		$parts = self::read( $service );
		return $parts ? substr( $parts['id'] ?? $parts['secret'], -4 ) : '';
	}

	/** @return array<string, mixed> */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? array_intersect_key( $all, self::PARTS ) : array();
	}

	/** What is stored for the service, whatever it is; null for nothing. An option that isn't a list any more is damage to every service's. */
	private static function entry( string $service ): mixed {
		$all = get_option( self::OPTION, null );
		if ( null !== $all && false !== $all && ! is_array( $all ) ) {
			return $all;
		}
		return $all[ $service ] ?? null;
	}

	/** @return array<string, string>|null */
	private static function open( string $service, string $box ): ?array {
		$key = self::box_key();
		if ( null === $key || ! str_starts_with( $box, self::VERSION ) || ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' ) ) {
			return null;
		}
		$raw = base64_decode( substr( $box, strlen( self::VERSION ) ), true );
		$cut = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( false === $raw || strlen( $raw ) <= $cut + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) {
			return null;
		}
		try {
			$json = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $cut ), self::context( $service ), substr( $raw, 0, $cut ), $key );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
		$parts = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $parts ) && array_keys( $parts ) === self::PARTS[ $service ] && $parts === array_filter( $parts, 'is_string' ) ? $parts : null;
	}

	/** What a box is for: another service's, or another site of the network's, doesn't open here. */
	private static function context( string $service ): string {
		return 'cueflag|' . self::VERSION . $service . '|' . get_current_blog_id();
	}

	/** The encryption key, or null when wp-config.php has no security keys of its own. Not wp_salt(): it falls back to the database's. */
	private static function box_key(): ?string {
		$salts = array();
		foreach ( array( 'AUTH_KEY', 'AUTH_SALT' ) as $name ) {
			$value = defined( $name ) ? constant( $name ) : null;
			if ( ! is_string( $value ) || strlen( $value ) < self::MIN_SALT || self::SAMPLE === $value ) {
				return null;
			}
			$salts[] = $value;
		}
		return $salts[0] === $salts[1] ? null : hash_hkdf( 'sha256', $salts[0], 32, 'cueflag-keys-v1', $salts[1] );
	}

	/** One line an hour: a page view reads the keys. The flag is a cueflag_mux_ transient, which uninstall removes with the rest. */
	private static function log(): void {
		if ( false === get_transient( 'cueflag_mux_logged_saved_keys' ) ) {
			set_transient( 'cueflag_mux_logged_saved_keys', 1, HOUR_IN_SECONDS );
			error_log( 'Cueflag: a key saved in Settings can’t be read any more, because this site’s security keys (AUTH_KEY and AUTH_SALT in wp-config.php) changed. Save it again under Settings → Cueflag.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
