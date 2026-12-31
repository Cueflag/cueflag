<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Render;
use Cueflag\Shortcodes;
use PHPUnit\Framework\Attributes\DataProvider;

final class ShortcodesTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		// WordPress casts $atts to an array and keeps only the known keys.
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		Shortcodes::reset();
		$this->stub_player_context();
	}

	public function test_registers_transcript_and_time(): void {
		$tags = array();
		Functions\when( 'add_shortcode' )->alias(
			static function ( $tag, $callback ) use ( &$tags ) {
				$tags[ $tag ] = $callback;
			}
		);
		Shortcodes::register();
		$this->assertSame( array( Shortcodes::class, 'transcript' ), $tags['cueflag_transcript'] );
		$this->assertSame( array( Shortcodes::class, 'time' ), $tags['cueflag_time'] );
	}

	public function test_time_runs_do_shortcode_over_content_without_other_tags(): void {
		// Only a [cueflag_transcript /] may sit inside; anything else is the stamp alone (below).
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\expect( 'do_shortcode' )->once()->with( '<b>x</b> [cueflag_transcript src="1" /]' )->andReturn( '<b>X</b> Hi' );
		$html = Shortcodes::time( array( 'time' => '1:02:41', 'for' => 'intro', 'stamp' => 'hide', 'other' => 'dropped' ), '<b>x</b> [cueflag_transcript src="1" /]' );
		$this->assertSame( '<cueflag-time class="cueflag-time" time="3761" for="intro"><button type="button" class="cueflag-time-stamp cueflag-time-stamp-focus" aria-label="Play from 1:02:41">1:02:41</button><b>X</b> Hi</cueflag-time>', $html );
	}

	public function test_self_closing_time_is_the_stamp_alone(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\expect( 'do_shortcode' )->never();
		$this->assertSame( '<cueflag-time class="cueflag-time" time="5"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:05">0:05</button></cueflag-time>', Shortcodes::time( array( 'time' => '5', 'stamp' => 'hide' ) ) );
		$this->assertSame( '', Shortcodes::time( '' ) ); // no time: nothing to show
	}

	public function test_transcript_passes_only_its_own_attributes(): void {
		$seen = null;
		\Patchwork\redefine( array( Render::class, 'transcript' ), static function ( array $args ) use ( &$seen ) {
			$seen = $args;
			return 'T';
		} );
		$this->assertSame( 'T', Shortcodes::transcript( array( 'src' => '12', 'post_id' => '99', 'gated' => '1', 'scope' => 'fc_lesson:4', 'load' => 'eager', 'heading' => 'h2' ) ) );
		$this->assertSame( array( 'src', 'playback_id', 'captions', 'for', 'load', 'collapsed', 'heading', 'id', 'signed', 'fields' ), array_keys( $seen ) );
		$this->assertSame( array(), $seen['fields'] );
		$this->assertSame( array( '12', 'eager', 'h2' ), array( $seen['src'], $seen['load'], $seen['heading'] ) );
	}

	public function test_field_attributes(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		$args = Shortcodes::args( array( 'playback_id' => 'abc', 'playback_id_field' => 'video', 'title_field' => 'post:title', 'captions_field' => 'vtt', 'signed_field' => '_no', 'gated_field' => 'x' ), '' );
		$this->assertSame( array( 'playback_id' => 'video', 'title' => 'post:title', 'captions' => 'vtt' ), $args['fields'] );
		$this->assertSame( array(), array_filter( array_keys( $args ), static fn( $k ) => str_ends_with( (string) $k, '_field' ) ) );
		$this->assertSame( array(), Shortcodes::args( array( 'playback_id' => 'abc' ), '' )['fields'] );

		$seen = null;
		\Patchwork\redefine( array( Render::class, 'transcript' ), static function ( array $args ) use ( &$seen ) {
			$seen = $args;
			return 'T';
		} );
		Shortcodes::transcript( array( 'src_field' => 'cues', 'playback_id_field' => 'video', 'title_field' => 'x' ) );
		$this->assertSame( array( 'transcript' => 'cues', 'playback_id' => 'video' ), $seen['fields'] );
	}

	public function test_maps_attributes_and_nested_chapters(): void {
		$args = Shortcodes::args(
			array( 'src' => 'https://stream.mux.com/abc.m3u8', 'poster' => 'https://x.test/p.jpg', 'captions' => 'off' ),
			'[cueflag_chapter time="0:00" title="Introduction"][cueflag_chapter time="3:41" title="Two"]'
		);
		$this->assertSame( 'https://stream.mux.com/abc.m3u8', $args['src'] );
		$this->assertSame( 'off', $args['captions_default'] );
		$this->assertArrayNotHasKey( 'captions', $args );
		$this->assertCount( 2, $args['chapters'] );
	}

	public function test_transcript_and_search_attributes(): void {
		$args = Shortcodes::args( array(
			'playback_id'          => 'abc',
			'transcript'           => '11994',
			'search'               => 'off',
			'transcript_below'     => 'no',
			'transcript_load'      => 'eager',
			'transcript_collapsed' => 'no',
		), '' );
		$this->assertSame(
			array( '11994', 'off', 'no', 'eager', 'no' ),
			array( $args['transcript'], $args['search'], $args['transcript_below'], $args['transcript_load'], $args['transcript_collapsed'] )
		);
		$none = Shortcodes::args( '', '' );
		foreach ( array( 'transcript', 'search', 'transcript_below', 'transcript_load', 'transcript_collapsed' ) as $key ) {
			$this->assertSame( '', $none[ $key ], $key ); // '' = the site setting
		}
	}

	public function test_signed_and_mode_pass_through_and_default_to_empty(): void {
		$args = Shortcodes::args( array( 'playback_id' => 'x', 'signed' => 'yes', 'mode' => 'live' ), '' );
		$this->assertSame( array( 'yes', 'live' ), array( $args['signed'], $args['mode'] ) );
		$none = Shortcodes::args( array( 'playback_id' => 'x' ), '' );
		$this->assertSame( array( '', '' ), array( $none['signed'], $none['mode'] ) );
	}

	public function test_a_bare_signed_signs_the_player(): void {
		$bare = static fn( array $extra ) => Shortcodes::args( array_merge( array( 'playback_id' => 'x' ), $extra ), '' )['signed'];
		$this->assertSame( 'on', $bare( array( 'signed' ) ) );
		$this->assertSame( 'on', $bare( array( ' SIGNED ' ) ) );
		$this->assertSame( 'on', $bare( array( 'mode' => 'live', 'signed' ) ) );
		$this->assertSame( 'on', Shortcodes::args( array( 'playback_id' => 'x', 'signed' => 'off', 0 => 'signed' ), '' )['signed'] );
		$this->assertSame( 'off', Shortcodes::args( array( 'playback_id' => 'x', 'signed' => 'off', 0 => 'other' ), '' )['signed'] );
		$this->assertSame( '', Shortcodes::args( array( 'playback_id' => 'x', 0 => 'unsigned' ), '' )['signed'] );
	}

	public function test_a_bare_signed_signs_the_transcript(): void {
		$seen = null;
		\Patchwork\redefine( array( Render::class, 'transcript' ), static function ( array $args ) use ( &$seen ) {
			$seen = $args;
			return 'T';
		} );
		Shortcodes::transcript( array( 'src' => '12', 'signed' ) );
		$this->assertSame( 'on', $seen['signed'] );
		Shortcodes::transcript( array( 'signed' => 'off', 0 => 'signed', 'src' => '12' ) );
		$this->assertSame( 'on', $seen['signed'] );
		Shortcodes::transcript( array( 'signed' => 'off', 'src' => '12' ) );
		$this->assertSame( 'off', $seen['signed'] );
	}

	public function test_transcript_passes_signed(): void {
		$seen = null;
		\Patchwork\redefine( array( Render::class, 'transcript' ), static function ( array $args ) use ( &$seen ) {
			$seen = $args;
			return 'T';
		} );
		Shortcodes::transcript( array( 'src' => '12', 'signed' => 'yes' ) );
		$this->assertSame( 'yes', $seen['signed'] );
		Shortcodes::transcript( array( 'src' => '12' ) );
		$this->assertSame( '', $seen['signed'] );
	}

	public function test_post_id_and_gated_are_for_php_callers_only(): void {
		$args = Shortcodes::args( array( 'playback_id' => 'abc', 'post_id' => '99', 'gated' => '1', 'scope' => 'fc_lesson:4' ), '' );
		$this->assertArrayNotHasKey( 'post_id', $args );
		$this->assertArrayNotHasKey( 'gated', $args );
		$this->assertArrayNotHasKey( 'scope', $args ); // an author can't bind a reference to a scope
	}

	public static function captions_values(): array {
		// Phase 0's captions="on|off" (captions on at start) keeps its meaning; anything else names a captions file.
		return array(
			'off'      => array( 'off', 'off', null ),
			'ON'       => array( 'ON', 'ON', null ),
			'no'       => array( 'no', 'no', null ),
			'true'     => array( ' true ', ' true ', null ),
			'zero'     => array( '0', '0', null ),
			'one'      => array( '1', '1', null ), // as Phase 0 documented; name media ID 1 by its URL
			'empty'    => array( '', '', null ),
			'media ID' => array( '12', null, '12' ),
			'URL'      => array( 'https://x.test/c.vtt', null, 'https://x.test/c.vtt' ),
			'captions' => array( 'captions', null, 'captions' ), // Render ignores it: it names no file
			'garbage'  => array( 'disabled', null, 'disabled' ), // Render's Sources::normalize() refuses it: ignored, as in Phase 0
		);
	}

	#[DataProvider( 'captions_values' )]
	public function test_captions_is_the_captions_flag_or_a_captions_file( string $value, ?string $flag, ?string $file ): void {
		$args = Shortcodes::args( array( 'captions' => $value ), '' );
		$this->assertSame( $flag ?? '', $args['captions_default'] );
		if ( null === $file ) {
			$this->assertArrayNotHasKey( 'captions', $args );
		} else {
			$this->assertSame( $file, $args['captions'] );
		}
	}

	public function test_captions_default_gives_a_file_and_the_flag_together(): void {
		$args = Shortcodes::args( array( 'captions' => '/x.vtt', 'captions_default' => 'on' ), '' );
		$this->assertSame( '/x.vtt', $args['captions'] );
		$this->assertSame( 'on', $args['captions_default'] );
	}

	public function test_captions_default_wins_over_a_bool_captions(): void {
		// captions_default is the explicit attribute: "off" beats captions="on".
		$args = Shortcodes::args( array( 'captions' => 'on', 'captions_default' => 'off' ), '' );
		$this->assertSame( 'off', $args['captions_default'] );
		$this->assertArrayNotHasKey( 'captions', $args );
		$args = Shortcodes::args( array( 'captions_default' => 'on' ), '' );
		$this->assertSame( 'on', $args['captions_default'] );
	}

	public function test_a_captions_default_that_is_not_a_bool_is_ignored(): void {
		// A typo must not cancel captions="on".
		$args = Shortcodes::args( array( 'captions' => 'on', 'captions_default' => 'onn' ), '' );
		$this->assertSame( 'on', $args['captions_default'] );
		$args = Shortcodes::args( array( 'captions' => '/x.vtt', 'captions_default' => 'onn' ), '' );
		$this->assertSame( '', $args['captions_default'] );
		$this->assertSame( '/x.vtt', $args['captions'] );
		$args = Shortcodes::args( array( 'captions' => 'on', 'captions_default' => ' OFF ' ), '' );
		$this->assertSame( ' OFF ', $args['captions_default'] );
	}

	public function test_an_empty_captions_default_changes_nothing(): void {
		foreach ( array( '', '  ' ) as $empty ) {
			$args = Shortcodes::args( array( 'captions' => 'off', 'captions_default' => $empty ), '' );
			$this->assertSame( 'off', $args['captions_default'] );
			$args = Shortcodes::args( array( 'captions' => '/x.vtt', 'captions_default' => $empty ), '' );
			$this->assertSame( '', $args['captions_default'] );
			$this->assertSame( '/x.vtt', $args['captions'] );
		}
	}

	public function test_mux_data_cookies_attribute(): void {
		$this->assertSame( 'on', Shortcodes::args( array( 'mux_data_cookies' => 'on' ), '' )['mux_data_cookies'] );
	}

	public function test_the_phase_2_attributes_pass_through(): void {
		$args = Shortcodes::args( array( 'resume' => 'off', 'sticky' => 'on', 'mux_data_consent' => 'on' ), '' );
		$this->assertSame( array( 'off', 'on', 'on' ), array( $args['resume'], $args['sticky'], $args['mux_data_consent'] ) );
		$args = Shortcodes::args( array(), '' );
		$this->assertSame( array( '', '', '' ), array( $args['resume'], $args['sticky'], $args['mux_data_consent'] ) );
		// Completion is the block's: the shortcode has no such attributes.
		$args = Shortcodes::args( array( 'completion_mode' => 'seconds', 'completion_threshold' => '80' ), '' );
		$this->assertArrayNotHasKey( 'completion_mode', $args );
		$this->assertArrayNotHasKey( 'completion_threshold', $args );
	}

	public function test_a_shortcode_cannot_stop_a_player_waiting_for_consent(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => true ) );
		$this->assertTrue( \Cueflag\Settings::effective( Shortcodes::args( array( 'mux_data_consent' => 'off' ), '' ) )['mux_data_consent'] );
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => false ) );
		$this->assertTrue( \Cueflag\Settings::effective( Shortcodes::args( array( 'mux_data_consent' => 'on' ), '' ) )['mux_data_consent'] );
	}

	public function test_title_display_and_title(): void {
		$args = Shortcodes::args( array( 'playback_id' => 'abc', 'title' => 'Backups', 'title_display' => 'custom' ), '' );
		$this->assertSame( 'custom', $args['title_display'] );
		$this->assertSame( 'Backups', $args['title'] );
	}

	public function test_no_attributes(): void {
		$args = Shortcodes::args( '', '' ); // WordPress passes '' for [cueflag]
		$this->assertSame( '', $args['playback_id'] );
		$this->assertSame( '', $args['title_display'] );
		$this->assertSame( array(), $args['chapters'] );
	}

	public function test_player_renders(): void {
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$html = Shortcodes::player( array( 'playback_id' => 'abc123', 'title_display' => 'mux' ), '[cueflag_chapter time="62:41" title="Books &amp; Estate Planning"]' );
		$this->assertStringContainsString( 'value="3761"', $html );
		$this->assertStringContainsString( 'data-hours', $html );
		$this->assertMatchesRegularExpression( '#<media-title class="media-title" id="cm[a-z0-9]{6}-\\d+_title"></media-title>#', $html );
	}

	public function test_chapter_titles_are_decoded_once(): void {
		// Normalizing in both Shortcodes and Render decoded twice: "&lt;b&gt; tag" lost its "<b>".
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$html = Shortcodes::player( array( 'playback_id' => 'abc123' ), '[cueflag_chapter time="0" title="&lt;b&gt; tag"][cueflag_chapter time="5" title="&amp;lt;3"]' );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">&lt;b&gt; tag</span>', $html );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">&amp;lt;3</span>', $html );
		preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
		$this->assertSame( array( '<b> tag', '&lt;3' ), array_column( json_decode( $m[1], true )['chapters'], 'text' ) );
	}

	public function test_args_carry_raw_chapter_rows(): void {
		$args = Shortcodes::args( array(), '[cueflag_chapter time="3:41" title="&lt;b&gt; tag"]' );
		$this->assertSame( array( array( 'time' => '3:41', 'title' => '&lt;b&gt; tag' ) ), $args['chapters'] );
	}

	private function stub_player_rendering(): void {
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		// Enough of do_shortcode() for [cueflag …] with quoted attributes.
		Functions\when( 'do_shortcode' )->alias( static function ( string $content ): string {
			return (string) preg_replace_callback( '/\[cueflag\b([^\]]*)\]/', static function ( array $m ): string {
				preg_match_all( '/(\w+)="([^"]*)"/', $m[1], $pairs, PREG_SET_ORDER );
				return Shortcodes::player( array_column( $pairs, 2, 1 ), '' );
			}, $content );
		} );
	}

	/** Each player's chapter titles, in page order, from its JSON config. */
	private static function chapters_by_player( string $html ): array {
		preg_match_all( '#<mux-video src="https://stream\.mux\.com/(\w+)\.m3u8".*?<script type="application/json">(.*?)</script>#s', $html, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $player ) {
			$out[ $player[1] ] = array_column( json_decode( $player[2], true )['chapters'], 'text' );
		}
		return $out;
	}

	public function test_an_unclosed_cueflag_keeps_what_it_swallowed(): void {
		// [cueflag] with no [/cueflag] encloses everything up to the next one, players included.
		$html = $this->render_page( '[cueflag playback_id="aaa111"]<p>Paragraph</p>[cueflag playback_id="bbb222" id="second"][cueflag_chapter time="0:00" title="Intro"][/cueflag]' );
		$this->assertSame( 2, substr_count( $html, '<video-player' ) );
		$this->assertStringContainsString( '<p>Paragraph</p>', $html );
		$this->assertStringContainsString( 'id="second"', $html );
		$this->assertLessThan( strpos( $html, '<p>Paragraph</p>' ), strpos( $html, '<mux-video src="https://stream.mux.com/aaa111.m3u8"' ) ); // the player, then what followed it
		$this->assertStringNotContainsString( '[cueflag', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	public function test_an_unclosed_player_before_another_is_a_single_line(): void {
		// Without the pairing pass too: a nested [cueflag opener makes the first player a single
		// line, so it takes no chapters; the ones before the second belong to neither.
		$html = $this->render_page(
			'[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A one"]<p>Paragraph</p>'
			. '[cueflag playback_id="bbb222"][cueflag_chapter time="0:00" title="B one"][cueflag_chapter time="1:00" title="B two"]'
			. '<p>More</p>[cueflag playback_id="ccc333"][cueflag_chapter time="0:00" title="C one"][/cueflag]'
		);
		$this->assertSame( array( 'aaa111' => array(), 'bbb222' => array(), 'ccc333' => array( 'C one' ) ), self::chapters_by_player( $html ) );
		$this->assertStringContainsString( '<p>Paragraph</p>', $html );
		$this->assertStringContainsString( '<p>More</p>', $html );
		$this->assertStringNotContainsString( 'A one', $html ); // an orphan chapter shows visitors nothing
		$this->assertStringNotContainsString( 'cueflag_chapter', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	public function test_a_self_closed_player_after_an_unclosed_one_leaves_no_stray_closer(): void {
		$html = $this->render_page( '[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A one"][cueflag playback_id="bbb222" /]<p>After</p>[/cueflag]' );
		$this->assertSame( array( 'aaa111' => array(), 'bbb222' => array() ), self::chapters_by_player( $html ) );
		$this->assertStringContainsString( '<p>After</p>', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	public function test_an_escaped_player_after_an_unclosed_one_stays_text(): void {
		$html = $this->render_page( '[cueflag playback_id="aaa111"]<p>Write [[cueflag playback_id="bbb222"]] for a player.</p>[/cueflag]' );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );
		$this->assertStringContainsString( '<p>Write [cueflag playback_id="bbb222"] for a player.</p>', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	public function test_a_one_sided_escape_is_still_a_player_with_its_chapters(): void {
		// WordPress escapes a tag only with both "[[" and "]]": "[[cueflag b]" is "[" and a player.
		$html = $this->render_page( '[cueflag playback_id="aaa111"]<p>x</p>[[cueflag playback_id="bbb222"][cueflag_chapter time="0:00" title="B one"][/cueflag]' );
		$this->assertSame( array( 'aaa111' => array(), 'bbb222' => array( 'B one' ) ), self::chapters_by_player( $html ) );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	/** The C1 page: a public trailer left unclosed above a WishList Member gate with the full video. */
	private const GATED_PAGE = '[cueflag playback_id="trailer"]<p>Public intro</p>[wlm_private "Member"]<p>Secret notes</p>[cueflag playback_id="fullvod"][cueflag_chapter time="0:00" title="Members-only chapter"][/cueflag][/wlm_private]';

	/**
	 * Runs $content through the fake do_shortcode(), with Cueflag's shortcodes and a stand-in for
	 * WishList Member's [wlm_private], which shows its content to members only.
	 */
	private function render_page( string $content, bool $member = false, bool $editor = false ): string {
		$this->install_page( $member, $editor );
		return do_shortcode( $content );
	}

	/** Cueflag's shortcodes, a [wlm_private] stand-in and any $extra tags, registered in the fake. */
	private function install_page( bool $member = false, bool $editor = false, array $extra = array() ): void {
		$this->stub_player_rendering();
		FakeShortcodes::install();
		Functions\when( 'current_user_can' )->justReturn( $editor );
		Shortcodes::register();
		add_shortcode( 'wlm_private', static fn( $atts, $inner = null ) => $member ? do_shortcode( (string) $inner ) : '' );
		foreach ( $extra as $tag => $callback ) {
			add_shortcode( $tag, $callback );
		}
	}

	public function test_the_wlm_stand_in_gates_a_closed_page(): void {
		$page = '[cueflag playback_id="trailer" /]<p>Public intro</p>[wlm_private "Member"]<p>Secret notes</p>[cueflag playback_id="fullvod"][cueflag_chapter time="0:00" title="Members-only chapter"][/cueflag][/wlm_private]';
		$this->assertStringNotContainsString( 'Secret notes', $this->render_page( $page ) );
		$this->assertStringContainsString( 'Secret notes', $this->render_page( $page, true ) );
	}

	public function test_an_unclosed_cueflag_above_a_gate_shows_visitors_nothing_gated(): void {
		// WordPress pairs [cueflag playback_id="trailer"] with the [/cueflag] inside the gate. What it
		// swallowed holds [wlm_private] without its closer, which would then read as self-closing.
		$html = $this->render_page( self::GATED_PAGE );
		$this->assertStringNotContainsString( 'Secret notes', $html );
		$this->assertStringNotContainsString( 'fullvod', $html );
		$this->assertStringNotContainsString( 'cueflag-error', $html );
		$this->assertSame( array( 'trailer' => array() ), self::chapters_by_player( $html ) ); // not the gated video's
		$this->assertStringNotContainsString( 'Public intro', $html ); // nothing extra, until the author closes the trailer
		$this->assertStringContainsString( 'stream.mux.com/trailer.m3u8', $html );
	}

	public function test_an_unclosed_cueflag_above_a_gate_tells_editors_why(): void {
		$html = $this->render_page( self::GATED_PAGE, false, true );
		$this->assertStringNotContainsString( 'Secret notes', $html );
		$this->assertStringNotContainsString( 'fullvod', $html );
		$this->assertMatchesRegularExpression( '#<p class="cueflag-error">Cueflag: this &\#091;cueflag&\#093; isn’t closed[^<]*&\#091;/cueflag&\#093;[^<]*</p>#u', $html );
	}

	public function test_a_member_gets_no_more_from_an_unclosed_cueflag_either(): void {
		// Fail closed: the gate never ran on what the trailer swallowed, so nobody gets it.
		$html = $this->render_page( self::GATED_PAGE, true );
		$this->assertStringNotContainsString( 'Secret notes', $html );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );
	}

	/**
	 * What the_content does with $content: Cueflag's pairing pass at priority 10 (after wpautop),
	 * then do_shortcode() at 11. render_page() is a theme or plugin calling do_shortcode() itself.
	 */
	private function render_content( string $content, bool $member = false, bool $editor = false, array $extra = array() ): string {
		$this->install_page( $member, $editor, $extra ); // first: the pass asks which tags are registered
		return do_shortcode( Shortcodes::close_unclosed( $content ) );
	}

	/** The usual member page: the video, then notes below it, all inside the gate; a trailer above, unclosed. */
	private const NOTES_PAGE = '[cueflag playback_id="trailer"]<p>Pub</p>[wlm_private "M"]<p>x</p>[cueflag playback_id="fullvod"][/cueflag]<p>SECRET after</p>[/wlm_private]';

	public function test_the_pairing_pass_runs_on_post_content_and_widgets_before_shortcodes(): void {
		Functions\when( 'add_shortcode' )->justReturn( null );
		Shortcodes::register();
		foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content' ) as $hook ) {
			$this->assertSame( 10, has_filter( $hook, array( Shortcodes::class, 'close_unclosed' ) ), $hook ); // do_shortcode runs at 11
		}
	}

	public function test_gated_notes_after_the_gated_player_stay_gated_for_visitors(): void {
		$html = $this->render_content( self::NOTES_PAGE );
		$this->assertStringNotContainsString( 'SECRET', $html );
		$this->assertStringNotContainsString( '<p>x</p>', $html );
		$this->assertStringNotContainsString( 'fullvod', $html );
		$this->assertStringNotContainsString( 'wlm_private', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
		$this->assertStringContainsString( '<p>Pub</p>', $html );
		$this->assertSame( array( 'trailer' => array() ), self::chapters_by_player( $html ) );
	}

	public function test_gated_notes_after_the_gated_player_stay_gated_for_editors(): void {
		$html = $this->render_content( self::NOTES_PAGE, false, true );
		$this->assertStringNotContainsString( 'SECRET', $html );
		$this->assertStringNotContainsString( 'fullvod', $html );
		$this->assertStringNotContainsString( 'wlm_private', $html );
	}

	public function test_a_member_gets_the_gated_player_and_its_notes(): void {
		$html = $this->render_content( self::NOTES_PAGE, true );
		$this->assertStringContainsString( '<p>SECRET after</p>', $html );
		$this->assertStringContainsString( '<p>x</p>', $html );
		$this->assertSame( array( 'trailer', 'fullvod' ), array_keys( self::chapters_by_player( $html ) ) );
		$this->assertStringNotContainsString( 'wlm_private', $html );
		$this->assertStringNotContainsString( '[/cueflag]', $html );
	}

	public function test_control_a_closed_trailer_and_a_gated_player_with_notes(): void {
		$page = '[cueflag playback_id="trailer"][cueflag_chapter time="0:00" title="T"][/cueflag]<p>Pub</p>[wlm_private "M"][cueflag playback_id="fullvod"][cueflag_chapter time="0:00" title="F"][/cueflag]<p>SECRET after</p>[/wlm_private]';
		$this->assertSame( $page, Shortcodes::close_unclosed( $page ) );
		$visitor = $this->render_content( $page );
		$this->assertStringNotContainsString( 'SECRET', $visitor );
		$this->assertSame( array( 'trailer' => array( 'T' ) ), self::chapters_by_player( $visitor ) );
		$member = $this->render_content( $page, true );
		$this->assertStringContainsString( '<p>SECRET after</p>', $member );
		$this->assertSame( array( 'trailer' => array( 'T' ), 'fullvod' => array( 'F' ) ), self::chapters_by_player( $member ) );
	}

	public function test_the_c1_page_through_the_content(): void {
		$visitor = $this->render_content( self::GATED_PAGE );
		$this->assertStringNotContainsString( 'Secret notes', $visitor );
		$this->assertSame( array( 'trailer' => array() ), self::chapters_by_player( $visitor ) );
		$this->assertStringContainsString( '<p>Public intro</p>', $visitor ); // outside the gate, so shown
		$member = $this->render_content( self::GATED_PAGE, true );
		$this->assertStringContainsString( 'Secret notes', $member );
		$this->assertSame( array( 'trailer' => array(), 'fullvod' => array( 'Members-only chapter' ) ), self::chapters_by_player( $member ) );
	}

	public static function pairing_cases(): array {
		$ch = '[cueflag_chapter time="0:00" title="A"]';
		return array(
			// Any tag but a chapter: closed after its leading chapters, and the orphaned [/cueflag] goes.
			'closed, with another shortcode inside' => array( '[cueflag a="1"][gallery][/cueflag]', '[cueflag a="1"][/cueflag][gallery]' ),
			'closed, with a balanced gate inside'   => array( '[cueflag a="1"][wlm_private]x[/wlm_private][/cueflag]', '[cueflag a="1"][/cueflag][wlm_private]x[/wlm_private]' ),
			'a gate after its chapters'             => array( "[cueflag a=\"1\"]{$ch}[wlm_private]s[/cueflag]m[/wlm_private]", "[cueflag a=\"1\"]{$ch}[/cueflag][wlm_private]sm[/wlm_private]" ),
			'a gate that closes after the closer'   => array( '[cueflag a="1"][wlm_private]s[/cueflag]m[/wlm_private]', '[cueflag a="1"][/cueflag][wlm_private]sm[/wlm_private]' ),
			'a closer for a gate opened before it'  => array( '[wlm_private][cueflag a="1"]s[/wlm_private]p[/cueflag]', '[wlm_private][cueflag a="1"][/cueflag]s[/wlm_private]p' ),
			// An escaped [[cueflag …]] pairs with a later [/cueflag] in core: it becomes text that can't.
			'an escaped player inside is text'      => array( '[cueflag a="1"][[cueflag b="2"]][/cueflag]', '[cueflag a="1"]&#91;cueflag b="2"&#93;[/cueflag]' ),
			'an escaped closer is text'             => array( '[cueflag a="1"]x[[/cueflag]]', '[cueflag a="1"]x[&#91;/cueflag&#93;]' ),
			'an escaped tag in markup is left'      => array( '<a title="[[cueflag b=\'2\']]">l</a>[cueflag a="1"][/cueflag]', '<a title="[[cueflag b=\'2\']]">l</a>[cueflag a="1"][/cueflag]' ),
			'a gate in an unregistered-looking tag' => array( '[cueflag a="1"][1 [wlm_private]s[/cueflag]m[/wlm_private]', '[cueflag a="1"][/cueflag][1 [wlm_private]sm[/wlm_private]' ),
			'an escaped player after chapters'      => array( "[cueflag a=\"1\"]{$ch}[[cueflag b=\"2\"]][/cueflag]", "[cueflag a=\"1\"]{$ch}&#91;cueflag b=\"2\"&#93;[/cueflag]" ),
			// A closer WordPress ignores (do_shortcodes_in_html_tags() escapes it) isn't the one.
			'a closer in a comment isn\'t one'      => array( '[cueflag a="1"]<!-- [/cueflag] -->[wlm_private]x[/cueflag]S[/wlm_private]', '[cueflag a="1"][/cueflag]<!-- [/cueflag] -->[wlm_private]xS[/wlm_private]' ),
			'a tag in an attribute doesn\'t count'  => array( '[cueflag a="1"]<a title="[x]">l</a>[/cueflag]', '[cueflag a="1"]<a title="[x]">l</a>[/cueflag]' ),
			// Left alone.
			'closed, with chapters'                 => array( "[cueflag a=\"1\"]{$ch}[/cueflag]", "[cueflag a=\"1\"]{$ch}[/cueflag]" ),
			'self-closed'                           => array( '[cueflag a="1" /]x[cueflag b="2"][/cueflag]', '[cueflag a="1" /]x[cueflag b="2"][/cueflag]' ),
			'no closer anywhere'                    => array( '[cueflag a="1"]x', '[cueflag a="1"]x' ),
			'an escaped player is no opener'        => array( '[[cueflag a="1"]]x[cueflag b="2"][/cueflag]', '&#91;cueflag a="1"&#93;x[cueflag b="2"][/cueflag]' ),
			// A second player before the [/cueflag]: the first is a single line, closed right after its
			// opener, so it takes no chapters (they belong to neither). The [/cueflag] is the second's.
			'another player first'                  => array( "[cueflag a=\"1\"]{$ch}<p>x</p>[cueflag b=\"2\"]{$ch}[/cueflag]", "[cueflag a=\"1\"][/cueflag]{$ch}<p>x</p>[cueflag b=\"2\"]{$ch}[/cueflag]" ),
			'a self-closed second player'           => array( "[cueflag a=\"1\"]{$ch}[cueflag b=\"2\" /]x[/cueflag]", "[cueflag a=\"1\"][/cueflag]{$ch}[cueflag b=\"2\" /]x" ),
			'a one-sided escape is an opener'       => array( "[cueflag a=\"1\"]{$ch}x[[cueflag b=\"2\"][/cueflag]", "[cueflag a=\"1\"][/cueflag]{$ch}x[[cueflag b=\"2\"][/cueflag]" ),
			'three, chained'                        => array( "[cueflag a=\"1\"]{$ch}[cueflag b=\"2\"]{$ch}[cueflag c=\"3\"]{$ch}[/cueflag]", "[cueflag a=\"1\"][/cueflag]{$ch}[cueflag b=\"2\"][/cueflag]{$ch}[cueflag c=\"3\"]{$ch}[/cueflag]" ),
		);
	}

	/** Closer-lookalikes WordPress ignores inside a gate, after an unclosed trailer. */
	public static function lookalike_pages(): array {
		return array(
			'in a comment'      => array( '[cueflag playback_id="t"][wlm_private "M"]x<!-- [/wlm_private] -->[/cueflag]<p>SECRET</p>[/wlm_private]' ),
			'in an attribute'   => array( '[cueflag playback_id="t"][wlm_private "M"]x<a title="[/wlm_private]">l</a>[/cueflag]<p>SECRET</p>[/wlm_private]' ),
			'with an attribute' => array( '[cueflag playback_id="t"][wlm_private "M"]x[/wlm_private x][/cueflag]<p>SECRET</p>[/wlm_private]' ),
		);
	}

	#[DataProvider( 'lookalike_pages' )]
	public function test_a_closer_lookalike_inside_a_gate_leaks_nothing( string $page ): void {
		$without_cueflag = str_replace( '[cueflag playback_id="t"]', '', $page );
		$this->assertStringNotContainsString( 'SECRET', $this->render_content( str_replace( '[/cueflag]', '', $without_cueflag ) ) ); // WordPress alone gates it
		$visitor = $this->render_content( $page );
		$this->assertStringNotContainsString( 'SECRET', $visitor );
		$this->assertStringNotContainsString( 'wlm_private', $visitor );
		$this->assertStringNotContainsString( '[/cueflag]', $visitor );
		$this->assertSame( array( 't' => array() ), self::chapters_by_player( $visitor ) );
		$member = $this->render_content( $page, true );
		$this->assertStringContainsString( '<p>SECRET</p>', $member );
		$this->assertStringNotContainsString( '[/cueflag]', $member );
	}

	/** An escaped example above a gate: core pairs [[cueflag …]] with the gated player's [/cueflag]. */
	private const ESCAPED_PAGE = '<p>Write [[cueflag playback_id="abc"]] to embed.</p>[wlm_private "M"]<p>SECRET</p>[cueflag playback_id="f"][/cueflag]<p>SECRET2</p>[/wlm_private]';

	public function test_an_escaped_example_above_a_gate_leaks_nothing(): void {
		$this->assertStringNotContainsString( 'SECRET', $this->render_page( str_replace( array( '[cueflag playback_id="f"]', '[/cueflag]' ), '', self::ESCAPED_PAGE ) ) ); // WordPress alone gates it
		foreach ( array( false, true ) as $editor ) {
			$visitor = $this->render_content( self::ESCAPED_PAGE, false, $editor );
			$this->assertStringNotContainsString( 'SECRET', $visitor );
			$this->assertStringNotContainsString( 'wlm_private', $visitor );
			$this->assertStringNotContainsString( '<video-player', $visitor );
			$this->assertStringContainsString( '<p>Write [cueflag playback_id="abc"] to embed.</p>', $visitor );
		}
		$member = $this->render_content( self::ESCAPED_PAGE, true );
		$this->assertStringContainsString( '<p>SECRET</p>', $member );
		$this->assertStringContainsString( '<p>SECRET2</p>', $member );
		$this->assertSame( array( 'f' => array() ), self::chapters_by_player( $member ) );
		$this->assertStringContainsString( '<p>Write [cueflag playback_id="abc"] to embed.</p>', $member );
	}

	public function test_a_standalone_escaped_example_still_reads_as_text(): void {
		$this->assertSame( '<p>Write [cueflag playback_id="abc"] to embed.</p>', $this->render_content( '<p>Write [[cueflag playback_id="abc"]] to embed.</p>' ) );
		$html = $this->render_content( '<p>Write [[cueflag playback_id="abc"]] to embed.</p>[cueflag playback_id="f" /]' );
		$this->assertStringStartsWith( '<p>Write [cueflag playback_id="abc"] to embed.</p><div class="cueflag"', $html );
		$this->assertSame( array( 'f' => array() ), self::chapters_by_player( $html ) );
	}

	public function test_an_escaped_closer_still_reads_as_written(): void {
		// Core leaves "[[/cueflag]]" as it is (a closer can't be escaped); it must not close a player.
		// With no tag left to run, do_shortcode() returns early and the entities reach the browser.
		$this->assertSame( '<p>[[/cueflag]]</p>', html_entity_decode( $this->render_content( '<p>[[/cueflag]]</p>' ) ) );
		$html = $this->render_content( '[cueflag playback_id="aaa111"]<p>End with [[/cueflag]].</p>' );
		$this->assertSame( array( 'aaa111' => array() ), self::chapters_by_player( $html ) );
		$this->assertStringEndsWith( '</cueflag-transcript><p>End with [[/cueflag]].</p>', $html ); // after the player and the transcript under it
	}

	public function test_a_closed_player_holding_another_shortcode_shows_it_after_the_player(): void {
		$html = $this->render_content( '[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A"][gallery ids="1"][/cueflag]', false, true );
		$this->assertSame( array( 'aaa111' => array( 'A' ) ), self::chapters_by_player( $html ) );
		$this->assertStringEndsWith( '</cueflag-transcript>[gallery ids="1"]', $html ); // unregistered in the fake: left as text
		$this->assertStringNotContainsString( 'cueflag-error', $html );
	}

	public function test_a_closed_player_holding_a_gate_leaves_the_gate_working(): void {
		$page = '[cueflag playback_id="aaa111"][wlm_private "M"]<p>s</p>[/wlm_private][/cueflag]';
		$this->assertStringNotContainsString( '<p>s</p>', $this->render_content( $page ) );
		$this->assertStringContainsString( '<p>s</p>', $this->render_content( $page, true ) );
	}

	#[DataProvider( 'pairing_cases' )]
	public function test_the_pairing_pass_closes_only_players_that_are_unclosed_in_effect( string $in, string $out ): void {
		$this->assertSame( $out, Shortcodes::close_unclosed( $in ) );
	}

	public function test_the_pairing_pass_leaves_anything_but_a_string_alone(): void {
		$this->assertNull( Shortcodes::close_unclosed( null ) );
		$this->assertSame( 'no players', Shortcodes::close_unclosed( 'no players' ) );
	}

	public function test_a_closed_player_holding_another_shortcode_says_so_to_editors(): void {
		// Where do_shortcode() runs without the pairing pass: leftover() hides it and says why.
		$html = $this->render_page( '[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A"][gallery ids="1"][/cueflag]', false, true );
		$this->assertMatchesRegularExpression( '#<p class="cueflag-error">Cueflag: this &\#091;cueflag&\#093; holds another shortcode[^<]*</p>#u', $html );
		$this->assertStringNotContainsString( 'isn’t closed', $html );
		$this->assertSame( array( 'aaa111' => array( 'A' ) ), self::chapters_by_player( $html ) );
	}

	public function test_a_closed_player_holding_a_balanced_gate_says_so_to_editors(): void {
		$html = $this->render_page( '[cueflag playback_id="aaa111"][wlm_private "M"]s[/wlm_private][/cueflag]', false, true );
		$this->assertStringContainsString( 'holds another shortcode', $html );
		$this->assertStringNotContainsString( '>s<', $html );
	}

	public function test_the_same_page_through_the_content_agrees(): void {
		$page = '[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A one"]<p>Paragraph</p>[cueflag playback_id="bbb222"][cueflag_chapter time="0:00" title="B one"][/cueflag]';
		$this->assertSame( self::chapters_by_player( $this->render_page( $page ) ), self::chapters_by_player( $this->render_content( $page ) ) );
		$this->assertSame( array( 'aaa111' => array(), 'bbb222' => array( 'B one' ) ), self::chapters_by_player( $this->render_content( $page ) ) );
	}

	public function test_an_orphan_chapter_shows_editors_a_note(): void {
		$page = '[cueflag playback_id="aaa111"][cueflag_chapter time="0:00" title="A one"][cueflag playback_id="bbb222"][/cueflag]';
		$visitor = $this->render_content( $page );
		$this->assertStringNotContainsString( 'cueflag-error', $visitor );
		$editor = $this->render_content( $page, false, true );
		$this->assertSame( 1, preg_match_all( '#<span class="cueflag-error">Cueflag: [^<]*&\#091;cueflag_chapter&\#093;[^<]* aren’t inside a player[^<]*</span>#u', $editor ) );
		$this->assertStringNotContainsString( 'A one', $editor );
	}

	public function test_the_orphan_chapter_note_shows_once_per_request(): void {
		$chapters = str_repeat( '[cueflag_chapter time="0:00" title="A"]', 24 );
		$editor   = $this->render_content( '[cueflag playback_id="aaa111"]' . $chapters . '[cueflag playback_id="bbb222"][/cueflag]', false, true );
		$editor  .= do_shortcode( '[cueflag_chapter time="1:00" title="B"]' ); // later in the same request
		$this->assertSame( 1, substr_count( $editor, 'cueflag-error' ) );
		Shortcodes::reset(); // the next request
		$this->assertStringContainsString( 'cueflag-error', do_shortcode( '[cueflag_chapter time="1:00" title="B"]' ) );
	}

	public function test_an_orphan_chapter_prints_nothing_inside_wp_head(): void {
		$this->stub_player_rendering();
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = null;
		\Brain\Monkey\Actions\expectDone( 'wp_head' )->once()->whenHappen( static function () use ( &$html ) {
			$html = Shortcodes::orphan_chapter();
		} );
		do_action( 'wp_head' );
		$this->assertSame( '', $html );
	}

	public static function unsafe_leftovers(): array {
		return array(
			'another shortcode, opened' => array( '<p>x</p>[gallery ids="1"]secret' ),
			'another shortcode, closed' => array( '<p>x</p>secret[/wlm_private]' ),
			'an unregistered tag'       => array( '<p>x</p>[members_only]secret' ),
			'after a nested player'     => array( '[cueflag playback_id="bbb222"]<p>x</p>[gallery]secret' ),
		);
	}

	#[DataProvider( 'unsafe_leftovers' )]
	public function test_a_leftover_with_other_shortcodes_is_not_rendered_for_visitors( string $leftover ): void {
		$this->stub_player_rendering();
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'do_shortcode' )->never();
		$html = Shortcodes::player( array( 'playback_id' => 'aaa111' ), $leftover );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );
		$this->assertStringNotContainsString( 'secret', $html );
		$this->assertStringNotContainsString( '<p>x</p>', $html ); // nothing extra at all
		$this->assertStringNotContainsString( 'bbb222', $html );
	}

	public function test_an_unclosed_player_keeps_a_timestamped_description_for_visitors(): void {
		// Without the pairing pass (a theme's own do_shortcode()): the tail holds only Cueflag's own
		// tags, so it's shown. [cueflag_time] and [cueflag_transcript] gate nothing.
		$this->stub_transcript_rendering();
		$html = $this->render_page( '[cueflag playback_id="aaa111"]<p>[cueflag_time time="0:31"]Hello there[/cueflag_time]</p>[cueflag_transcript src="12"]<p>After</p>[/cueflag]' );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );
		$this->assertTrue( str_contains( $html, '<p><cueflag-time class="cueflag-time" time="31"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:31">0:31</button>Hello there</cueflag-time></p>' ), 'the timestamp' );
		$this->assertTrue( str_contains( $html, '<cueflag-transcript class="cueflag-transcript" id="cueflag-transcript"' ), 'the transcript' );
		$this->assertTrue( str_contains( $html, '<p>After</p>' ), 'the text after' );
		$this->assertFalse( str_contains( $html, 'cueflag-error' ), 'no note' );
		$this->assertFalse( str_contains( $html, '[/cueflag' ), 'no closer left' );
	}

	/**
	 * The security review's page: a timestamp written without "/]" above a gate, and a closed one
	 * inside it. WordPress pairs the first with the gate's [/cueflag_time], so it would take in the
	 * gate's opener and run what it gates for everyone.
	 */
	private const TIME_GATE_PAGE = '<p>Intro [cueflag_time time="0:31"]public text</p>[wlm_private "Member"]<p>SECRET members notes</p><p>[cueflag_time time="1:00"]members line[/cueflag_time]</p>[/wlm_private]<p>Outro</p>';

	public function test_an_unslashed_timestamp_above_a_gate_leaks_nothing_to_visitors(): void {
		$html = $this->render_content( self::TIME_GATE_PAGE );
		$this->assertFalse( str_contains( $html, 'SECRET' ), 'gated notes' );
		$this->assertFalse( str_contains( $html, 'members line' ), 'gated timestamp' );
		$this->assertFalse( str_contains( $html, 'wlm_private' ), 'stray gate tag' );
		$this->assertFalse( str_contains( $html, 'cueflag_time' ), 'stray timestamp tag' );
		$this->assertTrue( str_contains( $html, '<p>Intro <cueflag-time class="cueflag-time" time="31"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:31">0:31</button></cueflag-time>public text</p>' ), 'the stamp alone, the text after it' );
		$this->assertTrue( str_contains( $html, '<p>Outro</p>' ), 'what follows the gate' );
	}

	public function test_an_unslashed_timestamp_above_a_gate_leaves_members_everything(): void {
		$html = $this->render_content( self::TIME_GATE_PAGE, true );
		$this->assertTrue( str_contains( $html, '<p>SECRET members notes</p>' ), 'gated notes' );
		$this->assertTrue( str_contains( $html, 'aria-label="Play from 1:00">1:00</button>members line</cueflag-time>' ), 'gated timestamp' );
		$this->assertSame( 2, substr_count( $html, '<cueflag-time ' ) );
		$this->assertFalse( str_contains( $html, 'cueflag_time' ), 'stray timestamp tag' );
	}

	public function test_an_unslashed_timestamp_whose_closer_is_inside_a_gate_leaks_nothing(): void {
		$page = '[cueflag_time time="5"]pub[wlm_private "M"]SECRET[/cueflag_time][/wlm_private]';
		$visitor = $this->render_content( $page );
		$this->assertFalse( str_contains( $visitor, 'SECRET' ), 'gated' );
		$this->assertFalse( str_contains( $visitor, '[/' ), 'stray closers' );
		$this->assertTrue( str_contains( $visitor, '</cueflag-time>pub' ), 'the text after the stamp' );
		$this->assertTrue( str_contains( $this->render_content( $page, true ), 'SECRET' ), 'members' );
	}

	public function test_an_escaped_timestamp_above_a_gate_stays_text_and_leaks_nothing(): void {
		$html = $this->render_content( '<p>Write [[cueflag_time time="1"]] for a stamp.</p>[wlm_private "M"]SECRET[cueflag_time time="2"]x[/cueflag_time][/wlm_private]' );
		$this->assertTrue( str_contains( $html, '<p>Write [cueflag_time time="1"] for a stamp.</p>' ), 'the example' );
		$this->assertFalse( str_contains( $html, 'SECRET' ), 'gated' );
		$this->assertFalse( str_contains( $html, '<cueflag-time' ), 'no stamp' );
	}

	public function test_an_unslashed_transcript_above_a_gate_leaks_nothing(): void {
		$this->stub_transcript_rendering();
		$page    = '[cueflag_transcript src="12"]<p>pub</p>[wlm_private "M"]SECRET[/cueflag_transcript][/wlm_private]';
		$visitor = $this->render_content( $page );
		$this->assertSame( 1, substr_count( $visitor, '<cueflag-transcript ' ) );
		$this->assertFalse( str_contains( $visitor, 'SECRET' ), 'gated' );
		$this->assertFalse( str_contains( $visitor, '[/' ), 'stray closers' );
		$this->assertTrue( str_contains( $visitor, '<p>pub</p>' ), 'what it used to swallow is the page’s again' );
		$this->assertTrue( str_contains( $this->render_content( $page, true ), 'SECRET' ), 'members' );
	}

	public static function inline_pairing_cases(): array {
		return array(
			'closed, plain text'                    => array( '[cueflag_time time="1"]Hi <b>there</b>[/cueflag_time]', '[cueflag_time time="1"]Hi <b>there</b>[/cueflag_time]' ),
			'self-closing'                          => array( '[cueflag_time time="1" /] and [cueflag_time time="2"/]', '[cueflag_time time="1" /] and [cueflag_time time="2"/]' ),
			'no closer anywhere'                    => array( '[cueflag_time time="1"] hi', '[cueflag_time time="1"] hi' ),
			'another timestamp before the closer'   => array( '[cueflag_time time="1"]a [cueflag_time time="2"]b[/cueflag_time]', '[cueflag_time time="1" /]a [cueflag_time time="2"]b[/cueflag_time]' ),
			'a gate before the closer'              => array( '[cueflag_time time="1"]a[g]s[/cueflag_time][/g]', '[cueflag_time time="1" /]a[g]s[/g]' ),
			'a balanced shortcode inside'           => array( '[cueflag_time time="1"][b]x[/b][/cueflag_time]', '[cueflag_time time="1" /][b]x[/b]' ),
			'brackets inside markup don’t count'    => array( '[cueflag_time time="1"]<a title="[g]">x</a>[/cueflag_time]', '[cueflag_time time="1"]<a title="[g]">x</a>[/cueflag_time]' ),
			'a closer inside markup doesn’t pair'   => array( '[cueflag_time time="1"]<!-- [/cueflag_time] -->[g]', '[cueflag_time time="1"]<!-- [/cueflag_time] -->[g]' ),
			'a transcript is always self-closing'   => array( '[cueflag_transcript src="1"]x[/cueflag_transcript]', '[cueflag_transcript src="1" /]x' ),
			'a self-closed transcript stays'        => array( '[cueflag_transcript src="1" /]', '[cueflag_transcript src="1" /]' ),
			'a transcript inside a timestamp is ok' => array( '[cueflag_time time="1"]a[cueflag_transcript src="1"]b[/cueflag_time]', '[cueflag_time time="1"]a[cueflag_transcript src="1" /]b[/cueflag_time]' ),
			'nothing of ours'                       => array( '<p>[gallery] [/x]</p>', '<p>[gallery] [/x]</p>' ),
			'bracketed text is just text'           => array( '[cueflag_time time="1"]Ha [laughs] see [1][/cueflag_time]', '[cueflag_time time="1"]Ha [laughs] see [1][/cueflag_time]' ),
			'a closer in CDATA doesn’t pair'        => array( '[cueflag_time time="1"]a<![CDATA[ x > [/cueflag_time] ]]>[g]s[/cueflag_time][/g]', '[cueflag_time time="1" /]a<![CDATA[ x > [/cueflag_time] ]]>[g]s[/g]' ),
			'a gate opener in CDATA doesn’t count'  => array( '[cueflag_time time="1"]<![CDATA[ > [g] ]]>x[/cueflag_time]', '[cueflag_time time="1"]<![CDATA[ > [g] ]]>x[/cueflag_time]' ),
		);
	}

	#[DataProvider( 'inline_pairing_cases' )]
	public function test_the_pairing_pass_self_closes_timestamps_that_would_swallow_tags( string $in, string $out ): void {
		// Only registered tags count inside a timestamp: [laughs] and [1] are text.
		Functions\when( 'shortcode_exists' )->alias( static fn( $t ) => in_array( $t, array( 'g', 'b', 'gallery', 'cueflag', 'cueflag_chapter', 'cueflag_time', 'cueflag_transcript' ), true ) );
		$this->assertSame( $out, Shortcodes::close_unclosed( $in ) );
	}

	public function test_a_player_closer_in_cdata_doesnt_pair_either(): void {
		$this->assertSame(
			'[cueflag playback_id="a"][/cueflag]<![CDATA[ > [/cueflag] ]]>[g]x',
			Shortcodes::close_unclosed( '[cueflag playback_id="a"]<![CDATA[ > [/cueflag] ]]>[g]x[/cueflag]' )
		);
	}

	/** The owner's [pptime] shim: registered straight to Shortcodes::time(), and named in the filter. */
	private function pptime(): array {
		Filters\expectApplied( 'cueflag_timestamp_tags' )->zeroOrMoreTimes()->andReturn( array( 'pptime' ) );
		return array( 'pptime' => array( Shortcodes::class, 'time' ) );
	}

	public function test_a_pptime_shim_above_a_gate_leaks_nothing_to_visitors(): void {
		$page = strtr( self::TIME_GATE_PAGE, array( 'cueflag_time' => 'pptime' ) );
		$html = $this->render_content( $page, false, false, $this->pptime() );
		$this->assertFalse( str_contains( $html, 'SECRET' ), 'gated notes' );
		$this->assertFalse( str_contains( $html, 'members line' ), 'gated timestamp' );
		$this->assertFalse( str_contains( $html, 'wlm_private' ), 'stray gate tag' );
		$this->assertFalse( str_contains( $html, 'pptime' ), 'stray timestamp tag' );
		$this->assertTrue( str_contains( $html, '<p>Intro <cueflag-time class="cueflag-time" time="31"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:31">0:31</button></cueflag-time>public text</p>' ), 'the stamp alone' );
		$member = $this->render_content( $page, true, false, $this->pptime() );
		$this->assertTrue( str_contains( $member, '<p>SECRET members notes</p>' ), 'members' );
		$this->assertTrue( str_contains( $member, '1:00</button>members line</cueflag-time>' ), 'members timestamp' );
	}

	public function test_a_pptime_shim_fails_closed_where_no_pass_ran(): void {
		$extra = $this->pptime();
		$this->install_page( false, true, $extra );
		$html = do_shortcode( '[pptime time="0:31"]pub[wlm_private "M"]SECRET[/pptime][/wlm_private]' );
		$this->assertFalse( str_contains( $html, 'SECRET' ), 'gated' );
		$this->assertTrue( str_contains( $html, '</cueflag-time><span class="cueflag-error">Cueflag: this &#091;pptime&#093; holds another shortcode' ), 'the note names the tag' );
	}

	public function test_a_pptime_shim_is_cueflags_own_and_never_a_gate(): void {
		$this->pptime();
		\Cueflag\Context::enter( false, 'pptime' );
		$this->assertFalse( \Cueflag\Context::gated( array() ) );
		\Cueflag\Context::enter( false, 'wlm_private' );
		$this->assertTrue( \Cueflag\Context::gated( array() ) );
	}

	public function test_the_timestamp_filter_cannot_drop_cueflag_time_or_add_junk(): void {
		Filters\expectApplied( 'cueflag_timestamp_tags' )->zeroOrMoreTimes()->andReturn( array( 'pptime', 'bad name]', 42, 'cueflag_transcript' ) );
		$this->assertSame( array( 'cueflag_time', 'pptime' ), Shortcodes::timestamp_tags() );
	}

	public function test_a_timestamp_with_bracketed_text_keeps_it(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'shortcode_exists' )->justReturn( false );
		Functions\when( 'do_shortcode' )->returnArg();
		$this->assertStringEndsWith( '</button>Ha [laughs] see [1]</cueflag-time>', Shortcodes::time( array( 'time' => '1' ), 'Ha [laughs] see [1]' ) );
	}

	public function test_a_timestamp_holding_another_shortcode_shows_its_stamp_alone(): void {
		// The fallback where no pairing pass ran (a theme's own do_shortcode()).
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\expect( 'do_shortcode' )->never();
		Functions\when( 'shortcode_exists' )->alias( static fn( $t ) => in_array( $t, array( 'wlm_private', 'cueflag_time' ), true ) );
		foreach ( array( 'pub[wlm_private "M"]SECRET', 'a [cueflag_time time="2"]b', 'x[/wlm_private]' ) as $content ) {
			Functions\when( 'current_user_can' )->justReturn( false );
			$this->assertSame( '<cueflag-time class="cueflag-time" time="1"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:01">0:01</button></cueflag-time>', Shortcodes::time( array( 'time' => '1' ), $content ), $content );
			Functions\when( 'current_user_can' )->justReturn( true );
			$this->assertStringContainsString( '</cueflag-time><span class="cueflag-error">Cueflag: this &#091;cueflag_time&#093; holds another shortcode', Shortcodes::time( array( 'time' => '1' ), $content ), $content );
		}
	}

	private function stub_transcript_rendering(): void {
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false ); // no post: a loose reference
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p );
		Functions\when( 'wp_make_link_relative' )->alias( static fn( $u ) => preg_replace( '#^https?://[^/]+#', '', $u ) );
	}

	public function test_the_pairing_pass_closes_a_player_before_a_timestamp(): void {
		$this->assertSame(
			'[cueflag playback_id="a"][/cueflag]<p>[cueflag_time time="1"]Hi[/cueflag_time]</p>',
			Shortcodes::close_unclosed( '[cueflag playback_id="a"]<p>[cueflag_time time="1"]Hi[/cueflag_time]</p>[/cueflag]' )
		);
	}

	public function test_a_tag_in_an_attribute_arrives_escaped_and_stays_text(): void {
		// do_shortcodes_in_html_tags() runs before the main pass: it has already run or escaped a
		// shortcode inside an HTML attribute, so the player's content holds &#91;…&#93;, not a tag.
		$this->stub_player_rendering();
		FakeShortcodes::install();
		add_shortcode( 'members_only', static fn() => 'EXECUTED' );
		Functions\when( 'current_user_can' )->justReturn( false );
		$html = Shortcodes::player( array( 'playback_id' => 'aaa111' ), '<p title="&#91;members_only&#93;">x</p>' );
		$this->assertStringContainsString( '<p title="&#91;members_only&#93;">x</p>', $html );
		$this->assertStringNotContainsString( 'EXECUTED', $html );
	}

	public function test_chapters_and_autop_leftovers_add_nothing(): void {
		Functions\expect( 'do_shortcode' )->never();
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$html = Shortcodes::player( array( 'playback_id' => 'aaa111' ), "</p>\n<p>[cueflag_chapter time=\"0\" title=\"A\"]<br />\n[cueflag_chapter time=\"5\" title=\"B\"]<br/></p>\n<p>" );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );
		$this->assertStringEndsWith( '</cueflag-transcript>', $html ); // the player, then the transcript under it: nothing else
	}
}
