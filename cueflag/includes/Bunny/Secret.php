<?php
namespace Cueflag\Bunny;

defined( 'ABSPATH' ) || exit;

/**
 * One secret per object, out of reach of everything that prints objects: it lives in a private
 * static WeakMap keyed by the object, never in a property, so var_export(), (array) casts and
 * get_object_vars() can't show it, and print_r(), var_dump() and json_encode() show nothing. As
 * Mux\Credentials does for Mux's.
 */
trait Secret {
	/** @var \WeakMap<self, string>|null each object's secret */
	private static ?\WeakMap $secrets = null;

	private function hide( #[\SensitiveParameter] string $secret ): void {
		self::$secrets ??= new \WeakMap();
		self::$secrets[ $this ] = $secret;
	}

	private function secret(): string {
		return self::$secrets[ $this ] ?? '';
	}

	/** Printable ASCII without spaces, 16 to 256 characters: Bunny's keys are UUIDs, or longer. */
	private static function plausible( #[\SensitiveParameter] mixed $secret ): bool {
		return is_string( $secret ) && 1 === preg_match( '/^[\x21-\x7E]{16,256}$/D', $secret );
	}

	/** What is wrong with a key someone typed: 'secret', or '' for nothing. */
	public static function check( #[\SensitiveParameter] string $secret ): string {
		return self::plausible( $secret ) ? '' : 'secret';
	}

	public function __debugInfo(): array {
		return array( 'secret' => '(redacted)' );
	}

	public function jsonSerialize(): array {
		return array();
	}

	public function __serialize(): array {
		throw new \LogicException( 'Cueflag: Bunny keys are not serializable.' );
	}

	public function __unserialize( array $data ): void {
		throw new \LogicException( 'Cueflag: Bunny keys are not serializable.' );
	}

	/** A copy would have no secret (the WeakMap is keyed by the object). */
	private function __clone() {}

	/**
	 * One log line per problem per hour: render reads the keys on every page view. The flag is a
	 * cueflag_bunny_ transient, which uninstall removes with the rest.
	 */
	private static function log( string $problem, string $line ): void {
		$flag = 'cueflag_bunny_logged_' . $problem;
		if ( false !== get_transient( $flag ) ) {
			return;
		}
		set_transient( $flag, 1, HOUR_IN_SECONDS );
		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
