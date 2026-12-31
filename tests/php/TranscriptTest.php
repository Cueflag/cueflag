<?php
namespace Cueflag\Tests;

use Cueflag\Transcript;
use Cueflag\Vtt;

final class TranscriptTest extends TestCase {
	private function doc(): Transcript {
		$json = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		return Transcript::from_array( json_decode( $json, true ) );
	}

	/** One paragraph with the given segments, for the tiling rules. */
	private function tiled( string $text, array $segments ): array {
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => $text, 'segments' => $segments ) ) ) );
		return $doc->pieces( $doc->paragraphs[0] );
	}

	public function test_labels_lose_controls_and_bidi_overrides(): void {
		$doc = Transcript::from_array( array(
			'chapters'   => array( array( 'time' => 0, 'title' => "Intro\u{202E}txt.exe\x07" ) ),
			'paragraphs' => array( array( 'text' => 'x', 'speaker' => "Bla\x00ine\u{2066}\u{2069}\x1B[31m", 'chapter' => "One\u{202A}\x7F\tTwo" ) ),
		) );
		$this->assertSame( 'Blaine[31m', $doc->paragraphs[0]['speaker'] );
		$this->assertSame( "One\tTwo", $doc->paragraphs[0]['chapter'] );
		$this->assertSame( 'Introtxt.exe', $doc->chapters[0]['title'] );
	}

	public function test_text_loses_controls_and_overrides_and_still_tiles(): void {
		// "ab" + RLO + "cd" + BEL + "e", with tab and newline kept; one segment is only a control.
		$text   = "ab\u{202E}cd\x07\te\nf";
		$pieces = $this->tiled( $text, array(
			array( 't' => 0, 's' => 0, 'e' => 2 ),
			array( 't' => 1, 's' => 2, 'e' => 5 ),
			array( 't' => 2, 's' => 5, 'e' => 6 ),  // BEL alone: dropped
			array( 't' => 3, 's' => 6, 'e' => 10 ),
		) );
		$this->assertSame( array( 'ab', 'cd', "\te\nf" ), array_column( $pieces, 'text' ) );
		$this->assertSame( array( 0.0, 1.0, 3.0 ), array_column( $pieces, 'time' ) );
	}

	public function test_text_with_bad_offsets_and_controls_is_untimed(): void {
		$pieces = $this->tiled( "a\x01b", array( array( 't' => 0, 's' => 0, 'e' => 9 ) ) );
		$this->assertSame( array( 'ab' ), array_column( $pieces, 'text' ) );
		$this->assertNull( $pieces[0]['time'] );
	}

	public function test_text_of_only_controls_is_no_paragraph(): void {
		$this->assertNull( Transcript::from_array( array( 'paragraphs' => array( array( 'text' => "\u{202E}\x01" ) ) ) ) );
	}

	public function test_reads_the_pipeline_shape(): void {
		$doc = $this->doc();
		$this->assertCount( 3, $doc->paragraphs );
		$this->assertSame( 'json', $doc->source );
		$this->assertSame( array( 0.0, 15.0 ), array_column( $doc->chapters, 'time' ) );
	}

	public function test_pieces_use_character_offsets(): void {
		$pieces = $this->doc()->pieces( $this->doc()->paragraphs[0] );
		$this->assertSame( array( 'Welcome, everybody — it’s “Hot Seats” day. ', 'Let’s start with backups.' ), array_column( $pieces, 'text' ) );
		$this->assertSame( array( 0.0, 4.767 ), array_column( $pieces, 'time' ) );
	}

	public function test_a_paragraph_that_does_not_tile_renders_untimed(): void {
		$doc = $this->doc();
		$this->assertSame( array( array( 'text' => $doc->paragraphs[1]['text'], 'time' => null, 'end' => null ) ), $doc->pieces( $doc->paragraphs[1] ) );
	}

	public function test_segments_must_tile_exactly_in_order(): void {
		$seg = static fn( $t, $s, $e ) => array( 't' => $t, 's' => $s, 'e' => $e );
		$this->assertNotNull( $this->tiled( 'aaaa', array( $seg( 0, 0, 2 ), $seg( 1, 2, 4 ) ) )[0]['time'] );
		$this->assertNull( $this->tiled( 'aaaa', array( $seg( 0, 2, 4 ), $seg( 1, 0, 2 ) ) )[0]['time'], 'out of order, though the characters match' );
		$this->assertNull( $this->tiled( 'aaaa', array( $seg( 0, 0, 2 ), $seg( 1, 1, 4 ) ) )[0]['time'], 'overlap' );
		$this->assertNull( $this->tiled( 'aaaa', array( $seg( 0, 0, 1 ), $seg( 1, 2, 4 ) ) )[0]['time'], 'gap' );
		$this->assertNull( $this->tiled( 'aaaa', array( $seg( 0, 0, 3 ) ) )[0]['time'], 'short' );
		$this->assertNull( $this->tiled( 'aaaa', array( $seg( 0, 1, 4 ) ) )[0]['time'], 'late start' );
	}

	public function test_one_bad_segment_drops_the_paragraphs_timing_not_its_text(): void {
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => 'Hi there', 'segments' => array( array( 't' => 0, 's' => 0, 'e' => 2 ), array( 't' => 'x', 's' => 2, 'e' => 8 ) ) ) ) ) );
		$this->assertSame( array(), $doc->paragraphs[0]['segments'] );
		$this->assertSame( 'Hi there', $doc->pieces( $doc->paragraphs[0] )[0]['text'] );
	}

	public function test_rejects_what_is_not_a_transcript(): void {
		$this->assertNull( Transcript::from_array( null ) );
		$this->assertNull( Transcript::from_array( array( 'paragraphs' => 'no' ) ) );
		$this->assertNull( Transcript::from_array( array( 'paragraphs' => array( array( 'text' => '   ' ), 'junk' ) ) ) );
	}

	public function test_bounds(): void {
		$many = array_fill( 0, Transcript::MAX_PARAGRAPHS + 5, array( 'text' => 'x' ) );
		$this->assertCount( Transcript::MAX_PARAGRAPHS, Transcript::from_array( array( 'paragraphs' => $many ) )->paragraphs );
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => 'x', 'speaker' => str_repeat( 'é', 500 ), 'time' => -3 ) ) ) );
		$this->assertSame( 200, mb_strlen( $doc->paragraphs[0]['speaker'] ) );
		$this->assertSame( 0.0, $doc->paragraphs[0]['time'] );
	}

	public function test_text_and_totals_are_capped(): void {
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => str_repeat( 'a', Transcript::MAX_TEXT + 50 ), 'segments' => array( array( 't' => 0, 's' => 0, 'e' => Transcript::MAX_TEXT + 50 ) ) ) ) ) );
		$this->assertSame( Transcript::MAX_TEXT, mb_strlen( $doc->paragraphs[0]['text'] ) );
		$this->assertNull( $doc->pieces( $doc->paragraphs[0] )[0]['time'], 'a cut paragraph no longer tiles' );
		$big = array_fill( 0, 200, array( 'text' => str_repeat( 'a', Transcript::MAX_TEXT ) ) );
		$this->assertLessThanOrEqual( Transcript::MAX_TOTAL_TEXT, array_sum( array_map( static fn( $p ) => mb_strlen( $p['text'] ), Transcript::from_array( array( 'paragraphs' => $big ) )->paragraphs ) ) );
		$chapters = array_fill( 0, Transcript::MAX_CHAPTERS + 5, array( 'time' => 1, 'title' => 'x' ) );
		$this->assertCount( Transcript::MAX_CHAPTERS, Transcript::from_array( array( 'paragraphs' => array( array( 'text' => 'x' ) ), 'chapters' => $chapters ) )->chapters );
	}

	public function test_times_are_finite_and_not_negative(): void {
		$seg = array( 't' => INF, 's' => 0, 'e' => 1 );
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => 'x', 'time' => NAN, 'segments' => array( $seg ) ), array( 'text' => 'y', 'time' => 1e999 ), array( 'text' => 'z', 'segments' => array( array( 't' => -1, 's' => 0, 'e' => 1 ) ) ) ),
			'chapters' => array( array( 'time' => -5, 'title' => 'Neg' ), array( 'time' => INF, 'title' => 'Inf' ), array( 'time' => 3, 'title' => '' ) ) ) );
		$this->assertSame( array( 0.0, 0.0, 0.0 ), array_column( $doc->paragraphs, 'time' ) );
		$this->assertSame( array( array(), array(), array() ), array_column( $doc->paragraphs, 'segments' ) );
		$this->assertSame( array(), $doc->chapters );
	}

	public function test_search_cues_are_trimmed_segments_with_ends(): void {
		$cues = $this->doc()->search_cues();
		$this->assertSame( array( 0.0, 4.766, 'Welcome, everybody — it’s “Hot Seats” day.' ), $cues[0] );
		$this->assertSame( array( 15.2, 21.5, 'This paragraph was edited after its cue points were made.' ), $cues[2] ); // untimed: runs to the next paragraph
		$this->assertSame( array( 21.5, 21.5, '[gallery] is not a shortcode here.' ), $cues[3] );
	}

	public function test_round_trips_through_the_cache_shape(): void {
		$doc = $this->doc();
		$this->assertEquals( $doc, Transcript::from_array( $doc->to_array(), $doc->to_array()['source'] ) );
	}

	public function test_from_json_reads_a_document_and_refuses_the_unbounded(): void {
		$json = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		$this->assertCount( 3, Transcript::from_json( $json )->paragraphs );
		$this->assertNull( Transcript::from_json( '{"paragraphs":' . str_repeat( '[', 2000 ) . str_repeat( ']', 2000 ) . '}' ), 'too deep' );
		$this->assertNull( Transcript::from_json( '{"paragraphs":[{"text":"' . str_repeat( 'a', Transcript::MAX_BYTES ) . '"}]}' ), 'too large' );
		$this->assertNull( Transcript::from_json( 'WEBVTT' ) );
		$this->assertNull( Transcript::from_json( '[1,2]' ) );
	}

	public function test_from_json_tolerates_a_byte_order_mark(): void {
		$this->assertCount( 1, Transcript::from_json( "\xEF\xBB\xBF" . '{"paragraphs":[{"text":"Hi"}]}' )->paragraphs );
	}

	public function test_groups_caption_cues_into_tiling_paragraphs(): void {
		$cues = Vtt::parse( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/notes.vtt' ) );
		$doc  = Transcript::from_cues( $cues, 'vtt' );
		$this->assertSame( 'vtt', $doc->source );
		// Blaine's two cues join; Dana (voice change, ">>", 4 s gap) starts a new paragraph; the hour-later cue another.
		$this->assertSame( array( 'Welcome, everybody — it’s “Hot Seats” day. Let’s start.', 'Thanks, Blaine.', 'Late <cue>' ), array_column( $doc->paragraphs, 'text' ) );
		$this->assertSame( array( 'Blaine Moore', 'Dana', '' ), array_column( $doc->paragraphs, 'speaker' ) );
		foreach ( $doc->paragraphs as $p ) {
			$this->assertNotNull( $doc->pieces( $p )[0]['time'], 'every grouped paragraph tiles' );
		}
	}

	public function test_a_leading_dash_or_marker_starts_a_paragraph(): void {
		$doc = Transcript::from_cues( array( array( 0.0, 1.0, 'One.', '' ), array( 1.1, 2.0, '- Two.', '' ), array( 2.1, 3.0, '>> Three.', '' ), array( 3.1, 4.0, 'Four.', '' ) ), 'vtt' );
		$this->assertSame( array( 'One.', 'Two.', 'Three. Four.' ), array_column( $doc->paragraphs, 'text' ) );
	}

	public function test_a_gap_of_two_seconds_starts_a_paragraph(): void {
		$doc = Transcript::from_cues( array( array( 0.0, 1.0, 'One', '' ), array( 2.9, 4.0, 'Two', '' ), array( 6.0, 7.0, 'Three', '' ) ), 'vtt' );
		$this->assertSame( array( 'One Two', 'Three' ), array_column( $doc->paragraphs, 'text' ) );
	}

	public function test_long_runs_break_at_a_sentence_after_400_characters(): void {
		$cues = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$cues[] = array( $i * 2.0, $i * 2.0 + 1.9, 'This is sentence number ' . $i . '.', '' );
		}
		$doc = Transcript::from_cues( $cues, 'captions' );
		$this->assertGreaterThan( 1, count( $doc->paragraphs ) );
		foreach ( $doc->paragraphs as $p ) {
			$this->assertLessThan( 460, mb_strlen( $p['text'] ) );
			$this->assertNotNull( $doc->pieces( $p )[0]['time'] );
		}
	}

	public function test_a_run_with_no_sentence_ends_breaks_at_1200_characters(): void {
		$cues = array();
		for ( $i = 0; $i < 100; $i++ ) {
			$cues[] = array( $i * 1.0, $i + 0.9, 'and then some more words without a stop', '' );
		}
		$doc = Transcript::from_cues( $cues, 'captions' );
		$this->assertGreaterThan( 1, count( $doc->paragraphs ) );
		foreach ( $doc->paragraphs as $p ) {
			$this->assertLessThan( 1300, mb_strlen( $p['text'] ) );
			$this->assertNotNull( $doc->pieces( $p )[0]['time'] );
		}
	}

	public function test_grouping_skips_bad_cues_and_caps_paragraphs(): void {
		$doc = Transcript::from_cues( array( array( -1.0, 1.0, 'neg', '' ), array( NAN, 1.0, 'nan', '' ), array( 0.0, INF, 'inf', '' ), array( 1.0, 2.0, 123, '' ), 'junk', array( 3.0, 4.0, 'ok', '' ), array( 5.0, 6.0, '>>', '' ) ), 'vtt' );
		$this->assertSame( array( 'ok' ), array_column( $doc->paragraphs, 'text' ) );
		$this->assertNull( Transcript::from_cues( array(), 'vtt' ) );
		$cues = array();
		for ( $i = 0; $i < Transcript::MAX_PARAGRAPHS + 10; $i++ ) {
			$cues[] = array( $i * 10.0, $i * 10.0 + 1, 'x', '' );
		}
		$doc = Transcript::from_cues( $cues, 'vtt' );
		$this->assertCount( Transcript::MAX_PARAGRAPHS, $doc->paragraphs );
		$this->assertNotNull( $doc->pieces( $doc->paragraphs[ Transcript::MAX_PARAGRAPHS - 1 ] )[0]['time'] );
	}

	public function test_a_file_under_the_byte_cap_cannot_exhaust_memory(): void {
		$json = '{"x":[' . str_repeat( '[0],', 400000 ) . '[0]]}';
		$this->assertLessThan( Transcript::MAX_BYTES, strlen( $json ) );
		memory_reset_peak_usage();
		$before = memory_get_peak_usage();
		$this->assertNull( Transcript::from_json( $json ) );
		$this->assertNull( Transcript::from_json( '{"paragraphs":[{"text":"a"}],' . str_repeat( '"a":{},', 150000 ) . '"z":0}' ) );
		$this->assertLessThan( 16 * 1048576, memory_get_peak_usage() - $before, 'refused before json_decode builds the tree' );
	}

	public function test_the_voice_change_rule_stands_alone(): void {
		$doc = Transcript::from_cues( array( array( 0.0, 1.0, 'Hello.', 'Ann' ), array( 1.1, 2.0, 'Hi.', 'Bob' ), array( 2.1, 3.0, 'Again.', 'Bob' ), array( 3.1, 4.0, 'Anon.', '' ) ), 'vtt' );
		$this->assertSame( array( 'Hello.', 'Hi. Again. Anon.' ), array_column( $doc->paragraphs, 'text' ) );
	}

	public function test_an_exact_two_second_gap_breaks_despite_float_rounding(): void {
		$doc = Transcript::from_cues( array( array( 0.0, 0.3, 'One', '' ), array( 2.3, 3.0, 'Two', '' ) ), 'vtt' );
		$this->assertCount( 2, $doc->paragraphs );
	}

	public function test_many_tiny_cues_still_tile(): void {
		$cues = array();
		for ( $i = 0; $i < 700; $i++ ) {
			$cues[] = array( $i * 0.1, $i * 0.1 + 0.09, 'a', '' );
		}
		$doc = Transcript::from_cues( $cues, 'captions' );
		$this->assertGreaterThan( 1, count( $doc->paragraphs ) );
		foreach ( $doc->paragraphs as $p ) {
			$this->assertLessThanOrEqual( Transcript::MAX_SEGMENTS, count( $p['segments'] ) );
			$this->assertNotNull( $doc->pieces( $p )[0]['time'] );
		}
	}

	public function test_sentence_ends_in_other_scripts_and_cjk_joins(): void {
		$cues = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$cues[] = array( $i * 1.0, $i + 0.9, str_repeat( '日本語', 5 ) . '。', '' );
		}
		$doc = Transcript::from_cues( $cues, 'captions' );
		$this->assertGreaterThan( 1, count( $doc->paragraphs ) );
		$this->assertStringNotContainsString( ' ', $doc->paragraphs[0]['text'] );
		$this->assertNotNull( $doc->pieces( $doc->paragraphs[0] )[0]['time'] );
	}

	public function test_a_bare_marker_breaks_the_next_paragraph(): void {
		$doc = Transcript::from_cues( array( array( 0.0, 1.0, 'One.', '' ), array( 1.1, 1.5, '>>', '' ), array( 1.6, 2.0, 'Two.', '' ) ), 'vtt' );
		$this->assertSame( array( 'One.', 'Two.' ), array_column( $doc->paragraphs, 'text' ) );
	}

	public function test_a_paragraph_never_passes_1200_characters(): void {
		$cues = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$cues[] = array( $i * 1.0, $i + 0.9, str_repeat( 'w', 190 ), '' );
		}
		foreach ( Transcript::from_cues( $cues, 'captions' )->paragraphs as $p ) {
			$this->assertLessThanOrEqual( 1200, mb_strlen( $p['text'] ) );
		}
	}

	public function test_zero_is_never_negative_and_time_follows_the_first_segment(): void {
		$doc = Transcript::from_array( array( 'paragraphs' => array( array( 'text' => 'ab', 'time' => 9, 'segments' => array( array( 't' => -0.0, 's' => 0, 'e' => 2 ) ) ) ) ) );
		$this->assertSame( '0', (string) $doc->paragraphs[0]['segments'][0]['t'] );
		$this->assertSame( 0.0, $doc->paragraphs[0]['time'] );
		$this->assertSame( '0', (string) $doc->search_cues()[0][0] );
	}

	public function test_segment_caps(): void {
		$seg   = static fn( $n ) => array_map( static fn( $i ) => array( 't' => $i, 's' => $i, 'e' => $i + 1 ), range( 0, $n - 1 ) );
		$para  = static fn( $n ) => array( 'text' => str_repeat( 'a', $n ), 'segments' => $seg( $n ) );
		$over  = Transcript::from_array( array( 'paragraphs' => array( $para( Transcript::MAX_SEGMENTS + 1 ) ) ) );
		$this->assertNull( $over->pieces( $over->paragraphs[0] )[0]['time'] );
		$all = Transcript::from_array( array( 'paragraphs' => array_fill( 0, Transcript::MAX_TOTAL_SEGMENTS / Transcript::MAX_SEGMENTS + 1, $para( Transcript::MAX_SEGMENTS ) ) ) );
		$this->assertNotNull( $all->pieces( $all->paragraphs[199] )[0]['time'] );
		$this->assertNull( $all->pieces( $all->paragraphs[200] )[0]['time'] );
	}

	public function test_the_byte_cap_is_two_mebibytes(): void {
		$doc = '{"paragraphs":[{"text":"a"}]}';
		$this->assertNotNull( Transcript::from_json( $doc . str_repeat( ' ', 2097152 - strlen( $doc ) ) ) );
		$this->assertNull( Transcript::from_json( $doc . str_repeat( ' ', 2097153 - strlen( $doc ) ) ) );
	}

	public function test_json_depth_is_capped_at_the_decoders_64(): void {
		$nested = static fn( int $depth ) => '{"paragraphs":[{"text":"a"}],"x":' . str_repeat( '[', $depth - 1 ) . '0' . str_repeat( ']', $depth - 1 ) . '}';
		$this->assertNotNull( Transcript::from_json( $nested( 63 ) ) ); // PHP counts the depth limit itself: depth 64 allows 63 levels
		$this->assertNull( Transcript::from_json( $nested( 64 ) ) );
	}

	public function test_closing_quotes_after_a_sentence_end_still_end_it(): void {
		foreach ( array( '»', '」', '』' ) as $closer ) {
			$doc = Transcript::from_cues( array( array( 0.0, 1.0, str_repeat( 'word ', 90 ) . 'end.' . $closer, '' ), array( 1.1, 2.0, 'Next.', '' ) ), 'captions' );
			$this->assertSame( 2, count( $doc->paragraphs ), $closer );
		}
	}
}
