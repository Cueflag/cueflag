<?php
namespace Cueflag\Tests;

use Cueflag\Vtt;

final class VttTest extends TestCase {
	private function fixture( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/' . $name );
	}

	public function test_mux_segment_shape(): void {
		$cues = Vtt::parse( $this->fixture( 'hls/0.vtt' ) );
		$this->assertCount( 3, $cues );
		$this->assertSame( array( 0.22, 3.9, 'Hello and welcome to the training.', '' ), $cues[0] );
	}

	public function test_settings_tags_entities_and_line_breaks(): void {
		$cues = Vtt::parse( $this->fixture( 'hls/1.vtt' ) );
		$this->assertSame( 'A few resources & a worksheet, spread over two lines.', $cues[1][2] );
	}

	public function test_bom_crlf_notes_style_voices_hours(): void {
		$vtt  = str_replace( "\n", "\r\n", $this->fixture( 'transcript/notes.vtt' ) );
		$cues = Vtt::parse( $vtt );
		$this->assertCount( 4, $cues ); // NOTE and STYLE are not cues
		$this->assertSame( array( 0.0, 2.5, 'Welcome, everybody — it’s “Hot Seats” day.', 'Blaine Moore' ), $cues[0] );
		$this->assertSame( 'Dana', $cues[2][3] );
		$this->assertSame( '>> Thanks, Blaine.', $cues[2][2] );
		$this->assertSame( array( 3600.0, 3601.0, 'Late <cue>', '' ), $cues[3] );
	}

	public function test_rejects_non_vtt_and_bad_timings(): void {
		$this->assertSame( array(), Vtt::parse( "1\n00:00:01,000 --> 00:00:02,000\nSRT, not VTT" ) );
		$this->assertSame( array(), Vtt::parse( "WEBVTT\n\n00:00:05.000 --> 00:00:01.000\nends before it starts" ) );
		$this->assertSame( array(), Vtt::parse( "WEBVTTX\n\n00:00:01.000 --> 00:00:02.000\nnot a header" ) );
	}

	public function test_merge_dedupes_across_segments_and_sorts(): void {
		$merged = Vtt::merge( array( Vtt::parse( $this->fixture( 'hls/1.vtt' ) ), Vtt::parse( $this->fixture( 'hls/0.vtt' ) ) ) );
		$this->assertCount( 4, $merged );
		$this->assertSame( array( 0.22, 4.74, 28.14, 31.1 ), array_column( $merged, 0 ) );
	}

	public function test_bounds(): void {
		$long = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n" . str_repeat( 'é', Vtt::MAX_TEXT + 50 );
		$this->assertSame( Vtt::MAX_TEXT, mb_strlen( Vtt::parse( $long )[0][2] ) );
	}

	public function test_cue_count_is_capped(): void {
		$vtt = "WEBVTT\n\n" . str_repeat( "00:00:00.000 --> 00:00:01.000\nx\n\n", Vtt::MAX_CUES + 10 );
		$this->assertCount( Vtt::MAX_CUES, Vtt::parse( $vtt ) );
	}

	public function test_hostile_input_is_cheap_and_bounded(): void {
		$t0 = microtime( true );
		// Many unclosed tags and <rt> openers in one cue, a huge line, a huge timestamp.
		$vtt  = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n" . str_repeat( '<rt><', 200000 ) . "\n\n";
		$vtt .= "99999999:00:00.000 --> 99999999:00:01.000\nx\n\n";
		$vtt .= str_repeat( 'a', 3000000 ) . "\n";
		$cues = Vtt::parse( $vtt );
		$this->assertLessThan( 2.0, microtime( true ) - $t0 );
		foreach ( $cues as $cue ) {
			$this->assertLessThanOrEqual( Vtt::MAX_TEXT, mb_strlen( $cue[2] ) );
		}
		$this->assertCount( 0, array_filter( $cues, static fn( $c ) => $c[0] > 1e6 ) );
	}

	public function test_a_split_multibyte_character_does_not_drop_the_cue(): void {
		$vtt = "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\n" . str_repeat( '€', 20000 );
		$this->assertNotSame( array(), Vtt::parse( $vtt ) );
	}

	public function test_memory_is_bounded_for_hostile_shapes(): void {
		$cases = array(
			'lines'  => "WEBVTT\n\n00:00.000 --> 00:01.000\n" . str_repeat( "a\n", 1000000 ),
			'blocks' => "WEBVTT\n\n" . str_repeat( "a\n\n", 700000 ),
		);
		foreach ( $cases as $name => $vtt ) {
			$base = memory_get_usage();
			memory_reset_peak_usage();
			Vtt::parse( $vtt );
			$this->assertLessThan( 20 * 1048576, memory_get_peak_usage() - $base, $name );
		}
	}

	public function test_a_bad_byte_costs_only_its_own_cue(): void {
		$vtt  = "WEBVTT\n\n00:00.000 --> 00:01.000\nit\x92s fine\n\n00:01.000 --> 00:02.000\nclean\n";
		$cues = Vtt::parse( $vtt );
		$this->assertCount( 2, $cues );
		$this->assertSame( 'clean', $cues[1][2] );
		$this->assertStringStartsWith( 'it', $cues[0][2] );
		$this->assertTrue( mb_check_encoding( $cues[0][2], 'UTF-8' ) );
	}

	public function test_invisibles_entities_and_control_characters(): void {
		$vtt  = "WEBVTT\n\n00:00.000 --> 00:01.000\na&nbsp;b&lrm;c&rlm;d\u{200B}e\u{FEFF}f\u{202E}g\x01h\n";
		$this->assertSame( 'a bcdefgh', Vtt::parse( $vtt )[0][2] );
	}

	public function test_empty_cues_are_dropped(): void {
		$this->assertSame( array(), Vtt::parse( "WEBVTT\n\n00:00.000 --> 00:01.000\n<i></i>\n\n00:01.000 --> 00:02.000\n" ) );
	}

	public function test_lenient_arrows_and_missing_blank_line(): void {
		$vtt  = "WEBVTT\n\n00:00.000-->00:01.000\none\n00:01.000\t-->\t00:02.000\ntwo\n";
		$cues = Vtt::parse( $vtt );
		$this->assertCount( 2, $cues );
		$this->assertSame( 'one', $cues[0][2] );
		$this->assertSame( 'two', $cues[1][2] );
	}

	public function test_timing_in_the_header_block_is_not_a_cue(): void {
		$this->assertSame( array(), Vtt::parse( "WEBVTT\n00:00.000 --> 00:01.000\nheader text\n" ) );
	}

	public function test_ruby_text_with_a_class_is_removed(): void {
		$cues = Vtt::parse( "WEBVTT\n\n00:00.000 --> 00:01.000\n<ruby>漢<rt.x>kan</rt></ruby>\n" );
		$this->assertSame( '漢', $cues[0][2] );
	}

	public function test_bare_identifier_at_the_end_of_a_segment(): void {
		$this->assertCount( 3, Vtt::parse( $this->fixture( 'hls/0.vtt' ) ) );
	}

	public function test_overlapping_distinct_cues_are_both_kept(): void {
		$a = array( array( 0.0, 5.0, 'one', '' ), array( 2.0, 6.0, 'two', '' ) );
		$this->assertCount( 2, Vtt::merge( array( $a, $a ) ) );
		$this->assertSame( array( 'one', 'two' ), array_column( Vtt::merge( array( array_reverse( $a ) ) ), 2 ) );
	}

	public function test_merge_stops_at_its_cap(): void {
		$acc  = array();
		$full = false;
		for ( $seg = 0; $seg < 5 && ! $full; $seg++ ) {
			$cues = array();
			for ( $i = 0; $i < Vtt::MAX_CUES; $i++ ) {
				$cues[] = array( (float) ( $seg * Vtt::MAX_CUES + $i ), 1e9, 'x' . $seg . '-' . $i, '' );
			}
			$full = ! Vtt::merge_into( $acc, $cues );
		}
		$this->assertTrue( $full );
		$this->assertLessThanOrEqual( 2 * Vtt::MAX_CUES, count( $acc ) );
		$this->assertCount( Vtt::MAX_CUES, Vtt::finish( $acc ) );
	}

	public function test_many_rt_openers_after_a_closer_stay_linear(): void {
		$t0 = microtime( true );
		Vtt::parse( "WEBVTT\n\n00:00.000 --> 00:01.000\n</rt>" . str_repeat( '<rt>', 3000 ) );
		$this->assertLessThan( 0.3, microtime( true ) - $t0 );
	}

	public function test_runs_of_blank_lines_do_not_use_the_block_budget(): void {
		$vtt = "WEBVTT\n\n" . str_repeat( "00:00.000 --> 00:01.000\nx\n\n\n\n\n\n\n", Vtt::MAX_CUES );
		$this->assertCount( Vtt::MAX_CUES, Vtt::parse( $vtt ) );
	}

	public function test_voice_stops_at_a_nested_tag(): void {
		$cues = Vtt::parse( "WEBVTT\n\n00:00.000 --> 00:01.000\n<v Bob <i>x</i>\n" );
		$this->assertNotSame( 'Bob <i', $cues[0][3] );
		$this->assertStringNotContainsString( '<', $cues[0][3] );
	}

	public function test_block_cut_does_not_split_a_character(): void {
		$cap = 2 * Vtt::MAX_LINE + Vtt::MAX_RAW;
		for ( $pad = 0; $pad < 3; $pad++ ) {
			$vtt = "WEBVTT\n\n00:00.000 --> 00:01.000\n" . str_repeat( 'a', 4000 ) . "\n" . str_repeat( 'b', 4000 ) . "\n" . str_repeat( 'c', 4000 ) . "\n" . str_repeat( 'd', 3000 + $pad ) . str_repeat( '€', 2000 );
			$this->assertNotSame( array(), Vtt::parse( $vtt ), (string) $cap );
		}
	}
}
