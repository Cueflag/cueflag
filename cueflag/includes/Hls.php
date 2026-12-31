<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

/**
 * HLS playlists, read only as far as captions need: any HLS stream, not only Mux.
 *
 * A playlist is whatever a remote host sent, so everything is bounded: the document, the number
 * and length of lines, the renditions and segments kept, and each attribute list. Nothing here
 * backtracks: lines are cut with strpos() and attribute lists are scanned once, left to right.
 *
 * Every URI that comes out is one Fetch will accept (https, port 443 or none, no user info, ASCII,
 * no whitespace). Anything else is dropped from a master playlist's renditions, and makes a
 * segment list null: a transcript with holes in it would be cached as if it were whole.
 */
final class Hls {
	public const MAX_SEGMENTS       = Fetch::MAX_URLS; // what Fetch::many() takes: 16 h of 30 s segments
	public const MAX_RENDITIONS     = 64;              // subtitle renditions kept from a master playlist
	public const MAX_BYTES          = 2097152;         // 2 MiB of playlist: 2,000 segments of 500 bytes is 1 MB
	public const MAX_LINES          = 20000;           // lines read
	public const MAX_LINE           = 4096;            // bytes of any one line; a longer one is skipped
	public const MAX_URI            = 2048;            // bytes of a URI, before and after resolving
	public const MAX_ATTRIBUTE_LIST = 8192;            // bytes of an attribute list that are read
	public const MAX_ATTRIBUTES     = 32;              // attributes kept from one list
	private const MAX_NAME          = 100;             // characters kept of a NAME or LANGUAGE

	/** @return list<array{uri: string, language: string, name: string, default: bool, autoselect: bool, forced: bool}> */
	public static function subtitles( string $master, string $base ): array {
		if ( ! self::is_playlist( $master ) ) {
			return array();
		}
		$out = array();
		foreach ( self::lines( $master ) as $line ) {
			if ( ! str_starts_with( $line, '#EXT-X-MEDIA:' ) ) {
				continue;
			}
			$a   = self::attributes( substr( $line, 13 ) );
			$uri = 'SUBTITLES' === ( $a['TYPE'] ?? '' ) && '' !== ( $a['URI'] ?? '' ) ? self::resolve( $a['URI'], $base ) : null;
			if ( null === $uri ) {
				continue;
			}
			$out[] = array(
				'uri'        => $uri,
				'language'   => strtolower( substr( $a['LANGUAGE'] ?? '', 0, self::MAX_NAME ) ),
				'name'       => substr( $a['NAME'] ?? '', 0, self::MAX_NAME ),
				'default'    => 'YES' === ( $a['DEFAULT'] ?? '' ),
				'autoselect' => 'YES' === ( $a['AUTOSELECT'] ?? '' ),
				'forced'     => 'YES' === ( $a['FORCED'] ?? '' ),
			);
			if ( count( $out ) >= self::MAX_RENDITIONS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * An attribute list: KEY=value or KEY="quoted, with commas". The first of a repeated key wins;
	 * a quote that never closes runs to the end of the list.
	 *
	 * @return array<string, string>
	 */
	public static function attributes( string $list ): array {
		$list = substr( $list, 0, self::MAX_ATTRIBUTE_LIST );
		$n    = strlen( $list );
		$out  = array();
		$i    = 0;
		while ( $i < $n && count( $out ) < self::MAX_ATTRIBUTES ) {
			$eq = strpos( $list, '=', $i );
			if ( false === $eq ) {
				break;
			}
			$key = trim( substr( $list, $i, $eq - $i ) );
			$i   = $eq + 1;
			if ( $i < $n && '"' === $list[ $i ] ) {
				$end = strpos( $list, '"', $i + 1 );
				$end = false === $end ? $n : $end;
				$val = substr( $list, $i + 1, $end - $i - 1 );
				$i   = $end + 1;
				$cut = $i < $n ? strpos( $list, ',', $i ) : false; // skip to the comma that ends the pair
				$i   = false === $cut ? $n : $cut + 1;
			} else {
				$cut = strpos( $list, ',', $i );
				$cut = false === $cut ? $n : $cut;
				$val = trim( substr( $list, $i, $cut - $i ) );
				$i   = $cut + 1;
			}
			// A key that isn't one (HLS's are upper case) means this wasn't a pair; its value is skipped with it.
			if ( 1 === preg_match( '/^[A-Z0-9-]{1,64}$/D', $key ) && ! isset( $out[ $key ] ) ) {
				$out[ $key ] = $val;
			}
		}
		return $out;
	}

	/**
	 * The rendition to search: not forced; then the site's language, DEFAULT, AUTOSELECT, in that
	 * order of weight (an exact language-region match outweighs them all); else the first. Mux marks its captions DEFAULT=NO, AUTOSELECT=YES (verified).
	 *
	 * Then, when the chosen track is a machine's and another track shares its language (primary
	 * subtag, as matched to the locale: an exact language-region match still outweighs it), the
	 * best of those that aren't, by the same order. After "Keep both" a video can have Mux's
	 * auto-captions and an uploaded file in one language: the author's file wins. With one track
	 * per language nothing changes.
	 *
	 * A machine's track is one $generated names (Mux's API says which tracks it generated:
	 * Mux\Client::generated_tracks(); the manifest's NAME is the track's name, unique among an
	 * asset's text tracks, and its LANGUAGE the track's language), or, failing that, one whose
	 * NAME says "generated" (any case). Checked on a real asset: Mux names its generated English
	 * track "English CC", so the name rule alone doesn't find it.
	 *
	 * @param list<array{uri: string, language: string, name: string, default: bool, autoselect: bool, forced: bool}> $tracks
	 * @param string $locale e.g. get_locale()'s "en_US"
	 * @param list<array{language: string, name: string}> $generated the asset's generated tracks, as Mux lists them
	 */
	public static function pick( array $tracks, string $locale, array $generated = array() ): ?array {
		$tracks = array_values( array_filter( $tracks, static fn( $t ) => ! $t['forced'] ) );
		if ( ! $tracks ) {
			return null;
		}
		$full     = strtolower( strtr( $locale, '_', '-' ) ); // "pt_BR" is "pt-br"
		$lang     = (string) strtok( $full, '-' );            // its primary subtag: "pt", or "fil"
		$matches  = static fn( $t ) => ( '' !== $lang && $lang === (string) strtok( $t['language'], '-' ) ? 4 : 0 )
			+ ( '' !== $full && $full === $t['language'] ? 8 : 0 ); // the whole tag beats a DEFAULT in another region
		$score    = static fn( $t ) => $matches( $t ) + ( $t['default'] ? 2 : 0 ) + ( $t['autoselect'] ? 1 : 0 );
		$best_of  = static function ( array $list ) use ( $score ): ?array {
			$best = null;
			foreach ( $list as $t ) {
				if ( null === $best || $score( $t ) > $score( $best ) ) {
					$best = $t;
				}
			}
			return $best;
		};
		$best     = $best_of( $tracks );
		$primary  = (string) strtok( $best['language'], '-' );
		if ( '' === $primary || ! self::generated( $best, $generated ) ) {
			return $best;
		}
		$uploaded = array_filter(
			$tracks,
			static fn( $t ) => ! self::generated( $t, $generated ) && $primary === (string) strtok( $t['language'], '-' ) && $matches( $t ) === $matches( $best )
		);
		return $best_of( $uploaded ) ?? $best;
	}

	/**
	 * Whether a rendition is a machine's: $generated lists one of its name (as subtitles() keeps
	 * it) and language (primary subtag; a listed '' matches any), or its NAME says "generated"
	 * ("English (generated)"), in any case.
	 */
	private static function generated( array $track, array $generated ): bool {
		if ( false !== stripos( $track['name'], 'generated' ) ) {
			return true;
		}
		foreach ( $generated as $g ) {
			$name     = is_array( $g ) && is_string( $g['name'] ?? null ) ? substr( $g['name'], 0, self::MAX_NAME ) : '';
			$language = is_array( $g ) && is_string( $g['language'] ?? null ) ? strtolower( $g['language'] ) : '';
			if ( '' !== $name && $name === $track['name']
				&& ( '' === $language || (string) strtok( $language, '-' ) === (string) strtok( $track['language'], '-' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether another rendition (not forced) shares $track's primary language subtag. */
	public static function shares_language( array $tracks, array $track ): bool {
		$primary = (string) strtok( $track['language'], '-' );
		foreach ( $tracks as $t ) {
			if ( $t !== $track && ! $t['forced'] && '' !== $primary && $primary === (string) strtok( $t['language'], '-' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Segments are plain files fetched one by one, so a playlist that needs more than that is refused.
	 * A live stream has no #EXT-X-ENDLIST and is refused too, because what's listed is only part of
	 * it and would be cached as the whole transcript: live streams get no caption search in Phase 1.
	 *
	 * @return list<string>|null absolute HTTPS segment URIs; null for a non-playlist, a master
	 *                           playlist, a playlist with no #EXT-X-ENDLIST, one with #EXT-X-MAP,
	 *                           #EXT-X-BYTERANGE or encryption, a URI Fetch would refuse, or a limit passed
	 */
	public static function segments( string $playlist, string $base ): ?array {
		if ( ! self::is_playlist( $playlist ) ) {
			return null;
		}
		$out   = array();
		$ended = false;
		foreach ( self::lines( $playlist, true ) as $line ) {
			if ( null === $line ) { // too long a line, or too many
				return null;
			}
			if ( '#EXT-X-ENDLIST' === $line ) {
				$ended = true;
			}
			if ( str_starts_with( $line, '#EXT-X-STREAM-INF' ) || str_starts_with( $line, '#EXT-X-MAP' ) || str_starts_with( $line, '#EXT-X-BYTERANGE' ) ) {
				return null;
			}
			if ( str_starts_with( $line, '#EXT-X-KEY:' ) && 'NONE' !== ( self::attributes( substr( $line, 11 ) )['METHOD'] ?? '' ) ) {
				return null;
			}
			if ( str_starts_with( $line, '#' ) ) {
				continue;
			}
			$uri = self::resolve( $line, $base );
			if ( null === $uri || count( $out ) >= self::MAX_SEGMENTS ) {
				return null;
			}
			$out[] = $uri;
		}
		return $ended ? $out : null;
	}

	/**
	 * RFC 3986 reference resolution, enough for playlists: query strings are kept (signatures),
	 * fragments dropped, "." and ".." removed. Null unless the result is a URL Fetch accepts, so
	 * a base or reference with another scheme, a port, user info, non-ASCII or whitespace gives null.
	 */
	public static function resolve( string $uri, string $base ): ?string {
		$uri  = trim( $uri );
		$hash = strpos( $uri, '#' );
		if ( false !== $hash ) {
			$uri = substr( $uri, 0, $hash );
		}
		if ( '' === $uri || strlen( $uri ) > self::MAX_URI ) {
			return null;
		}
		if ( 1 === preg_match( '#^https://#i', $uri ) ) {
			return self::fetchable( $uri ) ? $uri : null;
		}
		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $uri ) ) {
			return null; // http:, data:, file: …
		}
		if ( 1 !== preg_match( '#^https://([^/?\#]*)([^?\#]*)(?:\?([^\#]*))?#i', $base, $b ) || ! self::fetchable( $b[0] ) ) {
			return null;
		}
		if ( str_starts_with( $uri, '//' ) ) {
			$url = 'https:' . $uri;
			return self::fetchable( $url ) ? $url : null;
		}
		$cut    = strpos( $uri, '?' );
		$path   = false === $cut ? $uri : substr( $uri, 0, $cut );
		$query  = false === $cut ? null : substr( $uri, $cut + 1 );
		$b_path = '' === $b[2] ? '/' : $b[2];
		if ( '' === $path ) { // "?q": the base's path, a new query
			$path = $b_path;
		} elseif ( '/' !== $path[0] ) { // merge with the base's directory
			$path = substr( $b_path, 0, (int) strrpos( $b_path, '/' ) + 1 ) . $path;
		}
		$url = 'https://' . $b[1] . self::remove_dots( $path ) . ( null === $query ? '' : '?' . $query );
		return self::fetchable( $url ) && strlen( $url ) <= self::MAX_URI ? $url : null;
	}

	/**
	 * Lines of $text, trimmed, with blank ones left out; at most MAX_LINES are read. A line over
	 * MAX_LINE is skipped, or when $strict yields null (once) and stops, as does reaching MAX_LINES.
	 */
	private static function lines( string $text, bool $strict = false ): \Generator {
		$pos      = str_starts_with( $text, "\xEF\xBB\xBF" ) ? 3 : 0;
		$len      = strlen( $text );
		for ( $count = 0; $pos < $len; $count++ ) {
			if ( $count >= self::MAX_LINES ) {
				if ( $strict ) {
					yield null;
				}
				return;
			}
			$nl   = strpos( $text, "\n", $pos );
			$nl   = false === $nl ? $len : $nl;
			$size = $nl - $pos;
			$line = $size > self::MAX_LINE ? null : trim( substr( $text, $pos, $size ) );
			$pos  = $nl + 1;
			if ( null === $line ) {
				if ( $strict ) {
					yield null;
					return;
				}
				continue;
			}
			if ( '' !== $line ) {
				yield $line;
			}
		}
	}

	/** RFC 3986 §5.2.4 for an absolute path: "." and ".." segments resolved, never above the root. */
	private static function remove_dots( string $path ): string {
		$parts = explode( '/', substr( $path, 1 ) );
		$last  = count( $parts ) - 1;
		$out   = array();
		foreach ( $parts as $i => $part ) {
			if ( '.' === $part || '..' === $part ) {
				if ( '..' === $part ) {
					array_pop( $out );
				}
				if ( $i === $last ) {
					$out[] = ''; // "a/.." ends in a slash
				}
				continue;
			}
			$out[] = $part;
		}
		return '/' . implode( '/', $out );
	}

	/** Whether Fetch will take this URL, by Fetch's own URL checks. */
	private static function fetchable( string $url ): bool {
		return null !== Fetch::host( $url );
	}

	private static function is_playlist( string $text ): bool {
		return strlen( $text ) <= self::MAX_BYTES && str_starts_with( str_starts_with( $text, "\xEF\xBB\xBF" ) ? substr( $text, 3 ) : $text, '#EXTM3U' );
	}
}
