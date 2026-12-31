<?php
namespace Cueflag\Mux;

use Cueflag\Keys;

defined( 'ABSPATH' ) || exit;

/**
 * The Mux API access token (design §13 R7, plan Q1 and Q3): an ID and a secret from wp-config.php
 * (CUEFLAG_MUX_TOKEN_ID and CUEFLAG_MUX_TOKEN_SECRET), from Settings when wp-config.php has neither
 * (Keys, encrypted), or from a cueflag_mux_credentials filter. A "Mux Video: Read" token is enough to play, look up and browse videos; adding or
 * deleting captions from the block editor, and uploading a video from it, need "Read and Write"
 * (Client::write_access() finds out which this token has).
 *
 * The secret is never stored but by Keys, nor autoloaded, echoed, logged, serialized or sent to the browser. It
 * isn't even a property: it lives in a private static WeakMap keyed by the object, so
 * var_export(), (array) casts and get_object_vars() can't reach it, and print_r(), var_dump() and
 * json_encode() show the redacted shape. Only Client calls authorization().
 */
final class Credentials implements \JsonSerializable {
	public const TOKEN_ID     = 'CUEFLAG_MUX_TOKEN_ID';
	public const TOKEN_SECRET = 'CUEFLAG_MUX_TOKEN_SECRET';
	private const ID          = '/^[A-Za-z0-9-]{8,64}$/D';
	private const SECRET      = '/^[\x21-\x7E]{16,256}$/D'; // printable ASCII, no spaces

	/** The site (its blog ID) this was read for, or 0: a saved key is one site's own. */
	private static int $loaded = 0;
	private static ?self $configured = null;
	/** Where the configured credentials came from: 'constants', 'saved', 'filter', or '' for none. */
	private static string $origin = '';
	/** The constant that stopped the constants from giving credentials, Keys::LOCKED, or ''. */
	private static string $problem = '';
	/** Whether a cueflag_mux_credentials callback threw in this request. */
	private static bool $failed = false;
	/** @var \WeakMap<self, string>|null each object's secret */
	private static ?\WeakMap $secrets = null;

	private readonly string $id;

	// Not promoted: SensitiveParameter (which keeps the secret out of stack traces) targets parameters only.
	public function __construct( string $id, #[\SensitiveParameter] string $secret ) {
		if ( 1 !== preg_match( self::ID, $id ) ) {
			throw new \InvalidArgumentException( 'Cueflag: a Mux access token ID is 8 to 64 letters, digits and dashes.' );
		}
		if ( 1 !== preg_match( self::SECRET, $secret ) ) {
			throw new \InvalidArgumentException( 'Cueflag: a Mux access token secret is 16 to 256 printable characters.' );
		}
		$this->id        = $id;
		self::$secrets ??= new \WeakMap();
		self::$secrets[ $this ] = $secret;
	}

	/** What is wrong with a token someone typed: 'id', 'secret', or '' for nothing. */
	public static function check( string $id, #[\SensitiveParameter] string $secret ): string {
		return 1 !== preg_match( self::ID, $id ) ? 'id' : ( 1 !== preg_match( self::SECRET, $secret ) ? 'secret' : '' );
	}

	/** The site's credentials, or null when the Mux API isn't set up. Once per request. */
	public static function from_config(): ?self {
		if ( get_current_blog_id() === self::$loaded ) {
			return self::$configured;
		}
		self::$loaded  = get_current_blog_id();
		self::$origin  = '';
		self::$problem = '';
		self::$failed  = false;

		$credentials = self::from_constants();
		if ( $credentials ) {
			self::$origin = 'constants';
		} elseif ( '' === self::$problem ) { // neither constant is defined: one that is there, even unusable, wins
			$credentials  = self::from_saved();
			self::$origin = $credentials ? 'saved' : '';
		}
		try {
			// A secrets manager may supply its own. Anything but a Credentials is ignored.
			$filtered = apply_filters( 'cueflag_mux_credentials', $credentials );
		} catch ( \Throwable $e ) {
			// Render reaches this through Client::cached(): a broken callback mustn't take a page
			// down. The class only, never its message (which could hold anything).
			self::$failed     = true;
			self::$origin     = '';
			self::$configured = null;
			self::log( 'filter', 'Cueflag: the Mux API is off: a cueflag_mux_credentials callback failed (' . strtok( get_class( $e ), "\0" ) . ').' );
			return null;
		}
		if ( $filtered instanceof self && $filtered !== $credentials ) {
			$credentials  = $filtered;
			self::$origin = 'filter';
		}
		self::$configured = $credentials;
		return $credentials;
	}

	/** 'constants', 'saved' or 'filter' for the configured credentials; '' for none. Calls from_config(). */
	public static function origin(): string {
		self::from_config();
		return self::$origin;
	}

	/**
	 * The constant (TOKEN_ID or TOKEN_SECRET) that is defined but can't be used, or that is missing
	 * while the other is defined; Keys::LOCKED when the one saved in Settings can't be opened; '' when both are usable or neither is defined. Calls from_config().
	 */
	public static function problem(): string {
		self::from_config();
		return self::$problem;
	}

	/** Whether a cueflag_mux_credentials callback threw in this request. Calls from_config(). */
	public static function failed(): bool {
		self::from_config();
		return self::$failed;
	}

	/** The token ID's last four characters, for Settings. */
	public function hint(): string {
		return substr( $this->id, -4 );
	}

	/**
	 * The cache namespace (R2): a token belongs to one Mux environment, so what one token learns
	 * is never served under another. The first 12 hex of a namespaced SHA-256 of the ID: the
	 * secret plays no part (rotating it keeps the cache), and the ID can't be read back from it.
	 */
	public function environment(): string {
		return substr( hash( 'sha256', 'cueflag-mux|' . $this->id ), 0, 12 );
	}

	/**
	 * The HTTP Basic Authorization header's value. For Client's request helper only, which sends
	 * it to https://api.mux.com and nowhere else (a test checks no other file calls this).
	 *
	 * @internal
	 */
	public function authorization(): string {
		return 'Basic ' . base64_encode( $this->id . ':' . ( self::$secrets[ $this ] ?? '' ) );
	}

	/** print_r() and var_dump() show the redacted shape. */
	public function __debugInfo(): array {
		return array( 'hint' => '…' . $this->hint(), 'secret' => '(redacted)' );
	}

	/** json_encode() shows nothing. */
	public function jsonSerialize(): array {
		return array();
	}

	public function __serialize(): array {
		throw new \LogicException( 'Cueflag: Mux API credentials are not serializable.' );
	}

	public function __unserialize( array $data ): void {
		throw new \LogicException( 'Cueflag: Mux API credentials are not serializable.' );
	}

	/** A copy would have no secret (the WeakMap is keyed by the object): make one with new. */
	private function __clone() {}

	/** Test hook: forget this request's credentials. */
	public static function reset(): void {
		self::$loaded     = 0;
		self::$configured = null;
		self::$origin     = '';
		self::$problem    = '';
		self::$failed     = false;
	}

	/**
	 * The credentials the two constants describe, or null. Neither defined: null, silently.
	 * Anything else that fails: null, and one log line naming the constant, never its value.
	 */
	private static function from_constants(): ?self {
		$has_id     = defined( self::TOKEN_ID );
		$has_secret = defined( self::TOKEN_SECRET );
		if ( ! $has_id && ! $has_secret ) {
			return null;
		}
		$id = $has_id ? constant( self::TOKEN_ID ) : null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::ID, $id ) ) {
			return self::refuse( self::TOKEN_ID, 'is missing, or is not a Mux access token ID' );
		}
		$secret = $has_secret ? constant( self::TOKEN_SECRET ) : null;
		if ( ! is_string( $secret ) || 1 !== preg_match( self::SECRET, $secret ) ) {
			unset( $secret );
			return self::refuse( self::TOKEN_SECRET, 'is missing, or is not a Mux access token secret' );
		}
		$credentials = new self( $id, $secret );
		unset( $secret );
		return $credentials;
	}

	/** Settings' own, or null: none saved, or locked (Keys logs it). */
	private static function from_saved(): ?self {
		$parts = Keys::read( Keys::MUX_TOKEN, $locked );
		try {
			$credentials = $parts ? new self( $parts['id'], $parts['secret'] ) : null;
		} catch ( \InvalidArgumentException $e ) { // saved by a version with other rules
			unset( $e );
			$credentials = null;
			$locked      = true;
		}
		unset( $parts );
		self::$problem = $locked ? Keys::LOCKED : '';
		return $credentials;
	}

	private static function refuse( string $constant, string $why ): null {
		self::$problem = $constant;
		self::log( strtolower( $constant ), 'Cueflag: the Mux API is off: ' . $constant . ' ' . $why . '.' );
		return null;
	}

	/**
	 * One log line per problem per hour: render reads the credentials on every page view, so a
	 * broken constant would otherwise log on each. The flag is a cueflag_mux_ transient, which
	 * uninstall removes with the rest.
	 */
	private static function log( string $problem, string $line ): void {
		$flag = 'cueflag_mux_logged_' . $problem;
		if ( false !== get_transient( $flag ) ) {
			return;
		}
		set_transient( $flag, 1, HOUR_IN_SECONDS );
		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
