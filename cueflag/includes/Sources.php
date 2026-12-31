<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * Transcript and caption sources (design §6; R3). A source named by an author becomes a descriptor
 * at render time; the descriptor rides inside a sealed reference (Ref); the REST routes turn it back
 * into a document here. Nothing here ever takes a URL from a request.
 *
 * A URL under this site's uploads, in either scheme, is read from disk (decision 44) and is never
 * fetched, so there is no loopback request. The disk path is held to:
 *
 * - a plain relative path: no "." or ".." segment, encoded or not; no encoded "/" or "\"; nothing
 *   double-encoded; no NUL, control byte, backslash, colon or hidden ("." first) segment;
 * - a .json or .vtt name, both as typed and after symlinks are resolved;
 * - a real path inside the real uploads folder (and, on a multisite network's main site, not
 *   inside another site's uploads/sites/<id>, in any case);
 * - not private: no .htaccess from the file's folder up to the uploads root holds an access
 *   rule (see denies(): anything but "everyone may read" counts, failing closed), none above it
 *   up to the WordPress root denies transcripts in particular, and the file isn't under a
 *   `cueflag_private_upload_dirs` folder (woocommerce_uploads, edd). The web server wouldn't
 *   serve such a file to everyone, so Cueflag mustn't either. `cueflag_upload_is_private` has
 *   the last word;
 * - a regular file, no larger than MAX_BYTES, whose first bytes look like JSON or WebVTT, all
 *   checked on the open handle before the body is read.
 *
 * A URL on this site (the uploads, home or site URL's host) that isn't a plain uploads path
 * (/Uploads/, %75ploads, //wp-content, /wp-json/…) is refused, not fetched. Any other URL must pass Fetch's rules (HTTPS, public host) and is
 * fetched by Fetch::get.
 *
 * An attachment must be a real attachment with a transcript MIME type, not trashed (nor its
 * parent) or private (an attachment inherits its parent post's status). When the caller names the
 * post's author as $owner, that author must be able to `read_post` it: an Author can't reach
 * someone else's draft. With no owner its status must be publicly viewable. The same file named
 * by its uploads URL skips these checks: a file the web server serves to everyone is public
 * whichever post it hangs from.
 */
final class Sources {
	public const MAX_BYTES  = 4194304; // 4 MiB; training 647's cue points are 160 KB
	public const TTL        = 12 * HOUR_IN_SECONDS;
	public const MISS_TTL   = 5 * MINUTE_IN_SECONDS;
	public const LOCK_TTL   = 30;      // seconds (decision 38); one fetch takes Fetch::TIMEOUT at most
	private const MAX_CACHE = 2097152; // bytes of one cached document (decision 38)
	private const MAX_URL   = 2000;
	private const HEAD      = 1024;    // bytes sniffed before a file is read
	private const SCHEMA    = 'v1';    // bump when the cached shape changes
	private const MIMES     = array( 'application/json', 'text/vtt', 'text/plain' );
	private const HTACCESS  = 65536;   // bytes of an .htaccess read for deny rules
	private const TRANSCRIPT_NAME = '/\.(?:json|vtt)$/iD'; // what a transcript or captions source may be called
	private const TRACK_NAME      = '/\.(?:vtt|srt)$/iD';  // what a captions file sent to Mux may be called (vet_attachment())

	/** '' | 'captions' | 'a:<attachment id>' | 'u:<url>'; null when it's none of them. */
	public static function normalize( mixed $raw ): ?string {
		if ( null !== $raw && ! is_scalar( $raw ) ) {
			return null;
		}
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( in_array( strtolower( $raw ), array( 'captions', 'mux' ), true ) ) {
			return 'captions';
		}
		if ( preg_match( '/^[1-9][0-9]{0,17}$/D', $raw ) ) {
			return 'a:' . $raw;
		}
		// The classic editor and wptexturize write a URL's "&" as "&amp;" or "&#038;".
		$url = str_ireplace( array( '&amp;', '&#038;', '&#38;' ), '&', $raw );
		if ( strlen( $url ) > self::MAX_URL ) {
			return null;
		}
		$rel = self::upload_relative( $url );
		if ( null !== $rel ) {
			return false === $rel ? null : 'u:' . $url;
		}
		return null !== Fetch::host( $url ) ? 'u:' . $url : null;
	}

	/**
	 * @param string   $media_key and $captions: what a 'captions' transcript is built from
	 * @param int|null $owner the user an attachment must be readable by (`read_post`): the post's
	 *                        author, so an author can only show attachments they could open
	 *                        themselves. Null skips that check; trashed and private attachments
	 *                        are refused either way.
	 * @param bool     $signed the resource is signed: its captions are a signed video's (Captions::for_media())
	 * @return array{status: 'ok'|'none'|'busy'|'error', doc?: Transcript, error?: string}
	 *         error: bad_source, not_found, private, too_large, unreadable, or a Fetch error
	 */
	public static function document( string $source, string $media_key = '', string $captions = '', ?int $owner = null, bool $signed = false ): array {
		if ( '' === $source ) {
			return array( 'status' => 'none' );
		}
		if ( 'captions' === $source ) {
			$cc = Captions::for_media( $media_key, $captions, $owner, $signed );
			if ( 'ok' !== $cc['status'] ) {
				return array( 'status' => $cc['status'], 'error' => $cc['error'] ?? '' );
			}
			$doc = Transcript::from_cues( $cc['cues'], 'captions' );
			return $doc ? array( 'status' => 'ok', 'doc' => $doc ) : array( 'status' => 'none', 'error' => '' );
		}
		if ( str_starts_with( $source, 'a:' ) ) {
			$id = substr( $source, 2 );
			return preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) ? self::from_file( self::attachment_path( (int) $id, $owner ) ) : self::error( 'bad_source' );
		}
		if ( ! str_starts_with( $source, 'u:' ) ) {
			return self::error( 'bad_source' );
		}
		$url = substr( $source, 2 );
		$rel = self::upload_relative( $url );
		if ( null === $rel ) {
			return self::from_url( $url );
		}
		// On the uploads origin: read from disk or not at all.
		return self::from_file( false === $rel ? array( null, 'not_found' ) : self::inside_uploads( rtrim( self::basedir(), '/\\' ) . '/' . $rel ) );
	}

	/**
	 * Cues from a captions file (any VTT, or a cue points JSON), for search.
	 *
	 * @param int|null $owner as for document()
	 * @return array{status: string, cues?: list<array{0: float, 1: float, 2: string, 3: string}>, error?: string}
	 */
	public static function cues( string $source, ?int $owner = null ): array {
		$r = 'captions' === $source ? self::error( 'bad_source' ) : self::document( $source, '', '', $owner );
		if ( 'ok' !== $r['status'] ) {
			return $r;
		}
		return array( 'status' => 'ok', 'cues' => array_map( static fn( $c ) => array( $c[0], $c[1], $c[2], '' ), $r['doc']->search_cues() ) );
	}

	/** A JSON body is a cue points document; a WEBVTT body, cues grouped into paragraphs. */
	public static function parse( string $body ): ?Transcript {
		return match ( self::kind( $body ) ) {
			'json'  => Transcript::from_json( self::trim_head( $body ), 'json' ),
			'vtt'   => Transcript::from_cues( Vtt::parse( self::trim_head( $body ) ), 'vtt' ),
			default => null,
		};
	}

	/** Drops the cached copy of a remote source (for a "re-published transcript" admin action, later). */
	public static function flush( string $source ): void {
		$key = self::cache_key( $source );
		delete_transient( $key );
		delete_transient( $key . '_miss' );
	}

	/** Namespaced by environment, policy and schema (R2): staging and production never share entries. */
	public static function cache_key( string $source ): string {
		return 'cueflag_doc_' . substr( md5( wp_get_environment_type() . '|public|' . self::SCHEMA . '|' . $source ), 0, 24 );
	}

	/**
	 * With WP_DEBUG, for editors: an HTML comment naming the source that failed and why (design §7).
	 * URLs lose their user info, query string and fragment, where tokens live (R2).
	 *
	 * @param int $post_id the post it renders in: then only users who can edit_post it see it;
	 *                     0 = anyone who can edit_posts
	 */
	public static function debug( string $source, string $error, ?bool $debug = null, int $post_id = 0 ): string {
		$debug ??= defined( 'WP_DEBUG' ) && WP_DEBUG;
		if ( ! $debug || ! ( $post_id > 0 ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' ) ) ) {
			return '';
		}
		$text = sprintf( 'Cueflag: transcript %s failed (%s)', self::redact( $source ), self::code( $error, 'unknown' ) );
		return '<!-- ' . str_replace( array( '--', '>' ), array( '- -', '&gt;' ), $text ) . ' -->';
	}

	public static function redact( string $source ): string {
		if ( ! str_starts_with( $source, 'u:' ) ) {
			return $source;
		}
		$bare = (string) preg_replace( '/[?#].*/s', '', substr( $source, 2 ) );
		return (string) preg_replace( '#^([a-z][a-z0-9+.-]*://)[^/]*@#i', '$1', $bare );
	}

	/** 'json', 'vtt' or null, from the first bytes: an optional UTF-8 BOM and white space, then "{" or a WEBVTT line. */
	private static function kind( string $body ): ?string {
		$head = self::trim_head( substr( $body, 0, self::HEAD ) );
		if ( str_starts_with( $head, '{' ) ) {
			return 'json';
		}
		return preg_match( '/^WEBVTT(?:[ \t\r\n]|$)/D', $head ) ? 'vtt' : null;
	}

	/** Why parse() refused a body: JSON past Transcript's own cap is too large, anything else unreadable. */
	private static function unparsed( string $body ): string {
		return 'json' === self::kind( $body ) && strlen( $body ) > Transcript::MAX_BYTES ? 'too_large' : 'unreadable';
	}

	private static function trim_head( string $body ): string {
		return ltrim( str_starts_with( $body, "\xEF\xBB\xBF" ) ? substr( $body, 3 ) : $body, " \t\r\n" );
	}

	private static function from_url( string $url ): array {
		$key = self::cache_key( 'u:' . $url );
		$doc = self::cached( get_transient( $key ) );
		if ( $doc ) {
			return array( 'status' => 'ok', 'doc' => $doc );
		}
		$miss = get_transient( $key . '_miss' );
		if ( is_string( $miss ) ) {
			return self::error( $miss ); // a dead URL on a busy page: no 5 s wait on every view
		}
		if ( ! self::lock( $key ) ) {
			return array( 'status' => 'busy' );
		}
		try {
			// Another request may have stored it between the first read and the lock.
			$doc = self::cached( get_transient( $key ) );
			if ( $doc ) {
				return array( 'status' => 'ok', 'doc' => $doc );
			}
			$r   = Fetch::get( $url, self::MAX_BYTES );
			$doc = $r['ok'] ? self::parse( $r['body'] ) : null;
		} finally {
			self::unlock( $key );
		}
		if ( ! $doc ) {
			$error = $r['ok'] ? self::unparsed( $r['body'] ) : self::code( $r['error'], 'fetch_failed' );
			// A body that is too big or not a transcript stays that way until it's re-published
			// (flush() forgets it sooner); a network failure may pass in minutes.
			set_transient( $key . '_miss', $error, in_array( $error, array( 'too_large', 'unreadable' ), true ) ? self::TTL : self::MISS_TTL );
			return self::error( $error );
		}
		$cache = $doc->to_array();
		if ( strlen( serialize( $cache ) ) <= self::MAX_CACHE ) {
			set_transient( $key, $cache, self::TTL );
		}
		return array( 'status' => 'ok', 'doc' => $doc );
	}

	/**
	 * Reads an already-vetted real path (inside_uploads) through one handle: stat, sniff, then
	 * read. $vetted is [the real path, ''] or [null, the error code vetting gave].
	 *
	 * The handle must be the file that was vetted: if the path was swapped for a symlink (or
	 * another file) after realpath(), lstat() and fstat() disagree and nothing is read. Two limits
	 * remain, both needing write access to the uploads folder: a folder above the file swapped for
	 * a symlink in that same instant, and a hard link inside uploads to a file outside it (a hard
	 * link is the file; no path check can tell).
	 */
	private static function from_file( array $vetted ): array {
		[ $path, $error ] = $vetted;
		if ( null === $path ) {
			return self::error( $error );
		}
		$h    = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $h ) {
			return self::error( 'not_found' );
		}
		try {
			$stat = fstat( $h );
			$link = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $stat || ! $link || 0100000 !== ( $stat['mode'] & 0170000 ) // a regular file
				|| $link['dev'] !== $stat['dev'] || $link['ino'] !== $stat['ino'] ) { // and the one vetted
				return self::error( 'not_found' );
			}
			$size = (int) $stat['size'];
			// The file's version: a rewrite in the same second, at the same size, still changes ino or ctime.
			$key = 'file_' . md5( wp_get_environment_type() . '|' . self::SCHEMA . '|' . $path . '|' . $stat['ino'] . '|' . $stat['mtime'] . '|' . $stat['ctime'] . '|' . $size );
			$doc = self::cached( wp_cache_get( $key, 'cueflag' ) );
			if ( $doc ) {
				return array( 'status' => 'ok', 'doc' => $doc );
			}
			if ( $size > self::MAX_BYTES ) {
				return self::error( 'too_large' );
			}
			$head = (string) fread( $h, self::HEAD ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$kind = self::kind( $head );
			if ( null === $kind ) {
				return self::error( 'unreadable' );
			}
			if ( 'json' === $kind && $size > Transcript::MAX_BYTES ) {
				return self::error( 'too_large' ); // Transcript::from_json() would refuse it: don't read it
			}
			$body = $head . (string) stream_get_contents( $h, self::MAX_BYTES + 1 - strlen( $head ) );
			if ( strlen( $body ) > self::MAX_BYTES ) {
				return self::error( 'too_large' ); // it grew after fstat
			}
		} finally {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$doc = self::parse( $body );
		if ( ! $doc ) {
			return self::error( self::unparsed( $body ) );
		}
		$cache = $doc->to_array();
		if ( strlen( serialize( $cache ) ) <= self::MAX_CACHE ) {
			wp_cache_set( $key, $cache, 'cueflag', self::TTL );
		}
		return array( 'status' => 'ok', 'doc' => $doc );
	}

	/**
	 * A captions file to send to Mux (captions plan Task 2: Mux\TrackPolicy::file()): an attachment
	 * held to the same rules as a transcript attachment (attachment_path(): its MIME type, not
	 * trashed or private, readable by $owner, and inside_uploads()'s path and privacy checks), but
	 * named .vtt or .srt, never .json. Reads nothing: the caller opens the real path itself.
	 *
	 * The MIME check here is attachment_path()'s (any transcript type, text/plain included): it
	 * doesn't pair the type with the extension. Callers must check that themselves (a .vtt is
	 * text/vtt, an .srt text/plain), as TrackPolicy::file() does.
	 *
	 * @param int|null $owner the user who must be able to `read_post` it; null: it must be publicly viewable
	 * @return array{0: ?string, 1: string} [real path, ''] or [null, 'not_found' | 'private']
	 */
	public static function vet_attachment( int $id, ?int $owner ): array {
		if ( $id <= 0 ) {
			return array( null, 'not_found' );
		}
		return self::attachment_path( $id, $owner, self::TRACK_NAME );
	}

	/** A cached document, rebuilt and re-checked by from_array(); null for anything else. */
	private static function cached( mixed $hit ): ?Transcript {
		return is_array( $hit ) ? Transcript::from_array( $hit, is_string( $hit['source'] ?? null ) ? $hit['source'] : 'json' ) : null;
	}

	/** Whether $owner (null: anyone) may read this media library file as a transcript or captions. */
	public static function attachment_readable( int $id, ?int $owner ): bool {
		return null !== self::attachment_path( $id, $owner )[0];
	}

	/**
	 * A real attachment with a transcript MIME type, not trashed (nor its parent) or private,
	 * readable by $owner when one is named and publicly viewable when not, whose file passes
	 * inside_uploads() (named as $names allows: a transcript's .json or .vtt unless told otherwise).
	 *
	 * @return array{0: ?string, 1: string} [real path, ''] or [null, error code]
	 */
	private static function attachment_path( int $id, ?int $owner, string $names = self::TRANSCRIPT_NAME ): array {
		if ( 'attachment' !== get_post_type( $id ) || ! in_array( get_post_mime_type( $id ), self::MIMES, true ) ) {
			return array( null, 'not_found' );
		}
		// get_post_status() gives an "inherit" attachment its parent's status, but for a trashed
		// parent the status it had before the trash: so ask about the parent too.
		$status = get_post_status( $id );
		$parent = (int) wp_get_post_parent_id( $id );
		if ( in_array( $status, array( 'trash', 'private' ), true ) || ( $parent > 0 && 'trash' === get_post_status( $parent ) ) ) {
			return array( null, 'private' );
		}
		$allowed = null === $owner
			? is_string( $status ) && is_post_status_viewable( $status ) // a draft, pending or future parent: no
			: user_can( $owner, 'read_post', $id );
		if ( ! $allowed ) {
			return array( null, 'private' );
		}
		$file = get_attached_file( $id );
		return is_string( $file ) ? self::inside_uploads( $file, $names ) : array( null, 'not_found' );
	}

	/**
	 * For a URL under this site's uploads, on the uploads, home or site URL's host (http or https,
	 * any case of scheme and host, a default port or none, a root dot or none; the query and
	 * fragment ignored): its decoded path relative to the uploads folder. False for any other URL
	 * on those hosts, or one that isn't a plain path to a .json or .vtt file: fetching it would be
	 * a request to this site. Null for a URL elsewhere.
	 */
	private static function upload_relative( string $url ): string|false|null {
		$here = self::origin_and_path( self::bare( $url ) );
		if ( null === $here ) {
			return null;
		}
		$base = self::origin_and_path( self::bare( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) ) );
		$ours = array( $base[0] ?? null );
		foreach ( array( home_url(), site_url() ) as $site ) {
			$ours[] = self::origin_and_path( self::bare( (string) $site ) )[0] ?? null;
		}
		if ( ! in_array( $here[0], $ours, true ) ) {
			return null;
		}
		$prefix = null === $base ? null : rtrim( $base[1], '/' ) . '/';
		if ( null === $prefix || ! str_starts_with( $here[1], $prefix ) ) {
			return false;
		}
		$raw = substr( $here[1], strlen( $prefix ) );
		// Raw: printable, no backslash, and no encoded separator or NUL (which decoding would make real).
		if ( preg_match( '/[\x00-\x20\x7F\\\\]|%(?:2f|5c|00)/i', $raw ) ) {
			return false;
		}
		$rel = rawurldecode( $raw );
		// Decoded: still no control byte, backslash, colon (a drive or a stream wrapper) or "%" (double encoding).
		if ( ! mb_check_encoding( $rel, 'UTF-8' ) || preg_match( '/[\x00-\x1F\x7F\\\\:%]/', $rel ) ) {
			return false;
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '' === $segment || str_starts_with( $segment, '.' ) ) { // "", ".", ".." and hidden names
				return false;
			}
		}
		return self::transcript_name( $rel ) ? $rel : false;
	}

	/** A URL without its query and fragment. */
	private static function bare( string $url ): string {
		return (string) preg_replace( '/[?#].*/s', '', $url );
	}

	/**
	 * [lower-case "host[:port]" without a default port, path] of an http(s) URL; null otherwise.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function origin_and_path( string $url ): ?array {
		if ( ! preg_match( '#^(https?)://([^/?\#]*)(/[^?\#]*)?$#iD', $url, $m ) ) {
			return null;
		}
		$authority = strtolower( $m[2] );
		$authority = (string) preg_replace( '/:' . ( 'https' === strtolower( $m[1] ) ? '443' : '80' ) . '$/D', '', $authority );
		$authority = (string) preg_replace( '/\.(?=(?::\d+)?$)/D', '', $authority ); // "site.test." is site.test
		return '' === $authority ? null : array( $authority, $m[3] ?? '' );
	}

	/**
	 * A real path inside the real uploads folder, to a regular .json or .vtt file (or as $names
	 * allows) that isn't private. Not cached: it's a few stats.
	 *
	 * @return array{0: ?string, 1: string} [real path, ''] or [null, 'not_found' | 'private']
	 */
	private static function inside_uploads( string $path, string $names = self::TRANSCRIPT_NAME ): array {
		$missing = array( null, 'not_found' );
		// realpath() throws on NUL; "phar://" and other wrappers never belong here.
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '://' ) || ! self::transcript_name( $path, $names ) ) {
			return $missing;
		}
		$root = realpath( self::basedir() );
		$real = realpath( $path );
		if ( ! $root || ! $real || ! is_file( $real ) || ! self::transcript_name( $real, $names ) ) {
			return $missing;
		}
		$root = rtrim( $root, '/\\' );
		if ( ! str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) ) {
			return $missing;
		}
		// Case-insensitive: on APFS or NTFS, uploads/Sites/2 is uploads/sites/2.
		$rel = strtolower( str_replace( '\\', '/', substr( $real, strlen( $root ) + 1 ) ) );
		// On a network's main site, uploads/sites/<id> belongs to another site.
		if ( is_multisite() && str_starts_with( $rel, 'sites/' ) ) {
			return $missing;
		}
		/**
		 * Folders under uploads, relative to it, whose files Cueflag never reads: they hold files
		 * the web server is told not to serve, as on nginx, which ignores .htaccess.
		 *
		 * @param list<string> $dirs
		 */
		$dirs    = apply_filters( 'cueflag_private_upload_dirs', array( 'woocommerce_uploads', 'edd' ) );
		$private = false;
		foreach ( is_array( $dirs ) ? $dirs : array() as $dir ) {
			$dir = is_string( $dir ) ? strtolower( trim( str_replace( '\\', '/', $dir ), '/' ) ) : '';
			if ( '' !== $dir && str_starts_with( $rel, $dir . '/' ) ) {
				$private = true;
				break;
			}
		}
		// Every folder from the file's own up to the WordPress root (Apache applies them all), or
		// up to the uploads root when uploads live outside it.
		$abs  = realpath( ABSPATH );
		$abs  = $abs ? rtrim( $abs, '/\\' ) : '';
		$stop = '' !== $abs && str_starts_with( $root . DIRECTORY_SEPARATOR, $abs . DIRECTORY_SEPARATOR ) ? $abs : $root;
		// The URL path a RedirectMatch sees: the uploads URL's path, then the file's path in uploads.
		$url_path = rtrim( self::origin_and_path( self::bare( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) ) )[1] ?? '', '/' )
			. '/' . str_replace( '\\', '/', substr( $real, strlen( $root ) + 1 ) );
		for ( $dir = dirname( $real ); ! $private && strlen( $dir ) >= strlen( $stop ); $dir = dirname( $dir ) ) {
			$private = self::denies( $dir . DIRECTORY_SEPARATOR . '.htaccess', $real, strlen( $dir ) >= strlen( $root ), $url_path );
			if ( $dir === $stop || dirname( $dir ) === $dir ) {
				break;
			}
		}
		/**
		 * Whether Cueflag treats a file under uploads as private (never read, error "private"),
		 * after its own checks: a private upload folder, or an .htaccess rule. Return false to
		 * read a file those checks refused (say, a folder whose rule only blocks hotlinking), or
		 * true to refuse one they allowed (say, a folder nginx denies).
		 *
		 * @param bool   $private   what Cueflag's checks decided
		 * @param string $real_path the file's real path, inside uploads
		 */
		if ( (bool) apply_filters( 'cueflag_upload_is_private', $private, $real ) ) {
			return array( null, 'private' );
		}
		return array( $real, '' );
	}

	/**
	 * Whether an .htaccess may keep anyone from reading $name.
	 *
	 * In the uploads tree ($in_uploads) it fails closed: Apache's access rules are too many to
	 * evaluate, so any rule that isn't "everyone may read" counts. Ignored: comment lines, and
	 * <Files>/<FilesMatch> blocks whose pattern $name doesn't match (security plugins deny *.php
	 * in uploads that way, which mustn't hide transcripts). Counted: any Require but "Require all
	 * granted"; any Deny, Order or Satisfy; any Allow but "Allow from all"; any Auth* directive;
	 * any RewriteRule; a line continued with "\"; an .htaccess past the read cap or that can't be
	 * read; and a <Files> pattern PHP can't compile.
	 *
	 * Above uploads (wp-content, the WordPress root) a rule that isn't scoped to files gates the
	 * page that shows the transcript as well (a staging site behind Basic auth, say), so the
	 * transcript is no more private than the page. There only these count:
	 * - the same rules inside a <Files>/<FilesMatch> block that the file matches (RewriteRule
	 *   aside: every WordPress root has permalink rules);
	 * - a rule aimed at a path that mentions uploads: <If>, SetEnvIf*, RewriteCond or Redirect
	 *   (membership plugins gate uploads with these). A RewriteRule or RedirectMatch is tested
	 *   against the file's own path, so "deny *.php under uploads" (this site's security plugin)
	 *   doesn't hide transcripts; one negated or that PHP can't compile counts. Rewrite rules that
	 *   can't keep the file from anyone are skipped in the exact shapes rewrites() lists (page
	 *   caches, a same-path HTTPS redirect, request-wide refusals, multisite's real-file guard).
	 *
	 * @param string $real     the file's real path
	 * @param string $url_path the path in its URL, as RedirectMatch sees it
	 */
	private static function denies( string $htaccess, string $real, bool $in_uploads, string $url_path ): bool {
		$name = basename( $real );
		if ( ! is_file( $htaccess ) ) {
			return false;
		}
		$text = @file_get_contents( $htaccess, false, null, 0, self::HTACCESS + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_string( $text ) || strlen( $text ) > self::HTACCESS ) {
			return $in_uploads;
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		// Apache joins a continued line before it looks for comments, so check the raw text.
		if ( $in_uploads && preg_match( '/\\\\[ \t]*$/m', $text ) ) {
			return true;
		}
		// Above uploads, join them as Apache does (trailing blanks and the backslash dropped), so a
		// comment ending in "\" swallows the next line here too.
		$text   = $in_uploads ? $text : (string) preg_replace( '/\\\\[ \t]*\n/', '', $text );
		$text   = (string) preg_replace( '/^[ \t]*#.*$/m', '', $text );
		$scoped = ''; // the bodies of the blocks that match $name
		$merged = false; // whether a block that matches $name holds a rewrite directive
		$text   = (string) preg_replace_callback(
			'#<(Files(?:Match)?)[ \t]+([^>\n]*)>(.*?)</\1[ \t]*>#is',
			static function ( array $m ) use ( $name, &$scoped, &$merged ): string {
				$arg   = trim( $m[2] );
				$regex = 0 === strcasecmp( $m[1], 'FilesMatch' );
				if ( ! $regex && str_starts_with( $arg, '~' ) ) {
					$regex = true;
					$arg   = ltrim( substr( $arg, 1 ) );
				}
				$arg = trim( $arg, "\"'" );
				if ( $regex ) {
					$hit     = @preg_match( '#' . str_replace( '#', '\#', $arg ) . '#', $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$applies = 1 === $hit || false === $hit;
				} else {
					$applies = fnmatch( $arg, $name );
				}
				if ( ! $applies ) {
					return '';
				}
				$scoped .= "\n" . $m[3] . "\n";
				$merged  = $merged || 1 === preg_match( '/^[ \t]*rewrite/im', $m[3] );
				return $m[3];
			},
			$text
		);
		// A RewriteRule matches the path below this .htaccess's folder.
		$below = str_replace( '\\', '/', substr( $real, strlen( dirname( $htaccess ) ) + 1 ) );
		// Apache merges <Files*>, <If>, <ElseIf>, <Else> and <Limit*> sections after the folder's own
		// rules, and their rewrite rules replace the folder's: then no rule order can be trusted.
		$ordered = ! $merged && ! preg_match( '/^[ \t]*<(?:if|elseif|else|limit|limitexcept)(?=[\s>])/im', $text );
		if ( self::rewrites( $text, $below, $in_uploads, $url_path, $ordered ) ) {
			return true;
		}
		if ( ! $in_uploads ) {
			if ( self::aims_at_uploads( $text, $url_path ) ) {
				return true;
			}
			$text = $scoped;
		}
		$rules = array(
			'/^[ \t]*require\b(?![ \t]+all[ \t]+granted[ \t]*$)/im',
			'/^[ \t]*(?:deny|order|satisfy)\b/im',
			'/^[ \t]*allow\b(?![ \t]+from[ \t]+all[ \t]*$)/im',
			'/^[ \t]*auth\w*\b/im',
		);
		if ( $in_uploads ) {
			$rules[] = '/^[ \t]*redirect(?:match|permanent|temp)?\b/im';
		}
		foreach ( $rules as $rule ) {
			if ( preg_match( $rule, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a RewriteRule, outside <Files> blocks the file doesn't match, may act on it. Each
	 * rule is tested against $below (the file's path below the .htaccess's folder), with its NC
	 * flag; a negated pattern, or one PHP can't compile, may. Skipped: a rule bound (with no [OR])
	 * to a "!-f" (or "!-F") test of the requested file itself, %{REQUEST_FILENAME} or
	 * %{DOCUMENT_ROOT}[/]%{REQUEST_URI}, which never applies to a real file (WordPress's permalink
	 * rules); a "!-f" of any other path (a derived .webp, an "unlocked" copy) is no such skip, so
	 * that rule is tested like the rest. Also skipped: a "-" rule that only sets flags such as E=
	 * (no F, G or R) and doesn't mention uploads, such as WordPress's HTTP_AUTHORIZATION rule,
	 * which serves every request alike. Only in an .htaccess above uploads ($in_uploads false),
	 * also skipped, each recognised only in the exact shape its method describes:
	 * - a page cache's static-file rule (serves_cached_copy(): xSpeed, WP Super Cache, WP Rocket,
	 *   W3 Total Cache);
	 * - a redirect to the same path on this site over HTTPS (redirects_to_same_path());
	 * - a refusal that depends only on what the request carries (refuses_request_wide(): Solid
	 *   Security's banned user agents and request filters);
	 * - WordPress multisite's "-f [OR] -d" then "^ - [L]" (stops_for_real_files()), and with it
	 *   every rule after it, which a real file never reaches; only when $ordered (no section
	 *   that Apache merges later holds rewrite rules), the rule and its conditions sit in no
	 *   section but <IfModule mod_rewrite.c> (one Apache may not load could hold it), and no
	 *   earlier rule's S= skip, or a C chain into it, could jump over it.
	 * A RewriteCond counts only through the rule it binds to; a rule that can't be read counts.
	 *
	 * @param string $url_path the path in the file's URL, as %{REQUEST_URI} holds it
	 * @param bool   $ordered  whether Apache runs this file's rewrite rules in file order
	 */
	private static function rewrites( string $text, string $below, bool $in_uploads, string $url_path, bool $ordered = false ): bool {
		$rules = self::rewrite_rules( $text );
		if ( null === $rules ) {
			return true; // a rule we can't read
		}
		foreach ( $rules as $i => [ 'line' => $line, 'args' => $args, 'flags' => $flags, 'bound' => $bound, 'plain' => $plain ] ) {
			$or       = false;
			$not_file = false;
			foreach ( $bound as $c ) {
				$or       = $or || (bool) array_intersect( isset( $c[2] ) ? self::flags( $c[2] ) : array(), array( 'OR', 'ORNEXT' ) );
				$not_file = $not_file || self::tests_requested_file_missing( $c );
			}
			if ( $not_file && ! $or ) {
				continue;
			}
			if ( ! $in_uploads ) {
				if ( ! $or && self::serves_cached_copy( $args, $flags, $bound, $line, array_slice( $rules, 0, $i ), $text, $url_path ) ) {
					continue;
				}
				if ( $ordered && $plain && self::stops_for_real_files( $args, $flags, $bound ) && ! self::may_be_passed_over( $rules, $i ) ) {
					return false; // a real file never reaches a rule after WordPress's "-f [OR] -d → ^ - [L]"
				}
				if ( self::redirects_to_same_path( $args, $below, $url_path ) || self::refuses_request_wide( $args, $flags, $bound, $below, $url_path ) ) {
					continue;
				}
			}
			$acts = array_intersect( $flags, array( 'F', 'FORBIDDEN', 'G', 'GONE', 'R', 'REDIRECT' ) );
			if ( '-' === ( $args[1] ?? '-' ) && ! $acts && false === stripos( $line, 'uploads' ) ) {
				continue;
			}
			if ( self::may_match( $args[0], $below, (bool) array_intersect( $flags, array( 'NC', 'NOCASE' ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The RewriteRules in $text, in order, each with the RewriteConds bound to it, and "plain"
	 * when the rule and its conditions sit in no section but <IfModule mod_rewrite.c>; null if a
	 * rule has no pattern.
	 *
	 * @return list<array{line: string, args: list<string>, flags: list<string>, bound: list<list<string>>, plain: bool}>|null
	 */
	private static function rewrite_rules( string $text ): ?array {
		$rules    = array();
		$conds    = array();
		$sections = array(); // for each open section, whether it's <IfModule mod_rewrite.c>
		$plain    = true;    // whether the conditions so far are outside other sections
		foreach ( explode( "\n", $text ) as $line ) {
			if ( preg_match( '#^[ \t]*</#', $line ) ) {
				array_pop( $sections );
				continue;
			}
			if ( preg_match( '#^[ \t]*<#', $line ) ) {
				$sections[] = (bool) preg_match( '#^[ \t]*<ifmodule[ \t]+mod_rewrite\.c[ \t]*>[ \t]*$#i', $line );
				continue;
			}
			if ( ! preg_match( '/^[ \t]*(rewrite(?:rule|cond))\b(.*)$/i', $line, $m ) ) {
				continue;
			}
			$here = ! in_array( false, $sections, true );
			$args = self::rewrite_args( $m[2] );
			if ( 0 === strcasecmp( $m[1], 'RewriteCond' ) ) {
				$conds[] = $args;
				$plain   = $plain && $here;
				continue;
			}
			if ( ! isset( $args[0] ) ) {
				return null;
			}
			$rules[] = array(
				'line'  => $line,
				'args'  => $args,
				'flags' => isset( $args[2] ) && str_starts_with( $args[2], '[' ) ? self::flags( $args[2] ) : array(),
				'bound' => $conds,
				'plain' => $plain && $here,
			);
			$conds   = array();
			$plain   = true;
		}
		return $rules;
	}

	/**
	 * Whether a RewriteCond is "!-f" (or "!-F") of the requested file itself (names_requested_file()).
	 *
	 * @param list<string> $cond the condition's arguments
	 */
	private static function tests_requested_file_missing( array $cond ): bool {
		return in_array( $cond[1] ?? '', array( '!-f', '!-F' ), true ) && self::names_requested_file( $cond[0] ?? '' );
	}

	/**
	 * Whether a RewriteCond's test string is the requested file: %{REQUEST_FILENAME},
	 * %{SCRIPT_FILENAME} (the same value), or %{DOCUMENT_ROOT} then %{REQUEST_URI}, with or without
	 * a "/" between them. Variable names are case-sensitive in Apache; any other spelling isn't.
	 */
	private static function names_requested_file( string $test ): bool {
		return (bool) preg_match( '#^(?:%\{(?:REQUEST|SCRIPT)_FILENAME\}|%\{DOCUMENT_ROOT\}/?%\{REQUEST_URI\})$#D', $test );
	}

	/**
	 * Whether a RewriteRule only serves a page cache's static copy of a page, as xSpeed Cache's,
	 * WP Rocket's and W3 Total Cache's do: it applies only when that copy exists, and a page cache
	 * never writes one at an uploaded file's path. Only asked of an .htaccess above uploads. All
	 * of these must hold, or the rule counts:
	 * - its pattern matches every request: "^", ".*", "^.*", "^(.*)" or "^(.*)$" (xSpeed's "^",
	 *   WP Super Cache's "^(.*)"), so it was never written to pick out some files;
	 * - an internal rewrite whose flags are only L, END, E, NC, NS, NE or QS* (no F, G, R, P, H,
	 *   C...), and whose line doesn't mention uploads;
	 * - its target is a path under the content folder's cache/ (wp-content/cache/, or the folder
	 *   content_url() names), with no "." or ".." segment and no query, ending .html, .htm or .xml
	 *   then, in any order, any number of %{ENV:NAME} and at most one .gz or .br (WP Rocket's
	 *   ".html%{ENV:WPR_ENC}"); %{ENV:NAME} may also sit inside the path (W3TC's
	 *   "_index%{ENV:W3TC_SSL}"), but never as a whole segment ("/%{ENV:X}/"), which could name
	 *   any folder;
	 * - its target is named by the request: a %N, $N or %{REQUEST_URI}, or an %{ENV:NAME} that the
	 *   rules before it set to the request's path (path_env(), W3 Total Cache 2.10+'s
	 *   W3TC_URI_PATH_SLASH);
	 * - its last bound condition (none [OR], checked by the caller) is a "-f" test of that same
	 *   target, written the same way, %{DOCUMENT_ROOT} first or not.
	 *
	 * @param list<string>       $args    the rule's arguments
	 * @param list<string>       $flags   its flags
	 * @param list<list<string>> $bound   the conditions bound to it
	 * @param list<array>        $earlier the rules before it in this .htaccess (rewrite_rules())
	 */
	private static function serves_cached_copy( array $args, array $flags, array $bound, string $line, array $earlier, string $text, string $url_path ): bool {
		$target = $args[1] ?? '-';
		$quiet  = array( 'L', 'LAST', 'END', 'E', 'ENV', 'NC', 'NOCASE', 'NS', 'NOSUBREQ', 'NE', 'NOESCAPE', 'QSA', 'QSAPPEND', 'QSD', 'QSDISCARD' );
		if ( ! in_array( $args[0] ?? '', array( '^', '.*', '^.*', '^(.*)', '^(.*)$' ), true )
			|| isset( $args[3] ) || ( isset( $args[2] ) && ! str_starts_with( $args[2], '[' ) ) || array_diff( $flags, $quiet )
			|| false !== stripos( $line, 'uploads' )
			|| ! preg_match( '#^/[^?\s]*?\.(?:html?|xml)((?:%\{ENV:[A-Za-z0-9_]+\}|\.(?:gz|br))*)$#iD', $target, $end )
			|| preg_match_all( '/\.(?:gz|br)/i', $end[1] ) > 1
			|| preg_match( '#/(?:%\{ENV:[^}]*\})+(?:/|$)#', $target )
			|| preg_match( '#/\.\.?(?:/|$)#', $target ) ) {
			return false;
		}
		if ( ! preg_match( '/%\d|\$\d|%\{REQUEST_URI\}/', $target ) ) {
			$path  = ltrim( $url_path, '/' );
			$named = false;
			preg_match_all( '/%\{ENV:([A-Za-z0-9_]+)\}/', $target, $envs );
			foreach ( array_unique( $envs[1] ) as $env ) {
				$value = self::path_env( $env, $earlier, $text, $url_path );
				if ( '' !== $path && null !== $value && str_contains( $value, $path ) ) {
					$named = true;
					break;
				}
			}
			if ( ! $named ) {
				return false;
			}
		}
		if ( ! str_starts_with( $target, '/wp-content/cache/' ) ) {
			$content = function_exists( 'content_url' ) ? rtrim( self::origin_and_path( self::bare( (string) content_url() ) )[1] ?? '', '/' ) : '';
			if ( '' === $content || ! str_starts_with( $target, $content . '/cache/' ) ) {
				return false;
			}
		}
		$last = end( $bound );
		if ( ! is_array( $last ) || '-f' !== ( $last[1] ?? '' ) ) {
			return false;
		}
		$tested = $last[0];
		if ( str_starts_with( $tested, '%{DOCUMENT_ROOT}' ) ) {
			$tested = '/' . ltrim( substr( $tested, strlen( '%{DOCUMENT_ROOT}' ) ), '/' );
		}
		return $tested === $target;
	}

	/**
	 * The value $rules (a page cache's, in order) give %{ENV:$name} for a request for $url_path,
	 * when only quiet rules set it from the request's path, as W3 Total Cache 2.10+ sets
	 * W3TC_URI_PATH_SLASH (from W3TC_REQUEST_URI, itself from %{REQUEST_URI}); null when it may be
	 * anything else. Every rule that sets $name (with E= or ENV=) must:
	 * - be "-" on every path ("^", ".*" or "^.*") with only E/ENV flags, setting it to "", "%N" or
	 *   "%N/";
	 * - be bound (no [OR]) only to conditions on %{REQUEST_URI} or on another such variable (as
	 *   the rules before this one set it), each a regex (negated or not, NC allowed) PHP
	 *   compiles; %N is the last condition's group N;
	 * - not be one an earlier rule's S= skip or C chain could pass over.
	 * Those whose conditions the request meets apply in order. Names are compared without case,
	 * as Apache's environment table does. Null too when no rule sets it, one unsets it, the
	 * request meets none, or a SetEnv, SetEnvIf*, UnsetEnv, PassEnv or BrowserMatch* line names it.
	 *
	 * @param list<array> $rules rewrite_rules() entries
	 */
	private static function path_env( string $name, array $rules, string $text, string $url_path, int $depth = 0 ): ?string {
		if ( $depth > 2 || preg_match( '/^[ \t]*(?:setenv\w*|unsetenv|passenv|browsermatch\w*)\b[^\n]*\b' . preg_quote( $name, '/' ) . '\b/im', $text ) ) {
			return null;
		}
		$value = null;
		$seen  = false;
		foreach ( $rules as $j => [ 'args' => $args, 'flags' => $flags, 'bound' => $bound ] ) {
			$sets = null;
			foreach ( self::flag_pairs( $args[2] ?? '' ) as [ $flag, $arg ] ) {
				if ( ! in_array( $flag, array( 'E', 'ENV' ), true ) || null === $arg ) {
					continue;
				}
				if ( 0 === strcasecmp( '!' . $name, $arg ) ) {
					return null;
				}
				[ $var, $val ] = array_pad( explode( ':', $arg, 2 ), 2, '' );
				if ( 0 === strcasecmp( $var, $name ) ) {
					if ( null !== $sets || ! preg_match( '#^(?:%[1-9]/?)?$#D', $val ) ) {
						return null;
					}
					$sets = $val;
				}
			}
			if ( null === $sets ) {
				continue;
			}
			$seen = true;
			if ( '-' !== ( $args[1] ?? '' ) || isset( $args[3] ) || ! in_array( $args[0], array( '^', '.*', '^.*' ), true ) || array_diff( $flags, array( 'E', 'ENV' ) )
				|| self::may_be_passed_over( $rules, $j ) ) {
				return null;
			}
			$tests = array();
			foreach ( $bound as $c ) {
				$pattern = $c[1] ?? '';
				$negated = str_starts_with( $pattern, '!' );
				$pattern = $negated ? substr( $pattern, 1 ) : $pattern;
				$cflags  = isset( $c[2] ) ? self::flags( $c[2] ) : array();
				if ( isset( $c[3] ) || array_diff( $cflags, array( 'NC', 'NOCASE' ) ) || '' === $pattern || preg_match( '/^[-=<>]/', $pattern ) ) {
					return null;
				}
				if ( '%{REQUEST_URI}' === ( $c[0] ?? '' ) ) {
					$subject = $url_path;
				} elseif ( preg_match( '/^%\{ENV:([A-Za-z0-9_]+)\}$/D', $c[0] ?? '', $e ) && 0 !== strcasecmp( $e[1], $name ) ) {
					$subject = self::path_env( $e[1], array_slice( $rules, 0, $j ), $text, $url_path, $depth + 1 ); // as Apache sees it at this rule
				} else {
					return null;
				}
				if ( null === $subject ) {
					return null;
				}
				$tests[] = array( '#' . str_replace( '#', '\#', $pattern ) . '#' . ( $cflags ? 'i' : '' ), $negated, $subject );
			}
			$groups = array();
			foreach ( $tests as [ $regex, $negated, $subject ] ) {
				$hit = @preg_match( $regex, $subject, $groups ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $hit ) {
					return null;
				}
				if ( ( 1 === $hit ) === $negated ) {
					continue 2; // the request doesn't meet this rule's conditions
				}
				// A negated condition that holds didn't match, so $groups is empty: Apache's %N too.
			}
			$value = (string) preg_replace_callback( '/%([1-9])/', static fn( array $g ): string => (string) ( $groups[ (int) $g[1] ] ?? '' ), $sets );
		}
		return $seen ? $value : null;
	}

	/**
	 * Whether a RewriteRule is WordPress multisite's guard, "-f [OR] -d" of the requested file then
	 * "^ - [L]": in per-directory context it ends the pass for any file that exists without
	 * rewriting it, so no later rule in that .htaccess ever applies to an uploaded file. All of
	 * these must hold, or it's tested like any rule:
	 * - its target is "-", its flags only L or END (and NC), with L or END;
	 * - its pattern is "^", ".", ".*" or "^.*";
	 * - one or two bound conditions, each "-f" or "-d" (not negated, flags only OR and NC) of
	 *   %{REQUEST_FILENAME} or %{SCRIPT_FILENAME} (not %{DOCUMENT_ROOT}%{REQUEST_URI}, which
	 *   needn't be the file under an Alias or a subdirectory install), at least one "-f", every
	 *   one but the last [OR].
	 *
	 * @param list<string>       $args  the rule's arguments
	 * @param list<string>       $flags its flags
	 * @param list<list<string>> $bound the conditions bound to it
	 */
	private static function stops_for_real_files( array $args, array $flags, array $bound ): bool {
		$n = count( $bound );
		if ( '-' !== ( $args[1] ?? '' ) || isset( $args[3] ) || ! in_array( $args[0], array( '^', '.', '.*', '^.*' ), true )
			|| array_diff( $flags, array( 'L', 'LAST', 'END', 'NC', 'NOCASE' ) ) || ! array_intersect( $flags, array( 'L', 'LAST', 'END' ) )
			|| $n < 1 || $n > 2 ) {
			return false;
		}
		$file = false;
		foreach ( array_values( $bound ) as $k => $c ) {
			$cflags = isset( $c[2] ) ? self::flags( $c[2] ) : array();
			if ( ! in_array( $c[1] ?? '', array( '-f', '-d' ), true ) || ! in_array( $c[0] ?? '', array( '%{REQUEST_FILENAME}', '%{SCRIPT_FILENAME}' ), true ) || isset( $c[3] )
				|| array_diff( $cflags, array( 'OR', 'ORNEXT', 'NC', 'NOCASE' ) )
				|| ( $k < $n - 1 && ! array_intersect( $cflags, array( 'OR', 'ORNEXT' ) ) ) ) {
				return false;
			}
			$file = $file || '-f' === $c[1];
		}
		return $file;
	}

	/**
	 * Whether Apache may never reach rule $at: an earlier rule's S=N (skip) could jump over it, or
	 * the rule before it is chained (C) and could fail.
	 *
	 * @param list<array> $rules rewrite_rules() entries
	 */
	private static function may_be_passed_over( array $rules, int $at ): bool {
		for ( $i = 0; $i < $at; $i++ ) {
			foreach ( self::flag_pairs( $rules[ $i ]['args'][2] ?? '' ) as [ $flag, $arg ] ) {
				if ( in_array( $flag, array( 'S', 'SKIP' ), true ) && ( ! preg_match( '/^\d+$/D', (string) $arg ) || $i + (int) $arg >= $at ) ) {
					return true;
				}
				if ( $i === $at - 1 && in_array( $flag, array( 'C', 'CHAIN' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a RewriteRule only redirects to the same path on this site over HTTPS, as Really
	 * Simple Security's (and many hand-written) rules do: a visitor reaches the same file one hop
	 * later. Its conditions don't matter. All of these must hold, or the rule counts:
	 * - its pattern matches every path: "^", ".*", "^.*", "^(.*)", "^(.*)$", "(.*)" or "(.*)$";
	 * - its flags are only R (bare, 301, 302, 303, 307, 308, permanent, temp or seeother), L, END,
	 *   NC, NE, QSA and QSD, with R and with L or END (without them Apache goes on to the next
	 *   rules with the redirect pending);
	 * - its target is "https://", a host, then %{REQUEST_URI}, or "/$1" when the pattern captures
	 *   the whole path and this .htaccess sits at the site's URL root (the file's URL path is "/"
	 *   then its path below this folder);
	 * - the host is %{HTTP_HOST}, %{SERVER_NAME}, or (any case, a root dot or none) the host of
	 *   home_url(), site_url() or the uploads URL, without a port.
	 *
	 * @param list<string> $args the rule's arguments
	 */
	private static function redirects_to_same_path( array $args, string $below, string $url_path ): bool {
		$pattern = $args[0] ?? '';
		if ( ! in_array( $pattern, array( '^', '.*', '^.*', '^(.*)', '^(.*)$', '(.*)', '(.*)$' ), true ) || isset( $args[3] ) || ! str_starts_with( $args[2] ?? '', '[' ) ) {
			return false;
		}
		$redirect = false;
		$last     = false;
		foreach ( self::flag_pairs( $args[2] ) as [ $flag, $arg ] ) {
			$last = $last || in_array( $flag, array( 'L', 'LAST', 'END' ), true );
			if ( in_array( $flag, array( 'R', 'REDIRECT' ), true ) ) {
				if ( null !== $arg && ! preg_match( '/^(?:30[12378]|permanent|temp|seeother)$/iD', $arg ) ) {
					return false;
				}
				$redirect = true;
			} elseif ( null !== $arg || ! in_array( $flag, array( 'L', 'LAST', 'END', 'NC', 'NOCASE', 'NE', 'NOESCAPE', 'QSA', 'QSAPPEND', 'QSD', 'QSDISCARD' ), true ) ) {
				return false;
			}
		}
		if ( ! $redirect || ! $last || ! preg_match( '#^(?i:https)://([A-Za-z0-9.-]+|%\{(?:HTTP_HOST|SERVER_NAME)\})(%\{REQUEST_URI\}|/\$1)$#D', $args[1] ?? '', $m ) ) {
			return false;
		}
		if ( '/$1' === $m[2] && ( ! str_contains( $pattern, '(.*)' ) || '/' . $below !== $url_path ) ) {
			return false;
		}
		if ( str_starts_with( $m[1], '%' ) ) {
			return true;
		}
		$host = self::origin_and_path( 'https://' . $m[1] )[0] ?? null;
		foreach ( array( home_url(), site_url(), (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) ) as $ours ) {
			if ( null !== $host && ( self::origin_and_path( self::bare( (string) $ours ) )[0] ?? null ) === $host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a RewriteRule refuses requests only for what they carry, as Solid Security's banned
	 * user agents and request filters do: the page that shows the transcript is refused alike. All
	 * of these must hold, or the rule counts:
	 * - its pattern matches every path: "^", ".*", "^.*", "^(.*)", "^(.*)$", "(.*)" or "(.*)$";
	 * - its target is "-" and its flags only F (or FORBIDDEN), L and NC, with F;
	 * - it has at least one condition, and every one (OR or AND; flags only OR, NC and NV) tests
	 *   %{QUERY_STRING}, %{REQUEST_METHOD}, %{HTTP_USER_AGENT}, %{REMOTE_ADDR}, %{REMOTE_HOST} or
	 *   %{HTTP:X-Forwarded-For} (spelled so: Apache's names are case-sensitive), or is
	 *   %{REQUEST_URI} with a regex, not negated, that can't match the file's URL path (Q14).
	 * HTTP_COOKIE, HTTP_REFERER, THE_REQUEST, REQUEST_FILENAME or anything else: it counts.
	 * And the site's pages (home_url()'s path) must be under this .htaccess's folder, or the
	 * rule refuses the file without refusing the page (an address allowlist in wp-content/).
	 *
	 * @param list<string>       $args  the rule's arguments
	 * @param list<string>       $flags its flags
	 * @param list<list<string>> $bound the conditions bound to it
	 */
	private static function refuses_request_wide( array $args, array $flags, array $bound, string $below, string $url_path ): bool {
		$folder = str_ends_with( $url_path, '/' . $below ) ? substr( $url_path, 0, -strlen( '/' . $below ) ) : null;
		$home   = self::origin_and_path( self::bare( (string) home_url() ) )[1] ?? null;
		if ( null === $folder || null === $home || ! str_starts_with( rtrim( $home, '/' ) . '/', $folder . '/' ) ) {
			return false;
		}
		if ( ! in_array( $args[0] ?? '', array( '^', '.*', '^.*', '^(.*)', '^(.*)$', '(.*)', '(.*)$' ), true ) || '-' !== ( $args[1] ?? '' ) || isset( $args[3] )
			|| ! str_starts_with( $args[2] ?? '', '[' ) || ! array_intersect( $flags, array( 'F', 'FORBIDDEN' ) ) || ! $bound ) {
			return false;
		}
		foreach ( self::flag_pairs( $args[2] ) as [ $flag, $arg ] ) {
			if ( null !== $arg || ! in_array( $flag, array( 'F', 'FORBIDDEN', 'L', 'LAST', 'NC', 'NOCASE' ), true ) ) {
				return false;
			}
		}
		$wide = array( '%{QUERY_STRING}', '%{REQUEST_METHOD}', '%{HTTP_USER_AGENT}', '%{REMOTE_ADDR}', '%{REMOTE_HOST}', '%{HTTP:X-Forwarded-For}' );
		foreach ( $bound as $c ) {
			$cflags = isset( $c[2] ) ? self::flags( $c[2] ) : array();
			if ( isset( $c[3] ) || array_diff( $cflags, array( 'OR', 'ORNEXT', 'NC', 'NOCASE', 'NV', 'NOVARY' ) ) ) {
				return false;
			}
			$pattern = $c[1] ?? '';
			if ( in_array( $c[0] ?? '', $wide, true ) ) {
				continue;
			}
			if ( '%{REQUEST_URI}' !== ( $c[0] ?? '' ) || '' === $pattern || preg_match( '/^[-=<>!]/', $pattern )
				|| self::may_match( $pattern, $url_path, (bool) array_intersect( $cflags, array( 'NC', 'NOCASE' ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A rewrite directive's arguments, quoted ones (which may hold spaces) unquoted. As in Apache,
	 * a backslash keeps the next character, a space included, in the argument (Solid Security's
	 * "^Evil\ Scraper"); the backslash stays, as the regex needs it.
	 *
	 * @return list<string>
	 */
	private static function rewrite_args( string $args ): array {
		preg_match_all( '/"(?:[^"\\\\]|\\\\.)*"|(?:\\\\.|[^\s\\\\])+\\\\?|\\\\/', $args, $m );
		return array_map( static fn( $a ) => str_starts_with( $a, '"' ) && strlen( $a ) > 1 ? substr( $a, 1, -1 ) : $a, $m[0] );
	}

	/**
	 * "[NC,L,E=x:1]" as upper-case flag names: NC, L, E.
	 *
	 * @return list<string>
	 */
	private static function flags( string $flags ): array {
		$out = array();
		foreach ( explode( ',', trim( $flags, '[] ' ) ) as $f ) {
			$out[] = strtoupper( trim( explode( '=', $f, 2 )[0] ) );
		}
		return $out;
	}

	/**
	 * "[R=301,L,E=x:1]" as [upper-case name, value or null] pairs: [R, 301], [L, null], [E, x:1].
	 *
	 * @return list<array{0: string, 1: ?string}>
	 */
	private static function flag_pairs( string $flags ): array {
		$out = array();
		foreach ( explode( ',', trim( $flags, '[] ' ) ) as $f ) {
			$pair  = explode( '=', $f, 2 );
			$out[] = array( strtoupper( trim( $pair[0] ) ), isset( $pair[1] ) ? trim( $pair[1] ) : null );
		}
		return $out;
	}

	/**
	 * Whether a rule above uploads, outside <Files> blocks the file doesn't match, may be aimed at
	 * it by path: a line of <If>, SetEnvIf* or Redirect* that mentions uploads, except a
	 * RedirectMatch whose pattern can't match $url_path. (RewriteRule and RewriteCond: rewrites().)
	 */
	private static function aims_at_uploads( string $text, string $url_path ): bool {
		if ( ! preg_match_all( '/^[ \t]*(redirect(?:match|permanent|temp)?|<if|setenvif\w*)\b(.*uploads.*)$/im', $text, $lines, PREG_SET_ORDER ) ) {
			return false;
		}
		foreach ( $lines as [ , $directive, $args ] ) {
			$directive = strtolower( $directive );
			if ( 'redirectmatch' === $directive ) {
				// RedirectMatch [status] regex [URL]: a status is a number or a word.
				$args = preg_split( '/[ \t]+/', trim( $args ) ) ?: array();
				if ( isset( $args[0] ) && preg_match( '/^(?:\d{3}|permanent|temp|seeother|gone)$/iD', $args[0] ) ) {
					array_shift( $args );
				}
				if ( self::may_match( trim( $args[0] ?? '', '"' ), $url_path, false ) ) {
					return true;
				}
			} else {
				return true;
			}
		}
		return false;
	}

	/** Whether an Apache regex may match $subject: it does, it's negated or empty, or PHP can't compile it. */
	private static function may_match( string $pattern, string $subject, bool $nocase ): bool {
		if ( '' === $pattern || str_starts_with( $pattern, '!' ) ) {
			return true;
		}
		$hit = @preg_match( '#' . str_replace( '#', '\#', $pattern ) . '#' . ( $nocase ? 'i' : '' ), $subject ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return 0 !== $hit;
	}

	private static function transcript_name( string $path, string $names = self::TRANSCRIPT_NAME ): bool {
		return (bool) preg_match( $names, $path );
	}

	private static function basedir(): string {
		return (string) ( wp_get_upload_dir()['basedir'] ?? '' );
	}

	/** One request fetches a source at a time; a short TTL means a crash can't strand the lock. */
	private static function lock( string $key ): bool {
		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $key . '_lock', 1, 'cueflag', self::LOCK_TTL ); // atomic in Redis and Memcached
		}
		// Transients aren't atomic: two requests can pass together, which bounds the stampede, not prevents it.
		if ( get_transient( $key . '_lock' ) ) {
			return false;
		}
		set_transient( $key . '_lock', 1, self::LOCK_TTL );
		return true;
	}

	private static function unlock( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key . '_lock', 'cueflag' );
			return;
		}
		delete_transient( $key . '_lock' );
	}

	/** An error code that can't carry a URL or a path. */
	private static function code( string $error, string $fallback ): string {
		return preg_match( '/^[a-z0-9_]{1,64}$/D', $error ) ? $error : $fallback;
	}

	private static function error( string $error ): array {
		return array( 'status' => 'error', 'error' => $error );
	}
}
