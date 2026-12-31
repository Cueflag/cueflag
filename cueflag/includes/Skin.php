<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Skin {
	/** Filled by the caller: already-escaped HTML, or for player_name already-escaped attribute markup. */
	public const SLOTS = array( 'media', 'chapters', 'search', 'title', 'player_name', 'start' );

	/** Variant => template file. File names come from here, never from input. */
	private const FILES = array(
		'video' => 'skin.html',
		'live'  => 'skin-live.html',
		'embed' => 'skin-embed.html', // YouTube or Vimeo with its own controls: nothing here goes over the video
	);

	/** @var array<string, string> */
	private static array $templates = array();

	/**
	 * @param string                $variant 'video' (default; also for anything unknown), 'live' or 'embed'
	 * @param string                $uid   the player's internal uid; the template's ids are "{uid}_N"
	 * @param array<string, string> $slots already-escaped HTML for {{media}}, {{chapters}}, {{search}}
	 *                                     and {{title}}, and for {{player_name}} the container's
	 *                                     naming attribute with a leading space (` aria-label="…"` or
	 *                                     ` aria-labelledby="…"`); a missing slot renders empty, and a
	 *                                     missing name is ` aria-label="Video"`
	 */
	public static function render( string $uid, array $slots, string $variant = 'video' ): string {
		// Whitespace between tags goes: wpautop would turn the template's newlines into <p> and <br>.
		$variant                    = isset( self::FILES[ $variant ] ) ? $variant : 'video';
		self::$templates[ $variant ] ??= (string) preg_replace( '/(>|\}\})\s+(?=<|\{\{)/', '$1', trim( (string) file_get_contents( CUEFLAG_DIR . 'templates/' . self::FILES[ $variant ] ) ) );
		$map = array( '{{uid}}' => $uid );
		foreach ( self::SLOTS as $slot ) {
			$map[ '{{' . $slot . '}}' ] = $slots[ $slot ] ?? '';
		}
		if ( '' === $map['{{player_name}}'] ) {
			$map['{{player_name}}'] = ' aria-label="' . esc_attr__( 'Video', 'cueflag' ) . '"';
		}
		foreach ( self::menu_labels() as $token => $label ) {
			$map[ '{{' . $token . '}}' ] = $label;
		}
		// Video.js's translations (about 50 languages) reach the controls only from inside this element. It follows the page's language.
		return '<media-i18n>' . strtr( self::$templates[ $variant ], $map ) . '</media-i18n>';
	}

	/**
	 * Names for the settings menu's pages. Each is a role="menu" that nothing else names:
	 * the submenus' radio groups name only themselves, and the back item is just an item.
	 *
	 * @return array<string, string> escaped attribute values
	 */
	private static function menu_labels(): array {
		return array(
			'label_settings' => esc_attr__( 'Settings', 'cueflag' ),
			'label_quality'  => esc_attr__( 'Quality', 'cueflag' ),
			'label_audio'    => esc_attr__( 'Audio', 'cueflag' ),
			'label_speed'    => esc_attr__( 'Speed', 'cueflag' ),
			'label_captions' => esc_attr__( 'Captions', 'cueflag' ),
		);
	}
}
