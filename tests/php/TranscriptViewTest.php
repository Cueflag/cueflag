<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Html;
use Cueflag\Transcript;
use Cueflag\TranscriptView;

final class TranscriptViewTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
	}

	private function doc(): Transcript {
		$doc = Transcript::from_json( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ) );
		$this->assertInstanceOf( Transcript::class, $doc );
		return $doc;
	}

	/** A one-paragraph document with $text as its chapter, speaker and words. */
	private function hostile( string $text ): Transcript {
		$doc = Transcript::from_array( array( 'paragraphs' => array(
			array( 'time' => 1.5, 'speaker' => $text, 'chapter' => $text, 'text' => $text, 'segments' => array() ),
		) ) );
		$this->assertInstanceOf( Transcript::class, $doc );
		return $doc;
	}

	public function test_body_marks_chapters_speakers_stamps_and_segments(): void {
		$html = TranscriptView::body( $this->doc() ); // fixtures/transcript/training.json
		$this->assertSame( 2, substr_count( $html, '<h3 class="cueflag-transcript-chapter">' ) );
		$this->assertSame( 3, substr_count( $html, 'class="cueflag-transcript-speaker"' ) ); // Blaine; Blaine again (a new chapter repeats the speaker); Dana
		$this->assertSame( 3, substr_count( $html, '<p class="cueflag-transcript-para"' ) );
		$this->assertStringContainsString( '<p class="cueflag-transcript-para" data-t="0"><button type="button" class="cueflag-transcript-stamp" data-t="0" tabindex="-1" aria-label="Play from 0:00">0:00</button> ', $html );
		$this->assertStringContainsString( '<span class="cueflag-seg" data-t="4.767">Let’s start with backups.</span>', $html );
		$this->assertStringContainsString( 'This paragraph was edited after its cue points were made.</p>', $html ); // untimed: no span
		$this->assertStringContainsString( 'data-t="15.2"', $html );
		$this->assertStringNotContainsString( "\n", $html ); // wpautop can't add <p> or <br>
	}

	public function test_chapter_titles_are_double_encoded(): void {
		$html = TranscriptView::body( $this->doc() );
		$this->assertStringContainsString( '<h3 class="cueflag-transcript-chapter">News &amp; &lt;Notes&gt;</h3>', $html );
		$this->assertStringContainsString( '<h3 class="cueflag-transcript-chapter">Introduction</h3>', $html );
	}

	public function test_heading_level_is_limited(): void {
		$this->assertStringContainsString( '<h2 class="cueflag-transcript-chapter">', TranscriptView::body( $this->doc(), 'h2' ) );
		$this->assertStringContainsString( '<h4 class="cueflag-transcript-chapter">', TranscriptView::body( $this->doc(), 'H4' ) );
		foreach ( array( 'script', 'h1', 'h5', 'h3 onclick=alert(1)', 'img src=x onerror=alert(1)//', '' ) as $bad ) {
			$html = TranscriptView::body( $this->doc(), $bad );
			$this->assertStringContainsString( '<h3 class="cueflag-transcript-chapter">', $html, $bad );
			$this->assertStringNotContainsString( 'onerror', $html, $bad );
			$this->assertStringNotContainsString( 'onclick', $html, $bad );
		}
	}

	public function test_a_paragraph_seeks_to_its_first_segment(): void {
		$doc  = Transcript::from_array( array( 'paragraphs' => array(
			array( 'time' => 10, 'text' => 'Hi there', 'segments' => array( array( 't' => 10.25, 'end' => 12, 's' => 0, 'e' => 8 ) ) ),
		) ) );
		$html = TranscriptView::body( $doc );
		$this->assertStringContainsString( '<p class="cueflag-transcript-para" data-t="10.25"><button type="button" class="cueflag-transcript-stamp" data-t="10.25" tabindex="-1" aria-label="Play from 0:10">0:10</button> <span class="cueflag-seg" data-t="10.25">Hi there</span></p>', $html );
		$this->assertStringNotContainsString( 'cueflag-transcript-chapter', $html );
		$this->assertStringNotContainsString( 'cueflag-transcript-speaker', $html );
	}

	public function test_cue_text_is_always_text(): void {
		$attacks = array(
			'</script><script>alert(1)</script>',
			'"><img src=x onerror=alert(1)>',
			"'><svg onload=alert(1)>",
			'<a href="javascript:alert(1)">x</a>',
			'&lt;script&gt;alert(1)&lt;/script&gt;', // entities stay entities: shown, not decoded
			'<!-- x --><![CDATA[ y ]]>',
			'[cueflag playback_id="abc"] [gallery]',
		);
		foreach ( $attacks as $attack ) {
			$html = TranscriptView::body( $this->hostile( $attack ) );
			$this->assertStringNotContainsString( '<script', $html, $attack );
			$this->assertStringNotContainsString( '<img', $html, $attack );
			$this->assertStringNotContainsString( '<svg', $html, $attack );
			$this->assertStringNotContainsString( '<a ', $html, $attack );
			$this->assertStringNotContainsString( '<!--', $html, $attack );
			$this->assertStringNotContainsString( '[', $html, $attack );
			$this->assertStringNotContainsString( ']', $html, $attack );
			// Every tag left is one of ours.
			preg_match_all( '#<([a-z0-9]+)#', $html, $tags );
			$this->assertSame( array(), array_diff( $tags[1], array( 'h3', 'p', 'button' ) ), $attack );
			// What a browser shows is the text exactly as written.
			$this->assertStringContainsString( $attack, html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $attack );
		}
		$this->assertStringContainsString( '&amp;lt;script&amp;gt;', TranscriptView::body( $this->hostile( '&lt;script&gt;' ) ) );
	}

	public function test_invalid_utf8_does_not_empty_the_text(): void {
		$html = Html::text( "ok \xC3\x28 still" );
		$this->assertStringContainsString( 'ok ', $html );
		$this->assertStringContainsString( ' still', $html );
	}

	private function shell( array $o = array() ): string {
		return TranscriptView::shell( $o + array(
			'id'       => 'intro-transcript',
			'load'     => 'open',
			'for'      => 'intro',
			'source'   => 'pending',
			'expanded' => false,
			'accent'   => '',
			'body'     => '',
			'config'   => array( 'endpoint' => 'https://site.test/wp-json/cueflag/v1/transcript/', 'ref' => 'abc', 'i18n' => array( 'busy' => 'Still [preparing]' ) ),
		) );
	}

	public function test_shell_for_open_starts_collapsed_and_hidden(): void {
		$html = $this->shell();
		$this->assertStringStartsWith( '<cueflag-transcript class="cueflag-transcript" id="intro-transcript" load="open" for="intro" data-cueflag-source="pending">', $html );
		$this->assertStringContainsString( '<button type="button" class="cueflag-transcript-toggle" aria-expanded="false" aria-controls="intro-transcript-body">', $html );
		$this->assertStringContainsString( '<div class="cueflag-transcript-body" id="intro-transcript-body" hidden></div>', $html );
		$this->assertStringContainsString( '<label class="cueflag-transcript-follow" hidden><input type="checkbox" checked> Auto-scroll</label>', $html );
		$this->assertStringContainsString( '<label class="cueflag-transcript-follow cueflag-transcript-highlight" hidden><input type="checkbox" checked> Highlight words</label></div></div>', $html );
		$this->assertStringContainsString( '<p class="cueflag-transcript-status" role="status"></p>', $html );
		$this->assertStringContainsString( '<span class="cueflag-transcript-title">Transcript</span>', $html );
		$this->assertStringEndsWith( '</script></cueflag-transcript>', $html );
		$this->assertStringNotContainsString( "\n", $html );
	}

	public function test_shell_for_visible_starts_expanded_and_empty(): void {
		$html = $this->shell( array( 'load' => 'visible', 'expanded' => true ) );
		$this->assertStringContainsString( 'aria-expanded="true"', $html );
		$this->assertStringContainsString( '<div class="cueflag-transcript-body" id="intro-transcript-body"></div>', $html );
	}

	public function test_shell_for_eager_is_findable_while_collapsed(): void {
		$html = $this->shell( array( 'load' => 'eager', 'source' => 'json', 'body' => '<p class="cueflag-transcript-para">x</p>' ) );
		$this->assertStringContainsString( 'load="eager"', $html );
		$this->assertStringContainsString( 'data-cueflag-source="json"', $html );
		$this->assertStringContainsString( '<div class="cueflag-transcript-body" id="intro-transcript-body" hidden="until-found"><p class="cueflag-transcript-para">x</p></div>', $html );
		$expanded = $this->shell( array( 'load' => 'eager', 'expanded' => true, 'body' => 'x' ) );
		$this->assertStringContainsString( '<div class="cueflag-transcript-body" id="intro-transcript-body">x</div>', $expanded );
		$this->assertStringContainsString( 'aria-expanded="true"', $expanded );
	}

	public function test_shell_without_a_player_has_no_for(): void {
		$this->assertStringNotContainsString( ' for=', $this->shell( array( 'for' => '' ) ) );
	}

	public function test_shell_carries_the_accent(): void {
		$this->assertStringContainsString( ' style="--cueflag-accent:#e8611a;--cueflag-accent-text:#000">', $this->shell( array( 'accent' => '#e8611a' ) ) );
		$this->assertStringNotContainsString( 'style=', $this->shell() );
	}

	public function test_shell_config_is_raw_json_and_the_markup_is_inert(): void {
		$html = $this->shell( array( 'body' => '&#091;gallery&#093;' ) );
		$this->assertSame( 1, preg_match( '#<script type="application/json" class="cueflag-transcript-config">(.*?)</script>#', $html, $m ) );
		$this->assertSame( 'Still [preparing]', json_decode( $m[1], true )['i18n']['busy'] );
		$this->assertStringContainsString( '\\u005bpreparing\\u005d', $m[1] ); // escaped in the string, not entity-encoded
		$this->assertStringNotContainsString( '&#091;', $m[1] );
		$outside = str_replace( $m[0], '', $html );
		$this->assertStringNotContainsString( '[', $outside );
		$this->assertStringNotContainsString( ']', $outside );
	}
}
