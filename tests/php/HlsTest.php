<?php
namespace Cueflag\Tests;

use Cueflag\Fetch;
use Cueflag\Hls;
use PHPUnit\Framework\Attributes\DataProvider;

final class HlsTest extends TestCase {
	private const BASE = 'https://stream.mux.com/abc.m3u8';

	private function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/hls/' . $name );
	}

	public function test_subtitle_renditions_only(): void {
		$tracks = Hls::subtitles( $this->fixture( 'master.m3u8' ), self::BASE );
		$this->assertSame( array( 'es', 'en', 'en' ), array_column( $tracks, 'language' ) );
		$this->assertSame( 'https://manifest-test.fastly.mux.com/es/subtitles.m3u8?expires=1&signature=a,b', $tracks[0]['uri'] ); // comma inside quotes kept
	}

	public function test_pick_prefers_the_site_language_and_skips_forced(): void {
		$tracks = Hls::subtitles( $this->fixture( 'master.m3u8' ), self::BASE );
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_US' )['name'] );
		$this->assertSame( 'Español', Hls::pick( $tracks, 'es_MX' )['name'] );
		$this->assertSame( 'English', Hls::pick( $tracks, 'de_DE' )['name'] ); // AUTOSELECT wins
		$this->assertNull( Hls::pick( array(), 'en_US' ) );
	}

	public function test_pick_matches_whole_language_subtags(): void {
		$track = static fn( $lang, $name ) => array( 'uri' => 'https://h.test/x', 'language' => $lang, 'name' => $name, 'default' => false, 'autoselect' => false, 'forced' => false );
		$this->assertSame( 'Mexican', Hls::pick( array( $track( 'est', 'Estonian' ), $track( 'et', 'Et' ), $track( 'es-mx', 'Mexican' ) ), 'es_ES' )['name'] );
		$this->assertSame( 'Estonian', Hls::pick( array( $track( 'est', 'Estonian' ), $track( 'et', 'Et' ) ), 'es_ES' )['name'], '"es" is not "est": no match, so the first' );
	}

	public function test_a_playlist_that_has_not_ended_is_refused(): void {
		$live = "#EXTM3U\n#EXT-X-TARGETDURATION:30\n#EXTINF:30,\na.vtt\n";
		$this->assertNull( Hls::segments( $live, self::BASE ) );
		$this->assertSame( array( 'https://h.test/a.vtt' ), Hls::segments( $live . "#EXT-X-ENDLIST\n", 'https://h.test/p.m3u8' ) );
	}

	public function test_segments_refuse_what_is_not_plain_text_files(): void {
		$ok = "#EXTM3U\n#EXTINF:30,\na.vtt\n#EXT-X-ENDLIST\n";
		$this->assertNotNull( Hls::segments( str_replace( "#EXTINF", "#EXT-X-KEY:METHOD=NONE\n#EXTINF", $ok ), self::BASE ) );
		foreach ( array( '#EXT-X-MAP:URI="init.mp4"', '#EXT-X-KEY:METHOD=AES-128,URI="k"', '#EXT-X-KEY:METHOD=SAMPLE-AES,URI="k"', '#EXT-X-BYTERANGE:100@0' ) as $tag ) {
			$this->assertNull( Hls::segments( str_replace( "#EXTINF", $tag . "\n#EXTINF", $ok ), self::BASE ), $tag );
		}
	}

	public function test_pick_compares_primary_subtags(): void {
		$track = static fn( $lang, $default = false ) => array( 'uri' => 'https://h.test/x', 'language' => $lang, 'name' => $lang, 'default' => $default, 'autoselect' => false, 'forced' => false );
		$pick  = static fn( array $langs, string $locale ) => Hls::pick( array_map( $track, $langs, array_map( static fn( $l ) => 'pt-pt' === $l || 'fi' === $l || 'ka' === $l || 'as' === $l, $langs ) ), $locale )['language'];
		$this->assertSame( 'fil', $pick( array( 'fi', 'fil' ), 'fil_PH' ) );
		$this->assertSame( 'ast', $pick( array( 'as', 'ast' ), 'ast' ) );
		$this->assertSame( 'kab', $pick( array( 'ka', 'kab' ), 'kab' ) );
		$this->assertSame( 'pt-br', $pick( array( 'pt-pt', 'pt-br' ), 'pt_BR' ), 'the full tag beats DEFAULT' );
		$this->assertSame( 'es-mx', $pick( array( 'es', 'es-mx' ), 'es_MX' ) );
		$this->assertSame( 'es', $pick( array( 'en', 'es' ), 'es_MX' ) );
		$this->assertSame( 'en', $pick( array( 'es', 'en' ), 'en_US' ) );
	}

	// pick() after "Keep both" (captions plan Task 4): two tracks in one language.

	private static function rendition( string $lang, string $name, bool $default = false, bool $autoselect = false ): array {
		return array( 'uri' => 'https://h.test/' . rawurlencode( $name ), 'language' => $lang, 'name' => $name, 'default' => $default, 'autoselect' => $autoselect, 'forced' => false );
	}

	public function test_pick_prefers_an_uploaded_track_to_a_generated_one_in_the_same_language(): void {
		// Mux marks its own captions AUTOSELECT=YES; the uploaded one may carry no flags at all.
		$tracks = array( self::rendition( 'en', 'English (generated)', false, true ), self::rendition( 'en', 'English' ) );
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_US' )['name'] );
		$this->assertSame( 'English', Hls::pick( array_reverse( $tracks ), 'en_US' )['name'] );
		$this->assertSame( 'English', Hls::pick( $tracks, 'de_DE' )['name'], 'no language matches: English is still the one chosen' );
		// Any case.
		$this->assertSame( 'English', Hls::pick( array( self::rendition( 'en', 'English (GENERATED)', true, true ), self::rendition( 'en', 'English' ) ), 'en_US' )['name'] );
		$this->assertSame( 'English', Hls::pick( array( self::rendition( 'en', 'Auto-Generated', true, true ), self::rendition( 'en', 'English' ) ), 'en_US' )['name'] );
	}

	public function test_pick_among_uploaded_tracks_in_one_language_keeps_its_old_preference(): void {
		// Two not generated: DEFAULT, AUTOSELECT, then the first, as before.
		$this->assertSame( 'B', Hls::pick( array( self::rendition( 'en', 'English (generated)', true, true ), self::rendition( 'en', 'A' ), self::rendition( 'en', 'B', false, true ) ), 'en_US' )['name'] );
		$this->assertSame( 'A', Hls::pick( array( self::rendition( 'en', 'English (generated)', true, true ), self::rendition( 'en', 'A' ), self::rendition( 'en', 'B' ) ), 'en_US' )['name'] );
		$this->assertSame( 'A', Hls::pick( array( self::rendition( 'en', 'A' ), self::rendition( 'en', 'B' ) ), 'en_US' )['name'] );
		// Two generated: as before.
		$this->assertSame( 'Y (generated)', Hls::pick( array( self::rendition( 'en', 'X (generated)' ), self::rendition( 'en', 'Y (generated)', false, true ) ), 'en_US' )['name'] );
	}

	public function test_pick_keeps_a_whole_tag_match_ahead_of_an_uploaded_track(): void {
		// en-us matches en_US whole: it wins, generated or not, as before.
		$tracks = array( self::rendition( 'en', 'English' ), self::rendition( 'en-us', 'English (generated)', false, true ) );
		$this->assertSame( 'English (generated)', Hls::pick( $tracks, 'en_US' )['name'] );
		// Without a whole-tag match, both are English: the uploaded one.
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_GB' )['name'] );
		$this->assertSame( 'English', Hls::pick( $tracks, 'de_DE' )['name'] );
	}

	public function test_pick_with_one_track_per_language_is_unchanged(): void {
		// A generated track in another language than an uploaded one: AUTOSELECT wins, as before.
		$tracks = array( self::rendition( 'es', "Espa\u{00F1}ol" ), self::rendition( 'en', 'English (generated)', false, true ) );
		$this->assertSame( 'English (generated)', Hls::pick( $tracks, 'de_DE' )['name'] );
		$this->assertSame( 'English (generated)', Hls::pick( $tracks, 'en_US' )['name'] );
		$this->assertSame( "Espa\u{00F1}ol", Hls::pick( $tracks, 'es_ES' )['name'] );
		$this->assertSame( 'English (generated)', Hls::pick( array( self::rendition( 'en', 'English (generated)' ) ), 'en_US' )['name'] );
		// Tracks without a language don't share one.
		$this->assertSame( 'x generated', Hls::pick( array( self::rendition( '', 'x generated' ), self::rendition( '', 'y' ) ), 'en_US' )['name'] );
	}

	public function test_pick_prefers_an_uploaded_track_to_one_mux_says_it_generated(): void {
		// The owner's real asset: Mux's generated English track is "English CC", AUTOSELECT=YES.
		$tracks    = array( self::rendition( 'en', 'English CC', false, true ), self::rendition( 'en', 'English' ) );
		$generated = array( array( 'language' => 'en', 'name' => 'English CC' ) );
		$this->assertSame( 'English CC', Hls::pick( $tracks, 'en_US' )['name'], 'by name alone it looks uploaded' );
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_US', $generated )['name'] );
		$this->assertSame( 'English', Hls::pick( array_reverse( $tracks ), 'en_US', $generated )['name'] );
		$this->assertSame( 'English', Hls::pick( $tracks, 'de_DE', $generated )['name'] );
		// Matched by language too (primary subtag, any case), or any language when Mux gave none.
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_US', array( array( 'language' => 'EN-us', 'name' => 'English CC' ) ) )['name'] );
		$this->assertSame( 'English', Hls::pick( $tracks, 'en_US', array( array( 'language' => '', 'name' => 'English CC' ) ) )['name'] );
		$this->assertSame( 'English CC', Hls::pick( $tracks, 'en_US', array( array( 'language' => 'fr', 'name' => 'English CC' ) ) )['name'] );
		// A name that is only similar, or junk, marks nothing.
		foreach ( array( array( array( 'language' => 'en', 'name' => 'english cc' ) ), array( array( 'language' => 'en', 'name' => '' ) ), array( 'junk', array( 'name' => 5 ) ) ) as $junk ) {
			$this->assertSame( 'English CC', Hls::pick( $tracks, 'en_US', $junk )['name'] );
		}
		// The only English track stays chosen, generated or not.
		$this->assertSame( 'English CC', Hls::pick( array( self::rendition( 'en', 'English CC', false, true ) ), 'en_US', $generated )['name'] );
		// The name rule still applies with the list.
		$this->assertSame( 'English', Hls::pick( array( self::rendition( 'en', 'English (generated)', false, true ), self::rendition( 'en', 'English' ) ), 'en_US', $generated )['name'] );
	}

	public function test_shares_language(): void {
		$en  = self::rendition( 'en', 'English' );
		$cc  = self::rendition( 'en-GB', 'English CC' );
		$es  = self::rendition( 'es', "Espa\u{00F1}ol" );
		$this->assertTrue( Hls::shares_language( array( $en, $cc, $es ), $en ) );
		$this->assertFalse( Hls::shares_language( array( $en, $es ), $en ) );
		$this->assertFalse( Hls::shares_language( array( $en, array( 'forced' => true ) + $cc ), $en ) );
		$this->assertFalse( Hls::shares_language( array( self::rendition( '', 'a' ), self::rendition( '', 'b' ) ), self::rendition( '', 'a' ) ) );
	}

	public function test_segments_resolve_relative_uris_against_the_playlist(): void {
		$base = 'https://chunk-test.fastly.mux.com/v1/subtitle/abc/subtitles.m3u8?sig=z';
		$this->assertSame( array(
			'https://chunk-test.fastly.mux.com/v1/subtitle/abc/0.vtt?skid=default&signature=x',
			'https://chunk-test.fastly.mux.com/v1/subtitle/abc/1.vtt?skid=default&signature=y',
		), Hls::segments( $this->fixture( 'subtitles.m3u8' ), $base ) );
	}

	public function test_resolve(): void {
		$this->assertSame( 'https://h.test/a/b/0.vtt?x=1', Hls::resolve( '0.vtt?x=1', 'https://h.test/a/b/s.m3u8?q' ) );
		$this->assertSame( 'https://h.test/v/0.vtt', Hls::resolve( '/v/0.vtt', 'https://h.test/a/b.m3u8' ) );
		$this->assertSame( 'https://cdn.test/0.vtt', Hls::resolve( '//cdn.test/0.vtt', 'https://h.test/a' ) );
		$this->assertNull( Hls::resolve( 'http://h.test/0.vtt', 'https://h.test/a' ) );
		$this->assertNull( Hls::resolve( 'data:text/vtt,WEBVTT', 'https://h.test/a' ) );
		$this->assertNull( Hls::resolve( '0.vtt', 'http://h.test/a' ) );
	}

	#[DataProvider( 'references' )]
	public function test_resolve_follows_rfc_3986( string $ref, string $base, ?string $expected ): void {
		$this->assertSame( $expected, Hls::resolve( $ref, $base ) );
		if ( null !== $expected ) { // what comes out must be something Fetch will take
			Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => '', 'error' => '' );
			$this->assertTrue( Fetch::get( $expected, 100 )['ok'], $expected );
		}
	}

	public static function references(): array {
		$b = 'https://h.test/a/b/c/s.m3u8?q=1#frag';
		return array(
			'sibling'               => array( '0.vtt', $b, 'https://h.test/a/b/c/0.vtt' ),
			'dot'                   => array( './0.vtt', $b, 'https://h.test/a/b/c/0.vtt' ),
			'parent'                => array( '../0.vtt', $b, 'https://h.test/a/b/0.vtt' ),
			'two parents'           => array( '../../x/0.vtt?s=1&t=2', $b, 'https://h.test/a/x/0.vtt?s=1&t=2' ),
			'above the root'        => array( '../../../../../0.vtt', $b, 'https://h.test/0.vtt' ),
			'dot in the middle'     => array( 'x/./y/../0.vtt', $b, 'https://h.test/a/b/c/x/0.vtt' ),
			'ends in dot-dot'       => array( 'x/..', $b, 'https://h.test/a/b/c/' ),
			'rooted'                => array( '/0.vtt?k=v', $b, 'https://h.test/0.vtt?k=v' ),
			'rooted with dots'      => array( '/a/../0.vtt', $b, 'https://h.test/0.vtt' ),
			'query only'            => array( '?page=2', $b, 'https://h.test/a/b/c/s.m3u8?page=2' ),
			'query with a slash'    => array( '0.vtt?next=../x', $b, 'https://h.test/a/b/c/0.vtt?next=../x' ),
			'fragment dropped'      => array( '0.vtt#t=1', $b, 'https://h.test/a/b/c/0.vtt' ),
			'bare host base'        => array( '0.vtt', 'https://h.test', 'https://h.test/0.vtt' ),
			'query-only base'       => array( '0.vtt', 'https://h.test?x=1', 'https://h.test/0.vtt' ),
			'port 443 kept'         => array( '0.vtt', 'https://h.test:443/a/s.m3u8', 'https://h.test:443/a/0.vtt' ),
			'absolute'              => array( 'https://cdn.test/0.vtt?s=1', $b, 'https://cdn.test/0.vtt?s=1' ),
			'scheme-relative'       => array( '//cdn.test/0.vtt', $b, 'https://cdn.test/0.vtt' ),
			'padded'                => array( "  0.vtt \t", $b, 'https://h.test/a/b/c/0.vtt' ),
			'empty'                 => array( '', $b, null ),
			'fragment only'         => array( '#x', $b, null ),
			'http'                  => array( 'http://h.test/0.vtt', $b, null ),
			'other scheme'          => array( 'file:///etc/passwd', $b, null ),
			'javascript'            => array( 'javascript:alert(1)', $b, null ),
			'absolute with a port'  => array( 'https://cdn.test:8443/0.vtt', $b, null ),
			'absolute with userinfo' => array( 'https://u:p@cdn.test/0.vtt', $b, null ),
			'scheme-relative userinfo' => array( '//u@cdn.test/0.vtt', $b, null ),
			'ipv6 literal'          => array( 'https://[::1]/0.vtt', $b, null ),
			'non-ASCII'             => array( 'caf%C3%A9/é.vtt', $b, null ),
			'inner whitespace'      => array( 'a b.vtt', $b, null ),
			'backslash'             => array( '..\\0.vtt', $b, null ),
			'base on a port'        => array( '0.vtt', 'https://h.test:8443/a/s.m3u8', null ),
			'base with userinfo'    => array( '0.vtt', 'https://u@h.test/a/s.m3u8', null ),
			'base not https'        => array( '/0.vtt', 'http://h.test/a/s.m3u8', null ),
			'base not a URL'        => array( '0.vtt', 'not a url', null ),
			'overlong'              => array( str_repeat( 'a', Hls::MAX_URI ) . '.vtt', $b, null ),
		);
	}

	public function test_attributes_handle_quotes_commas_and_junk(): void {
		$a = Hls::attributes( 'TYPE=SUBTITLES,NAME="A, B=C",URI="https://h.test/x?a=1,b=2",DEFAULT=NO' );
		$this->assertSame( array( 'TYPE' => 'SUBTITLES', 'NAME' => 'A, B=C', 'URI' => 'https://h.test/x?a=1,b=2', 'DEFAULT' => 'NO' ), $a );
		$this->assertSame( array( 'A' => '1' ), Hls::attributes( 'A=1,A=2' ), 'the first one wins' );
		$this->assertSame( array( 'B' => 'open' ), Hls::attributes( 'A,b=low,B="open' ), 'an unterminated quote runs to the end' );
		$this->assertSame( array(), Hls::attributes( '' ) );
		$this->assertSame( array( 'X' => '' ), Hls::attributes( 'X=' ) );
	}

	public function test_attribute_lists_are_bounded(): void {
		$many = implode( ',', array_map( static fn( $i ) => 'K' . $i . '=v', range( 1, 500 ) ) );
		$this->assertCount( Hls::MAX_ATTRIBUTES, Hls::attributes( $many ) );
		$this->assertLessThanOrEqual( Hls::MAX_ATTRIBUTE_LIST, strlen( implode( '', Hls::attributes( 'K="' . str_repeat( 'x', 1000000 ) . '"' ) ) ) );
		$this->assertSame( array(), Hls::attributes( str_repeat( '"=,', 100000 ) ) ); // junk keys: nothing kept
		$this->assertSame( array( 'A' ), array_keys( Hls::attributes( 'A=' . str_repeat( 'x', Hls::MAX_ATTRIBUTE_LIST ) . ',B=1' ) ), 'what lies past the cap is not read' );
	}

	public function test_bad_rendition_uris_are_dropped_and_the_rest_kept(): void {
		$master = "#EXTM3U\n"
			. "#EXT-X-MEDIA:TYPE=SUBTITLES,NAME=\"Plain\",LANGUAGE=\"en\",URI=\"http://h.test/a.m3u8\"\n"
			. "#EXT-X-MEDIA:TYPE=SUBTITLES,NAME=\"Port\",LANGUAGE=\"en\",URI=\"https://h.test:8443/a.m3u8\"\n"
			. "#EXT-X-MEDIA:TYPE=SUBTITLES,NAME=\"None\",LANGUAGE=\"en\"\n"
			. "#EXT-X-MEDIA:TYPE=CLOSED-CAPTIONS,NAME=\"CC\",LANGUAGE=\"en\",URI=\"cc.m3u8\"\n"
			. "#EXT-X-MEDIA:TYPE=SUBTITLES,NAME=\"Good\",LANGUAGE=\"EN\",URI=\"../en.m3u8\"\r\n";
		$tracks = Hls::subtitles( $master, 'https://h.test/x/y/master.m3u8' );
		$this->assertCount( 1, $tracks );
		$this->assertSame( 'Good', $tracks[0]['name'] );
		$this->assertSame( 'en', $tracks[0]['language'] );
		$this->assertSame( 'https://h.test/x/en.m3u8', $tracks[0]['uri'] );
	}

	public function test_renditions_lines_and_sizes_are_bounded(): void {
		$line   = static fn( $i ) => '#EXT-X-MEDIA:TYPE=SUBTITLES,NAME="T' . $i . '",LANGUAGE="en",URI="s' . $i . '.m3u8"' . "\n";
		$master = "#EXTM3U\n";
		for ( $i = 0; $i < Hls::MAX_RENDITIONS + 20; $i++ ) {
			$master .= $line( $i );
		}
		$this->assertCount( Hls::MAX_RENDITIONS, Hls::subtitles( $master, self::BASE ) );

		// Lines past MAX_LINES aren't read, and an over-long line is skipped, not parsed.
		$tail = "#EXTM3U\n" . str_repeat( "\n", Hls::MAX_LINES ) . $line( 1 );
		$this->assertSame( array(), Hls::subtitles( $tail, self::BASE ) );
		$long = "#EXTM3U\n#EXT-X-MEDIA:TYPE=SUBTITLES,NAME=\"" . str_repeat( 'x', Hls::MAX_LINE ) . "\",URI=\"a.m3u8\"\n" . $line( 2 );
		$this->assertSame( array( 'T2' ), array_column( Hls::subtitles( $long, self::BASE ), 'name' ) );
		$this->assertSame( array(), Hls::subtitles( "#EXTM3U\n" . str_repeat( ' ', Hls::MAX_BYTES ), self::BASE ) );
	}

	public function test_not_a_playlist_or_too_many_segments(): void {
		$this->assertSame( array(), Hls::subtitles( '<html>', self::BASE ) );
		$this->assertNull( Hls::segments( 'WEBVTT', self::BASE ) );
		$many = "#EXTM3U\n" . str_repeat( "#EXTINF:1,\nx.vtt\n", Fetch::MAX_URLS + 1 ) . "#EXT-X-ENDLIST\n";
		$this->assertNull( Hls::segments( $many, self::BASE ) );
		$max = "#EXTM3U\n" . str_repeat( "#EXTINF:1,\nx.vtt\n", Fetch::MAX_URLS ) . "#EXT-X-ENDLIST\n";
		$this->assertCount( Fetch::MAX_URLS, Hls::segments( $max, self::BASE ) );
		$this->assertSame( Fetch::MAX_URLS, Hls::MAX_SEGMENTS );
	}

	public function test_segments_fail_closed_on_anything_unfetchable(): void {
		$this->assertNull( Hls::segments( "#EXTM3U\n#EXTINF:1,\nhttp://h.test/0.vtt\n#EXT-X-ENDLIST\n", self::BASE ) );
		$this->assertNull( Hls::segments( "#EXTM3U\n#EXTINF:1,\nhttps://h.test:8443/0.vtt\n#EXT-X-ENDLIST\n", self::BASE ) );
		$this->assertNull( Hls::segments( "#EXTM3U\n#EXTINF:1,\n" . str_repeat( 'a', Hls::MAX_LINE ) . "\n#EXT-X-ENDLIST\n", self::BASE ) );
		$this->assertNull( Hls::segments( "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\nrendition.m3u8\n#EXT-X-ENDLIST\n", self::BASE ), 'a master playlist has no segments' );
		$this->assertSame( array(), Hls::segments( "#EXTM3U\n#EXT-X-ENDLIST\n", self::BASE ) );
	}

	public function test_segments_ignore_blank_lines_comments_bom_and_crlf(): void {
		$playlist = "\xEF\xBB\xBF#EXTM3U\r\n\r\n#EXTINF:30,\r\n  a.vtt  \r\n# a comment\r\n#EXTINF:30,\r\nb.vtt\r\n#EXT-X-ENDLIST\r\n";
		$this->assertSame( array( 'https://h.test/a.vtt', 'https://h.test/b.vtt' ), Hls::segments( $playlist, 'https://h.test/p.m3u8' ) );
	}

	public function test_only_a_whole_bom_is_stripped(): void {
		$vtt = "#EXTM3U\n#EXT-X-MEDIA:TYPE=SUBTITLES,URI=\"a.m3u8\"\n#EXTINF:1,\na.vtt\n#EXT-X-ENDLIST\n";
		$this->assertCount( 1, Hls::subtitles( "\xEF\xBB\xBF" . $vtt, 'https://h.test/p.m3u8' ) );
		$this->assertNotNull( Hls::segments( "\xEF\xBB\xBF" . $vtt, 'https://h.test/p.m3u8' ) );
		foreach ( array( "\xEF\xBB", "\xEF" ) as $part ) {
			$this->assertSame( array(), Hls::subtitles( $part . $vtt, 'https://h.test/p.m3u8' ) );
			$this->assertNull( Hls::segments( $part . $vtt, 'https://h.test/p.m3u8' ) );
		}
	}

	public function test_lines_past_the_cap_are_not_read(): void {
		$playlist = "#EXTM3U\n" . str_repeat( "# note\n", Hls::MAX_LINES ) . "a.vtt\n#EXT-X-ENDLIST\n";
		$this->assertNull( Hls::segments( $playlist, self::BASE ), 'a playlist that long is refused, not truncated' );
	}
}
