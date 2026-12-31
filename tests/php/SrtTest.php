<?php
namespace Cueflag\Tests;

use Cueflag\Srt;
use Cueflag\Vtt;

/** SubRip cues, in Vtt::parse()'s shape and under its caps (captions plan Task 2). */
final class SrtTest extends TestCase {
	private const SRT = "1\n00:00:01,000 --> 00:00:04,250\nHello and welcome\nto the training.\n\n2\n00:00:05,500 --> 00:00:07,000\nA second cue.\n";

	public function test_cues_have_vtt_s_shape(): void {
		$this->assertSame(
			array(
				array( 1.0, 4.25, 'Hello and welcome to the training.', '' ),
				array( 5.5, 7.0, 'A second cue.', '' ),
			),
			Srt::parse( self::SRT )
		);
	}

	public function test_bom_and_windows_line_endings(): void {
		$this->assertSame( Srt::parse( self::SRT ), Srt::parse( "\xEF\xBB\xBF" . str_replace( "\n", "\r\n", self::SRT ) ) );
		$this->assertSame( Srt::parse( self::SRT ), Srt::parse( str_replace( "\n", "\r", self::SRT ) ) );
	}

	public function test_missing_index_lines_and_either_millisecond_mark(): void {
		$srt = "00:00:01.000 --> 00:00:04,250\nHello and welcome\nto the training.\n\n00:00:05,500-->00:00:07.000\nA second cue.";
		$this->assertSame( Srt::parse( self::SRT ), Srt::parse( $srt ) );
	}

	public function test_a_missing_blank_line_doesnt_swallow_the_next_cue(): void {
		$srt  = "1\n00:00:01,000 --> 00:00:02,000\nOne\n2\n00:00:03,000 --> 00:00:04,000\nTwo\n";
		$cues = Srt::parse( $srt );
		// The "2" is read as the first cue's text, as Vtt does with a stray line.
		$this->assertSame( array( 1.0, 3.0 ), array_column( $cues, 0 ) );
		$this->assertSame( 'Two', $cues[1][2] );
	}

	public function test_hours_past_99_and_coordinates_after_the_timing(): void {
		$cues = Srt::parse( "1\n100:00:00,000 --> 100:00:01,500  X1:100 X2:200 Y1:10 Y2:20\nLate\n" );
		$this->assertSame( array( array( 360000.0, 360001.5, 'Late', '' ) ), $cues );
	}

	public function test_tags_and_positioning_codes_are_removed(): void {
		$srt  = "1\n00:00:01,000 --> 00:00:02,000\n{\\an8}<i>Quiet</i> <font color=\"#ff0000\">please</font> &amp; thanks\n";
		$this->assertSame( 'Quiet please & thanks', Srt::parse( $srt )[0][2] );
	}

	public function test_bad_timings_and_empty_cues_are_dropped(): void {
		$srt = "1\n00:00:05,000 --> 00:00:01,000\nends before it starts\n\n2\n00:00:06,000 --> 00:00:07,000\n<i></i>\n\n3\n00:00:08,000 --> 00:00:09,000\nKept\n";
		$this->assertSame( array( array( 8.0, 9.0, 'Kept', '' ) ), Srt::parse( $srt ) );
	}

	public function test_text_that_isnt_srt_has_no_cues(): void {
		$this->assertSame( array(), Srt::parse( '' ) );
		$this->assertSame( array(), Srt::parse( "Just some notes.\nNo timings here.\n" ) );
		$this->assertSame( array(), Srt::parse( "1\n00:00:01 --> 00:00:02\nno milliseconds\n" ) );
		$this->assertSame( array(), Srt::parse( '{"cues":[]}' ) );
	}

	public function test_vtt_s_caps_apply(): void {
		$long = "1\n00:00:00,000 --> 00:00:01,000\n" . str_repeat( 'é', Vtt::MAX_TEXT + 50 ) . "\n";
		$this->assertSame( Vtt::MAX_TEXT, mb_strlen( Srt::parse( $long )[0][2] ) );
		$many = str_repeat( "00:00:00,000 --> 00:00:01,000\nx\n\n", Vtt::MAX_CUES + 10 );
		$this->assertCount( Vtt::MAX_CUES, Srt::parse( $many ) );
	}

	public function test_hostile_input_is_cheap_and_bounded(): void {
		$t0   = microtime( true );
		$srt  = "1\n00:00:00,000 --> 00:00:01,000\n" . str_repeat( '{\\', 200000 ) . str_repeat( '<i><', 200000 ) . "\n\n";
		$srt .= "99999999:00:00,000 --> 99999999:00:01,000\nx\n\n";
		$srt .= str_repeat( '0', 3000000 ) . ",000 --> 00:00:01,000\n";
		$cues = Srt::parse( $srt );
		$this->assertLessThan( 2.0, microtime( true ) - $t0 );
		foreach ( $cues as $cue ) {
			$this->assertLessThanOrEqual( Vtt::MAX_TEXT, mb_strlen( $cue[2] ) );
			$this->assertLessThan( 1e6, $cue[0] );
		}
	}

	public function test_a_bad_byte_costs_nothing_but_itself(): void {
		$cues = Srt::parse( "1\n00:00:01,000 --> 00:00:02,000\nIt\x92s fine\n" );
		$this->assertCount( 1, $cues );
		$this->assertTrue( mb_check_encoding( $cues[0][2], 'UTF-8' ) );
	}
}
