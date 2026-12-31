<?php
namespace Cueflag\Tests;

use Cueflag\Skin;

/** The real skin template: tokens, ids and the references between them. */
final class SkinTest extends TestCase {
	private static function template(): string {
		return (string) file_get_contents( CUEFLAG_DIR . 'templates/skin.html' );
	}

	public function test_each_slot_appears_exactly_once(): void {
		$tokens = array( 'media', 'chapters', 'search', 'title', 'player_name', 'label_settings', 'label_quality', 'label_audio', 'label_speed', 'label_captions' );
		foreach ( $tokens as $slot ) {
			$this->assertSame( 1, substr_count( self::template(), '{{' . $slot . '}}' ), $slot );
		}
	}

	public function test_every_skin_is_inside_video_js_s_translations(): void {
		foreach ( array( 'video', 'live', 'embed' ) as $variant ) {
			$this->assertMatchesRegularExpression( '#^<media-i18n><media-container\b.*</media-container></media-i18n>$#s', Skin::render( 'cm1', array(), $variant ), $variant );
		}
	}

	public function test_only_known_tokens(): void {
		preg_match_all( '/\{\{([^}]*)\}\}/', self::template(), $m );
		$this->assertSame(
			array( 'chapters', 'label_audio', 'label_captions', 'label_quality', 'label_settings', 'label_speed', 'media', 'player_name', 'search', 'title', 'uid' ),
			self::sorted( $m[1] )
		);
	}

	public function test_no_raw_angle_brackets_in_attribute_values(): void {
		// wptexturize() (the_content, priority 10, after blocks render) finds tags by their first
		// ">": keys=">" ended the tag there and curled the quotes after it, so the speed hotkeys
		// and the markup after them broke. The HTML parser reads &gt; and &lt; as > and <.
		preg_match_all( '/="[^"]*[<>][^"]*"/', self::template(), $m );
		$this->assertSame( array(), $m[0] );
		$this->assertStringContainsString( '<media-hotkey keys="&gt;" action="speedUp">', self::template() );
		$this->assertStringContainsString( '<media-hotkey keys="&lt;" action="speedDown">', self::template() );
	}

	public function test_no_video_js_class_prefix(): void {
		$this->assertStringNotContainsString( 'vjs-', self::template() );
	}

	public function test_every_id_is_per_instance_and_unique(): void {
		preg_match_all( '/(?<![\w-])id="([^"]*)"/', self::template(), $m );
		$this->assertNotEmpty( $m[1] );
		foreach ( $m[1] as $id ) {
			$this->assertMatchesRegularExpression( '/^\{\{uid\}\}_[A-Za-z0-9_-]+$/D', $id );
		}
		$this->assertSame( count( $m[1] ), count( array_unique( $m[1] ) ) );
	}

	public function test_every_reference_has_an_id(): void {
		$html = self::template();
		preg_match_all( '/(?<![\w-])id="([^"]*)"/', $html, $ids );
		preg_match_all( '/(?<![\w-])(?:trigger|commandfor|for|aria-[a-z]+)="([^"]*\{\{uid\}\}[^"]*)"/', $html, $refs );
		$this->assertNotEmpty( $refs[1] );
		foreach ( $refs[1] as $ref ) {
			foreach ( preg_split( '/\s+/', trim( $ref ) ) as $one ) { // aria-labelledby and friends take id lists
				$this->assertContains( $one, $ids[1], $one );
			}
		}
	}

	public function test_search_markers_sit_in_the_time_slider_once(): void {
		$html = self::template();
		$this->assertSame( 1, substr_count( $html, '<media-time-slider-markers' ) );
		// Between the chapters and the thumb, so the thumb draws over the markers.
		$this->assertMatchesRegularExpression(
			'#<media-time-slider class="media-slider media-time-slider">\s*<media-time-slider-chapters\b.*?</media-time-slider-chapters>\s*<media-time-slider-markers kind="metadata" label="cueflag-search" class="cueflag-search-markers">\s*</media-time-slider-markers>\s*<media-slider-thumb class="media-slider-thumb media-time-slider-thumb">#s',
			$html
		);
	}

	public function test_render_fills_every_slot(): void {
		$html = Skin::render( 'p1', array( 'media' => '<M>', 'chapters' => '<C>', 'search' => '<S>', 'title' => '<T>' ) );
		foreach ( array( '<M>', '<C>', '<S>', '<T>', 'id="p1_seek-back"' ) as $needle ) {
			$this->assertStringContainsString( $needle, $html );
		}
		$this->assertStringNotContainsString( '{{', $html );
	}

	public function test_whitespace_between_tags_is_removed(): void {
		$html = Skin::render( 'p1', array( 'media' => '<M>', 'chapters' => '<C>' ) );
		$this->assertStringNotContainsString( "\n", $html );
		$this->assertDoesNotMatchRegularExpression( '/>\s+</', $html );
		$this->assertStringContainsString( '<span class="media-seek-button-label media-seek-button-backward-label">10</span>', $html ); // text inside tags is kept
	}

	public function test_player_and_every_menu_page_are_named(): void {
		$html = Skin::render( 'p1', array( 'player_name' => ' aria-labelledby="p1_title"' ) );
		$this->assertStringContainsString( '<media-container class="media-skin media-container video-skin" data-theme="neutral" data-preset="video" aria-labelledby="p1_title">', $html );
		// Every menu page has role="menu" and nothing else names it; the submenus' radio groups name only themselves.
		preg_match_all( '#<media-menu-content\b[^>]*>#', $html, $m );
		$this->assertCount( 5, $m[0] );
		foreach ( $m[0] as $tag ) {
			$this->assertMatchesRegularExpression( '/ aria-label="[^"]+"/', $tag );
		}
		foreach ( array( 'Settings', 'Quality', 'Audio', 'Speed', 'Captions' ) as $label ) {
			$this->assertStringContainsString( 'aria-label="' . $label . '"', $html );
		}
	}

	public function test_player_label_defaults_to_video(): void {
		$this->assertStringContainsString( 'data-preset="video" aria-label="Video">', Skin::render( 'p1', array() ) );
	}

	public function test_missing_slots_render_empty(): void {
		$this->assertStringNotContainsString( '{{', Skin::render( 'p1', array() ) );
	}

	/** @param array<int, string> $tokens */
	private static function sorted( array $tokens ): array {
		$tokens = array_values( array_unique( $tokens ) );
		sort( $tokens );
		return $tokens;
	}

	// ---- the live variant (Phase 4, Task 11) -------------------------------------------------------

	private static function live(): string {
		return (string) file_get_contents( CUEFLAG_DIR . 'templates/skin-live.html' );
	}

	public function test_live_slots_appear_once_and_the_vod_only_ones_never(): void {
		foreach ( array( 'media', 'title', 'player_name', 'label_settings', 'label_quality', 'label_audio', 'label_captions' ) as $slot ) {
			$this->assertSame( 1, substr_count( self::live(), '{{' . $slot . '}}' ), $slot );
		}
		foreach ( array( 'chapters', 'search', 'label_speed' ) as $slot ) {
			$this->assertSame( 0, substr_count( self::live(), '{{' . $slot . '}}' ), $slot );
		}
	}

	public function test_live_has_no_seek_bar_seek_buttons_or_time_display(): void {
		foreach ( array( 'media-time-slider', 'media-seek-button', 'media-time-group', 'media-time ', 'seekStep', 'seekToPercent', 'speedUp', 'speedDown', 'media-playback-rate' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, self::live(), $gone );
		}
		$this->assertSame( 1, substr_count( self::live(), '<media-live-button' ) );
		$this->assertStringContainsString( 'data-preset="live-video"{{player_name}}>', self::live() );
		$this->assertStringNotContainsString( 'vjs-', self::live() );
	}

	public function test_live_references_have_ids_and_ids_are_unique(): void {
		$html = self::live();
		preg_match_all( '/(?<![\w-])id="([^"]*)"/', $html, $ids );
		$this->assertSame( count( $ids[1] ), count( array_unique( $ids[1] ) ) );
		preg_match_all( '/(?<![\w-])(?:trigger|commandfor|for|aria-[a-z]+)="([^"]*\{\{uid\}\}[^"]*)"/', $html, $refs );
		$this->assertNotEmpty( $refs[1] );
		foreach ( $refs[1] as $ref ) {
			$this->assertContains( $ref, $ids[1], $ref );
		}
		preg_match_all( '/="[^"]*[<>][^"]*"/', $html, $m );
		$this->assertSame( array(), $m[0] );
	}

	public function test_render_reads_the_live_file_only_for_live(): void {
		$vod  = Skin::render( 'p1', array( 'chapters' => '<C>', 'search' => '<S>' ) );
		$live = Skin::render( 'p1', array( 'chapters' => '<C>', 'search' => '<S>' ), 'live' );
		$this->assertStringContainsString( 'media-time-slider', $vod );
		$this->assertStringContainsString( '<C>', $vod );
		$this->assertStringContainsString( '<media-live-button', $live );
		$this->assertStringNotContainsString( '<C>', $live );
		$this->assertStringNotContainsString( 'media-time-slider', $live );
		$this->assertStringNotContainsString( '{{', $live );
		$this->assertSame( $vod, Skin::render( 'p1', array( 'chapters' => '<C>', 'search' => '<S>' ), 'video' ) );
		$this->assertSame( $vod, Skin::render( 'p1', array( 'chapters' => '<C>', 'search' => '<S>' ), '../../x' ), 'an unknown variant is the default' );
	}
}
