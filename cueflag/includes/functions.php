<?php
/**
 * Global helper for shims and themes: echo cueflag_player( [ 'playback_id' => '…' ] );
 *
 * @package Cueflag
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cueflag_player' ) ) {
	/**
	 * The player's HTML, already escaped and final: print it as is, and don't pass it through
	 * wpautop or kses. Stable for 0.x: the arguments and the cases it returns are documented on
	 * Cueflag\Render::player() and in manual.md ("Developer API").
	 *
	 * @param array<string, mixed> $args See Cueflag\Render::player().
	 */
	function cueflag_player( array $args ): string {
		return \Cueflag\Render::player( $args );
	}
}
