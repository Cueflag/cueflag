<?php
namespace Cueflag\Integrations;

use Cueflag\Block;
use Cueflag\Fields;
use Cueflag\Mux\Client;
use Cueflag\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * ACF's "Cueflag video" field: a Mux video, uploaded or picked in the block editor with the player
 * block's own dialogs (blocks/player/video-field.js), or a link to one elsewhere. Outside the block
 * editor it is the text input it prints, for a playback ID or link.
 *
 * Stored as the playback ID, or "<ID> signed" for a signed one (Fields::fill() reads it): one field
 * holds both, whatever it is named. A video that isn't on Mux is stored as its link. get_field()
 * gives the ID or link alone. Loaded only by ACF
 * (Acf::field_type()), since its parent is ACF's.
 */
final class AcfVideoField extends \acf_field {
	public const TYPE = 'cueflag_video';

	public function initialize(): void {
		$this->name        = self::TYPE;
		$this->label       = __( 'Cueflag video', 'cueflag' );
		$this->category    = 'content';
		$this->description = __( 'A video for a Cueflag player: uploaded to Mux, picked from your Mux library, or a link.', 'cueflag' );
		// No "Allow Access to Value in Editor UI" switch: a player is all this is for (Fields::readable()).
		$this->supports['bindings'] = false;
	}

	/** @param array<string, mixed> $field */
	public function render_field( $field ): void {
		printf(
			'<div class="cueflag-video-field"><div class="acf-input-wrap"><input type="text" id="%s" name="%s" value="%s" placeholder="%s" spellcheck="false" autocapitalize="off" autocomplete="off"></div><div class="cueflag-video-ui"></div></div>',
			esc_attr( (string) ( $field['id'] ?? '' ) ),
			esc_attr( (string) ( $field['name'] ?? '' ) ),
			esc_attr( is_scalar( $field['value'] ?? null ) ? (string) $field['value'] : '' ),
			esc_attr__( 'Mux playback ID or video link', 'cueflag' )
		);
	}

	/** acf/input/admin_enqueue_scripts: only the block editor has the block's script and its per-user data. */
	public function input_admin_enqueue_scripts(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! $screen->is_block_editor() ) {
			return;
		}
		wp_enqueue_script(
			'cueflag-video-field',
			CUEFLAG_URL . 'blocks/player/video-field.js',
			array( 'acf-input', Block::editor_handle(), 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ),
			CUEFLAG_VERSION,
			true
		);
		wp_set_script_translations( 'cueflag-video-field', 'cueflag' ); // the blocks' scripts get theirs from block.json's textdomain; this one is registered by hand
	}

	/**
	 * acf/validate_value: true, false (required and empty: ACF's own message), or what is wrong.
	 *
	 * @param mixed $valid
	 * @param mixed $value
	 * @return mixed
	 */
	public function validate_value( $valid, $value, $field = null, $input = null ) {
		if ( true !== $valid || ! is_scalar( $value ) || '' === trim( (string) $value ) || '' !== self::clean( $value ) ) {
			return $valid;
		}
		return __( 'That isn’t a Mux playback ID or a link to a video Cueflag can play: a Bunny Stream link, or an https link to an .mp4, .m4v, .mov, .webm, or .m3u8 file.', 'cueflag' );
	}

	/** acf/update_value: only what clean() makes of it is ever stored. */
	public function update_value( $value, $post_id = null, $field = null ): string {
		return self::clean( $value );
	}

	/** acf/format_value: the playback ID, for a template or other code. */
	public function format_value( $value, $post_id = null, $field = null, $escape_html = false ): string {
		return Fields::split_signed( self::clean( $value ) )[0];
	}

	/** "<ID>", "<ID> signed", the link of a video that isn't on Mux, or '' for anything else. A Mux stream URL becomes its ID. */
	public static function clean( mixed $value ): string {
		[ $video, $signed ] = Fields::split_signed( is_scalar( $value ) ? trim( (string) $value ) : '' );
		$link               = 1 === preg_match( '#^https?://#i', $video );
		$id                 = $link ? (string) Resolver::playback_id_from_url( $video ) : $video;
		if ( $link && '' === $id ) {
			return '' !== Resolver::url_key( $video ) ? $video : '';
		}
		return 1 === preg_match( Client::ID, $id ) ? $id . ( $signed ? Fields::SIGNED : '' ) : '';
	}
}
