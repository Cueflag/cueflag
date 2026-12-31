<?php
/**
 * editor.js is plain JS against the wp.* globals, so this file is written by hand, not by a build.
 * It also needs the player block's scripts: helpers.js, and editor.js, which registers the player.
 */
defined( 'ABSPATH' ) || exit;

return array(
	'dependencies' => array( 'cueflag-player-editor-script', 'cueflag-player-editor-script-2', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-compose', 'wp-data', 'wp-element', 'wp-hooks', 'wp-i18n' ),
	'version'      => CUEFLAG_VERSION,
);
