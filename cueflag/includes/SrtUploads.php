<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Lets people who can upload files add a SubRip (.srt) captions file to the media library, so
 * the Captions panel can send it to Mux.
 *
 * WordPress knows .srt as text/plain, but PHP's file-type detection reads a real SRT file as
 * application/x-subrip, and wp_check_filetype_and_ext() refuses a file whose content type
 * differs from its extension's (even for an administrator). This steps in only for that one
 * case: the name ends in .srt, the detected type is application/x-subrip, the user may upload
 * files, and the file's first 2 KB open like an SRT file (a cue number, then a timing line).
 * Everything else, a .txt or .php that merely looks like SRT included, is left to WordPress.
 */
final class SrtUploads {
	private const HEAD = 2048;
	/** No /u: the 2 KB read may end inside a multibyte character, which would make a UTF-8 match fail; the BOM is matched as bytes. */
	private const SRT  = '/^(?:\xEF\xBB\xBF)?\s*\d+\s*\R\d\d:\d\d:\d\d[,.]\d{3}\s*-->/';

	/**
	 * wp_check_filetype_and_ext.
	 *
	 * @param mixed $data      array{ext: string|false, type: string|false, proper_filename: string|false}
	 * @param mixed $file      the temporary file's path
	 * @param mixed $filename  the name it will have
	 * @param mixed $mimes     unused
	 * @param mixed $real_mime the type PHP detected, or false
	 * @return mixed $data, or the same with ext "srt" and type "text/plain"
	 */
	public static function check( mixed $data, mixed $file = null, mixed $filename = null, mixed $mimes = null, mixed $real_mime = null ): mixed {
		if ( ! is_array( $data ) || false !== ( $data['ext'] ?? null ) || ! is_string( $file ) || ! is_string( $filename )
			|| 'application/x-subrip' !== $real_mime || 'srt' !== strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) )
			|| ! current_user_can( 'upload_files' ) ) {
			return $data;
		}
		$head = is_file( $file ) ? file_get_contents( $file, false, null, 0, self::HEAD ) : false;
		if ( ! is_string( $head ) || 1 !== preg_match( self::SRT, $head ) ) {
			return $data;
		}
		$data['ext']  = 'srt';
		$data['type'] = 'text/plain';
		return $data; // proper_filename stays as WordPress had it
	}
}
