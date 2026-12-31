<?php
/**
 * cueflag/playlist front end: Playlist::block() renders the players in it, and decides when.
 *
 * @var array     $attributes
 * @var \WP_Block $block
 */
defined( 'ABSPATH' ) || exit;

echo \Cueflag\Playlist::block( (array) $attributes, get_block_wrapper_attributes(), $block ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
