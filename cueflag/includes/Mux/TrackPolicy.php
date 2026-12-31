<?php
namespace Cueflag\Mux;

use Cueflag\Fetch;
use Cueflag\Sources;
use Cueflag\Srt;
use Cueflag\Vtt;

defined( 'ABSPATH' ) || exit;

/**
 * Who may add or delete a Mux video's caption tracks from the block editor, and which files may
 * be sent (captions plan Task 2; the owner's answers Q5 and Q6).
 *
 * Who: `upload_files`, `edit_post` on the post being edited, and a literal true from
 * `cueflag_can_edit_mux_captions` (by default `edit_others_posts`, as for browsing the library:
 * P2-13). Sending a file also needs `read_post` on its attachment, which file() checks through
 * Sources::vet_attachment(). Listing tracks needs only `edit_posts` (the routes see to that).
 *
 * Which files: a .vtt (`text/vtt`) or .srt (`text/plain`) attachment that Sources' privacy rules
 * allow, at most MAX_BYTES of valid UTF-8 (a BOM is fine) that parses to at least one cue, at an
 * https URL Mux can download. Nothing is converted: Mux reads both formats. The answer is built
 * from fixed codes (ERRORS) and this site's own values: never the file's text.
 */
final class TrackPolicy {
	/** Why file() refused a file, in the order it checks. */
	public const ERRORS = array( 'not_found', 'type', 'private', 'unreachable', 'bad_name', 'too_large', 'encoding', 'unparsable', 'no_cues' );
	/** 2 MiB: a captions file is far smaller. */
	public const MAX_BYTES = 2097152;

	/** Extension => the MIME type WordPress gives it (wp_get_mime_types()). */
	private const KINDS = array(
		'vtt' => 'text/vtt',
		'srt' => 'text/plain',
	);
	/** Host names Mux can never reach: local and reserved endings (RFC 2606, RFC 6761, RFC 8375, and common LAN ones). */
	private const LOCAL = array( 'lcl', 'local', 'localhost', 'test', 'invalid', 'example', 'internal', 'lan', 'home.arpa' );
	private const SRT_TIMING = '/^[ \t]*(?:\d{1,4}:)?\d{1,2}:\d{2}[,.]\d{3}[ \t]*-->/m';
	/** ISO 3166-1 alpha-2: the regions a language hint may name. */
	private const REGIONS = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
	/** UN M.49 areas and ISO 15924 scripts a language hint may name (es-419, zh-Hant). */
	private const AREAS   = '001 002 003 005 009 011 013 014 015 017 018 019 021 029 030 034 035 039 053 054 057 061 142 143 145 150 151 154 155 419';
	private const SCRIPTS = 'Arab Armn Beng Cyrl Deva Ethi Geor Grek Gujr Guru Hans Hant Hebr Jpan Khmr Knda Kore Laoo Latn Mlym Mong Mymr Orya Sinh Taml Telu Thaa Thai Tibt';
	/** ISO 639-1: the languages a file name may hint at. */
	private const LANGUAGES = 'aa ab ae af ak am an ar as av ay az ba be bg bh bi bm bn bo br bs ca ce ch co cr cs cu cv cy da de dv dz ee el en eo es et eu fa ff fi fj fo fr fy ga gd gl gn gu gv ha he hi ho hr ht hu hy hz ia id ie ig ii ik io is it iu ja jv ka kg ki kj kk kl km kn ko kr ks ku kv kw ky la lb lg li ln lo lt lu lv mg mh mi mk ml mn mr ms mt my na nb nd ne ng nl nn no nr nv ny oc oj om or os pa pi pl ps pt qu rm rn ro ru rw sa sc sd se sg si sk sl sm sn so sq sr ss st su sv sw ta te tg th ti tk tl tn to tr ts tt tw ty ug uk ur uz ve vi vo wa wo xh yi yo za zh zu';

	/**
	 * Whether the current user may add or delete caption tracks for the video in $post_id: they
	 * can upload files and edit that post, and `cueflag_can_edit_mux_captions` says a literal true.
	 * The routes run this; a post ID of 0 is refused.
	 */
	public static function can_edit( int $post_id ): bool {
		if ( $post_id <= 0 || ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}
		return self::allowed( $post_id );
	}

	/**
	 * Whether the current user could edit caption tracks at all (`upload_files` and the filter),
	 * without a post. It only tells the editor whether to show Add and Delete: the routes run
	 * can_edit().
	 */
	public static function may_edit_at_all(): bool {
		return current_user_can( 'upload_files' ) && self::allowed( 0 );
	}

	private static function allowed( int $post_id ): bool {
		/**
		 * Whether this user may add and delete caption tracks on Mux videos from the block editor.
		 * Only a literal true allows it, and never for someone who can't upload files or (for a
		 * post) edit it. Tracks are deleted at Mux for every site that plays the video, so the
		 * default is editors and administrators.
		 *
		 * @param bool $allowed whether they can edit others' posts
		 * @param int  $user_id the current user
		 * @param int  $post_id the post being edited; 0 when the editor only asks whether to show the buttons
		 */
		return true === apply_filters( 'cueflag_can_edit_mux_captions', current_user_can( 'edit_others_posts' ), get_current_user_id(), $post_id );
	}

	/**
	 * Whether an attachment may be sent to Mux as a captions track, for $user_id (who must be able
	 * to `read_post` it). Checked in ERRORS' order: not_found, type, private, unreachable,
	 * bad_name (its URL doesn't plainly name the file vetted), too_large, encoding, unparsable,
	 * no_cues. message() gives each its fixed text.
	 *
	 * On success: the URL Mux downloads it from, its kind, its fingerprint (the first 12 hex of the
	 * file's sha1, for Client::PASSTHROUGH) and, when the file name ends in a known language
	 * (lesson.en.vtt, lesson_es.vtt, lesson_pt-BR.srt), that language.
	 *
	 * @return array{ok: bool, error?: string, url?: string, kind?: 'vtt'|'srt', fingerprint?: string, language_hint?: string}
	 */
	public static function file( int $attachment_id, int $user_id ): array {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return self::refuse( 'not_found' );
		}
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file ) {
			return self::refuse( 'not_found' );
		}
		$name = wp_basename( $file );
		$kind = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! isset( self::KINDS[ $kind ] ) || self::KINDS[ $kind ] !== get_post_mime_type( $attachment_id ) ) {
			return self::refuse( 'type' );
		}
		[ $path, $error ] = Sources::vet_attachment( $attachment_id, $user_id );
		if ( null === $path ) {
			return self::refuse( 'private' === $error ? 'private' : 'not_found' );
		}
		$url = self::url( wp_get_attachment_url( $attachment_id ) );
		if ( null === $url ) {
			return self::refuse( 'unreachable' );
		}
		if ( ! self::names( $url, $file ) ) {
			return self::refuse( 'bad_name' );
		}
		$body = self::read( $path, $error );
		if ( null === $body ) {
			return self::refuse( $error );
		}
		$text = str_starts_with( $body, "\xEF\xBB\xBF" ) ? substr( $body, 3 ) : $body;
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return self::refuse( 'encoding' );
		}
		$text   = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$parsed = 'vtt' === $kind ? 1 === preg_match( '/^WEBVTT(?:[ \t\n]|$)/D', $text ) : 1 === preg_match( self::SRT_TIMING, $text );
		if ( ! $parsed ) {
			return self::refuse( 'unparsable' );
		}
		if ( array() === ( 'vtt' === $kind ? Vtt::parse( $text ) : Srt::parse( $text ) ) ) {
			return self::refuse( 'no_cues' );
		}
		$answer = array(
			'ok'          => true,
			'url'         => $url,
			'kind'        => $kind,
			'fingerprint' => substr( sha1( $body ), 0, 12 ),
		);
		$hint = self::language_hint( $name );
		if ( null !== $hint ) {
			$answer['language_hint'] = $hint;
		}
		return $answer;
	}

	/**
	 * The language a captions file's name ends in, before its extension: "en" for lesson.en.vtt,
	 * "es" for lesson_es.vtt or es.vtt, "pt-BR" for lesson.pt-BR.vtt or lesson_pt-BR.srt. The tag
	 * follows a "." or "_" (or is the whole name), so words such as how-to or say-hi aren't read
	 * as languages; within it a "-" or "_" may join a known region (ISO 3166-1), area (es-419) or
	 * script (zh-Hant). Null when there's no such tag with a known (ISO 639-1) language. Only a
	 * guess for the editor's dialog to start from.
	 */
	public static function language_hint( string $name ): ?string {
		// WordPress renames lesson.es.vtt to lesson.es_.vtt on upload (a middle part that isn't a file type gets an underscore): ignore it.
		$stem      = rtrim( (string) preg_replace( '/\.[A-Za-z0-9]{1,8}$/D', '', $name ), '_' );
		$languages = explode( ' ', self::LANGUAGES );
		if ( preg_match( '/(?:^|[._])([A-Za-z]{2})[-_]([A-Za-z]{2}|[0-9]{3}|[A-Za-z]{4})$/D', $stem, $m ) && in_array( strtolower( $m[1] ), $languages, true ) ) {
			$sub = match ( strlen( $m[2] ) ) {
				2       => strtoupper( $m[2] ),
				4       => ucfirst( strtolower( $m[2] ) ),
				default => $m[2],
			};
			$known = match ( strlen( $m[2] ) ) {
				2       => self::REGIONS,
				4       => self::SCRIPTS,
				default => self::AREAS,
			};
			if ( in_array( $sub, explode( ' ', $known ), true ) ) {
				return strtolower( $m[1] ) . '-' . $sub;
			}
		}
		if ( preg_match( '/(?:^|[._])([A-Za-z]{2})$/D', $stem, $m ) && in_array( strtolower( $m[1] ), $languages, true ) ) {
			return strtolower( $m[1] );
		}
		return null;
	}

	/** The fixed message for one of file()'s codes (ERRORS); not_found's for any other. */
	public static function message( string $code ): string {
		$messages = array(
			'not_found'   => __( 'That captions file can’t be found.', 'cueflag' ),
			'type'        => __( 'Only .vtt and .srt captions files can be sent to Mux.', 'cueflag' ),
			'private'     => __( 'That captions file is private, so it can’t be sent to Mux.', 'cueflag' ),
			'unreachable' => __( 'Mux can’t download files from this site.', 'cueflag' ),
			'bad_name'    => __( 'That captions file’s name can’t be sent to Mux. Rename it without %, ? or # and upload it again.', 'cueflag' ),
			'too_large'   => __( 'That captions file is larger than 2 MB.', 'cueflag' ),
			'encoding'    => __( 'Save the file as UTF-8 and pick it again.', 'cueflag' ),
			'unparsable'  => __( 'That file isn’t a WebVTT or SRT captions file.', 'cueflag' ),
			'no_cues'     => __( 'That captions file has no captions in it.', 'cueflag' ),
		);
		return $messages[ $code ] ?? $messages['not_found'];
	}

	/**
	 * Whether $url plainly names the attached file: its path under uploads holds no "%", "?" or
	 * "#" (which a URL would read as an escape, a query or a fragment), and the URL's decoded path
	 * ends with it. So Mux downloads the file that was vetted, not some other.
	 */
	private static function names( string $url, string $file ): bool {
		$base = str_replace( '\\', '/', rtrim( (string) ( wp_get_upload_dir()['basedir'] ?? '' ), '/\\' ) ) . '/';
		$file = str_replace( '\\', '/', $file );
		if ( '/' === $base || ! str_starts_with( $file, $base ) ) {
			return false;
		}
		$rel = substr( $file, strlen( $base ) );
		if ( '' === $rel || strpbrk( $rel, '%?#' ) !== false ) {
			return false;
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return is_string( $path ) && str_ends_with( rawurldecode( $path ), '/' . $rel );
	}

	/**
	 * The attachment URL as Mux will get it, or null when Mux can't download it:
	 * - not https;
	 * - a local or reserved host name (LOCAL);
	 * - a host that doesn't resolve, or resolves to any address that isn't public IPv4
	 *   (Fetch::is_public_host(), its rules and its DNS test hook). This is checked here because
	 *   wp_http_validate_url() skips its own DNS and address checks for the site's own host, which
	 *   an attachment's URL nearly always is: a site in a hosts file or on a LAN would pass it;
	 * - one wp_http_validate_url() refuses (a user name or password, an odd port).
	 * Bytes outside printable ASCII (a space, an accented name) are percent-encoded.
	 */
	private static function url( mixed $url ): ?string {
		if ( ! is_string( $url ) || ! preg_match( '#^https://#iD', $url ) ) {
			return null;
		}
		$url  = (string) preg_replace_callback( '/[^\x21-\x7E]/', static fn( array $m ): string => rawurlencode( $m[0] ), $url );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$host = is_string( $host ) ? rtrim( strtolower( $host ), '.' ) : '';
		$ok   = '' !== $host;
		foreach ( self::LOCAL as $ending ) {
			if ( $host === $ending || str_ends_with( $host, '.' . $ending ) ) {
				$ok = false;
				break;
			}
		}
		$ok = $ok && Fetch::is_public_host( $host ) && false !== wp_http_validate_url( $url );
		/**
		 * TEST HOOK, for the end-to-end site only: whether Mux can download captions files from
		 * $url. Cueflag refuses local and reserved host names (such as .lcl and .test), a host that
		 * doesn't resolve to public addresses only, and any URL wp_http_validate_url() refuses,
		 * since Mux fetches the file from the public internet. A test site whose Mux API is
		 * stubbed returns true here. Only a literal true passes. Don't use it on a real site: Mux
		 * would be sent a URL it can't fetch.
		 *
		 * @param bool   $reachable what Cueflag's checks decided
		 * @param string $url       the attachment's URL
		 */
		return true === apply_filters( 'cueflag_mux_track_url_reachable', $ok, $url ) ? $url : null;
	}

	/**
	 * The file's bytes, through one handle that must be the regular file vetted (as in
	 * Sources::from_file()); null, with $error not_found or too_large, when it can't be.
	 */
	private static function read( string $path, ?string &$error = null ): ?string {
		$error = 'not_found';
		$h     = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $h ) {
			return null;
		}
		try {
			$stat = fstat( $h );
			$link = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $stat || ! $link || 0100000 !== ( $stat['mode'] & 0170000 )
				|| $link['dev'] !== $stat['dev'] || $link['ino'] !== $stat['ino'] ) {
				return null;
			}
			$error = 'too_large';
			if ( (int) $stat['size'] > self::MAX_BYTES ) {
				return null;
			}
			$body = (string) stream_get_contents( $h, self::MAX_BYTES + 1 );
		} finally {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return null; // it grew after fstat
		}
		$error = '';
		return $body;
	}

	private static function refuse( string $code ): array {
		return array(
			'ok'    => false,
			'error' => $code,
		);
	}
}
