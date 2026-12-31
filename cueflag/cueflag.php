<?php
/**
 * Plugin Name:       Cueflag
 * Plugin URI:        https://github.com/cueflag/cueflag
 * Description:       A Video.js 10 player for Mux, Bunny Stream, YouTube, Vimeo, and video files, with playlists, chapters, captions, search, transcripts, and settings.
 * Version:           1.0.0-rc.1
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            Blaine Moore
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       cueflag
 */

defined( 'ABSPATH' ) || exit;

define( 'CUEFLAG_VERSION', '1.0.0-rc.1' );
define( 'CUEFLAG_FILE', __FILE__ );
define( 'CUEFLAG_DIR', plugin_dir_path( __FILE__ ) );
define( 'CUEFLAG_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'Cueflag\\' ) ) {
			return;
		}
		$file = CUEFLAG_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, 8 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

require CUEFLAG_DIR . 'includes/functions.php';

// Priority 1, so boot() can add a plugins_loaded callback at 5 (the progress table's install): WordPress doesn't run a lower priority added from a higher one.
add_action( 'plugins_loaded', array( \Cueflag\Plugin::class, 'boot' ), 1 );
