<?php
namespace Cueflag\Tests;

use Cueflag\Chapters;
use PHPUnit\Framework\Attributes\DataProvider;

final class ChaptersTest extends TestCase {
	public function test_normalize_sorts_decodes_and_drops_bad_rows(): void {
		$out = Chapters::normalize( array(
			array( 'time' => '3:41', 'title' => 'What to Backup' ),
			array( 'time' => '0:00', 'title' => 'Introduction' ),
			array( 'time' => 'nope', 'title' => 'Bad time' ),
			array( 'time' => '1:00', 'title' => '   ' ),
			array( 'time' => '66:59', 'title' => 'Q&amp;A' ),
			array( 'time' => '0:00', 'title' => 'Duplicate start' ),
		) );
		$this->assertSame( array(
			array( 'time' => 0.0, 'title' => 'Introduction' ),
			array( 'time' => 221.0, 'title' => 'What to Backup' ),
			array( 'time' => 4019.0, 'title' => 'Q&A' ),
		), $out );
	}

	public function test_normalize_drops_chapters_past_duration(): void {
		$out = Chapters::normalize( array( array( 'time' => '0:00', 'title' => 'A' ), array( 'time' => '10:00', 'title' => 'B' ) ), 300.0 );
		$this->assertCount( 1, $out );
	}

	public function test_from_shortcode_content(): void {
		$content = "\n<br />\n    [cueflag_chapter time=\"0:00\" title=\"Introduction\"]<br />\n"
			. "    [cueflag_chapter time=\"62:41\" title=\"Books &amp; Estate Planning\"]\n"
			. "    [cueflag_chapter title='Single quoted' time='1:00']\n"
			. "    [cueflag_chapter time=\u{201D}2:00\u{201D} title=\u{201D}Curly quotes\u{201D}]\n";
		$out = Chapters::from_shortcode_content( $content );
		$this->assertSame( array( 0.0, 60.0, 120.0, 3761.0 ), array_column( $out, 'time' ) );
		$this->assertSame( 'Books & Estate Planning', $out[3]['title'] );
	}

	public static function curly_quoted(): array {
		return array(
			'apostrophe in a single-quoted value' => array( "[cueflag_chapter time='0:00' title='An Author\u{2019}s Guide']", "An Author\u{2019}s Guide" ),
			'curly single delimiters'             => array( "[cueflag_chapter time=\u{2018}0:00\u{2019} title=\u{2018}An Author\u{2019}s Guide\u{2019}]", "An Author\u{2019}s Guide" ),
			'apostrophe in curly double quotes'   => array( "[cueflag_chapter time=\u{201C}0:00\u{201D} title=\u{201C}Don\u{2019}t panic\u{201D}]", "Don\u{2019}t panic" ),
			'wptexturize double prime'            => array( "[cueflag_chapter time=\u{201D}0:00\u{2033} title=\u{201D}Don\u{2019}t panic\u{201D}]", "Don\u{2019}t panic" ),
			'entity delimiters'                   => array( '[cueflag_chapter time=&#8216;0:00&#8217; title=&#8216;An Author&#8217;s Guide&#8217;]', "An Author\u{2019}s Guide" ),
			'entity double quotes'                => array( '[cueflag_chapter time=&#8220;0:00&#8243; title=&#8220;Don&#8217;t panic&#8221;]', "Don\u{2019}t panic" ),
			'spaces after the equals sign'        => array( "[cueflag_chapter time= \u{201C}0:00\u{201D} title = \u{2018}It\u{2019}s here\u{2019} /]", "It\u{2019}s here" ),
		);
	}

	#[DataProvider( 'curly_quoted' )]
	public function test_curly_quotes_only_fold_where_they_delimit( string $content, string $title ): void {
		$this->assertSame( array( array( 'time' => 0.0, 'title' => $title ) ), Chapters::from_shortcode_content( $content ) );
	}

	public function test_rows_from_shortcode_content_are_raw(): void {
		$this->assertSame(
			array( array( 'time' => '0:00', 'title' => '&lt;b&gt; tag' ), array( 'title' => 'no time' ) ),
			Chapters::rows_from_shortcode_content( '[cueflag_chapter time="0:00" title="&lt;b&gt; tag"][cueflag_chapter title="no time"]' )
		);
	}

	public function test_from_lines(): void {
		$out = Chapters::from_lines( "0:00 Introduction\n3:41 - What to Backup\n\n  62:41   Books & Estate Planning \nnot a chapter" );
		$this->assertSame( array( 'Introduction', 'What to Backup', 'Books & Estate Planning' ), array_column( $out, 'title' ) );
	}

	public function test_rows_from_lines_are_raw(): void {
		// Neither decoded, validated, de-duplicated nor sorted: Render::player() normalizes once.
		$this->assertSame(
			array(
				array( 'time' => '3:41', 'title' => 'What to Backup' ),
				array( 'time' => '0:00', 'title' => 'Q&amp;A <b>live</b>' ),
				array( 'time' => '0:00', 'title' => 'Duplicate' ),
				array( 'time' => '99:99:99', 'title' => 'Bad time' ),
			),
			Chapters::rows_from_lines( "3:41 - What to Backup\n\n  0:00   Q&amp;A <b>live</b> \r\n0:00 Duplicate\n99:99:99 Bad time\nnot a chapter\n1:23" )
		);
	}

	public function test_rows_from_lines_split_on_whole_utf8_characters(): void {
		// Å, ą and many CJK characters carry a 0x85 byte, which a byte-wise \R took for a line break.
		$this->assertSame(
			array( array( 'time' => '0:00', 'title' => 'Åsa' ), array( 'time' => '1:00', 'title' => 'Zażółć gęślą' ), array( 'time' => '2:00', 'title' => '読書' ) ),
			Chapters::rows_from_lines( "0:00 Åsa\n1:00 Zażółć gęślą\r\n2:00 読書" )
		);
		$this->assertSame( array( '0:00', '1:00', '2:00' ), array_column( Chapters::rows_from_lines( "0:00 a\u{2028}1:00 b\u{0085}2:00 c" ), 'time' ) );
	}

	public function test_from_lines_is_rows_from_lines_normalized(): void {
		$text = "3:41 What to Backup\n0:00 Q&amp;A\n0:00 Duplicate";
		$this->assertSame( Chapters::normalize( Chapters::rows_from_lines( $text ) ), Chapters::from_lines( $text ) );
		$this->assertSame( array( 'Q&A', 'What to Backup' ), array_column( Chapters::from_lines( $text ), 'title' ) );
	}

	public function test_to_lines_round_trips(): void {
		$lines = "0:00 Introduction\n3:41 What to Backup";
		$this->assertSame( $lines, Chapters::to_lines( Chapters::from_lines( $lines ) ) );
	}

	public static function time_only_lines(): array {
		return array( array( '1:23' ), array( '95' ), array( '62:41' ), array( '0:00 -' ), array( '0:00 - ' ) );
	}

	#[DataProvider( 'time_only_lines' )]
	public function test_from_lines_ignores_time_only_lines( string $line ): void {
		$this->assertSame( array(), Chapters::from_lines( $line ) );
	}

	public function test_from_lines_accepts_title_glued_to_time(): void {
		$this->assertSame( array( array( 'time' => 0.0, 'title' => 'Intro' ) ), Chapters::from_lines( '0:00Intro' ) );
	}

	public static function titles(): array {
		return array(
			'heart'           => array( 'I <3 writing', 'I <3 writing' ),
			'less than'       => array( 'a < b', 'a < b' ),
			'tags stripped'   => array( 'Q&amp;A <b>"live"</b>', 'Q&A "live"' ),
			'encoded tags'    => array( 'Using &lt;video&gt; tags', 'Using <video> tags' ),
			'br'              => array( 'Line<br />Two', 'Line Two' ),
			'inner newline'   => array( "Line\nTwo", 'Line Two' ),
			'nbsp collapses'  => array( 'A&nbsp;&nbsp;B', 'A B' ),
		);
	}

	#[DataProvider( 'titles' )]
	public function test_normalize_title_cleanup( string $raw, string $expected ): void {
		$out = Chapters::normalize( array( array( 'time' => '0:00', 'title' => $raw ) ) );
		$this->assertSame( $expected, $out[0]['title'] ?? null );
	}

	public function test_normalize_drops_nbsp_only_title(): void {
		$this->assertSame( array(), Chapters::normalize( array( array( 'time' => '0:00', 'title' => '&nbsp;' ) ) ) );
	}

	public function test_normalize_rejects_non_scalar_and_bool_times(): void {
		$this->assertSame( array(), Chapters::normalize( array(
			array( 'time' => true, 'title' => 'Bool' ),
			array( 'time' => false, 'title' => 'Bool' ),
			array( 'time' => array( 1 ), 'title' => 'Array' ),
		) ) );
	}

	public function test_from_shortcode_content_unquoted_values(): void {
		$out = Chapters::from_shortcode_content( '[cueflag_chapter time=3:41 title="What to Backup"]' );
		$this->assertSame( array( array( 'time' => 221.0, 'title' => 'What to Backup' ) ), $out );
	}
	public static function file_chapters(): array {
		return array(
			'the fixture'             => array( array( array( 'time' => 0, 'title' => 'Introduction' ), array( 'time' => 15, 'title' => 'News & <Notes>' ) ) ),
			'unsorted, a duplicate'   => array( array( array( 'time' => 90, 'title' => 'B' ), array( 'time' => 0, 'title' => 'A' ), array( 'time' => 90, 'title' => 'Later B' ) ) ),
			'entities'                => array( array( array( 'time' => 1, 'title' => 'Q&amp;A' ), array( 'time' => 2, 'title' => '&amp;lt;b&amp;gt; shown' ), array( 'time' => 3, 'title' => '&#60;3 &#x3C;3 &amp;#60;' ) ) ),
			'less-than signs'         => array( array( array( 'time' => 0, 'title' => 'Intro' ), array( 'time' => 5, 'title' => 'I <3 writing' ), array( 'time' => 9, 'title' => 'Next' ), array( 'time' => 12, 'title' => 'a > b' ), array( 'time' => 13, 'title' => 'a < b & c' ) ) ),
			'fractions'               => array( array( array( 'time' => 62.5, 'title' => 'Half' ), array( 'time' => 62.125, 'title' => 'Eighth' ), array( 'time' => 3723.04, 'title' => 'Hours' ) ) ),
			'rounding boundaries'     => array( array( array( 'time' => 1.9996, 'title' => 'Up' ), array( 'time' => 59.9996, 'title' => 'Minute' ), array( 'time' => 1.0005, 'title' => 'A' ), array( 'time' => 1.0006, 'title' => 'B' ), array( 'time' => 604799.9996, 'title' => 'Max' ) ) ),
			'titles that look odd'    => array( array( array( 'time' => 5, 'title' => '2024 plans' ), array( 'time' => 6, 'title' => '- dash first' ), array( 'time' => 7, 'title' => "Two\nlines\t here" ), array( 'time' => 8, 'title' => "\u{2014} em dash" ), array( 'time' => 10, 'title' => '-' ) ) ),
			'rows the player drops'   => array( array( array( 'time' => -1, 'title' => 'Negative' ), array( 'time' => 3, 'title' => '   ' ), array( 'title' => 'No time' ), 'not a row', array( 'time' => 4, 'title' => '<b></b>' ), array( 'time' => 9, 'title' => 'Kept' ) ) ),
		);
	}

	/** A chapter list as normalize()'s keys (times to the millisecond) and titles. */
	private static function keyed( array $chapters ): array {
		return array_map( static fn( $c ) => array( sprintf( '%.3F', $c['time'] ), $c['title'] ), $chapters );
	}

	/**
	 * The Chapters box filled from a file shows, once rendered, what the file's chapters show,
	 * also after wp_kses (run over block attributes on save without unfiltered_html), which drops
	 * from a bare `<` to the next `>`: the lines hold no `<`.
	 */
	#[DataProvider( 'file_chapters' )]
	public function test_editable_lines_render_as_the_file_would( array $raw ): void {
		$lines  = Chapters::editable_lines( $raw );
		$expect = self::keyed( Chapters::normalize( array_values( array_filter( $raw, 'is_array' ) ) ) );
		$this->assertSame( $expect, self::keyed( Chapters::from_lines( $lines ) ) );
		$this->assertCount( count( $expect ), '' === $lines ? array() : explode( "\n", $lines ) );
		$this->assertStringNotContainsString( '<', $lines );
		// What kses does to what's left: a bare & or > becomes an entity, which decodes back.
		$kses = str_replace( '>', '&gt;', (string) preg_replace( '/&(?!#?[A-Za-z0-9]+;)/', '&amp;', $lines ) );
		$this->assertSame( $expect, self::keyed( Chapters::from_lines( $kses ) ) );
	}

	public function test_editable_lines_text(): void {
		$this->assertSame(
			"0:00 Introduction\n0:02 Rounded up\n0:15 News &\n1:02.5 Q&A &lt;3 &amp;lt;\n1:02:03.04 - - dash first",
			Chapters::editable_lines( array(
				array( 'time' => 3723.04, 'title' => '- dash first' ),
				array( 'time' => 15, 'title' => "News &\n <Notes>" ),
				array( 'time' => 0, 'title' => 'Introduction' ),
				array( 'time' => 1.9996, 'title' => 'Rounded up' ),
				array( 'time' => 62.5, 'title' => 'Q&amp;A <3 &amp;lt;' ),
			) )
		);
		$this->assertSame( '', Chapters::editable_lines( array() ) );
	}
}
