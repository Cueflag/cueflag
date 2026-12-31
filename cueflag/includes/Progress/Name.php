<?php
namespace Cueflag\Progress;

use Cueflag\Bunny;
use Cueflag\Embed;
use Cueflag\Mux;

defined( 'ABSPATH' ) || exit;

/** What to call a video, from the media key its progress is saved under: for lists people read. */
final class Name {
	/** The title Mux, Bunny, YouTube or Vimeo has for it, from the cache; '' when it isn't known. Never throws. */
	public static function title( string $media ): string {
		try {
			if ( str_starts_with( $media, 'mux:' ) ) {
				return (string) ( Mux\Client::cached( substr( $media, 4 ) )['title'] ?? '' );
			}
			return (string) ( ( str_starts_with( $media, 'bunny:' ) ? Bunny\Client::known( $media ) : Embed::known( $media ) )['title'] ?? '' );
		} catch ( \Throwable ) {
			return ''; // a broken cache drop-in costs the names, not the page
		}
	}

	/** Its ID; a file's key is a hash, which would tell nobody anything. */
	public static function id( string $media ): string {
		return str_starts_with( $media, 'file:' ) ? __( 'A video file or stream link', 'cueflag' ) : (string) preg_replace( '~^(?:mux:|bunny:[^/]*/)~', '', $media ); // "youtube:…" and "vimeo:…" as they are
	}

	/** The title and the ID as a table cell's HTML; without $id, the ID only stands in for a missing title. */
	public static function html( string $media, bool $id = true ): string {
		$title = self::title( $media );
		$html  = '' !== $title ? '<strong>' . esc_html( $title ) . '</strong>' : '';
		if ( ! $id && '' !== $html ) {
			return $html;
		}
		return $html . ( '' !== $html ? '<br>' : '' ) . '<code style="word-break:break-all">' . esc_html( self::id( $media ) ) . '</code>';
	}
}
