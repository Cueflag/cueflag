<?php
/**
 * editor.js is plain JS against the wp.* globals, so this file is written by hand, not by a build.
 * It also needs helpers.js (Block::HELPERS_HANDLE), which block.json lists first.
 */
defined( 'ABSPATH' ) || exit;

return array(
	'dependencies' => array( 'cueflag-player-editor-script', 'wp-a11y', 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-data', 'wp-element', 'wp-i18n' ),
	'version'      => CUEFLAG_VERSION,
);
