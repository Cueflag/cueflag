<?php
/** cueflag/history front end: Progress\Choice, as [cueflag_history]. */
defined( 'ABSPATH' ) || exit;

echo \Cueflag\Progress\Choice::html( get_block_wrapper_attributes() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is made
