<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Assets {
	public static function register(): void {
		$version = self::version();
		wp_register_script_module( 'cueflag', CUEFLAG_URL . 'assets/build/cueflag.js', array(), $version );
		wp_register_style( 'cueflag', CUEFLAG_URL . 'assets/build/cueflag.css', array(), $version );
	}

	private static ?string $version = null;
	private static ?bool $built = null;
	private static ?bool $fc_built = null;
	private static ?string $build_dir = null;

	/** Test hook: forget what was worked out, and optionally read another build folder. */
	public static function reset( ?string $build_dir = null ): void {
		self::$version   = null;
		self::$built     = null;
		self::$fc_built  = null;
		self::$build_dir = $build_dir;
	}

	private static function build_dir(): string {
		return self::$build_dir ?? CUEFLAG_DIR . 'assets/build/';
	}

	/** The asset version: the plugin version and a hash of this install's build, worked out once. */
	public static function version(): string {
		return self::$version ??= self::version_of( self::build_dir() );
	}

	/**
	 * Whether the built player is there. A copy of the plugin from git, without `npm run build`,
	 * has none: players would be raw markup, so Render shows the unavailable box instead.
	 */
	public static function built(): bool {
		return self::$built ??= is_readable( self::build_dir() . 'cueflag.js' );
	}

	/**
	 * Whether FluentCommunity's portal loader (cueflag-fc.js) is there too, beside the player.
	 * Only it can report a video's end, so without it the FluentCommunity integration doesn't lock.
	 */
	public static function fc_built(): bool {
		return self::$fc_built ??= self::built() && is_readable( self::build_dir() . 'cueflag-fc.js' );
	}

	/** Editors' explanation for a missing build: the player's error and the admin notice. */
	public static function missing_build_message(): string {
		return __( 'Cueflag: the player’s built files are missing (assets/build). Reinstall the plugin from its release zip.', 'cueflag' );
	}

	/**
	 * "<plugin version>-<8 hex>", the hash `npm run build` writes to the build's `version` file
	 * (bin/build-version.mjs) from the entry script and the stylesheet, so any rebuild changes the
	 * URLs even without a version bump. Without that, a browser's cached cueflag.js would import
	 * hashed chunks the rebuild (emptyOutDir) had deleted. Read, not worked out here: hashing the
	 * 1 MB script cost every request. The plain version if the file is missing or isn't 8 hex.
	 */
	public static function version_of( string $build_dir ): string {
		$file = $build_dir . 'version';
		$hash = is_readable( $file ) ? trim( (string) file_get_contents( $file, false, null, 0, 64 ) ) : '';
		return preg_match( '/^[0-9a-f]{8}$/D', $hash ) ? CUEFLAG_VERSION . '-' . $hash : CUEFLAG_VERSION;
	}

	/** The versioned URL of a build file: what WordPress prints for a script module of the same file. */
	public static function url( string $file ): string {
		return add_query_arg( 'ver', self::version(), CUEFLAG_URL . 'assets/build/' . $file );
	}

	/**
	 * The unupgraded player's placeholder (src/cueflag.css), minified, for pages that load the
	 * stylesheet late. A test keeps it in step with the stylesheet.
	 */
	public static function critical_css(): string {
		return '.cueflag :is(video-player,live-video-player):not(:defined){display:block;aspect-ratio:16/9;background:#000 var(--cueflag-poster,none) center/cover no-repeat}'
			. '.cueflag :is(video-player,live-video-player):not(:defined)>*{display:none}';
	}

	/** Safe to call during content rendering; WordPress prints late styles in the footer. */
	public static function enqueue(): void {
		wp_enqueue_script_module( 'cueflag' );
		wp_enqueue_style( 'cueflag' );
	}

	/** Shortcodes that print Cueflag's elements, so the post needs the script and style. */
	private const SHORTCODES = array( 'cueflag', 'cueflag_transcript', 'cueflag_time' );

	/** Enqueue in <head> when the queried post already shows it needs Cueflag, to avoid a flash of unstyled controls. */
	public static function maybe_enqueue_early(): void {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$needed = has_block( 'cueflag/player', $post );
		foreach ( self::SHORTCODES as $tag ) {
			$needed = $needed || has_shortcode( $post->post_content, $tag );
		}
		if ( $needed ) {
			self::enqueue();
		}
	}
}
