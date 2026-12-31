<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Sealed references to a resource, minted at render and the only thing the REST routes accept
 * (decision 32). XSalsa20-Poly1305 (libsodium secretbox) over the JSON claims
 * {v,p,m,t,c,u,x,r,g,k,s,l}: a reference can't be read or altered without the site's key.
 * Integrity and confidentiality are all a reference proves. Expiry, the viewer, the post's
 * version, the scope and the policy are Access's to check, on every request.
 *
 * Schemas: seal() writes schema 2 only. open() also accepts schema 1 (0.2.0–0.3.0: exactly
 * {v,p,m,t,c,u,x,r,g}, `v` = 1) and returns it with the schema 2 claims filled in (`k` = '',
 * `s` = 0, `l` = 0) but `v` kept at 1, so Access can tell one apart and refuse what schema 1 left
 * unbound. A schema 1 plaintext with any other claim, or a schema 2 one missing one, is refused.
 *
 * Wire format: URL-safe base64, unpadded and canonical (one spelling per reference), of a random
 * 24-byte nonce followed by the secretbox (16-byte tag, then the ciphertext).
 *
 * The key is HKDF-SHA256 over wp_salt( 'auth' ), with a context naming this purpose, the format
 * version, the site (multisite shares the salts across sites) and the `cueflag_ref_rotation`
 * option. CONTEXT stays `cueflag-ref-v1` across claim schemas: it names the key derivation and
 * the wire format, not the claims, and changing it would retire every reference. Bump that
 * option (an integer, not a secret) or rotate the auth salt to retire every reference at once.
 * A missing, non-numeric or below-1 counter counts as 1, so deleting the option
 * (uninstall does) or setting it to such a value resets it to 1 and revives references retired
 * at rotation 1. Of those, only a visitor's ungated public reference (`x` = 0) whose post is
 * unchanged (`r` still matches) is any use again: Access refuses the rest. Rotate the salt to
 * retire references for good.
 *
 * The sodium_* functions are the PHP extension's, or WordPress's bundled sodium_compat when the
 * extension is missing (wp-includes/compat.php loads it): the same format either way. Without
 * either, seal() throws and open() refuses everything. There is no weaker fallback.
 *
 * Errors never carry the key, the salt or a claim's value.
 */
final class Ref {
	public const VERSION    = 2;
	public const MAX_LENGTH = 2048; // characters of a reference: it goes in a URL path
	/** A scope an integration owns: "<name>:<positive id>", e.g. fc_lesson:12. Resource::SCOPE is this. */
	public const SCOPE      = '/^[a-z][a-z0-9_]{0,31}:[1-9][0-9]{0,17}$/D';
	private const CONTEXT   = 'cueflag-ref-v1';
	private const NONCE     = 24;   // SODIUM_CRYPTO_SECRETBOX_NONCEBYTES
	private const TAG       = 16;   // SODIUM_CRYPTO_SECRETBOX_MACBYTES
	private const KEY       = 32;   // SODIUM_CRYPTO_SECRETBOX_KEYBYTES
	private const MAX_PLAIN = ( self::MAX_LENGTH >> 2 ) * 3 - self::NONCE - self::TAG; // bytes of claims JSON (>> 2: a constant can't call intdiv)
	/** Every claim, in order, and its type. All are required. */
	private const SCHEMA = array(
		'v' => 'int',    // schema version
		'p' => 'int',    // post ID (0: outside any post)
		'm' => 'string', // media key
		't' => 'string', // transcript source descriptor
		'c' => 'string', // captions source descriptor
		'u' => 'int',    // user ID it was minted for (0: a visitor)
		'x' => 'int',    // expiry, Unix time (0: none)
		'r' => 'int',    // the post's post_modified_gmt, Unix time (0: no post)
		'g' => 'int',    // 1: rendered inside a gate
		'k' => 'string', // scope ('' = none), checked by the integration that owns it (SCOPE)
		's' => 'int',    // 1: signed playback
		'l' => 'int',    // 1: live
	);
	/** Schema 1 (0.2.0–0.3.0): the first nine claims, no more. Opened, never sealed. */
	private const V1 = array( 'v', 'p', 'm', 't', 'c', 'u', 'x', 'r', 'g' );
	/** What seal() fills in when they're left out, and what a schema 1 reference opens with. */
	private const DEFAULTS = array( 'k' => '', 's' => 0, 'l' => 0 );

	/**
	 * Always in the current schema. `v` may be left out (it's added) or passed as VERSION; any other
	 * `v` (schema 1 included) is refused. `k`, `s` and `l` may be left out: no scope, unsigned, on
	 * demand.
	 *
	 * @param array{v?: int, p: int, m: string, t: string, c: string, u: int, x: int, r: int, g: int, k?: string, s?: int, l?: int} $claims
	 * @throws \InvalidArgumentException claims that don't match the schema, or too long to fit MAX_LENGTH
	 * @throws \RuntimeException without libsodium or a salt
	 */
	public static function seal( array $claims ): string {
		if ( array_key_exists( 'v', $claims ) && self::VERSION !== $claims['v'] ) {
			throw new \InvalidArgumentException( 'Cueflag: references are sealed in the current schema only.' );
		}
		$claims += array( 'v' => self::VERSION ) + self::DEFAULTS;
		if ( ! self::valid( $claims ) ) {
			throw new \InvalidArgumentException( 'Cueflag: reference claims do not match the schema.' );
		}
		$ordered = array();
		foreach ( array_keys( self::SCHEMA ) as $k ) {
			$ordered[ $k ] = $claims[ $k ];
		}
		$json = json_encode( $ordered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( strlen( $json ) > self::MAX_PLAIN ) {
			throw new \InvalidArgumentException( 'Cueflag: reference claims are too long to seal.' );
		}
		return self::box( $json );
	}

	/**
	 * The claims, or null for anything that isn't a reference this site sealed with its current
	 * key, in schema 2 or schema 1. A schema 1 reference comes back with `k` = '', `s` = 0 and
	 * `l` = 0 added and `v` = 1 kept. Doesn't check expiry: Access does, with an injectable clock.
	 *
	 * @return array{v: int, p: int, m: string, t: string, c: string, u: int, x: int, r: int, g: int, k: string, s: int, l: int}|null
	 */
	public static function open( string $ref ): ?array {
		if ( strlen( $ref ) > self::MAX_LENGTH || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $ref ) ) {
			return null;
		}
		$raw = base64_decode( strtr( $ref, '-_', '+/' ), true );
		// Canonical only: base64_decode() ignores a final character's spare low bits, so a
		// reference would otherwise have several spellings.
		if ( false === $raw || strlen( $raw ) <= self::NONCE + self::TAG || ! hash_equals( self::encode( $raw ), $ref ) ) {
			return null;
		}
		$key = self::key();
		if ( null === $key || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		try {
			$json = sodium_crypto_secretbox_open( substr( $raw, self::NONCE ), substr( $raw, 0, self::NONCE ), $key ); // Poly1305, verified in constant time
		} catch ( \SodiumException ) {
			return null;
		}
		if ( ! is_string( $json ) ) {
			return null;
		}
		// The claims are one flat object: depth 2 refuses anything nested before it's built.
		$claims = json_decode( $json, true, 2 );
		if ( is_array( $claims ) && 1 === ( $claims['v'] ?? null ) ) {
			return self::valid_v1( $claims ) ? $claims + self::DEFAULTS : null;
		}
		return self::valid( $claims ) ? $claims : null;
	}

	/**
	 * Exactly the schema's claims, each of its type: ints non-negative, `g`, `s` and `l` 0 or 1,
	 * strings UTF-8, and `k` empty or a SCOPE.
	 */
	private static function valid( mixed $c ): bool {
		return self::typed( $c, self::SCHEMA )
			&& self::VERSION === $c['v'] && $c['g'] <= 1 && $c['s'] <= 1 && $c['l'] <= 1
			&& ( '' === $c['k'] || 1 === preg_match( self::SCOPE, $c['k'] ) );
	}

	/** Exactly schema 1's nine claims, of their types, with `v` = 1 and `g` 0 or 1. */
	private static function valid_v1( array $c ): bool {
		return self::typed( $c, array_intersect_key( self::SCHEMA, array_flip( self::V1 ) ) )
			&& 1 === $c['v'] && $c['g'] <= 1;
	}

	/**
	 * Exactly these claims, no more, each of its type: ints non-negative, strings UTF-8.
	 *
	 * @param array<string, 'int'|'string'> $schema
	 */
	private static function typed( mixed $c, array $schema ): bool {
		if ( ! is_array( $c ) || count( $c ) !== count( $schema ) ) {
			return false;
		}
		foreach ( $schema as $k => $type ) {
			if ( ! array_key_exists( $k, $c ) ) {
				return false;
			}
			$ok = 'int' === $type
				? is_int( $c[ $k ] ) && $c[ $k ] >= 0
				: is_string( $c[ $k ] ) && mb_check_encoding( $c[ $k ], 'UTF-8' );
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/** A fresh random nonce, then the secretbox of $plaintext, encoded. */
	private static function box( string $plaintext ): string {
		$key = self::key();
		if ( null === $key || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			throw new \RuntimeException( 'Cueflag: references need libsodium and an auth salt.' );
		}
		$nonce = random_bytes( self::NONCE );
		return self::encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, $key ) );
	}

	private static function encode( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/** Never the salt itself: HKDF with a context only this purpose uses. */
	private static function key(): ?string {
		$salt = (string) wp_salt( 'auth' );
		if ( '' === $salt ) {
			return null;
		}
		$rotation = get_option( 'cueflag_ref_rotation', 1 );
		$rotation = is_numeric( $rotation ) ? max( 1, (int) $rotation ) : 1;
		$info     = self::CONTEXT . '|site:' . (int) get_current_blog_id() . '|rotation:' . $rotation;
		return hash_hkdf( 'sha256', $salt, self::KEY, $info );
	}
}
