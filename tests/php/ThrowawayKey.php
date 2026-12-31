<?php
namespace Cueflag\Tests;

/**
 * Throwaway RSA keys, made in memory for one test process and never written anywhere, printed
 * or committed. No real Mux signing key is ever used in tests.
 *
 * Assertions about these keys use str_contains() with assertFalse()/assertTrue(), so a failure
 * never prints a key.
 */
trait ThrowawayKey {
	/** @var array<string, array{0: string, 1: string}> per process, in memory only */
	private static array $throwaways = array();

	/**
	 * A private PEM and its public PEM.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function throwaway( int $bits = 2048, int $type = OPENSSL_KEYTYPE_RSA, string $name = 'default' ): array {
		$slot = $name . ':' . $type . ':' . $bits;
		if ( isset( self::$throwaways[ $slot ] ) ) {
			return self::$throwaways[ $slot ];
		}
		$options = OPENSSL_KEYTYPE_EC === $type
			? array( 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1' )
			: array( 'private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA );
		$key = openssl_pkey_new( $options );
		if ( false === $key ) {
			while ( openssl_error_string() ) {
				// drain
			}
			self::markTestSkipped( 'openssl_pkey_new() failed here (no usable openssl.cnf?), so no throwaway key can be made.' );
		}
		openssl_pkey_export( $key, $pem ); // in memory only: never written to disk, never committed
		$public = openssl_pkey_get_details( $key )['key'];
		return self::$throwaways[ $slot ] = array( $pem, $public );
	}

	/** Mux's form of a key: the base64 of its PEM. */
	private static function muxed( string $pem ): string {
		return base64_encode( $pem );
	}
}
