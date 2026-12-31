<?php
/**
 * cueflag/player front end. Block::args() maps each attribute to its Render::player() argument,
 * and Block::render() decides when the player renders.
 *
 * @var array $attributes
 */
defined( 'ABSPATH' ) || exit;

// Block::render() wraps the player in the block's wrapper (its align class), now or in the
// shortcode pass; it escapes every value it prints.
echo \Cueflag\Block::render( (array) $attributes, get_block_wrapper_attributes() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
