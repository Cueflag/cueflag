<?php
namespace Cueflag\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Media;
use Cueflag\Render;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class RenderTest extends TestCase {
	use ThrowawayKey;
	use FakeMuxCache;

	/** User 3's role, the author of post 10. */
	private string $role = 'editor';

	protected function setUp(): void {
		parent::setUp();
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		// Task 11: every player is a resource (post 10, published, seen by a visitor).
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 10 );
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 10, 'post_status' => 'publish' ) );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_post_publicly_viewable' )->justReturn( true );
		Functions\when( 'get_post_modified_time' )->justReturn( 1796000000 );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p );
		Functions\when( 'wp_make_link_relative' )->alias( static fn( $u ) => preg_replace( '#^https?://[^/]+#', '', $u ) );
		// Brain Monkey's own doing_action() stays: test_nothing_renders_inside_wp_head() needs it.
		\Cueflag\Context::reset();
		// What the plan's list leaves out but a player now reaches: the post's author (Resource::owner()),
		// the captions cache's status entry (Captions::cached_state()) and its key's parts.
		$this->role = 'editor';
		Functions\when( 'get_post_field' )->alias( static fn( $field, $id ) => 10 === $id && 'post_author' === $field ? 3 : '' );
		Functions\when( 'user_can' )->alias( fn( $uid, $cap, $id = null ) => null === $id && 3 === $uid && self::role_has( $this->role, $cap ) );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
	}

	private function render( array $args = array() ): string {
		return Render::player( $args + array( 'playback_id' => 'SiHX00Vwg02X', 'chapters' => array(
			array( 'time' => '0:00', 'title' => 'Introduction' ),
			array( 'time' => '3:41', 'title' => 'What to &lt;Backup&gt;' ),
		) ) );
	}

	/** The opening <video-player …> tag. */
	private function player_tag( string $html ): string {
		preg_match( '#<video-player\b[^>]*>#', $html, $m );
		return $m[0] ?? '';
	}

	public function test_the_player_offers_three_times_speed(): void {
		$this->assertSame( '0.5 0.75 1 1.25 1.5 1.75 2 3', Render::RATES );
		$tag = $this->player_tag( $this->render() );
		$this->assertStringContainsString( ' default-playback-rates="0.5 0.75 1 1.25 1.5 1.75 2 3"', $tag );
		$this->assertSame( 1, substr_count( $this->render(), 'default-playback-rates' ) );
	}

	public function test_media_and_player(): void {
		$html = $this->render();
		$this->assertStringContainsString( '<mux-video src="https://stream.mux.com/SiHX00Vwg02X.m3u8"', $html );
		$this->assertStringContainsString( '<video-player', $html );
		$this->assertStringContainsString( '<cueflag-controller>', $html );
		$this->assertStringNotContainsString( '{{', $html );
	}

	/** The wrapper div's id. */
	private function wrapper_id( string $html ): string {
		return preg_match( '#^<div class="cueflag" id="([^"]*)"#', $html, $m ) ? $m[1] : '';
	}

	/** The template's internal uid, from the chapter menu's id. */
	private function uid( string $html ): string {
		return preg_match( '#id="([^"]+)_chapters"#', $html, $m ) ? $m[1] : '';
	}

	public function test_ids_are_unique_per_instance(): void {
		$a = $this->render();
		$b = $this->render();
		preg_match_all( '/(?<![\w-])id="([^"]+)"/', $a . $b, $m );
		$this->assertSame( count( $m[1] ), count( array_unique( $m[1] ) ) );
		$this->assertSame( 'cueflag-sihx00vw', $this->wrapper_id( $a ) );
		$this->assertSame( 'cueflag-sihx00vw-2', $this->wrapper_id( $b ) );
	}

	public function test_internal_uid_is_salted_per_request_and_never_a_wrapper_id(): void {
		$a = $this->render();
		$b = $this->render( array( 'id' => 'intro' ) );
		$this->assertMatchesRegularExpression( '/^cm[a-z0-9]{6}-1$/D', $this->uid( $a ) );
		$this->assertMatchesRegularExpression( '/^cm[a-z0-9]{6}-2$/D', $this->uid( $b ) );
		$this->assertNotSame( $this->uid( $a ), $this->uid( $b ) );
		foreach ( array( $a, $b ) as $html ) {
			$this->assertNotSame( $this->wrapper_id( $html ), $this->uid( $html ) );
		}
		$this->assertStringContainsString( 'id="' . $this->uid( $b ) . '_seek-back"', $b );
	}

	public function test_salt_changes_between_requests(): void {
		$salts = array();
		for ( $i = 0; $i < 5; $i++ ) {
			Render::reset();
			$salts[] = substr( $this->uid( $this->render() ), 2, 6 );
		}
		$this->assertGreaterThan( 1, count( array_unique( $salts ) ) );
	}

	public function test_references_resolve_within_each_player(): void {
		foreach ( array( $this->render(), $this->render() ) as $html ) {
			preg_match_all( '/(?<![\w-])id="([^"]+)"/', $html, $ids );
			preg_match_all( '/(?<![\w-])(?:trigger|commandfor|for|aria-[a-z]+)="(cm[a-z0-9]{6}-[^"]+)"/', $html, $refs );
			$this->assertNotEmpty( $refs[1] );
			$this->assertSame( array(), array_values( array_diff( $refs[1], $ids[1] ) ) );
		}
	}

	public function test_explicit_id_is_kept_verbatim_on_every_render(): void {
		$this->assertSame( 'intro', $this->wrapper_id( $this->render( array( 'id' => 'intro' ) ) ) );
		$this->assertSame( 'intro', $this->wrapper_id( $this->render( array( 'id' => 'intro' ) ) ) ); // duplicates are the author's to avoid
		$this->assertSame( 'intro-video', $this->wrapper_id( $this->render( array( 'id' => 'Intro Video' ) ) ) );
	}

	public function test_explicit_id_is_reduced_to_safe_characters(): void {
		$html = $this->render( array( 'id' => 'x" onclick="alert(1)' ) );
		$this->assertSame( 'x-onclick-alert-1', $this->wrapper_id( $html ) );
		$this->assertStringNotContainsString( 'onclick="', $html );
	}

	public function test_explicit_id_that_cleans_to_nothing_gets_the_default(): void {
		$this->assertSame( 'cueflag-sihx00vw', $this->wrapper_id( $this->render( array( 'id' => '"""' ) ) ) );
	}

	public function test_default_ids_never_reissue_a_taken_id(): void {
		// demo, demo-2, demo: the old allocator handed out cueflag-demo-2 twice.
		$ids = array(
			$this->wrapper_id( $this->render( array( 'playback_id' => 'demo' ) ) ),
			$this->wrapper_id( $this->render( array( 'playback_id' => 'demo', 'id' => 'cueflag-demo-2' ) ) ),
			$this->wrapper_id( $this->render( array( 'playback_id' => 'demo' ) ) ),
			$this->wrapper_id( $this->render( array( 'playback_id' => 'demo' ) ) ),
		);
		$this->assertSame( array( 'cueflag-demo', 'cueflag-demo-2', 'cueflag-demo-3', 'cueflag-demo-4' ), $ids );
	}

	public function test_default_ids_avoid_an_earlier_author_id(): void {
		$this->assertSame( 'cueflag-demo', $this->wrapper_id( $this->render( array( 'playback_id' => 'demo', 'id' => 'cueflag-demo' ) ) ) );
		$this->assertSame( 'cueflag-demo-2', $this->wrapper_id( $this->render( array( 'playback_id' => 'demo' ) ) ) );
	}

	public function test_nothing_renders_inside_wp_head(): void {
		// SEO plugins run do_shortcode() on the content in wp_head; that must not use up ids or print text.
		$html = null;
		Actions\expectDone( 'wp_head' )->once()->whenHappen( function () use ( &$html ) {
			$html = $this->render( array( 'id' => 'intro' ) );
		} );
		do_action( 'wp_head' );
		$this->assertSame( '', $html );
		// The body's first player is still the first: default id and uid -1.
		$body = $this->render();
		$this->assertSame( 'cueflag-sihx00vw', $this->wrapper_id( $body ) );
		$this->assertMatchesRegularExpression( '/^cm[a-z0-9]{6}-1$/D', $this->uid( $body ) );
	}

	public function test_no_player_preloads_from_the_server(): void {
		// Render order isn't page order (blocks render before shortcodes): the browser picks the
		// first player in the page to preload metadata (src/lib/preload.ts).
		foreach ( array( $this->render(), $this->render(), $this->render() ) as $html ) {
			$this->assertStringContainsString( 'preload="none"', $html );
			$this->assertStringNotContainsString( 'preload="metadata"', $html );
		}
	}

	public function test_chapter_menu_escapes_and_carries_times(): void {
		$html = $this->render();
		$this->assertStringContainsString( '<media-menu-radio-item class="media-menu-radio-item cueflag-chapter" value="221">', $html );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">What to &lt;Backup&gt;</span>', $html );
		$this->assertMatchesRegularExpression( '/id="cm[a-z0-9]{6}-1_chapters"/', $html );
		$this->assertStringNotContainsString( 'data-time=', $html );
	}

	public function test_chapter_titles_are_double_encoded_like_the_tooltip(): void {
		// WordPress's esc_html() keeps existing entities, so a title that decodes to a literal
		// "&amp;" would show "&" in the menu but "&amp;" in the slider tooltip.
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ) );
		$html = $this->render( array( 'chapters' => array( array( 'time' => '0:00', 'title' => 'Tom &amp;amp; Jerry &lt;b&gt;' ) ) ) );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">Tom &amp;amp; Jerry &lt;b&gt;</span>', $html );
		preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
		$this->assertSame( 'Tom &amp; Jerry <b>', json_decode( $m[1], true )['chapters'][0]['text'] );
	}

	public function test_chapter_menu_is_labelled_once(): void {
		$html = $this->render();
		$this->assertStringContainsString( '<media-menu-content class="media-menu-content" aria-label="Chapters">', $html );
		$this->assertStringContainsString( '<media-menu-radio-group class="media-menu-radio-group">', $html );
	}

	public function test_chapter_menu_marks_hours_only_past_an_hour(): void {
		$this->assertStringNotContainsString( 'data-hours', $this->render() );
		$long = $this->render( array( 'chapters' => array(
			array( 'time' => '0:00', 'title' => 'Start' ),
			array( 'time' => '1:00:00', 'title' => 'An hour in' ),
		) ) );
		$this->assertMatchesRegularExpression( '#<media-menu [^>]*\bdata-hours[ >]#', $long );
		$this->assertStringContainsString( '<span class="cueflag-chapter-time">1:00:00</span>', $long );
	}

	public function test_no_chapter_menu_without_chapters(): void {
		$this->assertStringNotContainsString( '<cueflag-chapters', $this->render( array( 'chapters' => array() ) ) );
	}

	public function test_config_json_is_safe_inside_a_script_tag(): void {
		$html = $this->render( array( 'chapters' => array( array( 'time' => '0:00', 'title' => 'Q&amp;A <b>"live"</b>' ) ) ) );
		preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
		$this->assertStringNotContainsString( '<', $m[1] );              // JSON_HEX_TAG: nothing can close the script early
		$this->assertSame( 'Q&A "live"', json_decode( $m[1], true )['chapters'][0]['text'] );
	}

	public function test_config_carries_settings(): void {
		$html = $this->render( array( 'captions_default' => 'off' ) );
		preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
		$config = json_decode( $m[1], true );
		$this->assertFalse( $config['captionsDefault'] );
		$this->assertTrue( $config['backToStart'] );
		$this->assertTrue( $config['pauseOthers'] );
		$this->assertEquals( array( 'startTime' => 221, 'text' => 'What to <Backup>' ), $config['chapters'][1] );
	}

	public function test_config_carries_the_fallback_name(): void {
		// The controller names the player with it when a Mux title it shows turns out empty.
		$label = static function ( string $html ): string {
			preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
			return json_decode( $m[1], true )['label'];
		};
		$this->assertSame( 'Video', $label( $this->render( array( 'title_display' => 'mux' ) ) ) );
		$this->assertSame( 'Backups & "More"', $label( $this->render( array( 'title' => 'Backups & "More"', 'title_display' => 'mux' ) ) ) );
		$this->assertSame( 'Hidden', $label( $this->render( array( 'title' => 'Hidden' ) ) ) );
	}

	public function test_poster_override_and_accent(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '#f5a623' ) );
		$html = $this->render( array( 'poster' => 'https://x.test/p.jpg' ) );
		$this->assertStringContainsString( '<video-player poster="https://x.test/p.jpg"', $html );
		$this->assertStringContainsString( 'style="--cueflag-accent:#f5a623;--cueflag-accent-text:#000"', $html );
	}

	public function test_dark_accent_gets_white_text(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '#1e3a8a' ) );
		$this->assertStringContainsString( 'style="--cueflag-accent:#1e3a8a;--cueflag-accent-text:#fff"', $this->render() );
	}

	public function test_no_style_without_accent(): void {
		$this->assertMatchesRegularExpression( '#^<div class="cueflag" id="[^"]+" data-cueflag-media="[^"]+" data-cueflag-chapters="explicit" data-cueflag-sticky><video-player#', $this->render() ); // the wrapper's style is only for the accent
	}

	public function test_mux_data_toggle(): void {
		$this->assertStringContainsString( '<mux-data', $this->render() );
		$this->assertStringNotContainsString( '<mux-data', $this->render( array( 'mux_data' => 'off' ) ) );
	}

	public function test_mux_data_is_printed_inert_in_a_template(): void {
		$html = $this->render();
		$this->assertSame( 1, preg_match( '#<template data-cueflag-mux-data><mux-data\b[^>]*></mux-data></template>#', $html ) );
		$this->assertSame( 1, substr_count( $html, '<mux-data' ) );
		$this->assertStringContainsString( '<video-player', explode( '<template data-cueflag-mux-data>', $html )[0] ); // inside the player
	}

	public function test_mux_data_template_is_the_same_with_consent_required(): void {
		$this->assertSame( $this->mux_data_tag( $this->render() ), $this->mux_data_tag( $this->render( array( 'mux_data_consent' => 'on' ) ) ) );
		// The template itself says so too, so a config that fails to parse in the browser can't fail open.
		$this->assertStringContainsString( '<template data-cueflag-mux-data="consent"><mux-data', $this->render( array( 'mux_data_consent' => 'on' ) ) );
		$this->assertStringNotContainsString( 'data-cueflag-mux-data="consent"', $this->render() );
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => true ) );
		$this->assertStringContainsString( '<template data-cueflag-mux-data="consent">', $this->render() );
	}

	public function test_config_says_when_consent_is_required(): void {
		$this->assertArrayNotHasKey( 'muxDataConsent', $this->controller( $this->render() )[1] );
		$this->assertTrue( $this->controller( $this->render( array( 'mux_data_consent' => 'on' ) ) )[1]['muxDataConsent'] );
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => true ) );
		$this->assertTrue( $this->controller( $this->render() )[1]['muxDataConsent'] );
	}

	public function test_no_template_and_no_consent_flag_when_mux_data_is_off(): void {
		$html = $this->render( array( 'mux_data' => 'off', 'mux_data_consent' => 'on' ) );
		$this->assertStringNotContainsString( 'data-cueflag-mux-data', $html );
		$this->assertArrayNotHasKey( 'muxDataConsent', $this->controller( $html )[1] );
	}

	public function test_mux_data_filter_removes_the_template_entirely(): void {
		Filters\expectApplied( 'cueflag_mux_data_enabled' )->once()->andReturn( false );
		$this->assertStringNotContainsString( 'data-cueflag-mux-data', $this->render() );
	}

	public function test_signed_and_live_players_print_the_template_too(): void {
		$this->with_signer();
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( true );
		$this->assertStringContainsString( '<template data-cueflag-mux-data>', $this->render( array( 'signed' => true ) ) );
		$this->assertStringContainsString( '<template data-cueflag-mux-data>', $this->render( array( 'mode' => 'live' ) ) );
	}

	/** The opening <mux-data …> tag, or ''. */
	private function mux_data_tag( string $html ): string {
		return preg_match( '#<mux-data\b[^>]*>#', $html, $m ) ? $m[0] : '';
	}

	public function test_mux_data_cookies_are_off_by_default(): void {
		$this->assertMatchesRegularExpression( '# disable-cookies[ >]#', $this->mux_data_tag( $this->render() ) );
	}

	public function test_site_can_allow_mux_data_cookies(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_cookies' => true ) );
		$this->assertStringNotContainsString( 'disable-cookies', $this->render() );
	}

	public function test_player_override_can_refuse_cookies_the_site_allows(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_cookies' => true ) );
		$this->assertMatchesRegularExpression( '# disable-cookies[ >]#', $this->mux_data_tag( $this->render( array( 'mux_data_cookies' => 'no' ) ) ) );
	}

	public function test_player_override_cannot_allow_cookies_the_site_refuses(): void {
		$this->assertMatchesRegularExpression( '# disable-cookies[ >]#', $this->mux_data_tag( $this->render( array( 'mux_data_cookies' => 'yes' ) ) ) );
	}

	public function test_player_override_can_turn_mux_data_off(): void {
		$this->assertSame( '', $this->mux_data_tag( $this->render( array( 'mux_data' => 'no' ) ) ) );
	}

	public function test_player_override_cannot_turn_mux_data_on_when_the_site_has_it_off(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data' => false ) );
		$this->assertSame( '', $this->mux_data_tag( $this->render( array( 'mux_data' => 'yes' ) ) ) );
	}

	public function test_mux_data_filter_still_applies_after_the_override(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data' => false ) );
		Filters\expectApplied( 'cueflag_mux_data_enabled' )->once()->with( false, Mockery::any(), Mockery::any() )->andReturn( true );
		$this->assertNotSame( '', $this->mux_data_tag( $this->render( array( 'mux_data' => 'yes' ) ) ) );
	}

	public function test_mux_data_filter_can_turn_it_off(): void {
		Filters\expectApplied( 'cueflag_mux_data_enabled' )->once()
			->with( true, Mockery::type( Media::class ), Mockery::on( static fn( $a ) => is_array( $a ) && 'SiHX00Vwg02X' === $a['playback_id'] ) )
			->andReturn( false );
		$this->assertSame( '', $this->mux_data_tag( $this->render() ) );
	}

	public function test_mux_data_filter_sees_the_setting(): void {
		Filters\expectApplied( 'cueflag_mux_data_enabled' )->once()->with( false, Mockery::any(), Mockery::any() )->andReturn( true );
		$this->assertNotSame( '', $this->mux_data_tag( $this->render( array( 'mux_data' => 'off' ) ) ) );
	}

	public function test_viewer_id_is_a_salted_hash_when_logged_in(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		$this->assertMatchesRegularExpression( '#metadata-viewer-user-id="([0-9a-f]{16})"#', $this->mux_data_tag( $this->render() ) );
		$this->assertStringContainsString( 'metadata-viewer-user-id="' . substr( hash_hmac( 'sha256', '7', 'test-salt' ), 0, 16 ) . '"', $this->render() );
		$this->assertStringNotContainsString( 'metadata-viewer-user-id="7"', $this->render() );
		// Not for someone who asked for no watch history.
		Functions\when( 'get_user_meta' )->alias( static fn( $u, $k ) => 7 === $u && 'cueflag_history' === $k ? 'off' : '' );
		$this->assertStringNotContainsString( 'metadata-viewer-user-id', $this->render() );
	}

	public function test_no_viewer_id_when_logged_out(): void {
		$this->assertStringNotContainsString( 'metadata-viewer-user-id', $this->render() );
	}

	public function test_viewer_id_filter(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Filters\expectApplied( 'cueflag_mux_viewer_id' )->once()
			->with( substr( hash_hmac( 'sha256', '7', 'test-salt' ), 0, 16 ), 7 )
			->andReturn( 'member-42' );
		$this->assertStringContainsString( 'metadata-viewer-user-id="member-42"', $this->render() );
	}

	public function test_viewer_id_filter_can_omit_it(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		Filters\expectApplied( 'cueflag_mux_viewer_id' )->once()->andReturn( '' );
		$this->assertStringNotContainsString( 'metadata-viewer-user-id', $this->render() );
	}

	public function test_no_env_key_without_the_constant(): void {
		$this->assertStringNotContainsString( 'env-key', $this->render() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_env_key_constant_is_passed_through(): void {
		define( 'CUEFLAG_MUX_DATA_ENV_KEY', 'env"123' );
		$this->assertStringContainsString( ' env-key="env&quot;123"', $this->mux_data_tag( $this->render() ) );
	}

	public function test_title_hidden_by_default(): void {
		$html = $this->render( array( 'title' => 'Bulletproof Backups' ) );
		$this->assertStringNotContainsString( '<media-title', $html );
		$this->assertStringNotContainsString( 'content-title', $html );
	}

	public function test_title_mux_shows_the_media_title(): void {
		$html = $this->render( array( 'title' => 'Bulletproof Backups', 'title_display' => 'mux' ) );
		$this->assertMatchesRegularExpression( '#<media-title class="media-title" id="cm[a-z0-9]{6}-\\d+_title"></media-title>#', $html );
		$this->assertStringNotContainsString( 'content-title', $html );
	}

	public function test_title_custom_sets_content_title(): void {
		$html = $this->render( array( 'title' => 'Bulletproof Backups', 'title_display' => 'custom' ) );
		$this->assertMatchesRegularExpression( '#<media-title class="media-title" id="cm[a-z0-9]{6}-\\d+_title"></media-title>#', $html );
		$this->assertStringContainsString( 'content-title="Bulletproof Backups"', $this->player_tag( $html ) );
	}

	public function test_title_custom_is_escaped(): void {
		$html = $this->render( array( 'title' => 'Q&A "live" <now>', 'title_display' => 'custom' ) );
		$this->assertStringContainsString( 'content-title="Q&amp;A &quot;live&quot; &lt;now&gt;"', $this->player_tag( $html ) );
	}

	public function test_title_custom_without_a_title_falls_back_to_mux(): void {
		$html = $this->render( array( 'title' => '   ', 'title_display' => 'custom' ) );
		$this->assertMatchesRegularExpression( '#<media-title class="media-title" id="cm[a-z0-9]{6}-\\d+_title"></media-title>#', $html );
		$this->assertStringNotContainsString( 'content-title', $html );
	}

	public function test_title_display_from_settings(): void {
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'custom' ) );
		$this->assertStringContainsString( 'content-title="T"', $this->render( array( 'title' => 'T' ) ) );
		$this->assertStringNotContainsString( '<media-title', $this->render( array( 'title' => 'T', 'title_display' => 'hide' ) ) );
	}

	public function test_mux_data_title_ignores_display_mode(): void {
		foreach ( array( 'hide', 'mux', 'custom' ) as $mode ) {
			$html = $this->render( array( 'title' => 'My "Video"', 'title_display' => $mode ) );
			$this->assertMatchesRegularExpression( '#<mux-data [^>]*metadata-video-title="My &quot;Video&quot;"#', $html, $mode );
		}
	}

	public function test_output_has_no_newlines(): void {
		// wpautop would turn them into <p> and <br> if a theme or caller runs it over the player.
		$html = $this->render( array( 'title' => 'T', 'title_display' => 'custom' ) );
		$this->assertStringNotContainsString( "\n", $html );
		$this->assertStringNotContainsString( "\r", $html );
	}

	public function test_chapter_time_and_title_keep_their_space(): void {
		// A real space, not just CSS gap: the item's accessible name reads "3:41 What to…".
		$this->assertStringContainsString( '<span class="cueflag-chapter-time">3:41</span> <span class="cueflag-chapter-title">', $this->render() );
	}

	public function test_unsafe_poster_is_left_out(): void {
		Functions\when( 'esc_url' )->alias( static fn( $u ) => preg_match( '#^https?://#i', trim( (string) $u ) ) ? trim( (string) $u ) : '' );
		foreach ( array( 'javascript:alert(1)', ' JaVaScRiPt:alert(1)', 'data:image/svg+xml,x' ) as $poster ) {
			$tag = $this->player_tag( $this->render( array( 'poster' => $poster ) ) );
			$this->assertStringNotContainsString( 'poster=', $tag, $poster );
		}
		$this->assertStringContainsString( 'poster="https://x.test/p.jpg"', $this->player_tag( $this->render( array( 'poster' => 'https://x.test/p.jpg' ) ) ) );
	}

	public function test_chapter_icon_has_an_intrinsic_size(): void {
		// Before the CSS loads, an unsized inline SVG fills the line.
		$this->assertMatchesRegularExpression( '#<svg class="media-button-icon" width="24" height="24" viewBox="0 0 24 24"#', $this->render() );
	}

	public function test_script_shaped_chapter_title_is_safe_in_json_and_menu(): void {
		// Search and the transcript have scripts of their own: this is the controller's alone.
		$html = $this->render( array( 'chapters' => array( array( 'time' => '0:00', 'title' => '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;' ) ), 'search' => 'off', 'transcript_below' => 'off' ) );
		$this->assertSame( 1, substr_count( $html, '<script' ) );
		$this->assertSame( 1, substr_count( $html, '</script>' ) );
		preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m );
		$this->assertSame( '</script><script>alert(1)</script>', json_decode( $m[1], true )['chapters'][0]['text'] );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;</span>', $html );
	}

	public function test_invalid_accent_prints_no_style(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => 'red;}body{display:none' ) );
		$html = $this->render();
		$this->assertMatchesRegularExpression( '#^<div class="cueflag" id="[^"]+" data-cueflag-media="[^"]+" data-cueflag-chapters="explicit" data-cueflag-sticky><#', $html );
		$this->assertStringNotContainsString( '--cueflag-accent', $html );
	}

	public function test_feed_gets_a_linked_poster_not_the_player(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/lesson/' );
		$html = $this->render( array( 'poster' => 'https://x.test/p.jpg', 'title' => 'Backups "live"' ) );
		$this->assertSame( '<p><a href="https://site.test/lesson/"><img src="https://x.test/p.jpg" alt="Backups &quot;live&quot;"></a></p>', $html );
	}

	public function test_feed_without_a_poster_gets_a_text_link(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/lesson/' );
		$this->assertSame( '<p><a href="https://site.test/lesson/">Watch the video</a></p>', $this->render() );
	}

	public function test_feed_with_unusable_poster_gets_a_text_link(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/lesson/' );
		Functions\when( 'esc_url' )->alias( static fn( $u ) => preg_match( '#^https?://#i', (string) $u ) ? (string) $u : '' );
		$this->assertSame( '<p><a href="https://site.test/lesson/">Watch the video</a></p>', $this->render( array( 'poster' => 'javascript:alert(1)' ) ) );
	}

	public function test_feed_without_a_permalink_prints_the_poster_alone(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		foreach ( array( false, '' ) as $permalink ) {
			Functions\when( 'get_permalink' )->justReturn( $permalink );
			$this->assertSame( '<p><img src="https://x.test/p.jpg" alt="Watch the video"></p>', $this->render( array( 'poster' => 'https://x.test/p.jpg' ) ) );
			$this->assertSame( '', $this->render() );
		}
	}

	public function test_feed_with_invalid_media_prints_nothing(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( '', Render::player( array( 'src' => 'https://www.youtube.com/watch?v=x' ) ) );
	}

	public function test_invalid_source_tells_visitors_neutrally(): void {
		$styles = array();
		Functions\when( 'wp_enqueue_style' )->alias( static function ( $handle ) use ( &$styles ) { $styles[] = $handle; } );
		$this->assertSame(
			'<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>',
			Render::player( array( 'src' => 'https://www.youtube.com/watch?v=x' ) )
		);
		$this->assertSame( array( 'cueflag' ), $styles );
	}

	/** The opening <media-container …> tag. */
	private function container_tag( string $html ): string {
		return preg_match( '#<media-container\b[^>]*>#', $html, $m ) ? $m[0] : '';
	}

	public function test_hidden_title_still_names_the_player(): void {
		$this->assertStringEndsWith( 'data-preset="video" aria-label="Backups &amp; &quot;More&quot;">', $this->container_tag( $this->render( array( 'title' => 'Backups & "More"' ) ) ) );
		$this->assertStringEndsWith( 'data-preset="video" aria-label="Video">', $this->container_tag( $this->render() ) );
	}

	public function test_visible_title_names_the_player(): void {
		foreach ( array( 'mux' => 'T', 'custom' => 'T', 'custom ' => '' ) as $mode => $title ) { // custom without a title falls back to mux
			$html = $this->render( array( 'title' => $title, 'title_display' => trim( $mode ) ) );
			$uid  = $this->uid( $html );
			$this->assertStringContainsString( '<media-title class="media-title" id="' . $uid . '_title"></media-title>', $html, $mode );
			$this->assertStringEndsWith( 'data-preset="video" aria-labelledby="' . $uid . '_title">', $this->container_tag( $html ), $mode );
			$this->assertStringNotContainsString( 'aria-label=', $this->container_tag( $html ), $mode );
		}
	}

	public function test_placeholder_poster_until_the_elements_upgrade(): void {
		$tag = $this->player_tag( $this->render( array( 'poster' => 'https://x.test/p.jpg' ) ) );
		$this->assertStringContainsString( ' style="--cueflag-poster:url(&quot;https://x.test/p.jpg&quot;)"', $tag );
		$tag = $this->player_tag( $this->render() );
		// The URL <mux-video> fetches for its own poster, so only one image downloads.
		$this->assertStringContainsString( ' style="--cueflag-poster:url(&quot;https://image.mux.com/SiHX00Vwg02X/thumbnail.webp&quot;)"', $tag );
	}

	public function test_placeholder_falls_back_to_mux_when_the_poster_is_unsafe(): void {
		Functions\when( 'esc_url' )->alias( static fn( $u ) => preg_match( '#^https?://#i', (string) $u ) ? (string) $u : '' );
		$tag = $this->player_tag( $this->render( array( 'poster' => 'javascript:alert(1)' ) ) );
		$this->assertStringContainsString( 'url(&quot;https://image.mux.com/SiHX00Vwg02X/thumbnail.webp&quot;)', $tag );
		$this->assertStringNotContainsString( 'javascript', $tag );
	}

	public function test_noscript_message(): void {
		$this->assertStringContainsString(
			'</video-player><noscript><p class="cueflag-noscript">Enable JavaScript to play this video.</p></noscript></div>',
			$this->render()
		);
	}

	public function test_invalid_source_explains_itself_to_editors(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertStringContainsString( 'class="cueflag-error"', Render::player( array( 'src' => 'https://www.youtube.com/watch?v=x' ) ) );
	}

	/**
	 * Shortcode syntax in a title would be run by a later do_shortcode() (the_content priority 11
	 * comes after blocks render, so a block player's output passes through it): a chapter titled
	 * "[cueflag …]" made a second player, inside the first one's JSON config.
	 */
	public function test_shortcode_syntax_in_user_text_stays_inert(): void {
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/lesson/' );
		$html = $this->render( array(
			'title'         => 'Replay [gallery]',
			'title_display' => 'custom',
			'poster'        => 'https://x.test/p.jpg?a[]=1',
			'chapters'      => array(
				array( 'time' => '0:00', 'title' => '[cueflag playback_id=SiHX00Vwg02X]' ),
				array( 'time' => '0:05', 'title' => '[gallery]' ),
			),
		) );
		$this->assertSame( 1, substr_count( $html, '<video-player' ) );

		// The JSON config gives back the literal text, and its strings carry no raw bracket.
		$this->assertSame( 1, preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m ) );
		$config = json_decode( $m[1], true );
		$this->assertSame( array( '[cueflag playback_id=SiHX00Vwg02X]', '[gallery]' ), array_column( $config['chapters'], 'text' ) );
		$this->assertSame( 'Replay [gallery]', $config['label'] );
		$strings = preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/', '""', $m[1] ); // the JSON with every string emptied
		$this->assertSame( substr_count( $m[1], '[' ), substr_count( $strings, '[' ) ); // brackets: the arrays' own only
		$this->assertSame( substr_count( $m[1], ']' ), substr_count( $strings, ']' ) );

		// Nowhere else in the markup: titles, labels, the poster URL and Mux Data's title.
		$outside = str_replace( $m[0], '', $html );
		$this->assertStringNotContainsString( '[', $outside );
		$this->assertStringNotContainsString( ']', $outside );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">&#091;gallery&#093;</span>', $html );
		$this->assertStringContainsString( 'content-title="Replay &#091;gallery&#093;"', $html );
		$this->assertStringContainsString( 'metadata-video-title="Replay &#091;gallery&#093;"', $html );

		// The feed's poster link too.
		Functions\when( 'is_feed' )->justReturn( true );
		$feed = $this->render( array( 'poster' => 'https://x.test/p.jpg', 'title' => '[gallery]' ) );
		$this->assertStringNotContainsString( '[', $feed );
		$this->assertStringContainsString( 'alt="&#091;gallery&#093;"', $feed );
	}

	public function test_brackets_stay_escaped_through_do_shortcodes_unescape(): void {
		// do_shortcode() ends with unescape_invalid_shortcodes(), which turns &#91; and &#93; back
		// into brackets in its output, so a second do_shortcode() pass would run them. It only
		// matches the unpadded form; browsers decode &#091; and &#093; the same.
		$unescape = static fn( string $html ): string => strtr( $html, array( '&#91;' => '[', '&#93;' => ']' ) ); // WP 7.1's, verbatim
		$html     = $this->render( array( 'chapters' => array( array( 'time' => '0:00', 'title' => '[cueflag playback_id=SiHX00Vwg02X]' ) ) ) );
		$this->assertSame( $html, $unescape( $html ) );
		$this->assertStringContainsString( '&#091;cueflag playback_id=SiHX00Vwg02X&#093;', $html );
		$this->assertSame( '[x]', html_entity_decode( '&#091;x&#093;', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public function test_a_missing_build_shows_the_unavailable_box_not_raw_markup(): void {
		\Cueflag\Assets::reset( sys_get_temp_dir() . '/cueflag-no-such-build/' );
		$html = $this->render();
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $html );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame(
			'<p class="cueflag-error">Cueflag: the player’s built files are missing (assets/build). Reinstall the plugin from its release zip.</p>',
			$this->render()
		);
	}

	public function test_the_player_carries_a_message_for_when_it_never_loads(): void {
		// Shown by CSS over the poster if <video-player> is still undefined after a while
		// (an old Safari, or the module failed to load).
		$tag = $this->player_tag( $this->render() );
		$this->assertStringContainsString( ' data-cueflag-fallback="This video is still loading, or this browser can’t play it. Try reloading the page, or use an up-to-date browser."', $tag );
	}

	public function test_the_fallback_message_is_escaped_and_inert(): void {
		// A translation with quotes, shortcode syntax and markup in it.
		Functions\when( '__' )->alias( static fn( $text ) => 'This video is still loading, or this browser can’t play it. Try reloading the page, or use an up-to-date browser.' === $text ? 'Can’t play "here" [gallery] <b>' : $text );
		$tag = $this->player_tag( $this->render() );
		$this->assertStringContainsString( ' data-cueflag-fallback="Can’t play &quot;here&quot; &#091;gallery&#093; &lt;b&gt;"', $tag );
	}

	// ---- Render::transcript() -------------------------------------------------------------------

	/** @var array<string, mixed> transients */
	private array $store = array();

	/** Post 10, published, by user 3 (an Editor), seen by a visitor; sources fetch through Fetch::$fake. */
	private function transcript_env( int $user = 0 ): void {
		$this->store = array();
		Functions\when( 'get_current_user_id' )->justReturn( $user );
		Functions\when( 'is_user_logged_in' )->justReturn( $user > 0 );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 10 );
		Functions\when( 'get_post' )->alias( static fn( $id = null ) => 10 === $id ? (object) array( 'ID' => 10, 'post_status' => 'publish' ) : null );
		Functions\when( 'get_post_field' )->alias( static fn( $field, $id ) => 10 === $id && 'post_author' === $field ? 3 : '' );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_post_publicly_viewable' )->justReturn( true );
		Functions\when( 'get_post_modified_time' )->justReturn( 1796000000 );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p );
		Functions\when( 'wp_make_link_relative' )->alias( static fn( $u ) => preg_replace( '#^https?://[^/]+#', '', $u ) );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->store[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->store[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/uploads' ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $k ) ) );
		\Cueflag\Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
	}

	private function training(): void {
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => true, 'status' => 200, 'body' => (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcript/training.json' ), 'error' => '' );
	}

	/** The transcript's JSON config. */
	private function transcript_config( string $html ): array {
		$this->assertSame( 1, preg_match( '#<script type="application/json" class="cueflag-transcript-config">(.*?)</script>#', $html, $m ) );
		return json_decode( $m[1], true );
	}

	public function test_open_transcript_prints_a_reference_and_no_words(): void {
		$this->transcript_env();
		$html = Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'for' => 'intro' ) );
		$this->assertStringStartsWith( '<cueflag-transcript class="cueflag-transcript" id="intro-transcript" load="open" for="intro" data-cueflag-source="pending">', $html );
		$this->assertMatchesRegularExpression( '/"ref":"[A-Za-z0-9_-]{40,}"/', $html );
		$this->assertStringNotContainsString( 'cueflag-transcript-para', $html );
		$this->assertStringNotContainsString( '"nonce"', $html ); // visitor
		$this->assertStringContainsString( ' hidden></div>', $html );
		$config = $this->transcript_config( $html );
		$this->assertSame( '/wp-json/cueflag/v1/transcript/', $config['endpoint'] );
		$this->assertSame( 'h3', $config['heading'] );
		$this->assertSame( array( 'loaded', 'failed', 'retry', 'login', 'reload', 'denied', 'busy', 'none', 'resize' ), array_keys( $config['i18n'] ) );
		$claims = \Cueflag\Ref::open( $config['ref'] );
		$this->assertSame( array( 10, '', 'u:https://media.example.com/t.json', '', 0, 0 ), array( $claims['p'], $claims['m'], $claims['t'], $claims['c'], $claims['u'], $claims['g'] ) );
	}

	public function test_a_visitor_never_gets_a_nonce(): void {
		$this->transcript_env();
		Functions\expect( 'wp_create_nonce' )->never();
		$this->assertArrayNotHasKey( 'nonce', $this->transcript_config( Render::transcript( array( 'src' => '12', 'load' => 'visible' ) ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_member_render_carries_a_nonce_and_skips_page_caches(): void {
		$this->transcript_env( 5 );
		$config = $this->transcript_config( Render::transcript( array( 'src' => '12' ) ) );
		$this->assertSame( 'n0nce', $config['nonce'] );
		$this->assertSame( 5, \Cueflag\Ref::open( $config['ref'] )['u'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_visible_transcript_starts_expanded_and_captions_carry_the_media_key(): void {
		$this->transcript_env();
		$html = Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'load' => 'VISIBLE' ) );
		$this->assertStringContainsString( 'load="visible"', $html );
		$this->assertStringContainsString( 'aria-expanded="true"', $html );
		$this->assertStringContainsString( '<div class="cueflag-transcript-body" id="cueflag-transcript-body"></div>', $html );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 'mux:SiHX00Vwg02X', 'captions' ), array( $claims['m'], $claims['t'] ) );
	}

	public function test_eager_transcript_is_in_the_page_and_findable(): void {
		$this->transcript_env();
		$this->training();
		$html = Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager', 'heading' => 'h4' ) );
		$this->assertStringContainsString( 'load="eager"', $html );
		$this->assertStringContainsString( 'data-cueflag-source="json"', $html );
		$this->assertStringContainsString( 'hidden="until-found"><h4 class="cueflag-transcript-chapter">Introduction</h4>', $html );
		$this->assertSame( 3, substr_count( $html, '<p class="cueflag-transcript-para"' ) );
		$this->assertStringContainsString( '&#091;gallery&#093; is not a shortcode here.', $html );
		$config = $this->transcript_config( $html );
		$this->assertArrayNotHasKey( 'ref', $config ); // nothing to fetch
		$this->assertArrayNotHasKey( 'nonce', $config );
		$this->assertSame( 'h4', $config['heading'] );
		$this->assertStringNotContainsString( "\n", $html );
	}

	public function test_eager_starts_collapsed_unless_collapsed_says_no(): void {
		$this->transcript_env();
		$this->training();
		// What the shortcode passes when collapsed isn't given, and other values that aren't "no".
		foreach ( array( '', ' ', 'yes', 'bogus', null, true ) as $collapsed ) {
			$html = Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager', 'collapsed' => $collapsed ) );
			$this->assertStringContainsString( 'aria-expanded="false"', $html, var_export( $collapsed, true ) );
			$this->assertStringContainsString( ' hidden="until-found"><h3', $html, var_export( $collapsed, true ) );
		}
	}

	public function test_eager_collapsed_no_starts_open(): void {
		$this->transcript_env();
		$this->training();
		$html = Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager', 'collapsed' => 'no' ) );
		$this->assertStringContainsString( 'aria-expanded="true"', $html );
		$this->assertStringContainsString( 'id="cueflag-transcript-body"><h3', $html );
	}

	public function test_eager_failure_prints_nothing_for_visitors(): void {
		$this->transcript_env();
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_eager_gated_transcript_mints_nothing_and_still_skips_page_caches(): void {
		$this->transcript_env();
		$this->training();
		\Cueflag\Context::enter( false, 'wlm_private' );
		\Cueflag\Context::enter( false, 'cueflag_transcript' );
		$html = Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) );
		$this->assertStringNotContainsString( '"ref"', $html );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_gated_render_still_skips_page_caches(): void {
		$this->transcript_env();
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		\Cueflag\Context::enter( false, 'wlm_private' );
		$this->assertSame( '', Render::transcript( array( 'src' => '12' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_an_eager_transcript_needs_the_transcript_purpose_too(): void {
		// An integration that lets the player render but keeps the words to members.
		$this->transcript_env();
		$this->training();
		$asked = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static function ( $allowed, $resource, $uid, $purpose ) use ( &$asked ) {
				$asked[] = $purpose;
				return 'render' === $purpose;
			}
		);
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
		$this->assertSame( array( 'render', 'transcript' ), $asked );
	}

	public function test_an_open_transcript_asks_only_for_render(): void {
		$this->transcript_env();
		$asked = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static function ( $allowed, $resource, $uid, $purpose ) use ( &$asked ) {
				$asked[] = $purpose;
				return true;
			}
		);
		$this->assertStringContainsString( '"ref":', Render::transcript( array( 'src' => '12' ) ) );
		$this->assertSame( array( 'render' ), $asked ); // the route asks for "transcript" on each request
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_eager_failure_is_never_page_cached(): void {
		$this->transcript_env();
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 503, 'body' => '', 'error' => 'http_503' );
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_eager_busy_source_is_never_page_cached(): void {
		$this->transcript_env();
		$this->store[ \Cueflag\Sources::cache_key( 'u:https://media.example.com/t.json' ) . '_lock' ] = 1; // another request is fetching it
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_eager_success_leaves_page_caches_alone(): void {
		$this->transcript_env();
		$this->training();
		$this->assertStringContainsString( 'cueflag-transcript-para', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_gated_render_with_a_bad_source_still_skips_page_caches(): void {
		$this->transcript_env();
		\Cueflag\Context::enter( false, 'wlm_private' );
		$this->assertSame( '', Render::transcript( array( 'src' => 'nonsense' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_gated_render_of_captions_without_a_video_still_skips_page_caches(): void {
		$this->transcript_env();
		\Cueflag\Context::enter( false, 'wlm_private' );
		$this->assertSame( '', Render::transcript( array( 'src' => 'captions' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_an_eager_failure_comment_is_for_this_posts_editors(): void {
		$this->transcript_env();
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => 'http_404' );
		$debug = static fn( string $html ): bool => str_starts_with( $html, '<!-- Cueflag: transcript' );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_posts' === $cap ); // can edit posts, not this one
		$this->assertSame( '', \Cueflag\Sources::debug( 'u:https://media.example.com/t.json', 'http_404', true, 10 ) );
		$this->assertTrue( $debug( \Cueflag\Sources::debug( 'u:https://media.example.com/t.json', 'http_404', true, 0 ) ) ); // no post: edit_posts, as before
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$this->assertTrue( $debug( \Cueflag\Sources::debug( 'u:https://media.example.com/t.json', 'http_404', true, 10 ) ) );
	}

	public function test_a_duplicate_transcript_id_is_noted_for_editors(): void {
		$this->transcript_env();
		$this->render( array( 'id' => 'intro' ) );
		$first = Render::transcript( array( 'src' => '12', 'id' => 'notes' ) );
		$this->assertStringNotContainsString( 'cueflag-error', $first );
		$this->assertStringStartsWith( '<cueflag-transcript class="cueflag-transcript" id="intro"', Render::transcript( array( 'src' => '12', 'id' => 'Intro' ) ) ); // kept, like a player's
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$html = Render::transcript( array( 'src' => '12', 'id' => 'notes' ) );
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: the id “notes” is already used on this page', $html );
		$this->assertStringContainsString( '<cueflag-transcript class="cueflag-transcript" id="notes"', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_ungated_visitor_render_leaves_page_caches_alone(): void {
		$this->transcript_env();
		Render::transcript( array( 'src' => '12' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_denied_render_prints_nothing(): void {
		$this->transcript_env();
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json' ) ) );
	}

	public function test_invalid_source_notes_editors_only(): void {
		$this->transcript_env();
		foreach ( array( '', 'http://media.example.com/t.json', 'ftp://x', 'javascript:alert(1)', '0', '-3' ) as $bad ) {
			Functions\when( 'current_user_can' )->justReturn( false );
			$this->assertSame( '', Render::transcript( array( 'src' => $bad ) ), $bad );
			Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
			$this->assertSame( '<span class="cueflag-error">Cueflag: a transcript is an https URL to a .json or .vtt file, a media library ID, or “captions”.</span>', Render::transcript( array( 'src' => $bad ) ), $bad );
		}
	}

	public function test_captions_without_a_video_notes_editors_only(): void {
		$this->transcript_env();
		$this->assertSame( '', Render::transcript( array( 'src' => 'captions' ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( '<span class="cueflag-error">Cueflag: “captions” needs the player’s video: add playback_id.</span>', Render::transcript( array( 'src' => 'captions', 'playback_id' => 'not a video' ) ) );
	}

	public function test_a_reference_that_cannot_be_minted_offers_no_transcript(): void {
		$this->transcript_env();
		Functions\when( 'wp_salt' )->justReturn( '' ); // Ref can't seal without a key
		$log = tempnam( sys_get_temp_dir(), 'cm' );
		$was = ini_set( 'error_log', $log );
		try {
			$this->assertSame( '', Render::transcript( array( 'src' => '12' ) ) );
			Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
			$html = Render::transcript( array( 'src' => '12' ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: this transcript can’t be offered', $html );
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
	}

	public function test_an_author_cannot_show_an_attachment_they_could_not_read(): void {
		// Attachment 7: a transcript on another user's draft. Post 10's author (3) is a plain Author.
		$this->transcript_env();
		$asked = array();
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => 7 === $id ? 'attachment' : 'post' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => 7 === $id ? 'application/json' : false );
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 20 );
		Functions\when( 'get_attached_file' )->justReturn( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		Functions\when( 'user_can' )->alias(
			static function ( $uid, $cap, $id ) use ( &$asked ) {
				$asked[] = array( $uid, $cap, $id );
				return false;
			}
		);
		$this->assertSame( '', Render::transcript( array( 'src' => '7', 'load' => 'eager' ) ) );
		$this->assertSame( array( array( 3, 'read_post', 7 ) ), $asked );
	}

	public function test_shortcode_atts_cannot_claim_another_post_or_gate(): void {
		$this->transcript_env();
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		$html   = \Cueflag\Shortcodes::transcript( array( 'src' => '12', 'post_id' => '99', 'gated' => '1' ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 10, 0 ), array( $claims['p'], $claims['g'] ) );
	}

	public function test_php_callers_can_name_the_post_and_the_gate(): void {
		$this->transcript_env();
		Functions\when( 'get_post' )->alias( static fn( $id = null ) => in_array( $id, array( 10, 11 ), true ) ? (object) array( 'ID' => $id, 'post_status' => 'publish' ) : null );
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => '12', 'post_id' => 11, 'gated' => true ) ) )['ref'] );
		$this->assertSame( array( 11, 1 ), array( $claims['p'], $claims['g'] ) );
	}

	public function test_transcript_ids_are_unique_and_never_a_player_id(): void {
		$this->transcript_env();
		$player = $this->render( array( 'transcript_below' => 'off' ) ); // its own transcript: test_ids_stay_unique_with_transcripts()
		$this->assertSame( 'cueflag-sihx00vw', $this->wrapper_id( $player ) );
		$ids = array();
		foreach ( array(
			array( 'for' => 'cueflag-sihx00vw' ),
			array( 'for' => 'cueflag-sihx00vw' ),
			array(),
			array(),
			array( 'id' => 'Notes!' ),
		) as $args ) {
			preg_match( '#^<cueflag-transcript class="cueflag-transcript" id="([^"]+)"#', Render::transcript( $args + array( 'src' => '12' ) ), $m );
			$ids[] = $m[1];
		}
		$this->assertSame( array( 'cueflag-sihx00vw-transcript', 'cueflag-sihx00vw-transcript-2', 'cueflag-transcript', 'cueflag-transcript-2', 'notes' ), $ids );
		// A player rendered later never takes one either.
		$this->assertSame( 'cueflag-transcript-3', preg_match( '#id="(cueflag-transcript-3)"#', Render::transcript( array( 'src' => '12' ) ), $m ) ? $m[1] : '' );
	}

	public function test_attributes_cannot_be_broken_out_of(): void {
		$this->transcript_env();
		$html = Render::transcript( array(
			'src'     => '12',
			'id'      => 'x" onmouseover="alert(1)',
			'for'     => '"><script>alert(1)</script>',
			'heading' => 'h2 onclick=alert(1)',
			'load'    => 'eager" onload="x',
		) );
		$this->assertStringStartsWith( '<cueflag-transcript class="cueflag-transcript" id="x-onmouseover-alert-1" load="open" for="script-alert-1-script" data-cueflag-source="pending">', $html );
		$this->assertSame( 'h3', $this->transcript_config( $html )['heading'] );
		$this->assertStringNotContainsString( '<script>alert', $html );
	}

	public function test_transcript_carries_the_accent(): void {
		$this->transcript_env();
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '#e8611a' ) );
		$this->assertStringContainsString( ' style="--cueflag-accent:#e8611a;--cueflag-accent-text:#000">', Render::transcript( array( 'src' => '12' ) ) );
	}

	public function test_no_transcript_in_wp_head_or_feeds(): void {
		$this->transcript_env();
		$html = null;
		Actions\expectDone( 'wp_head' )->once()->whenHappen( static function () use ( &$html ) {
			$html = Render::transcript( array( 'src' => '12' ) );
		} );
		do_action( 'wp_head' );
		$this->assertSame( '', $html );
		Functions\when( 'is_feed' )->justReturn( true );
		$this->assertSame( '', Render::transcript( array( 'src' => '12' ) ) );
		Functions\when( 'is_feed' )->justReturn( false );
		$this->assertStringContainsString( 'id="cueflag-transcript"', Render::transcript( array( 'src' => '12' ) ) ); // no id used up
	}

	// ---- Render::player(): references, search, the transcript below, chapters (Task 11) -----------

	/** The search slot's JSON config. */
	private function search_config( string $html ): array {
		$this->assertSame( 1, preg_match( '#<script type="application/json" class="cueflag-search-config">(.*?)</script>#', $html, $m ) );
		return json_decode( $m[1], true );
	}

	public function test_search_slot_carries_a_reference_for_this_player(): void {
		$html = $this->render();
		$uid  = $this->uid( $html );
		$this->assertStringContainsString( '<media-controls><cueflag-search class="cueflag-search"><button type="button" class="media-button cueflag-search-toggle" id="' . $uid . '_search-toggle" aria-label="Search this video" aria-expanded="false" aria-controls="' . $uid . '_search">', $html );
		$this->assertStringContainsString( '<media-tooltip trigger="' . $uid . '_search-toggle" side="bottom" class="media-popup media-popup-safe-area media-popup-transition media-popup-surface media-tooltip">Search</media-tooltip>', $html );
		$this->assertStringContainsString( '<div class="cueflag-search-panel" id="' . $uid . '_search" role="group" aria-label="Search this video" hidden>', $html );
		$this->assertStringContainsString( '<label class="cueflag-visually-hidden" for="' . $uid . '_search-input">Search this video</label><input type="search" id="' . $uid . '_search-input" class="cueflag-search-input" placeholder="Search" autocomplete="off" spellcheck="false" enterkeyhint="search">', $html );
		foreach ( array( 'cueflag-search-prev" aria-label="Previous match" disabled', 'cueflag-search-next" aria-label="Next match" disabled', 'cueflag-search-close" aria-label="Close search"' ) as $button ) {
			$this->assertStringContainsString( '<button type="button" class="media-button ' . $button . '>', $html );
		}
		// The status region sits outside the panel, which is hidden while closed: a live region must never be display: none.
		$this->assertStringContainsString( '<button type="button" class="media-button cueflag-search-close" aria-label="Close search">', $html );
		$this->assertMatchesRegularExpression( '#cueflag-search-close"[^>]*>(?:(?!</button>).)*</button></div><span class="cueflag-search-status cueflag-visually-hidden" role="status"></span><script#', $html );
		$config = $this->search_config( $html );
		$this->assertSame( array( 'endpoint', 'ref', 'min', 'limit', 'i18n' ), array_keys( $config ) ); // a visitor: no nonce
		$this->assertSame( array( '/wp-json/cueflag/v1/cues/', 2, 500 ), array( $config['endpoint'], $config['min'], $config['limit'] ) );
		$this->assertSame( array( 'loading', 'none', 'one', 'many', 'more', 'position', 'unavailable', 'login', 'denied', 'reload' ), array_keys( $config['i18n'] ) );
		$this->assertSame( 'You don’t have access to search this video.', $config['i18n']['denied'] );
		$this->assertSame( array( '%d match', '%d matches', 'Match %1$d of %2$d' ), array( $config['i18n']['one'], $config['i18n']['many'], $config['i18n']['position'] ) );
		$claims = \Cueflag\Ref::open( $config['ref'] );
		$this->assertSame( array( 'mux:SiHX00Vwg02X', 10, 0, 0, '', '' ), array( $claims['m'], $claims['p'], $claims['u'], $claims['g'], $claims['t'], $claims['c'] ) );
	}

	public function test_a_member_search_carries_a_nonce(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'user_can' )->justReturn( true );
		$config = $this->search_config( $this->render( array( 'transcript_below' => 'off', 'mux_data' => 'off' ) ) );
		$this->assertSame( 'n0nce', $config['nonce'] );
		$this->assertSame( 5, \Cueflag\Ref::open( $config['ref'] )['u'] );
	}

	public function test_search_carries_the_sources(): void {
		$this->transcript_env();
		$config = $this->search_config( $this->render( array( 'transcript' => 'https://media.example.com/t.json', 'captions' => '12' ) ) );
		$claims = \Cueflag\Ref::open( $config['ref'] );
		$this->assertSame( array( 'u:https://media.example.com/t.json', 'a:12' ), array( $claims['t'], $claims['c'] ) );
		$claims = \Cueflag\Ref::open( $this->search_config( $this->render( array( 'captions' => 'captions' ) ) )['ref'] );
		$this->assertSame( '', $claims['c'] ); // "captions" means nothing as a captions file
	}

	public function test_search_off_leaves_the_slot_empty(): void {
		$html = $this->render( array( 'search' => 'off' ) );
		$this->assertStringNotContainsString( '<cueflag-search', $html );
		$this->assertStringContainsString( '<media-controls><media-buffering-indicator', $html );
		Functions\when( 'get_option' )->justReturn( array( 'search' => false ) );
		$this->assertStringNotContainsString( '<cueflag-search', $this->render() );
		$this->assertStringContainsString( '<cueflag-search', $this->render( array( 'search' => 'on' ) ) );
	}

	public function test_search_and_transcript_endpoints_are_root_relative(): void {
		$this->assertStringStartsWith( '/', $this->search_config( $this->render() )['endpoint'] );
		$this->transcript_env();
		$this->assertStringStartsWith( '/', $this->transcript_config( Render::transcript( array( 'src' => '12' ) ) )['endpoint'] );
	}

	public function test_search_config_is_safe_inside_a_script_tag(): void {
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/</script><script>alert(1)</script>[gallery]/' . $p );
		Functions\when( 'wp_make_link_relative' )->alias( static fn( $u ) => preg_replace( '#^https?://[^/]+#', '', $u ) );
		$html = $this->render();
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( '\\u003C\\/script\\u003E\\u003Cscript\\u003Ealert(1)\\u003C\\/script\\u003E\\u005bgallery\\u005d', $html );
		$this->assertSame( '/</script><script>alert(1)</script>[gallery]/cueflag/v1/cues/', $this->search_config( $html )['endpoint'] );
	}

	/** The transcript under a player: its opening tag, and its JSON config. */
	private function below( string $html ): string {
		return preg_match( '#</noscript></div>(<cueflag-transcript\b[^>]*>)#', $html, $m ) ? $m[1] : '';
	}

	public function test_transcript_below_pairs_with_the_wrapper(): void {
		$this->transcript_env();
		$html = $this->render( array( 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertSame( '<cueflag-transcript class="cueflag-transcript" id="cueflag-sihx00vw-transcript" load="open" for="cueflag-sihx00vw" data-cueflag-source="pending">', $this->below( $html ) );
		$this->assertStringEndsWith( '</script></cueflag-transcript>', $html );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 10, 'mux:SiHX00Vwg02X', 'u:https://media.example.com/t.json', 0 ), array( $claims['p'], $claims['m'], $claims['t'], $claims['g'] ) );
	}

	public function test_a_scoped_render_binds_the_player_s_and_the_transcript_s_references(): void {
		$this->transcript_env( 5 );
		Functions\when( 'user_can' )->justReturn( true );
		Filters\expectApplied( 'cueflag_render_scope' )->andReturn( 'fc_lesson:9' );
		$seen = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static function ( $allowed, $r ) use ( &$seen ) {
			$seen[] = array( $allowed, $r->scope );
			return 'fc_lesson:9' === $r->scope ? true : $allowed; // the integration that owns the scope
		} );
		$html = $this->render( array( 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertSame( 'fc_lesson:9', \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['k'] );
		$this->assertSame( 'fc_lesson:9', \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] )['k'] );
		$this->assertSame( array( array( false, 'fc_lesson:9' ) ), array_values( array_unique( $seen, SORT_REGULAR ) ) ); // every Resource carried it
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => '12' ) ) )['ref'] );
		$this->assertSame( 'fc_lesson:9', $claims['k'] ); // [cueflag_transcript] too
	}

	public function test_a_scoped_render_with_no_integration_is_denied_and_mints_nothing(): void {
		$this->transcript_env();
		Filters\expectApplied( 'cueflag_render_scope' )->andReturn( 'fc_lesson:9' );
		$html = $this->render( array( 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html );
		$this->assertSame( '', Render::transcript( array( 'src' => '12' ) ) );
	}

	public function test_a_php_caller_s_scope_is_sealed(): void {
		Functions\when( '_doing_it_wrong' )->justReturn( null );
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( true );
		$this->assertSame( 'acme_session:3', \Cueflag\Ref::open( $this->search_config( $this->render( array( 'scope' => 'acme_session:3' ) ) )['ref'] )['k'] );
		$this->assertSame( '', \Cueflag\Ref::open( $this->search_config( $this->render( array( 'scope' => 'not a scope' ) ) )['ref'] )['k'] );
	}

	public function test_transcript_below_follows_the_load_and_collapsed_arguments(): void {
		$this->assertStringContainsString( ' load="visible"', $this->below( $this->render( array( 'transcript_load' => 'visible' ) ) ) );
		Functions\when( 'get_option' )->justReturn( array( 'transcript_load' => 'visible' ) );
		$this->assertStringContainsString( ' load="visible"', $this->below( $this->render() ) );
		$this->assertStringContainsString( ' load="open"', $this->below( $this->render( array( 'transcript_load' => 'OPEN' ) ) ) );
		$this->transcript_env();
		$this->training();
		$html = $this->render( array( 'transcript' => 'https://media.example.com/t.json', 'transcript_load' => 'eager', 'transcript_collapsed' => 'no' ) );
		$this->assertStringContainsString( ' load="eager"', $this->below( $html ) );
		$this->assertStringContainsString( 'aria-expanded="true" aria-controls="' . $this->wrapper_id( $html ) . '-transcript-body"', $html );
		$this->assertSame( 3, substr_count( $html, '<p class="cueflag-transcript-para"' ) );
	}

	public function test_a_mux_player_without_a_transcript_file_offers_its_captions(): void {
		$html = $this->render();
		$this->assertStringContainsString( ' data-cueflag-source="pending">', $this->below( $html ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 'captions', 'mux:SiHX00Vwg02X' ), array( $claims['t'], $claims['m'] ) );
	}

	public function test_a_player_whose_media_has_no_caption_provider_offers_no_transcript(): void {
		Filters\expectApplied( 'cueflag_caption_providers' )->andReturn( array() );
		$html = $this->render();
		$this->assertSame( '', $this->below( $html ) );
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
	}

	public function test_no_transcript_when_the_cache_knows_the_video_has_no_captions(): void {
		$this->transcript_env();
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' ) . '_s' ] = 'none';
		$this->assertStringNotContainsString( '<cueflag-transcript', $this->render() );
		// A transcript file is still offered, and so is a video the cache knows has captions.
		$this->assertNotSame( '', $this->below( $this->render( array( 'transcript' => '12' ) ) ) );
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' ) . '_s' ] = 'ok';
		$this->assertNotSame( '', $this->below( $this->render() ) );
	}

	public function test_a_captions_file_on_the_player_offers_the_transcript_whatever_the_cache_says(): void {
		$this->transcript_env();
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' ) . '_s' ] = 'none'; // the Mux lookup found none
		$html = $this->render( array( 'captions' => 'https://media.example.com/c.vtt' ) );
		$this->assertStringContainsString( ' load="open"', $this->below( $html ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( 'captions', $claims['t'] );
		// Eager never fetches to render: the captions file isn't read here either.
		$eager = $this->render( array( 'captions' => 'https://media.example.com/c.vtt', 'transcript_load' => 'eager' ) );
		$this->assertStringContainsString( ' load="open"', $this->below( $eager ) );
	}

	public function test_an_eager_transcript_with_a_captions_file_stays_eager_once_the_videos_captions_are_cached(): void {
		$this->transcript_env();
		$this->cached_cues();
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 404, 'body' => '', 'error' => '' ); // the file can't be read: the video's own captions
		$html = $this->render( array( 'captions' => 'https://media.example.com/c.vtt', 'transcript_load' => 'eager' ) );
		$this->assertStringContainsString( ' load="eager"', $this->below( $html ) );
		$this->assertStringContainsString( 'data-cueflag-source="captions"', $html );
		$this->assertStringContainsString( 'Hello and welcome.', $html );
		// A cache that hasn't looked yet still never fetches to render.
		$this->transcript_env();
		$this->assertStringContainsString( ' load="open"', $this->below( $this->render( array( 'captions' => 'https://media.example.com/c.vtt', 'transcript_load' => 'eager' ) ) ) );
	}

	public function test_the_wrapper_carries_the_media_key(): void {
		$this->assertStringContainsString( ' data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="explicit"', $this->render() );
	}

	public function test_transcript_below_off_prints_no_transcript(): void {
		$this->assertStringNotContainsString( '<cueflag-transcript', $this->render( array( 'transcript' => '12', 'transcript_below' => 'off' ) ) );
		Functions\when( 'get_option' )->justReturn( array( 'transcript_below' => false ) );
		$this->assertStringNotContainsString( '<cueflag-transcript', $this->render( array( 'transcript' => '12' ) ) );
		$this->assertNotSame( '', $this->below( $this->render( array( 'transcript' => '12', 'transcript_below' => 'on' ) ) ) );
	}

	public function test_render_never_fetches_to_decide_the_default_transcript(): void {
		$this->transcript_env(); // Fetch::$fake fails the test if called
		Functions\expect( 'wp_safe_remote_get' )->never();
		$html = $this->render();
		$this->assertNotSame( '', $this->below( $html ) );
		$this->assertSame( array(), $this->store ); // no lock taken, nothing cached
	}

	public function test_chapters_come_from_the_transcript_when_none_are_given(): void {
		$this->transcript_env();
		$this->training();
		$html = $this->render( array( 'chapters' => array(), 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertSame( 2, substr_count( $html, '<media-menu-radio-item class="media-menu-radio-item cueflag-chapter"' ) );
		$this->assertStringStartsWith( '<div class="cueflag" id="cueflag-sihx00vw" data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="transcript" data-cueflag-sticky>', $html );
		$this->assertStringContainsString( '<span class="cueflag-chapter-title">Introduction</span>', $html );
		preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#', $html, $m );
		$this->assertSame( array( 0, 15 ), array_column( json_decode( $m[1], true )['chapters'], 'startTime' ) );
		// Cached: the next render reads it without the network.
		\Cueflag\Fetch::$fake = function () {
			$this->fail( 'The network was touched.' );
		};
		$this->assertStringContainsString( 'data-cueflag-chapters="transcript"', $this->render( array( 'chapters' => array(), 'transcript' => 'https://media.example.com/t.json' ) ) );
	}

	public function test_explicit_chapters_win_and_the_transcript_is_not_fetched(): void {
		$this->transcript_env();
		Functions\expect( 'wp_safe_remote_get' )->never();
		$html = $this->render( array( 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertStringStartsWith( '<div class="cueflag" id="cueflag-sihx00vw" data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="explicit" data-cueflag-sticky>', $html );
		$this->assertSame( 2, substr_count( $html, 'cueflag-chapter"' ) );
	}

	public function test_no_chapters_without_explicit_ones_or_a_transcript_file(): void {
		$this->transcript_env();
		Functions\expect( 'wp_safe_remote_get' )->never();
		$this->assertStringStartsWith( '<div class="cueflag" id="cueflag-sihx00vw" data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="none" data-cueflag-sticky>', $this->render( array( 'chapters' => array() ) ) );
		// "captions" has no chapters to read: nothing is fetched for it.
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $this->render( array( 'chapters' => array(), 'transcript' => 'captions' ) ) );
	}

	public function test_transcript_chapters_need_the_transcript_purpose(): void {
		// An integration that lets the player render but keeps the transcript (and its chapter titles) to members.
		$this->transcript_env();
		$this->training();
		$asked = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static function ( $allowed, $resource, $uid, $purpose ) use ( &$asked ) {
				$asked[] = $purpose;
				return 'render' === $purpose;
			}
		);
		$html = $this->render( array( 'chapters' => array(), 'transcript' => 'https://media.example.com/t.json', 'transcript_below' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertStringNotContainsString( 'Introduction', $html );
		$this->assertSame( array( 'render', 'transcript' ), $asked );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_transcript_that_fails_for_chapters_keeps_the_page_out_of_caches(): void {
		$this->transcript_env();
		\Cueflag\Fetch::$fake = static fn() => array( 'ok' => false, 'status' => 503, 'body' => '', 'error' => 'http_503' );
		$html = $this->render( array( 'chapters' => array(), 'transcript' => 'https://media.example.com/t.json', 'transcript_below' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertStringContainsString( '<video-player', $html ); // the player still plays
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) ); // a cached page would keep the gap for days
	}

	public function test_an_author_cannot_take_chapters_from_an_attachment_they_could_not_read(): void {
		// Attachment 7: a transcript on another user's draft. Post 10's author (3) is a plain Author.
		$this->transcript_env();
		$asked = array();
		Functions\when( 'get_post_type' )->alias( static fn( $id ) => 7 === $id ? 'attachment' : 'post' );
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => 7 === $id ? 'application/json' : false );
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 20 );
		Functions\when( 'get_attached_file' )->justReturn( dirname( __DIR__ ) . '/fixtures/transcript/training.json' );
		Functions\when( 'user_can' )->alias(
			static function ( $uid, $cap, $id ) use ( &$asked ) {
				$asked[] = array( $uid, $cap, $id );
				return false;
			}
		);
		$html = $this->render( array( 'chapters' => array(), 'transcript' => '7', 'transcript_below' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertStringNotContainsString( 'Introduction', $html );
		$this->assertSame( array( array( 3, 'read_post', 7 ) ), $asked );
	}

	public function test_denied_render_shows_the_unavailable_box_and_mints_nothing(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( false );
		Filters\expectApplied( 'cueflag_ref_ttl' )->never(); // Access::mint() asks it for every reference
		Functions\expect( 'wp_enqueue_script_module' )->never();
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $this->render( array( 'transcript' => '12' ) ) );
	}

	public function test_the_denied_message_is_filterable_and_escaped(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		Filters\expectApplied( 'cueflag_denied_message' )->once()->with( 'This video isn’t available to you.', Mockery::type( \Cueflag\Resource::class ), 0 )->andReturn( 'Members only: <a href="/join">join</a> [gallery]' );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">Members only: &lt;a href=&quot;/join&quot;&gt;join&lt;/a&gt; &#091;gallery&#093;</div>', $this->render() );
	}

	public function test_a_denied_video_prints_nothing_in_a_feed(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/post/' );
		$this->assertSame( '', $this->render( array( 'poster' => 'https://x.test/p.jpg' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_gated_render_keeps_the_page_out_of_caches(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'gated' => true ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_gated_render_of_media_that_does_not_resolve_keeps_the_page_out_of_caches(): void {
		$this->assertStringContainsString( 'This video is unavailable.', Render::player( array( 'playback_id' => 'not an id', 'gated' => true ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_gated_render_without_the_build_keeps_the_page_out_of_caches(): void {
		\Cueflag\Assets::reset( '/nowhere/' );
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'gated' => true ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_member_render_that_cannot_mint_keeps_the_page_out_of_caches(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_salt' )->justReturn( '' );
		$log = tempnam( sys_get_temp_dir(), 'cm' );
		ini_set( 'error_log', $log );
		$this->assertStringContainsString( '<video-player', $this->render( array( 'mux_data' => 'off' ) ) );
		unlink( $log );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_ungated_visitor_player_leaves_page_caches_alone(): void {
		$this->render( array( 'transcript' => '12' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rendering_inside_an_enclosing_shortcode_marks_the_reference_gated(): void {
		\Cueflag\Context::enter( false, 'wlm_private' );
		\Cueflag\Context::enter( false, 'cueflag' );
		$html = $this->render();
		$this->assertSame( 1, \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['g'] );
		$this->assertSame( 1, \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] )['g'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_php_caller_can_mark_the_player_gated(): void {
		$html = $this->render( array( 'gated' => true ) );
		$this->assertSame( 1, \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['g'] );
		$this->assertSame( 1, \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] )['g'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_block_on_a_gated_post_marks_its_player_gated(): void {
		// Outside the content filters a block renders now, gated by the post's raw content.
		Functions\when( 'get_post' )->alias( static fn( $id = null ) => (object) array( 'ID' => 10, 'post_status' => 'publish', 'post_content' => '[wlm_private]x[/wlm_private]' ) );
		Functions\when( 'shortcode_exists' )->justReturn( true );
		$html = \Cueflag\Block::render( array( 'playbackId' => 'SiHX00Vwg02X', 'muxData' => 'off' ), 'class="wp-block-cueflag-player"' );
		$this->assertStringStartsWith( '<div class="wp-block-cueflag-player"><div class="cueflag" id="cueflag-sihx00vw"', $html );
		$this->assertStringEndsWith( '</cueflag-transcript></div>', $html ); // the transcript sits inside the block's wrapper
		$this->assertSame( 1, \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['g'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_a_php_caller_can_name_the_post(): void {
		Functions\when( 'get_post' )->alias( static fn( $id = null ) => in_array( $id, array( 10, 11 ), true ) ? (object) array( 'ID' => $id, 'post_status' => 'publish' ) : null );
		$html = $this->render( array( 'post_id' => 11 ) );
		$this->assertSame( 11, \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['p'] );
		$this->assertSame( 11, \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] )['p'] );
		// A post this viewer can't see: the box, whichever post the page is.
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'post_id' => 12 ) ) );
	}

	public function test_shortcode_atts_cannot_claim_another_post_or_gate_for_a_player(): void {
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		$html   = \Cueflag\Shortcodes::player( array( 'playback_id' => 'SiHX00Vwg02X', 'post_id' => '99', 'gated' => '1' ), '' );
		$claims = \Cueflag\Ref::open( $this->search_config( $html )['ref'] );
		$this->assertSame( array( 10, 0 ), array( $claims['p'], $claims['g'] ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 10, 0 ), array( $claims['p'], $claims['g'] ) );
	}

	public function test_shortcode_sources_and_flags_reach_the_player(): void {
		$this->transcript_env();
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		$html   = \Cueflag\Shortcodes::player( array( 'playback_id' => 'SiHX00Vwg02X', 'transcript' => '12', 'captions' => '13', 'transcript_load' => 'visible' ), '[cueflag_chapter time="0:00" title="A"]' ); // explicit: no attachment read
		$claims = \Cueflag\Ref::open( $this->search_config( $html )['ref'] );
		$this->assertSame( array( 'a:12', 'a:13' ), array( $claims['t'], $claims['c'] ) );
		$this->assertStringContainsString( ' load="visible"', $this->below( $html ) );
		$html = \Cueflag\Shortcodes::player( array( 'playback_id' => 'SiHX00Vwg02X', 'captions' => 'off', 'search' => 'off', 'transcript_below' => 'off' ), '' );
		preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#', $html, $m );
		$this->assertFalse( json_decode( $m[1], true )['captionsDefault'] ); // Phase 0's captions="off"
		$this->assertStringNotContainsString( '<cueflag-search', $html );
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
	}

	public function test_a_reference_that_cannot_be_minted_offers_neither_search_nor_transcript(): void {
		Functions\when( 'wp_salt' )->justReturn( '' ); // Ref can't seal without a key
		$log = tempnam( sys_get_temp_dir(), 'cm' );
		$was = ini_set( 'error_log', $log );
		try {
			$visitor = $this->render( array( 'transcript' => '12' ) );
			Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
			$editor = $this->render( array( 'transcript' => '12' ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
		foreach ( array( $visitor, $editor ) as $html ) {
			$this->assertStringContainsString( '<video-player', $html ); // it still plays
			$this->assertStringNotContainsString( '<cueflag-search', $html );
			$this->assertStringNotContainsString( '<cueflag-transcript', $html );
		}
		$this->assertStringStartsWith( '<div class="cueflag"', $visitor );
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: this video’s transcript or captions source is too long to use', $editor );
	}

	public function test_an_invalid_transcript_source_is_noted_for_editors_and_falls_back_to_captions(): void {
		$this->transcript_env();
		$visitor = $this->render( array( 'transcript' => 'http://media.example.com/t.json' ) );
		$this->assertStringStartsWith( '<div class="cueflag"', $visitor );
		$this->assertSame( 'captions', \Cueflag\Ref::open( $this->transcript_config( $visitor )['ref'] )['t'] );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$editor = $this->render( array( 'transcript' => 'javascript:alert(1)' ) );
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: a transcript is an https URL to a .json or .vtt file, a media library ID, or “captions”.</span><div class="cueflag"', $editor );
	}

	public function test_ids_stay_unique_with_transcripts(): void {
		$html = $this->render() . $this->render() . Render::transcript( array( 'src' => '12' ) ) . Render::transcript( array( 'src' => '12', 'for' => 'cueflag-sihx00vw' ) );
		preg_match_all( '/(?<![\w-])id="([^"]+)"/', $html, $m );
		$this->assertSame( count( $m[1] ), count( array_unique( $m[1] ) ) );
		$this->assertSame( 2, substr_count( $html, '<cueflag-search ' ) );
		$this->assertSame( 4, substr_count( $html, '<cueflag-transcript ' ) );
		foreach ( array( 'cueflag-sihx00vw', 'cueflag-sihx00vw-2', 'cueflag-sihx00vw-transcript', 'cueflag-sihx00vw-2-transcript', 'cueflag-transcript', 'cueflag-sihx00vw-transcript-2' ) as $id ) {
			$this->assertContains( $id, $m[1] );
		}
	}

	public function test_the_player_markup_stays_on_one_line_with_search_and_a_transcript(): void {
		$this->assertStringNotContainsString( "\n", $this->render( array( 'transcript' => '12' ) ) );
	}

	// ---- Task 11 review: page caching, minting, the placeholder, eager captions -------------------

	/**
	 * Ways a remote transcript read can fail, and whether the failure may pass soon (transient:
	 * the page must not be cached) or is the same answer every time (deterministic: cacheable).
	 */
	public static function read_failures(): array {
		return array(
			'a 404'         => array( 'http_404', false ),
			'a 410'         => array( 'http_410', false ),
			'a redirect'    => array( 'http_301', false ),
			'not a file'    => array( 'unreadable', false ),
			'too large'     => array( 'too_large', false ),
			'a cached 404'  => array( 'miss:http_404', false ),
			'a 503'         => array( 'http_503', true ),
			'a 429'         => array( 'http_429', true ),
			'a 408'         => array( 'http_408', true ),
			'a timeout'     => array( 'http_request_failed', true ),
			'no DNS'        => array( 'dns_failed', true ),
			'busy'          => array( 'busy', true ),
			'an unknown code' => array( 'something_new', true ), // fail closed
		);
	}

	/** Sets up https://media.example.com/t.json to fail as $kind. */
	private function fail_read( string $kind ): void {
		$this->transcript_env();
		$key = \Cueflag\Sources::cache_key( 'u:https://media.example.com/t.json' );
		if ( 'busy' === $kind ) {
			$this->store[ $key . '_lock' ] = 1; // another request is fetching it
			return;
		}
		if ( str_starts_with( $kind, 'miss:' ) ) {
			$this->store[ $key . '_miss' ] = substr( $kind, 5 ); // an earlier render's answer, remembered
			return;
		}
		\Cueflag\Fetch::$fake = match ( $kind ) {
			'unreadable' => static fn() => array( 'ok' => true, 'status' => 200, 'body' => 'not a transcript', 'error' => '' ),
			default      => static fn() => array( 'ok' => false, 'status' => (int) ( preg_match( '/^http_(\d+)$/D', $kind, $m ) ? $m[1] : 0 ), 'body' => '', 'error' => $kind ),
		};
	}

	/** Captions failures as the captions cache remembers them, and whether they may pass soon. */
	public static function captions_failures(): array {
		return array(
			'the master playlist 404s' => array( 'master:http_404', false ),
			'the subtitles 503'        => array( 'playlist:http_503', true ),
			'a bad playback ID'        => array( 'bad_id', false ),
			'no cues'                  => array( 'no_cues', false ),
			'a foreign playlist host'  => array( 'playlist_host', false ),
			'a provider exception'     => array( 'exception', true ),
			'missing segments'         => array( 'segments', true ),
			'a bad result'             => array( 'bad_result', true ),
			'no signing key'           => array( 'no_signer', false ), // Phase 4, Task 7: lasts until the key is added
		);
	}

	#[DataProvider( 'captions_failures' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_a_transient_captions_failure_keeps_the_page_out_of_caches( string $error, bool $transient ): void {
		$this->transcript_env(); // the network fails the test
		$key                        = \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' );
		$this->store[ $key ]        = array( 'provider' => 'mux_hls', 'status' => 'error', 'error' => $error );
		$this->store[ $key . '_s' ] = 'error';
		$this->assertSame( '', Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'load' => 'eager' ) ) );
		$this->assertSame( $transient, defined( 'DONOTCACHEPAGE' ) );
	}

	#[DataProvider( 'read_failures' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_a_transient_chapters_failure_keeps_the_page_out_of_caches( string $kind, bool $transient ): void {
		$this->fail_read( $kind );
		$html = $this->render( array( 'chapters' => array(), 'transcript' => 'https://media.example.com/t.json', 'transcript_below' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertSame( $transient, defined( 'DONOTCACHEPAGE' ) );
	}

	#[DataProvider( 'read_failures' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_a_transient_eager_failure_keeps_the_page_out_of_caches( string $kind, bool $transient ): void {
		$this->fail_read( $kind );
		$this->assertSame( '', Render::transcript( array( 'src' => 'https://media.example.com/t.json', 'load' => 'eager' ) ) );
		$this->assertSame( $transient, defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_attachment_that_is_gone_leaves_the_page_cacheable(): void {
		$this->transcript_env();
		Functions\when( 'get_post_type' )->justReturn( false ); // deleted
		$html = $this->render( array( 'chapters' => array(), 'transcript' => '7', 'transcript_below' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertSame( '', Render::transcript( array( 'src' => '7', 'load' => 'eager' ) ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	/** Runs $fn with error_log() sent to a temporary file. */
	private function quietly( callable $fn ): mixed {
		$log = tempnam( sys_get_temp_dir(), 'cm' );
		$was = ini_set( 'error_log', $log );
		try {
			return $fn();
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
	}

	public function test_an_eager_transcript_below_survives_a_failing_mint(): void {
		$this->transcript_env();
		$this->training();
		Functions\when( 'wp_salt' )->justReturn( '' ); // Ref can't seal: no search, but eager needs no reference
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$html = $this->quietly( fn() => $this->render( array( 'transcript' => 'https://media.example.com/t.json', 'transcript_load' => 'eager' ) ) );
		$this->assertStringNotContainsString( '<cueflag-search', $html );
		$this->assertSame( 3, substr_count( $html, '<p class="cueflag-transcript-para"' ) );
		$this->assertSame( 1, substr_count( $html, 'cueflag-error' ) );
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: this video’s transcript or captions source is too long to use, or this server can’t seal references (see the PHP error log), so it has no search.</span>', $html );
	}

	public function test_with_search_off_a_player_mints_once(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->once()->andReturnFirstArg(); // the transcript's own reference
		$html = $this->render( array( 'search' => 'off' ) );
		$this->assertNotSame( '', $this->below( $html ) );
	}

	public function test_with_search_on_and_no_transcript_a_player_mints_once(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->once()->andReturnFirstArg();
		$this->assertStringContainsString( 'cueflag-search-config', $this->render( array( 'transcript_below' => 'off' ) ) );
	}

	public static function mint_failures(): array {
		return array(
			'search on, transcript open'  => array( array(), 'so it has no search or transcript.' ),
			'search off, transcript open' => array( array( 'search' => 'off' ), 'this transcript can’t be offered' ),
			'search on, no transcript'    => array( array( 'transcript_below' => 'off' ), 'so it has no search.' ),
		);
	}

	#[DataProvider( 'mint_failures' )]
	public function test_a_failing_mint_shows_one_note( array $args, string $says ): void {
		Functions\when( 'wp_salt' )->justReturn( '' );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$html = $this->quietly( fn() => $this->render( $args ) );
		$this->assertSame( 1, substr_count( $html, 'cueflag-error' ) );
		$this->assertStringContainsString( $says, $html );
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
		$this->assertStringContainsString( '<video-player', $html );
	}

	public function test_a_poster_holding_the_old_placeholder_gets_one_search_panel(): void {
		Functions\when( 'esc_url' )->alias( static fn( $u ) => preg_match( '#^https?://#i', (string) $u ) ? (string) $u : '' );
		$html = $this->render( array( 'poster' => 'https://x.test/p.jpg?<!--cueflag:search-->', 'title' => '<!--cueflag:search-->', 'title_display' => 'custom' ) );
		$this->assertSame( 1, substr_count( $html, '<cueflag-search ' ) );
		$this->assertSame( 1, substr_count( $html, 'class="cueflag-search-config"' ) );
		$this->assertStringContainsString( 'poster="https://x.test/p.jpg?<!--cueflag:search-->"', $html ); // left as the author wrote it
	}

	public function test_the_search_placeholder_differs_per_render(): void {
		// Nothing of it survives into the page, so nothing an author writes can name it.
		$html = $this->render() . $this->render();
		$this->assertStringNotContainsString( '<!--cueflag:search:', $html );
		$this->assertSame( 2, substr_count( $html, '<cueflag-search ' ) );
	}

	/** Caption cues for SiHX00Vwg02X, as Captions caches them. */
	private function cached_cues(): void {
		$key                       = \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' );
		$this->store[ $key ]       = array( 'provider' => 'mux_hls', 'status' => 'ok', 'language' => 'en', 'cues' => array( array( 0.2, 3.9, 'Hello and welcome.', '' ), array( 4.0, 7.5, 'Today: backups.', '' ) ) );
		$this->store[ $key . '_s' ] = 'ok';
	}

	public function test_eager_captions_fallback_waits_until_the_cache_has_cues(): void {
		$this->transcript_env(); // the network fails the test
		Functions\expect( 'wp_safe_remote_get' )->never();
		$html = $this->render( array( 'transcript_load' => 'eager' ) );
		$this->assertStringContainsString( ' load="open"', $this->below( $html ) ); // cold cache: loaded by the client, not fetched now
		$this->assertStringContainsString( 'aria-expanded="false"', $html ); // collapsed, as the eager one would be
		$this->assertSame( 'captions', \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] )['t'] );
		$html = $this->render( array( 'transcript_load' => 'eager', 'transcript_collapsed' => 'no' ) );
		$this->assertStringContainsString( ' load="visible"', $this->below( $html ) ); // asked to start open: it loads as it shows
		$this->assertStringContainsString( 'aria-expanded="true"', $html );
		$this->cached_cues();
		$html = $this->render( array( 'transcript_load' => 'eager' ) );
		$this->assertStringContainsString( ' load="eager"', $this->below( $html ) );
		$this->assertStringContainsString( 'data-cueflag-source="captions"', $html );
		$this->assertStringContainsString( 'Hello and welcome.', $html );
	}

	public function test_an_eager_transcript_file_stays_eager_on_a_cold_captions_cache(): void {
		$this->transcript_env();
		$this->training();
		$this->assertStringContainsString( ' load="eager"', $this->below( $this->render( array( 'transcript' => 'https://media.example.com/t.json', 'transcript_load' => 'eager' ) ) ) );
	}

	public function test_a_render_asks_for_caption_providers_once(): void {
		Filters\expectApplied( 'cueflag_caption_providers' )->once()->andReturnFirstArg();
		$this->assertNotSame( '', $this->below( $this->render() ) );
	}

	// ---- Render::time() ---------------------------------------------------------------------------

	public function test_time_shows_its_stamp_in_front_of_the_content_by_default(): void {
		$html = Render::time( '62:41', '<strong>Blaine:</strong> Hello', array() );
		$this->assertSame( '<cueflag-time class="cueflag-time" time="3761"><button type="button" class="cueflag-time-stamp" aria-label="Play from 1:02:41">1:02:41</button><strong>Blaine:</strong> Hello</cueflag-time>', $html );
	}

	public function test_time_stamp_hide_keeps_it_for_keyboard_users_only(): void {
		$this->assertStringContainsString( '<button type="button" class="cueflag-time-stamp cueflag-time-stamp-focus" aria-label="Play from 0:31">0:31</button>', Render::time( '0:31', 'Hi', array( 'stamp' => 'HIDE' ) ) );
		$this->assertStringContainsString( 'class="cueflag-time-stamp"', Render::time( '0:31', 'Hi', array( 'stamp' => ' Show ' ) ) );
	}

	public function test_time_stamp_follows_the_site_setting_unless_overridden(): void {
		Functions\when( 'get_option' )->justReturn( array( 'time_stamp' => false ) );
		$this->assertStringContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array() ) );
		$this->assertStringContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array( 'stamp' => '' ) ) );
		$this->assertStringContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array( 'stamp' => 'bogus' ) ) );
		$this->assertStringNotContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array( 'stamp' => 'show' ) ) );
		Functions\when( 'get_option' )->justReturn( array( 'time_stamp' => true ) );
		$this->assertStringNotContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array( 'stamp' => 'bogus' ) ) );
		$this->assertStringContainsString( 'cueflag-time-stamp-focus', Render::time( '0:31', 'Hi', array( 'stamp' => 'hide' ) ) );
	}

	public function test_time_alone_is_a_visible_button_and_bad_times_leave_content_alone(): void {
		Functions\when( 'get_option' )->justReturn( array( 'time_stamp' => false ) );
		$this->assertSame( '<cueflag-time class="cueflag-time" time="31"><button type="button" class="cueflag-time-stamp" aria-label="Play from 0:31">0:31</button></cueflag-time>', Render::time( '0:31', null, array( 'stamp' => 'hide' ) ) );
		$this->assertStringNotContainsString( 'stamp-focus', Render::time( '0:31', '', array( 'stamp' => 'hide' ) ) );
		$this->assertStringNotContainsString( 'stamp-focus', Render::time( '0:31', " \n ", array( 'stamp' => 'hide' ) ) );
		$this->assertSame( 'Hello', Render::time( 'soon', 'Hello', array() ) );
		$this->assertSame( 'Hello', Render::time( '1:75', 'Hello', array() ) );
		$this->assertSame( '', Render::time( '', null, array() ) );
		$this->assertSame( 'Hello', Render::time( array( '0:31' ), 'Hello', array() ) );
	}

	public function test_time_pairs_with_a_player_and_keeps_fractions(): void {
		$this->assertStringStartsWith( '<cueflag-time class="cueflag-time" time="4.5" for="intro">', Render::time( '0:04.5', 'x', array( 'for' => 'Intro' ) ) );
		$this->assertStringStartsWith( '<cueflag-time class="cueflag-time" time="95" for="script-alert-1-script">', Render::time( '95', 'x', array( 'for' => '"><script>alert(1)</script>' ) ) );
	}

	public function test_time_content_is_the_authors_and_only_the_stamp_is_inert(): void {
		Functions\when( '__' )->alias( static fn( $text ) => 'Play from %s' === $text ? 'Play [from] %s' : $text );
		$html = Render::time( '0:31', '<em>[already run]</em>', array() );
		$this->assertStringContainsString( 'aria-label="Play &#091;from&#093; 0:31"', $html );
		$this->assertStringEndsWith( '</button><em>[already run]</em></cueflag-time>', $html );
	}

	public function test_time_never_links_or_scrolls(): void {
		$html = Render::time( '0:31', 'Hi', array( 'for' => 'intro' ) );
		$this->assertStringNotContainsString( 'href', $html );
		$this->assertStringNotContainsString( '#intro', $html );
		$this->assertStringNotContainsString( 'scroll', $html );
	}

	public function test_time_in_wp_head_and_feeds_is_the_content_alone(): void {
		Functions\when( 'is_feed' )->justReturn( true );
		$this->assertSame( 'Hello', Render::time( '0:31', 'Hello', array() ) );
		$this->assertSame( '0:31', Render::time( '0:31', null, array() ) );
	}

	public function test_time_enqueues_the_player_script(): void {
		$queued = array();
		Functions\when( 'wp_enqueue_script_module' )->alias(
			static function ( $handle ) use ( &$queued ) {
				$queued[] = $handle;
			}
		);
		Render::time( '0:31', 'Hi', array() );
		$this->assertSame( array( 'cueflag' ), $queued );
		Render::time( 'soon', 'Hi', array() );
		$this->assertSame( array( 'cueflag' ), $queued ); // nothing for a time that doesn't parse
	}

	// ---- Render::player(): signed playback (Phase 4, Task 5) --------------------------------------

	private const KID = 'RenderTestKid01';

	private static function signer(): \Cueflag\Mux\Signer {
		return new \Cueflag\Mux\Signer( self::KID, \Cueflag\Mux\Signer::parse_key( self::throwaway()[0] ) );
	}

	/** The site's signer is a throwaway one (cueflag_signer); posters are parsed. */
	private function with_signer(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturn( self::signer() );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	/**
	 * An integration that answers for signed media only: true for these purposes, false for the
	 * rest. Anything else keeps core's default (which, since 0.7.0, is true for signed media too).
	 *
	 * @param list<string> $purposes
	 */
	private function allow_signed( array $purposes = \Cueflag\Access::PURPOSES ): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static fn( $allowed, $r, $uid, $purpose ) => $r->signed ? in_array( $purpose, $purposes, true ) : $allowed
		);
	}

	/** An integration that refuses signed media for every purpose (a membership plugin, to a non-member). */
	private function refuse_signed(): void {
		$this->allow_signed( array() );
	}

	/** The controller's JSON config, raw (as printed) and decoded. @return array{0: string, 1: array} */
	private function controller( string $html ): array {
		$this->assertSame( 1, preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#', $html, $m ) );
		return array( $m[1], json_decode( $m[1], true ) );
	}

	/** A token's payload, after checking its signature against the throwaway public key. */
	private function jwt( string $token ): array {
		$parts = explode( '.', $token );
		$this->assertCount( 3, $parts );
		$unb64 = static fn( string $p ): string => (string) base64_decode( strtr( $p, '-_', '+/' ), true );
		$this->assertSame( 1, openssl_verify( $parts[0] . '.' . $parts[1], $unb64( $parts[2] ), self::throwaway()[1], OPENSSL_ALGO_SHA256 ) );
		return json_decode( $unb64( $parts[1] ), true );
	}

	/** Nothing in $html that a token could be: no JWT, no token parameter, no stream URL. */
	private function assert_no_token( string $html ): void {
		$this->assertStringNotContainsString( 'eyJhbGci', $html ); // a JWT header
		$this->assertStringNotContainsString( '?token=', $html ); // the skin's own token="menu…" attributes are i18n keys
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
		$this->assertStringNotContainsString( 'image.mux.com', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_video_with_no_integration_plays_with_tokens(): void {
		// Owner, 2026-12-16: "if it's a signed playback id, it should sign it". A visitor, ungated.
		$this->with_signer();
		Functions\when( 'current_user_can' )->justReturn( true ); // an editor gets no note either
		$html = $this->render( array( 'signed' => true ) );
		$this->assertStringNotContainsString( 'cueflag-error', $html );
		$this->assertStringContainsString( 'data-cueflag-signed', $html );
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
		$signed = $this->controller( $html )[1]['signed'];
		$this->assertSame( array( 'sub' => 'SiHX00Vwg02X', 'aud' => 'v', 'exp' => $signed['exp'] ), $this->jwt( $signed['tokens']['video'] ) );
		$this->assertSame( 1, \Cueflag\Ref::open( $signed['ref'] )['s'] );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) ); // signed renders stay out of page caches
	}

	public function test_a_signed_video_in_a_post_by_a_lower_role_is_refused_and_only_who_can_edit_it_hears_why(): void {
		$this->with_signer();
		$this->role = 'author';
		$box        = '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>';
		Functions\expect( 'wp_create_nonce' )->never();
		$this->assertSame( $box, $this->render( array( 'signed' => true ) ) ); // a visitor
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id ); // the author themself
		$html = $this->render( array( 'signed' => true ) );
		$this->assertStringContainsString( 'whose author’s role is Editor or higher', $html );
		$this->assertStringContainsString( 'Minimum role for signed videos', $html );
		$this->assertStringEndsWith( $box, $html );
		$this->assert_no_token( $html );
		$this->assertStringNotContainsString( '"ref"', $html );
		// The site's choice, by name.
		$this->role = 'editor';
		Functions\when( 'get_option' )->justReturn( array( 'signed_role' => 'administrator' ) );
		$this->assertStringContainsString( 'whose author’s role is Administrator or higher', $this->render( array( 'signed' => true ) ) );
		// A public video never asks.
		$this->assertStringContainsString( '<mux-video', $this->render() );
	}

	public function test_a_lone_signed_transcript_in_a_post_by_a_lower_role_says_why_to_who_can_edit_it(): void {
		$this->transcript_env();
		$this->role = 'contributor';
		$args       = array( 'src' => 'https://media.example.com/t.json', 'signed' => true );
		$this->assertSame( '', Render::transcript( $args ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = Render::transcript( $args );
		$this->assertStringContainsString( 'whose author’s role is Editor or higher', $html );
		$this->assertStringNotContainsString( '"ref"', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_postless_signed_render_plays_with_tokens_and_a_12_hour_reference(): void {
		// Review M3: a widget or theme template on a page that isn't a single post. Nothing for
		// WordPress to check, so cueflag_can_view's start (true) decides.
		$this->with_signer();
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\expect( 'get_post' )->never(); // no post checks run
		$asked = array();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static function ( $allowed, $r, $uid, $purpose ) use ( &$asked ) {
				$asked[] = array( $allowed, $r->post_id, $r->signed, $uid, $purpose );
				return $allowed;
			}
		);
		$html = $this->render( array( 'signed' => true ) );
		$this->assertSame( array( true, 0, true, 0, 'render' ), $asked[0] );
		$this->assertSame( array( true, 0, true, 0, 'playback' ), $asked[1] );
		$this->assertStringContainsString( 'data-cueflag-signed', $html );
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
		$signed = $this->controller( $html )[1]['signed'];
		$this->assertSame( array( 'sub' => 'SiHX00Vwg02X', 'aud' => 'v', 'exp' => $signed['exp'] ), $this->jwt( $signed['tokens']['video'] ) );
		$this->assertSame( 't', $this->jwt( $signed['tokens']['thumbnail'] )['aud'] );
		$this->assertSame( 's', $this->jwt( $signed['tokens']['storyboard'] )['aud'] );
		$claims = \Cueflag\Ref::open( $signed['ref'] );
		$this->assertSame( array( 0, 0, 0, 1, '' ), array( $claims['p'], $claims['r'], $claims['u'], $claims['s'], $claims['k'] ) );
		$this->assertEqualsWithDelta( time() + \Cueflag\Access::MEMBER_TTL, $claims['x'], 5 ); // 12 h, not the 7 days of an unsigned postless one
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertInstanceOf( \Cueflag\Resource::class, \Cueflag\Access::check( $signed['ref'], 'playback' ) );
		$this->assertSame( 'cueflag_expired', \Cueflag\Access::check( $signed['ref'], 'playback', $claims['x'] )->get_error_code() );
	}

	public function test_a_signed_video_a_callback_refuses_is_denied_and_mints_nothing(): void {
		$this->with_signer();
		$this->refuse_signed();
		Functions\expect( 'wp_create_nonce' )->never();
		$html = $this->render( array( 'signed' => true, 'poster' => 'https://example.test/p.jpg' ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note" style="--cueflag-poster:url(&quot;https://example.test/p.jpg&quot;)">This video isn’t available to you.</div>', $html );
		$this->assertStringNotContainsString( '<mux-video', $html );
		$this->assertStringNotContainsString( '"ref"', $html );
		$this->assert_no_token( $html );
	}

	public function test_a_denied_signed_video_never_shows_a_mux_image(): void {
		$this->with_signer();
		$this->refuse_signed();
		foreach ( array( 'https://image.mux.com/SiHX00Vwg02X/thumbnail.webp', 'https://IMAGE.MUX.COM/x/thumbnail.jpg?time=3', 'https://cdn.mux.com/x.jpg', '' ) as $poster ) {
			$html = $this->render( array( 'signed' => true, 'poster' => $poster ) );
			$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html, $poster );
		}
	}

	public function test_a_refused_signed_video_has_no_editors_note(): void {
		// The refusal is a callback's answer, not a missing setup: nothing for editors to fix.
		$this->with_signer();
		$this->refuse_signed();
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $this->render( array( 'signed' => true ) ) );
	}

	public function test_a_lesson_s_signed_player_with_no_yes_is_refused_without_a_note(): void {
		// Scoped: still starts at false. FluentCommunity's own callback isn't registered here.
		$this->with_signer();
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = $this->render( array( 'signed' => true, 'scope' => 'fc_lesson:21' ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html );
		$this->assert_no_token( $html );
	}

	public function test_an_unsigned_denied_box_takes_the_author_s_poster_too(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		$this->assertSame(
			'<div class="cueflag cueflag-unavailable" role="note" style="--cueflag-poster:url(&quot;https://example.test/p.jpg&quot;)">This video isn’t available to you.</div>',
			$this->render( array( 'poster' => 'https://example.test/p.jpg' ) )
		);
	}

	public function test_render_allowed_but_playback_refused_is_denied_and_mints_nothing(): void {
		$this->with_signer();
		$this->allow_signed( array( 'render', 'transcript', 'cues', 'progress' ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = $this->render( array( 'signed' => true ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_allowed_without_a_signer_is_unavailable_never_unsigned(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->allow_signed();
		$html = $this->render( array( 'signed' => true ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $html );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$html = $this->render( array( 'signed' => true ) );
		$this->assertSame( '<span class="cueflag-error">Cueflag: signed playback isn’t set up: add the signing key (Settings → Cueflag → Mux and uploads).</span><div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $html );
		$this->assert_no_token( $html );
	}

	public function test_a_signer_that_cannot_sign_is_unavailable_and_says_so_to_editors(): void {
		// A playback ID longer than any Mux issues: the signer exists, but Tokens refuses it.
		$this->with_signer();
		$this->allow_signed();
		$id = str_repeat( 'a', 129 );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $this->render( array( 'signed' => true, 'playback_id' => $id ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = $this->render( array( 'signed' => true, 'playback_id' => $id ) );
		$this->assertSame( '<span class="cueflag-error">Cueflag: playback tokens couldn’t be made for this signed video: check its playback ID, and the PHP error log.</span><div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $html );
		$this->assert_no_token( $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_signed_video_is_never_page_cached(): void {
		// A visitor, ungated: a cached refusal would be served to the next, entitled, visitor.
		$this->with_signer();
		$this->refuse_signed();
		$html = $this->render( array( 'signed' => true ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_unsigned_video_stays_cacheable(): void {
		// Unchanged: an integration whose answer for visitors varies calls no_page_cache() itself.
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		$this->assertStringContainsString( 'This video isn’t available to you.', $this->render() );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	/** Runs $fn with PHP's error log sent to a temporary file, and returns what was logged. */
	private static function logged( callable $fn ): string {
		$log = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$fn();
			return (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
	}

	/** @return array<string, array{0: string, 1: \Throwable}> */
	public static function throwing_filters(): array {
		return array(
			'cueflag_signer'    => array( 'cueflag_signer', new \RuntimeException( 'vault said: no key for SiHX00Vwg02X' ) ),
			'cueflag_token_ttl' => array( 'cueflag_token_ttl', new \DomainException( 'plan lookup failed for SiHX00Vwg02X' ) ),
		);
	}

	#[DataProvider( 'throwing_filters' )]
	public function test_a_throwing_signer_or_ttl_filter_is_unavailable_never_a_fatal( string $hook, \Throwable $e ): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		$this->allow_signed();
		if ( 'cueflag_signer' !== $hook ) {
			Filters\expectApplied( 'cueflag_signer' )->andReturn( self::signer() );
		}
		Filters\expectApplied( $hook )->andReturnUsing(
			static function () use ( $e ) {
				throw $e;
			}
		);
		$visitor = '';
		$editor  = '';
		$log     = self::logged(
			function () use ( &$visitor, &$editor ): void {
				$visitor = $this->render( array( 'signed' => true ) );
				Functions\when( 'current_user_can' )->justReturn( true );
				$editor = $this->render( array( 'signed' => true ) );
			}
		);
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $visitor );
		$this->assertSame( '<span class="cueflag-error">Cueflag: playback tokens couldn’t be made for this signed video: check its playback ID, and the PHP error log.</span><div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $editor );
		$this->assert_no_token( $visitor . $editor );
		$this->assertSame( 1, substr_count( $log, 'Cueflag: playback tokens could not be issued (' . get_class( $e ) . ')' ) );
		$this->assertSame( 1, substr_count( $log, 'Cueflag' ) );
		$this->assertStringNotContainsString( 'SiHX00Vwg02X', $log );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_allowed_signed_player_carries_its_tokens_in_the_config_only(): void {
		$this->with_signer();
		$this->allow_signed();
		$before = time();
		$html   = $this->render( array( 'signed' => true ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) ); // a visitor, ungated: only the tokens keep it out

		// No src: the controller assigns the whole source (plan Q6). Never the unsigned URL.
		$this->assertStringContainsString( '<mux-video playsinline crossorigin="anonymous" preload="none" data-cueflag-signed></mux-video>', $html );
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
		$this->assertDoesNotMatchRegularExpression( '#<mux-video[^>]*\ssrc=#', $html );

		[ $raw, $config ] = $this->controller( $html );
		$signed           = $config['signed'];
		$this->assertSame( array( 'playbackId', 'tokens', 'exp', 'ttl', 'endpoint', 'ref', 'i18n' ), array_keys( $signed ) ); // a visitor: no nonce
		$this->assertSame( 'SiHX00Vwg02X', $signed['playbackId'] );
		$this->assertSame( array( 'video', 'thumbnail', 'storyboard' ), array_keys( $signed['tokens'] ) );
		$this->assertSame( 14400, $signed['ttl'] );
		$this->assertGreaterThanOrEqual( $before + 14400, $signed['exp'] );
		$this->assertLessThanOrEqual( time() + 14400, $signed['exp'] );
		foreach ( array( 'video' => 'v', 'thumbnail' => 't', 'storyboard' => 's' ) as $key => $aud ) {
			$this->assertSame( array( 'sub' => 'SiHX00Vwg02X', 'aud' => $aud, 'exp' => $signed['exp'] ), $this->jwt( $signed['tokens'][ $key ] ), $key );
		}
		$this->assertSame( '/wp-json/cueflag/v1/token/', $signed['endpoint'] );
		$claims = \Cueflag\Ref::open( $signed['ref'] );
		$this->assertSame( array( 10, 'mux:SiHX00Vwg02X', 1, 0, 0 ), array( $claims['p'], $claims['m'], $claims['s'], $claims['l'], $claims['u'] ) );
		$this->assertSame( array( 'expired', 'denied', 'login', 'reload' ), array_keys( $signed['i18n'] ) );
		$this->assertSame( 'Session expired. Reload the page to keep watching.', $signed['i18n']['expired'] );
		$this->assertSame( 'This video isn’t available to you any more.', $signed['i18n']['denied'] );
		$this->assertSame( 'Log in again to keep watching.', $signed['i18n']['login'] );
		$this->assertSame( 'Reload', $signed['i18n']['reload'] );

		// The placeholder poster is the thumbnail, with its own token.
		$thumb = 'https://image.mux.com/SiHX00Vwg02X/thumbnail.webp?token=' . $signed['tokens']['thumbnail'];
		$style = ' style="' . esc_attr( '--cueflag-poster:url("' . $thumb . '")' ) . '"';
		$this->assertStringContainsString( $style, $this->player_tag( $html ) );
		$this->assertStringNotContainsString( ' poster=', $this->player_tag( $html ) );

		// No token anywhere else: not in an attribute, the markup or a comment.
		$rest = str_replace( array( $raw, $style ), '', $html );
		foreach ( $signed['tokens'] as $key => $token ) {
			$this->assertStringNotContainsString( $token, $rest, $key );
		}
		$this->assertStringNotContainsString( 'eyJhbGci', $rest );
		$this->assertStringNotContainsString( '?token=', $rest );
		$this->assertDoesNotMatchRegularExpression( '/<!--[^>]*eyJ/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<!--[^>]*token=/', $html );
		$this->assertSame( 1, substr_count( $html, $signed['tokens']['video'] ) );
		$this->assertSame( 2, substr_count( $html, $signed['tokens']['thumbnail'] ) ); // the config and the poster
	}

	public function test_a_cached_signed_policy_makes_an_unticked_block_render_signed(): void {
		$this->with_signer();
		$this->allow_signed();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'signed' ) );
		$html = $this->render(); // no `signed` attribute
		$this->assertStringContainsString( '<mux-video playsinline crossorigin="anonymous" preload="none" data-cueflag-signed></mux-video>', $html );
		$this->assertDoesNotMatchRegularExpression( '#<mux-video[^>]*\ssrc=#', $html );
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
		[ , $config ] = $this->controller( $html );
		$this->assertSame( array( 'video', 'thumbnail', 'storyboard' ), array_keys( $config['signed']['tokens'] ) );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	/** Mux refuses a token on a public ID, so a player still marked signed from an earlier video plays without one. */
	public function test_a_cached_public_policy_plays_unsigned_in_a_ticked_block(): void {
		$this->with_signer();
		$this->allow_signed();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'public' ) );
		$html = $this->render( array( 'signed' => true ) );
		$this->assertStringContainsString( '<mux-video src="https://stream.mux.com/SiHX00Vwg02X.m3u8"', $html );
		$this->assertStringNotContainsString( 'data-cueflag-signed', $html );
	}

	public function test_a_cache_miss_renders_as_the_attribute_says_and_schedules_one_lookup(): void {
		$this->with_signer();
		$this->allow_signed();
		$this->fake_mux_cache();
		$plain = $this->render();
		$this->assertStringContainsString( '<mux-video src="https://stream.mux.com/SiHX00Vwg02X.m3u8"', $plain );
		$this->assertStringNotContainsString( 'data-cueflag-signed', $plain );
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertSame( array( array( 'cueflag_mux_lookup', array( 'SiHX00Vwg02X' ) ) ), $this->mux_scheduled );
	}

	public function test_a_drm_playback_id_is_signed_and_only_editors_hear_it_is_unsupported(): void {
		$this->with_signer();
		$this->allow_signed();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'drm' ) );
		$visitor = $this->render();
		$this->assertStringContainsString( 'data-cueflag-signed', $visitor );
		$this->assertStringNotContainsString( 'cueflag-error', $visitor );
		$this->assertStringNotContainsString( 'DRM playback IDs', $visitor ); // the message, not 'DRM': the signed tokens are random base64 and can hold those letters
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$editor = $this->render();
		$this->assertStringContainsString( '<span class="cueflag-error">Cueflag: DRM playback IDs aren’t supported', $editor );
		$this->assertStringContainsString( 'data-cueflag-signed', $editor );
	}

	public function test_a_detected_signed_render_seals_s_1_and_a_detected_signed_transcript_is_signed(): void {
		$this->with_signer();
		$this->allow_signed();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'signed' ) );
		[ , $config ] = $this->controller( $this->render() );
		$this->assertSame( 1, \Cueflag\Ref::open( $config['signed']['ref'] )['s'] );
		$this->transcript_env();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'signed' ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X' ) ) )['ref'] );
		$this->assertSame( array( 1, 'mux:SiHX00Vwg02X' ), array( $claims['s'], $claims['m'] ) );
	}

	public function test_autoplay_and_loop_are_printed_only_when_asked_for(): void {
		$config = fn( array $args ): array => array_intersect_key( $this->controller( $this->render( $args ) )[1], array( 'autoplay' => 1, 'loop' => 1 ) );
		$this->assertSame( array(), $config( array() ) );
		$this->assertSame( array(), $config( array( 'autoplay' => 'off', 'loop' => 'sometimes' ) ) );
		$this->assertSame( array( 'autoplay' => true, 'loop' => true ), $config( array( 'autoplay' => 'on', 'loop' => true ) ) );
		$this->assertSame( array( 'autoplay' => true ), $config( array( 'autoplay' => 'on', 'loop' => 'on', 'mode' => 'live' ) ), 'a live stream has no end' );
		$this->assertDoesNotMatchRegularExpression( '/<mux-video[^>]*(?:autoplay|muted|loop)/', $this->render( array( 'autoplay' => 'on', 'loop' => 'on' ) ), 'the controller starts it, or not' );
	}

	public function test_a_lone_transcript_marked_signed_follows_a_public_video(): void {
		$this->transcript_env();
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'public' ) );
		$args   = array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'signed' => 'on' );
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( $args ) )['ref'] );
		$this->assertSame( array( 0, 'mux:SiHX00Vwg02X' ), array( $claims['s'], $claims['m'] ) );
	}

	public function test_editors_hear_about_a_drm_id_whatever_else_stops_the_render(): void {
		$this->fake_mux_cache();
		$this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'drm' ) );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$note = '<span class="cueflag-error">Cueflag: DRM playback IDs aren’t supported';
		$this->assertStringStartsWith( $note, $this->render(), 'denied: no integration allows it' );
		$this->allow_signed();
		$this->assertStringStartsWith( $note, $this->render(), 'allowed but no signing key' );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertStringNotContainsString( 'DRM', $this->render() );
	}

	/** @return array<string, array{0: string}> */
	public static function settled_states(): array {
		return array( 'not found' => array( 'not_found' ), 'a cached error' => array( 'unauthorized' ), 'a public hit' => array( 'public' ), 'no credentials' => array( 'none' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_render_with_no_answer_yet_is_kept_out_of_page_caches(): void {
		$this->fake_mux_cache();
		$sent = $this->count_nocache_headers();
		$html = $this->render();
		$this->assertStringContainsString( '<mux-video src="https://stream.mux.com/SiHX00Vwg02X.m3u8"', $html );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[DataProvider( 'settled_states' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_render_with_a_settled_answer_stays_cacheable( string $state ): void {
		if ( 'none' !== $state ) {
			$this->fake_mux_cache();
			'public' === $state ? $this->put_mux( 'SiHX00Vwg02X', array( 'policy' => 'public' ) ) : $this->put_mux_error( 'SiHX00Vwg02X', $state );
		}
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( '<mux-video src=', $this->render() );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 0, $sent['calls'] );
	}

	/** The player wrapper's opening tag. */
	private function wrapper_tag( string $html ): string {
		preg_match( '#<div class="cueflag[^"]*" id="[^"]*"[^>]*>#', $html, $m );
		return $m[0] ?? '';
	}

	public function test_a_signed_player_is_masked_from_session_replay(): void {
		// Video.js reflects the signed URLs into attributes: replay and heatmap tools must not record them.
		$this->with_signer();
		$this->allow_signed();
		$tag = $this->wrapper_tag( $this->render( array( 'signed' => true ) ) );
		$this->assertMatchesRegularExpression( '#^<div class="cueflag rr-block" id="[^"]+" data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="[^"]*" data-hj-suppress data-clarity-mask="true" data-cueflag-sticky>$#', $tag );
	}

	public function test_an_unsigned_player_s_wrapper_is_unchanged(): void {
		$tag = $this->wrapper_tag( $this->render() );
		$this->assertMatchesRegularExpression( '#^<div class="cueflag" id="[^"]+" data-cueflag-media="mux:SiHX00Vwg02X" data-cueflag-chapters="[^"]*" data-cueflag-sticky>$#', $tag );
		$html = $this->render();
		foreach ( array( 'rr-block', 'data-hj-suppress', 'data-clarity-mask' ) as $hook ) {
			$this->assertStringNotContainsString( $hook, $html, $hook );
		}
	}

	/** Counts nocache_headers() calls from now on. */
	private function count_nocache_headers(): \ArrayObject {
		$sent = new \ArrayObject( array( 'calls' => 0 ) );
		Functions\when( 'nocache_headers' )->alias( static function () use ( $sent ): void {
			++$sent['calls'];
		} );
		return $sent;
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_render_sends_no_store_headers(): void {
		// CDNs and reverse proxies ignore DONOTCACHEPAGE: the response itself must say no-store.
		$this->with_signer();
		$this->allow_signed();
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_signed_render_sends_no_store_headers(): void {
		$this->with_signer();
		$this->refuse_signed();
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'signed' => true ) ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_render_sends_no_headers(): void {
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( '<mux-video src=', $this->render() );
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( false );
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render() );
		$this->assertSame( 0, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_render_in_a_rest_response_sends_no_headers(): void {
		// The REST server sends its own headers (and a FluentCommunity lesson body comes this way).
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 0, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_render_in_a_rest_response_has_the_rest_server_send_no_cache_headers_for_visitors_too(): void {
		// WordPress sends them on REST responses for logged-in users only: a visitor's tokens (a
		// FluentCommunity free preview lesson) would go out with no Cache-Control. Once a request.
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		$this->assertFalse( has_filter( 'rest_send_nocache_headers', '__return_true' ) );
		Filters\expectAdded( 'rest_send_nocache_headers' )->once()->with( '__return_true' );
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertNotFalse( has_filter( 'rest_send_nocache_headers', '__return_true' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_signed_render_in_a_rest_response_has_the_rest_server_send_no_cache_headers(): void {
		$this->with_signer();
		$this->refuse_signed();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'signed' => true ) ) );
		$this->assertNotFalse( has_filter( 'rest_send_nocache_headers', '__return_true' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_or_page_render_leaves_the_rest_server_s_headers_alone(): void {
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		$this->assertStringContainsString( '<mux-video src=', $this->render() );
		$this->assertFalse( has_filter( 'rest_send_nocache_headers', '__return_true' ) );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		$this->with_signer();
		$this->allow_signed();
		$this->count_nocache_headers();
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$this->assertFalse( has_filter( 'rest_send_nocache_headers', '__return_true' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_render_in_a_feed_sends_no_headers(): void {
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/post/' );
		$sent = $this->count_nocache_headers();
		$this->assertSame( '<p><a href="https://site.test/post/">Watch the video</a></p>', $this->render( array( 'signed' => true ) ) );
		$this->assertSame( 0, $sent['calls'] );
	}

	public function test_a_member_s_signed_config_carries_a_nonce(): void {
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
		$signed = $this->controller( $this->render( array( 'signed' => true, 'mux_data' => 'off' ) ) )[1]['signed'];
		$this->assertSame( 'n0nce', $signed['nonce'] );
		$this->assertSame( 5, \Cueflag\Ref::open( $signed['ref'] )['u'] );
	}

	public function test_the_ttl_filter_sees_the_viewer_at_render(): void {
		$this->with_signer();
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_token_ttl' )->once()->andReturnUsing( static fn( $ttl, $r, $uid ) => 0 === $uid && $r->signed ? 900 : $ttl );
		$signed = $this->controller( $this->render( array( 'signed' => true ) ) )[1]['signed'];
		$this->assertSame( 900, $signed['ttl'] );
		$this->assertSame( $signed['exp'], $this->jwt( $signed['tokens']['video'] )['exp'] );
	}

	public function test_an_author_poster_still_wins_but_never_a_mux_image_without_a_token(): void {
		$this->with_signer();
		$this->allow_signed();
		$tag = $this->player_tag( $this->render( array( 'signed' => true, 'poster' => 'https://example.test/p.jpg' ) ) );
		$this->assertStringContainsString( ' poster="https://example.test/p.jpg"', $tag );
		$this->assertStringContainsString( 'url(&quot;https://example.test/p.jpg&quot;)', $tag );
		$this->assertStringNotContainsString( '?token=', $tag );
		// A Mux image an author pasted has no token, so it would never load: the tokened thumbnail instead.
		$html = $this->render( array( 'signed' => true, 'poster' => 'https://image.mux.com/SiHX00Vwg02X/thumbnail.jpg?time=10' ) );
		$tag  = $this->player_tag( $html );
		$this->assertStringNotContainsString( ' poster=', $tag );
		$this->assertStringNotContainsString( 'time=10', $html );
		$this->assertStringContainsString( 'url(&quot;https://image.mux.com/SiHX00Vwg02X/thumbnail.webp?token=' . $this->controller( $html )[1]['signed']['tokens']['thumbnail'] . '&quot;)', $tag );
	}

	public function test_a_signed_player_with_search_off_still_mints_a_reference(): void {
		$this->with_signer();
		$this->allow_signed();
		$html = $this->render( array( 'signed' => true, 'search' => 'off' ) );
		$this->assertStringNotContainsString( '<cueflag-search', $html );
		$signed = $this->controller( $html )[1]['signed'];
		$this->assertSame( 1, \Cueflag\Ref::open( $signed['ref'] )['s'] );
		$this->assertSame( '/wp-json/cueflag/v1/token/', $signed['endpoint'] );
	}

	public function test_search_on_a_signed_player_shares_its_signed_reference(): void {
		$this->with_signer();
		$this->allow_signed();
		$html   = $this->render( array( 'signed' => true ) );
		$search = $this->search_config( $html );
		$this->assertSame( $this->controller( $html )[1]['signed']['ref'], $search['ref'] );
		$this->assertSame( 1, \Cueflag\Ref::open( $search['ref'] )['s'] );
	}

	public function test_a_reference_that_cannot_be_sealed_still_embeds_the_tokens_and_tells_editors(): void {
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'wp_salt' )->justReturn( '' ); // Ref can't seal without a key
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = null ) => 'edit_post' === $cap && 10 === $id );
		$log = tempnam( sys_get_temp_dir(), 'cm' );
		$was = ini_set( 'error_log', $log );
		try {
			$html = $this->render( array( 'signed' => true, 'search' => 'off', 'transcript_below' => 'off' ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
		$signed = $this->controller( $html )[1]['signed'];
		$this->assertSame( array( 'playbackId', 'tokens', 'exp', 'ttl', 'i18n' ), array_keys( $signed ) ); // nothing to refresh with
		$this->assertSame( 'v', $this->jwt( $signed['tokens']['video'] )['aud'] );
		$this->assertStringStartsWith( '<span class="cueflag-error">Cueflag: this signed video can’t refresh its playback tokens; it plays until they expire.', $html );
		Functions\when( 'current_user_can' )->justReturn( false );
		$was = ini_set( 'error_log', $log = (string) tempnam( sys_get_temp_dir(), 'cm' ) );
		try {
			$this->assertStringStartsWith( '<div class="cueflag rr-block"', $this->render( array( 'signed' => true, 'search' => 'off', 'transcript_below' => 'off' ) ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
	}

	public function test_the_transcript_under_a_signed_player_is_signed_too(): void {
		$this->transcript_env();
		$this->with_signer();
		$this->allow_signed();
		$html   = $this->render( array( 'signed' => true, 'transcript' => 'https://media.example.com/t.json' ) );
		$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] );
		$this->assertSame( array( 1, 'mux:SiHX00Vwg02X', 'u:https://media.example.com/t.json' ), array( $claims['s'], $claims['m'], $claims['t'] ) );
	}

	public function test_an_eager_transcript_under_a_signed_player_needs_the_transcript_purpose(): void {
		$this->transcript_env();
		$this->training();
		$this->with_signer();
		$this->allow_signed( array( 'render', 'playback', 'cues', 'progress' ) );
		$html = $this->render( array( 'signed' => true, 'transcript' => 'https://media.example.com/t.json', 'transcript_load' => 'eager', 'search' => 'off' ) );
		$this->assertStringContainsString( 'data-cueflag-signed', $html ); // the player renders
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
		$this->assertStringNotContainsString( 'cueflag-transcript-para', $html );
	}

	public function test_a_signed_player_in_a_feed_mints_and_prints_nothing_secret(): void {
		$this->with_signer();
		$this->allow_signed();
		Functions\when( 'is_feed' )->justReturn( true );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/lesson/' );
		Functions\expect( 'wp_create_nonce' )->never();
		$this->assertSame( '<p><a href="https://site.test/lesson/"><img src="https://x.test/p.jpg" alt="Watch the video"></a></p>', $this->render( array( 'signed' => true, 'poster' => 'https://x.test/p.jpg' ) ) );
		$html = $this->render( array( 'signed' => true, 'poster' => 'https://image.mux.com/SiHX00Vwg02X/thumbnail.jpg' ) );
		$this->assertSame( '<p><a href="https://site.test/lesson/">Watch the video</a></p>', $html );
		$this->assert_no_token( $html );
	}

	public function test_an_unsigned_player_has_no_signed_config_or_marker(): void {
		$html = $this->render();
		$this->assertStringContainsString( '<mux-video src="https://stream.mux.com/SiHX00Vwg02X.m3u8" playsinline crossorigin="anonymous" preload="none"></mux-video>', $html );
		$this->assertStringNotContainsString( 'data-cueflag-signed', $html );
		$this->assertStringNotContainsString( '?token=', $html );
		$this->assertStringNotContainsString( 'eyJhbGci', $html );
		$this->assertArrayNotHasKey( 'signed', $this->controller( $html )[1] );
		$this->assertSame( 0, \Cueflag\Ref::open( $this->search_config( $html )['ref'] )['s'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_visitor_player_stays_page_cacheable(): void {
		$this->render( array( 'signed' => 'no' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	// ---- [cueflag_transcript signed]: signed with or without a video (Task 4's review) -------------

	public function test_a_standalone_transcript_marked_signed_without_a_video_is_signed(): void {
		$this->transcript_env();
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		// With no integration it renders, and its reference is signed: a callback that refuses
		// signed media refuses it.
		foreach ( array( \Cueflag\Shortcodes::transcript( array( 'src' => '12', 'signed' => 'yes' ) ), Render::transcript( array( 'src' => '12', 'signed' => 'sure' ) ), Render::transcript( array( 'src' => '12', 'signed' => true ) ) ) as $html ) {
			$claims = \Cueflag\Ref::open( $this->transcript_config( $html )['ref'] ); // 'sure', unrecognised: signed
			$this->assertSame( array( 1, '', 'a:12' ), array( $claims['s'], $claims['m'], $claims['t'] ) );
		}
		$this->refuse_signed();
		$this->assertSame( '', \Cueflag\Shortcodes::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertSame( '', Render::transcript( array( 'src' => '12', 'signed' => 'sure' ) ) );
	}

	public function test_a_standalone_transcript_of_a_signed_video_is_signed(): void {
		$this->transcript_env();
		$this->allow_signed();
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'signed' => 'on' ) ) )['ref'] );
		$this->assertSame( array( 1, 'mux:SiHX00Vwg02X' ), array( $claims['s'], $claims['m'] ) );
		// cueflag_resolve_media signs it too, and a later "no" never unsigns.
		Filters\expectApplied( 'cueflag_resolve_media' )->andReturnUsing( static fn( $a ) => array( 'signed' => true ) + $a );
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'signed' => 'no' ) ) )['ref'] );
		$this->assertSame( 1, $claims['s'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_allowed_standalone_signed_transcript_is_never_page_cached(): void {
		// As a signed player: what a visitor gets depends on an integration's answer for them.
		$this->transcript_env();
		$this->allow_signed();
		$this->assertStringContainsString( '<cueflag-transcript', Render::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_standalone_signed_transcript_is_never_page_cached(): void {
		// A cached refusal would be served to the next, entitled, visitor.
		$this->transcript_env();
		$this->refuse_signed();
		$this->assertSame( '', Render::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_standalone_transcript_of_a_signed_video_is_never_page_cached(): void {
		$this->transcript_env();
		$this->allow_signed();
		Filters\expectApplied( 'cueflag_resolve_media' )->andReturnUsing( static fn( $a ) => array( 'signed' => true ) + $a );
		$this->assertStringContainsString( '<cueflag-transcript', Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_allowed_standalone_signed_transcript_sends_no_store_headers(): void {
		// Review I1: CDNs and reverse proxies ignore DONOTCACHEPAGE, as for a signed player.
		$this->transcript_env();
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( '<cueflag-transcript', Render::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_denied_standalone_signed_transcript_sends_no_store_headers(): void {
		$this->transcript_env();
		$this->refuse_signed();
		$sent = $this->count_nocache_headers();
		$this->assertSame( '', Render::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_standalone_transcript_of_a_detected_signed_video_sends_no_store_headers(): void {
		$this->transcript_env();
		Filters\expectApplied( 'cueflag_resolve_media' )->andReturnUsing( static fn( $a ) => array( 'signed' => true ) + $a );
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( '<cueflag-transcript', Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X' ) ) );
		$this->assertSame( 1, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_unsigned_standalone_transcript_sends_no_headers(): void {
		$this->transcript_env();
		$sent = $this->count_nocache_headers();
		$this->assertStringContainsString( '<cueflag-transcript', Render::transcript( array( 'src' => '12' ) ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->assertSame( 0, $sent['calls'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_signed_player_with_its_transcript_sends_the_headers_once(): void {
		$this->transcript_env();
		$this->with_signer();
		$sent = $this->count_nocache_headers();
		$html = $this->render( array( 'signed' => true, 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertStringContainsString( '<cueflag-transcript', $html );
		$this->assertSame( 1, $sent['calls'] );
	}

	// ---- The block renderer route (review I2) ------------------------------------------------------

	/** The block renderer route is being served, as WordPress's before-callbacks filter reports it. */
	private function in_block_renderer( string $route = '/wp/v2/block-renderer/cueflag/player' ): void {
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( false ); // no post_id: the postless render
		\Cueflag\Rest::enter( null, array(), new \WP_REST_Request( 'POST', $route ) );
	}

	public function test_a_signed_player_in_the_block_renderer_mints_nothing(): void {
		// Any edit_posts user can ask the route to render any playback ID with no post.
		$this->transcript_env( 5 );
		$this->with_signer();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\expect( 'wp_create_nonce' )->never();
		foreach ( array( '/wp/v2/block-renderer/cueflag/player', '/WP/V2/Block-Renderer/other/block' ) as $route ) {
			\Cueflag\Rest::reset();
			$this->in_block_renderer( $route );
			$html = $this->render( array( 'signed' => true, 'transcript' => 'https://media.example.com/t.json' ) );
			$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html, $route );
			$this->assert_no_token( $html );
			$this->assertStringNotContainsString( '"ref"', $html );
		}
	}

	public function test_an_unsigned_player_in_the_block_renderer_mints_nothing_either(): void {
		// Re-check I1: an unsigned reference minted here would be honoured as signed once the Mux
		// cache learns the ID is signed. Cueflag's editor never uses the route, so nothing renders.
		$this->transcript_env( 5 );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\when( 'is_singular' )->justReturn( false );
		$this->in_block_renderer();
		Functions\expect( 'wp_create_nonce' )->never();
		$html = $this->render( array( 'search' => 'on', 'transcript' => 'https://media.example.com/t.json' ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video isn’t available to you.</div>', $html );
		$this->assertStringNotContainsString( '"ref"', $html );
		$this->assertStringNotContainsString( 'stream.mux.com', $html );
	}

	public function test_a_pending_id_in_the_block_renderer_gets_no_reference(): void {
		// The Mux API is set up and hasn't seen the ID: it renders unsigned (pending) elsewhere.
		$this->fake_mux_cache();
		$this->assertTrue( \Cueflag\Mux\Client::pending( 'SiHX00Vwg02X' ) );
		$elsewhere = $this->render( array( 'search' => 'on' ) );
		$this->assertSame( 0, \Cueflag\Ref::open( $this->search_config( $elsewhere )['ref'] )['s'] );
		$this->in_block_renderer();
		$html = $this->render( array( 'search' => 'on' ) );
		$this->assertStringContainsString( 'cueflag-unavailable', $html );
		$this->assertStringNotContainsString( '"ref"', $html );
	}

	public function test_a_signed_player_elsewhere_in_rest_still_plays(): void {
		$this->with_signer();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		\Cueflag\Rest::enter( null, array(), new \WP_REST_Request( 'GET', '/wp/v2/posts/10' ) );
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
		$renderer = new \WP_REST_Request( 'POST', '/wp/v2/block-renderer/cueflag/player' );
		\Cueflag\Rest::enter( null, array(), $renderer ); // dispatched from it
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( array( 'signed' => true ) ) );
		\Cueflag\Rest::leave( null, array(), $renderer );
		$this->assertStringContainsString( 'data-cueflag-signed', $this->render( array( 'signed' => true ) ) );
	}

	public function test_a_standalone_transcript_in_the_block_renderer_mints_nothing(): void {
		$this->transcript_env();
		$this->in_block_renderer();
		$this->assertSame( '', Render::transcript( array( 'src' => '12', 'signed' => 'yes' ) ) );
		$this->assertSame( '', Render::transcript( array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'signed' => 'on' ) ) );
		$this->assertSame( '', Render::transcript( array( 'src' => '12' ) ) ); // unsigned too: nothing renders there
	}

	public function test_the_editor_never_uses_the_block_renderer(): void {
		// The guard costs editors nothing only while the block draws its own preview.
		foreach ( array( 'editor.js', 'helpers.js' ) as $file ) {
			$js = (string) file_get_contents( CUEFLAG_DIR . 'blocks/player/' . $file );
			$this->assertStringNotContainsString( 'ServerSideRender', $js, $file );
			$this->assertStringNotContainsString( 'block-renderer', $js, $file );
		}
	}

	public function test_a_standalone_transcript_not_marked_signed_stays_unsigned(): void {
		$this->transcript_env();
		foreach ( array( '', 'no', 'off', '0', false ) as $value ) {
			$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => '12', 'signed' => $value ) ) )['ref'] );
			$this->assertSame( 0, $claims['s'], var_export( $value, true ) );
		}
		$claims = \Cueflag\Ref::open( $this->transcript_config( Render::transcript( array( 'src' => '12' ) ) )['ref'] );
		$this->assertSame( 0, $claims['s'] );
	}

	// ---- Captions of a signed video (Task 7) ----------------------------------------------------

	public function test_a_signed_player_offers_its_transcript_from_the_signed_captions_cache(): void {
		$this->transcript_env();
		$this->with_signer();
		$this->allow_signed();
		// The unsigned namespace says "none" for this ID; the signed one hasn't looked: offered.
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' ) . '_s' ] = 'none';
		$this->assertNotSame( '', $this->below( $this->render( array( 'signed' => true ) ) ) );
		// The signed namespace says "none": not offered, whatever the unsigned one says.
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X' ) . '_s' ]       = 'ok';
		$this->store[ \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X', true ) . '_s' ] = 'none';
		$this->assertStringNotContainsString( '<cueflag-transcript', $this->render( array( 'signed' => true ) ) );
	}

	public function test_an_eager_signed_captions_transcript_reads_only_signed_cues(): void {
		$this->transcript_env(); // the network fails the test
		$this->allow_signed();
		$this->cached_cues(); // the unsigned namespace has cues for this ID
		$args = array( 'src' => 'captions', 'playback_id' => 'SiHX00Vwg02X', 'load' => 'eager', 'signed' => 'yes' );
		$this->assertSame( '', Render::transcript( $args ) ); // no signer: no captions, and nothing fetched
		\Cueflag\Mux\Signer::reset();
		$this->with_signer();
		$key                        = \Cueflag\Captions::cache_key( 'mux:SiHX00Vwg02X', true );
		$this->store[ $key ]        = array( 'provider' => 'mux_hls', 'status' => 'ok', 'language' => 'en', 'cues' => array( array( 0.2, 3.9, 'Signed hello.', '' ) ) );
		$this->store[ $key . '_s' ] = 'ok';
		$html                       = Render::transcript( $args );
		$this->assertStringContainsString( 'Signed hello.', $html );
		$this->assertStringNotContainsString( 'Hello and welcome.', $html );
	}

	// ---- Render::player(): live mode (Phase 4, Task 11) -------------------------------------------

	private const LIVE_EXTRAS = array(
		'search'            => 'on',
		'transcript_below'  => 'on',
		'transcript'        => 'https://media.example.com/t.json',
		'back_to_start'     => 'on',
	);

	/** What a transcript source reaches when it is resolved (a remote JSON file; nothing is fetched). */
	private function with_transcript_source(): void {
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/uploads' ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_http_validate_url' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $k ) ) );
	}

	#[DataProvider( 'live_words' )]
	public function test_live_mode_prints_the_live_player( string $word ): void {
		$this->with_transcript_source();
		$html = $this->render( array( 'mode' => $word ) + self::LIVE_EXTRAS );
		$this->assertStringContainsString( ' data-cueflag-mode="live"', $html );
		$this->assertStringContainsString( '<live-video-player', $html );
		$this->assertStringContainsString( '</live-video-player>', $html );
		$this->assertStringNotContainsString( '<video-player', $html );
		$this->assertStringNotContainsString( '</video-player>', $html );
		$this->assertStringNotContainsString( 'default-playback-rates', $html ); // a live player has no speed menu
		$this->assertMatchesRegularExpression( '#<mux-video [^>]*\bstream-type="live"#', $html );
		$this->assertMatchesRegularExpression( '#<mux-data [^>]*\bmetadata-video-stream-type="live"#', $html );
		$this->assertStringContainsString( '<media-live-button', $html );
		$this->assertStringContainsString( 'data-preset="live-video"', $html );
		$this->assertStringNotContainsString( 'media-time-slider', $html );
	}

	/** @return array<string, array{string}> */
	public static function live_words(): array {
		return array( 'live' => array( 'live' ), 'any case and padding' => array( 'LIVE ' ) );
	}

	public function test_live_mode_turns_off_chapters_search_transcript_and_back_to_start(): void {
		$this->with_transcript_source();
		$html = $this->render( array( 'mode' => 'live' ) + self::LIVE_EXTRAS );
		$this->assertStringNotContainsString( '<cueflag-chapters', $html );
		$this->assertStringContainsString( 'data-cueflag-chapters="none"', $html );
		$this->assertStringNotContainsString( 'cueflag-search', $html );
		$this->assertStringNotContainsString( '<cueflag-transcript', $html );
		[ , $config ] = $this->controller( $html );
		$this->assertTrue( $config['live'] );
		$this->assertFalse( $config['backToStart'] );
		$this->assertSame( array(), $config['chapters'] );
	}

	/** The markup without what differs per render: the salted uid and sealed references. */
	private function steady( string $html ): string {
		return (string) preg_replace( array( '/cm[a-z0-9]{6}-/', '/"ref":"[^"]*"/' ), array( 'cmX-', '"ref":"R"' ), $html );
	}

	public function test_nothing_but_live_means_live(): void {
		Render::reset();
		$base = $this->steady( $this->render( array( 'back_to_start' => 'on' ) ) );
		foreach ( array( 'vod', '', 'other', 'on-demand', 'liv', true, array( 'live' ), null ) as $mode ) {
			Render::reset();
			$html = $this->steady( $this->render( array( 'mode' => $mode ) + array( 'back_to_start' => 'on' ) ) );
			$this->assertSame( $base, $html, var_export( $mode, true ) );
		}
		$this->assertStringNotContainsString( 'live', preg_replace( '#"label":"[^"]*"#', '', $base ) ?? '' );
		$this->assertStringContainsString( '<video-player', $base );
		$this->assertStringContainsString( '<cueflag-chapters', $base );
		$this->assertStringContainsString( 'media-time-slider', $base );
		$this->assertStringContainsString( 'data-cueflag-chapters="', $base );
		$this->assertStringNotContainsString( 'data-cueflag-mode', $base );
		$this->assertStringNotContainsString( 'stream-type', $base );
		$this->assertArrayNotHasKey( 'live', $this->controller( $base )[1] );
	}

	public function test_live_mode_gives_a_signed_player_a_live_reference_and_tokens(): void {
		$this->with_signer();
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing(
			static fn( $allowed, $r, $uid, $purpose ) => $r->signed && $r->live ? true : $allowed
		);
		$before = time();
		$html   = $this->render( array( 'signed' => true, 'mode' => 'live' ) );
		[ , $config ] = $this->controller( $html );
		$signed       = $config['signed'];
		$this->assertTrue( $config['live'] );
		$this->assertSame( 21600, $signed['ttl'] );
		$this->assertGreaterThanOrEqual( $before + 21600, $signed['exp'] );
		$this->assertSame( '', $signed['tokens']['storyboard'] );
		$this->assertNotSame( '', $signed['tokens']['video'] );
		$this->assertSame( 1, \Cueflag\Ref::open( $signed['ref'] )['l'] );
		$this->assertMatchesRegularExpression( '#<mux-video [^>]*\bstream-type="live"[^>]*data-cueflag-signed#', $html );
	}

	// ---- progress and resume (Phase 2, Task 4) ------------------------------------------------------

	/** get_option(): the progress table installed (or not), no saved settings otherwise. */
	private function progress_table( bool $ready = true, array $settings = array() ): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => match ( $name ) {
			'cueflag_db_version' => $ready ? '2' : false,
			'cueflag_settings'   => $settings,
			default              => $default,
		} );
	}

	private function member( int $user = 5 ): void {
		Functions\when( 'get_current_user_id' )->justReturn( $user );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'user_can' )->justReturn( true );
	}

	private function progress_config( string $html ): ?array {
		return $this->controller( $html )[1]['progress'] ?? null;
	}

	public function test_a_member_s_player_carries_its_progress_endpoint_reference_and_keys(): void {
		$this->progress_table();
		$this->member();
		$progress = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) );
		$this->assertSame( array( 'endpoint', 'ref', 'nonce', 'account', 'site', 'i18n' ), array_keys( $progress ) );
		$this->assertSame( '/wp-json/cueflag/v1/progress/', $progress['endpoint'] );
		$this->assertSame( 'n0nce', $progress['nonce'] );
		$this->assertSame( substr( hash_hmac( 'sha256', 'progress|5', 'salt' ), 0, 16 ), $progress['account'] );
		$this->assertSame( substr( md5( 'https://site.test/' ), 0, 8 ), $progress['site'] );
		$claims = \Cueflag\Ref::open( $progress['ref'] );
		$this->assertSame( array( 'mux:SiHX00Vwg02X', 10, 5, 0 ), array( $claims['m'], $claims['p'], $claims['u'], $claims['l'] ) );
		$this->assertStringNotContainsString( '"5"', $progress['account'] ); // never the user ID
	}

	public function test_a_member_s_reference_is_minted_for_progress_even_without_search(): void {
		$this->progress_table();
		$this->member();
		$html = $this->render( array( 'search' => 'off', 'transcript_below' => 'off', 'mux_data' => 'off' ) );
		$this->assertStringNotContainsString( '<cueflag-search', $html );
		$this->assertSame( 5, \Cueflag\Ref::open( $this->progress_config( $html )['ref'] )['u'] );
	}

	public function test_accounts_differ_per_member_and_per_site(): void {
		$this->progress_table();
		$this->member( 5 );
		$five = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['account'];
		$this->member( 6 );
		$six = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['account'];
		$this->assertNotSame( $five, $six );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $six );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://site.test/two' . $path );
		$this->assertSame( substr( md5( 'https://site.test/two/' ), 0, 8 ), $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['site'] );
	}

	public function test_a_visitor_gets_local_progress_only(): void {
		$this->progress_table();
		Functions\expect( 'wp_create_nonce' )->never();
		$progress = $this->progress_config( $this->render( array( 'search' => 'off', 'mux_data' => 'off' ) ) );
		$this->assertSame( array( 'account', 'site', 'i18n' ), array_keys( $progress ) );
		$this->assertSame( '', $progress['account'] );
		$this->assertSame( substr( md5( 'https://site.test/' ), 0, 8 ), $progress['site'] );
	}

	public function test_the_resume_chip_strings_come_from_php_for_members_and_visitors(): void {
		$this->progress_table();
		$expected = array( 'resumed' => 'Resumed at %s', 'startOver' => 'Start over' );
		$this->assertSame( $expected, $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['i18n'] ); // a visitor
		$this->member();
		$this->assertSame( $expected, $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['i18n'] ); // a member
		$this->progress_table( false );
		$this->assertSame( $expected, $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['i18n'] ); // a member, local only
	}

	public function test_the_resume_time_placeholder_is_printed_in_the_config(): void {
		$this->progress_table();
		$html = $this->render( array( 'mux_data' => 'off' ) );
		$this->assertStringContainsString( 'Resumed at %s', $html );
	}

	public function test_without_the_table_a_member_keeps_progress_locally(): void {
		$this->progress_table( false );
		$this->member();
		$html     = $this->render( array( 'search' => 'off', 'transcript_below' => 'off', 'mux_data' => 'off' ) );
		$progress = $this->progress_config( $html );
		$this->assertSame( array( 'account', 'site', 'i18n' ), array_keys( $progress ) );
		$this->assertStringNotContainsString( '"ref"', $html ); // nothing minted for it
	}

	public function test_a_member_whose_history_is_off_keeps_progress_in_their_browser_under_another_key(): void {
		$this->progress_table();
		$this->member( 5 );
		$on = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) )['account'];
		Functions\when( 'get_user_meta' )->alias( static fn( $u, $k ) => 'cueflag_history' === $k ? 'off' : '' );
		$progress = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) );
		$this->assertSame( array( 'account', 'site', 'i18n' ), array_keys( $progress ) ); // nothing to send it with
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $progress['account'] );
		$this->assertNotSame( $on, $progress['account'] ); // or it would be sent once history is on again
		// Not even for something that counts the seconds watched.
		Filters\expectApplied( 'cueflag_progress_required' )->never();
		$this->assertNull( $this->progress_config( $this->render( array( 'resume' => 'off', 'mux_data' => 'off' ) ) ) );
	}

	public function test_no_progress_for_live_or_with_resume_off(): void {
		$this->progress_table();
		$this->member();
		$this->assertNull( $this->progress_config( $this->render( array( 'mode' => 'live', 'mux_data' => 'off' ) ) ) );
		$this->assertNull( $this->progress_config( $this->render( array( 'resume' => 'off', 'mux_data' => 'off' ) ) ) );
		$this->progress_table( true, array( 'resume' => false ) );
		$this->assertNull( $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
		$this->assertNotNull( $this->progress_config( $this->render( array( 'resume' => 'on', 'mux_data' => 'off' ) ) ) ); // the per-player override
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->progress_table();
		$this->assertNull( $this->progress_config( $this->render( array( 'mode' => 'live', 'mux_data' => 'off' ) ) ) );
	}

	// Resume off, but an integration needs the seconds watched (a FluentCommunity lesson's required
	// video in seconds mode): the server half runs, resume doesn't.

	public function test_resume_off_but_progress_required_tracks_on_the_server_without_resume(): void {
		$this->progress_table( true, array( 'resume' => false ) );
		$this->member();
		$asked = array();
		Filters\expectApplied( 'cueflag_progress_required' )->andReturnUsing(
			static function ( $required, $resource, $args ) use ( &$asked ) {
				$asked[] = array( $required, $resource->media, $args['playback_id'] ?? null );
				return true;
			}
		);
		$progress = $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) );
		$this->assertSame( array( 'endpoint', 'ref', 'nonce', 'account', 'site', 'i18n', 'resume' ), array_keys( $progress ) );
		$this->assertFalse( $progress['resume'] );
		$this->assertSame( 5, \Cueflag\Ref::open( $progress['ref'] )['u'] );
		$this->assertSame( false, $asked[0][0], 'asked with false' );
		$this->assertMatchesRegularExpression( '/^mux:/', $asked[0][1] );
		// The per-player override too.
		$this->progress_table();
		$this->assertFalse( $this->progress_config( $this->render( array( 'resume' => 'off', 'mux_data' => 'off' ) ) )['resume'] );
	}

	public function test_resume_off_and_not_required_gives_no_progress_as_before(): void {
		$this->progress_table( true, array( 'resume' => false ) );
		$this->member();
		Filters\expectApplied( 'cueflag_progress_required' )->andReturn( false );
		$this->assertNull( $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
	}

	public function test_progress_required_needs_a_member_the_table_and_on_demand_video(): void {
		$this->progress_table( true, array( 'resume' => false ) );
		Filters\expectApplied( 'cueflag_progress_required' )->andReturn( true );
		// A visitor: never (their progress is local only, and resume is off).
		$this->assertNull( $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
		$this->member();
		$this->assertNull( $this->progress_config( $this->render( array( 'mode' => 'live', 'mux_data' => 'off' ) ) ) );
		$this->progress_table( false, array( 'resume' => false ) );
		$this->assertNull( $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ), 'no table: nothing to track into' );
	}

	public function test_a_truthy_non_true_answer_does_not_require_progress(): void {
		$this->progress_table( true, array( 'resume' => false ) );
		$this->member();
		Filters\expectApplied( 'cueflag_progress_required' )->andReturn( 'yes' );
		$this->assertNull( $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
	}

	public function test_with_resume_on_the_config_has_no_resume_key(): void {
		$this->progress_table();
		$this->member();
		$this->assertArrayNotHasKey( 'resume', $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_member_render_with_progress_still_skips_page_caches(): void {
		$this->progress_table();
		$this->member();
		$this->assertArrayHasKey( 'ref', $this->progress_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	// ---- the sticky mini player (Phase 2, Task 11) --------------------------------------------------

	private function sticky_config( string $html ): ?array {
		return $this->controller( $html )[1]['sticky'] ?? null;
	}

	public function test_sticky_is_on_by_default_with_the_wrapper_attribute_and_the_title_bar_strings(): void {
		$html = $this->render( array( 'mux_data' => 'off' ) );
		$this->assertStringContainsString( ' data-cueflag-sticky', $this->wrapper_tag( $html ) );
		$this->assertSame( array( 'i18n' => array( 'back' => 'Back to video', 'close' => 'Close mini player' ) ), $this->sticky_config( $html ) );
	}

	public function test_the_title_bar_strings_are_translated(): void {
		Functions\when( '__' )->alias( static fn( $text ) => 'x:' . $text );
		$config = $this->sticky_config( $this->render( array( 'mux_data' => 'off' ) ) );
		$this->assertSame( array( 'back' => 'x:Back to video', 'close' => 'x:Close mini player' ), $config['i18n'] );
	}

	public function test_sticky_off_prints_neither_the_attribute_nor_the_config(): void {
		$html = $this->render( array( 'sticky' => 'off', 'mux_data' => 'off' ) );
		$this->assertStringNotContainsString( 'data-cueflag-sticky', $html );
		$this->assertNull( $this->sticky_config( $html ) );
		Functions\when( 'get_option' )->justReturn( array( 'sticky' => false ) );
		$this->assertNull( $this->sticky_config( $this->render( array( 'mux_data' => 'off' ) ) ) );
	}

	public function test_a_per_player_override_turns_sticky_on_where_the_site_has_it_off(): void {
		Functions\when( 'get_option' )->justReturn( array( 'sticky' => false ) );
		$html = $this->render( array( 'sticky' => 'on', 'mux_data' => 'off' ) );
		$this->assertStringContainsString( ' data-cueflag-sticky', $this->wrapper_tag( $html ) );
		$this->assertNotNull( $this->sticky_config( $html ) );
	}

	public function test_a_live_player_can_be_sticky_too(): void {
		$html = $this->render( array( 'mode' => 'live', 'mux_data' => 'off' ) );
		$this->assertStringContainsString( ' data-cueflag-sticky', $this->wrapper_tag( $html ) );
		$this->assertStringContainsString( ' data-cueflag-mode="live"', $this->wrapper_tag( $html ) );
	}

	// Dynamic content (Fields). Values and permissions are FieldsTest's; here, what the page gets.

	/** Post 10's fields. */
	private function fields( array $meta ): void {
		Functions\when( 'is_protected_meta' )->justReturn( false );
		Functions\when( 'get_field_object' )->justReturn( false ); // see FieldsTest::setUp()
		Functions\when( 'acf_get_field' )->justReturn( false );
		Functions\when( 'acf_is_field_key' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => 10 === $id ? $meta[ $key ] ?? '' : '' );
	}

	public function test_a_player_from_fields(): void {
		$this->fields( array( 'video' => 'FieldVideo123', 'heading' => 'A "B" [cueflag] <script>', 'points' => "0:00 One\n1:00 Two" ) );
		$html = Render::player( array( 'title_display' => 'custom', 'fields_trusted' => true, 'fields' => array( 'playback_id' => 'video', 'title' => 'heading', 'chapters' => 'points' ) ) );
		$this->assertStringContainsString( 'src="https://stream.mux.com/FieldVideo123.m3u8"', $html );
		$this->assertStringContainsString( 'data-cueflag-chapters="explicit"', $html );
		$this->assertStringNotContainsString( '[cueflag]', $html );
		$this->assertStringNotContainsString( '<script>', str_replace( '<script type', '', $html ) );
	}

	public function test_a_post_with_no_video_shows_nothing_and_loads_nothing(): void {
		$this->fields( array() );
		Functions\expect( 'wp_enqueue_script_module' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		$args = array( 'fields_trusted' => true, 'fields' => array( 'playback_id' => 'video' ) );
		$this->assertSame( '', Render::player( $args ) );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = 0 ) => 'edit_post' === $cap && 10 === $id );
		$this->assertStringContainsString( 'this post has no video', Render::player( $args ) );
		$this->assertStringContainsString( 'cueflag-error', Render::player( $args ) );
	}

	public function test_a_field_that_is_not_a_video_is_still_an_error(): void {
		$this->fields( array( 'video' => 'not a video' ) );
		$this->assertStringContainsString( 'unavailable', Render::player( array( 'fields_trusted' => true, 'fields' => array( 'playback_id' => 'video' ) ) ) );
	}

	public function test_a_default_video_plays_when_the_field_is_empty(): void {
		$this->fields( array() );
		$html = Render::player( array( 'playback_id' => 'ComingSoon1', 'fields_trusted' => true, 'fields' => array( 'playback_id' => 'video' ) ) );
		$this->assertStringContainsString( 'src="https://stream.mux.com/ComingSoon1.m3u8"', $html );
	}

	public function test_fields_are_read_before_cueflag_resolve_media(): void {
		$this->fields( array( 'video' => 'FieldVideo123' ) );
		Filters\expectApplied( 'cueflag_resolve_media' )->once()->andReturnUsing( function ( array $args ): array {
			$this->assertSame( 'FieldVideo123', $args['playback_id'] );
			return $args;
		} );
		Render::player( array( 'fields_trusted' => true, 'fields' => array( 'playback_id' => 'video' ) ) );
	}

	public function test_a_transcript_with_an_empty_field_prints_nothing(): void {
		$this->fields( array() );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertSame( '', Render::transcript( array( 'fields_trusted' => true, 'fields' => array( 'transcript' => 'file' ) ) ) );
		$this->assertStringContainsString( 'cueflag-error', Render::transcript( array() ) ); // no field named: a mistake
	}

	// ---- videos that aren't on Mux ----------------------------------------------------------------

	private const FILE  = 'https://media.example.com/talk.mp4';
	private const BUNNY = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';

	private function bunny_url(): string {
		return 'https://vz-1.b-cdn.net/' . self::BUNNY . '/playlist.m3u8';
	}

	private function config( string $html ): array {
		return $this->controller( $html )[1];
	}

	public function test_the_viewer_s_choices_are_remembered_unless_the_site_says_no(): void {
		$this->assertTrue( $this->config( $this->render( array() ) )['remember'] );
		$this->assertTrue( $this->config( $this->render( array( 'remember' => 'off' ) ) )['remember'] ); // no player's own choice
		$this->assertArrayNotHasKey( 'remember', $this->config( $this->render( array( 'mode' => 'live' ) ) ) );
		Functions\when( 'get_option' )->justReturn( array( 'remember' => false ) );
		$this->assertArrayNotHasKey( 'remember', $this->config( $this->render( array() ) ) );
	}

	public function test_a_file_is_a_plain_video(): void {
		$html = $this->render( array( 'playback_id' => self::FILE . '?a=1&b=2' ) );
		$this->assertSame( 1, preg_match( '#<video src="([^"]*)"([^>]*)></video>#', $html, $m ) );
		$this->assertSame( self::FILE . '?a=1&b=2', html_entity_decode( $m[1] ) );
		$this->assertStringContainsString( ' playsinline preload="none"', $m[2] );
		$this->assertStringNotContainsString( 'crossorigin', $m[2] ); // a host without CORS headers still plays
		foreach ( array( 'mux-video', 'hlsjs-video', 'mux.com', '--cueflag-poster', ' poster=', 'cueflag-mux-data' ) as $none ) {
			$this->assertStringNotContainsString( $none, $html, $none );
		}
		$this->assertStringContainsString( 'cueflag-chapters', $html );
	}

	public function test_hls_elsewhere_and_bunny(): void {
		$html = $this->render( array( 'playback_id' => 'https://media.example.com/live/index.m3u8' ) );
		$this->assertStringContainsString( '<hlsjs-video src="https://media.example.com/live/index.m3u8" playsinline crossorigin="anonymous" preload="none"></hlsjs-video>', $html );
		$html = $this->render( array( 'playback_id' => $this->bunny_url() ) );
		$this->assertStringContainsString( '<hlsjs-video src="' . $this->bunny_url() . '"', $html );
		$poster = 'https://vz-1.b-cdn.net/' . self::BUNNY . '/thumbnail.jpg';
		$this->assertStringContainsString( ' poster="' . $poster . '"', $this->player_tag( $html ) );
		$this->assertSame( 'cueflag-eb1c4f77', $this->wrapper_id( $html ) );
		$own = $this->player_tag( $this->render( array( 'playback_id' => $this->bunny_url(), 'poster' => 'https://x.test/p.jpg' ) ) );
		$this->assertStringContainsString( ' poster="https://x.test/p.jpg"', $own );
		$this->assertStringNotContainsString( $poster, $own );
	}

	public function test_signed_and_mux_data_mean_nothing_elsewhere(): void {
		Filters\expectApplied( 'cueflag_mux_data_enabled' )->never();
		$html = $this->render( array( 'playback_id' => self::FILE, 'signed' => 'on', 'mux_data' => 'on' ) );
		$this->assertStringContainsString( '<video src="' . self::FILE . '"', $html );
		$this->assertArrayNotHasKey( 'signed', $this->config( $html ) );
	}

	public function test_a_bunny_embed_link_needs_the_zone(): void {
		$embed = array( 'playback_id' => 'https://iframe.mediadelivery.net/embed/7/' . self::BUNNY );
		$this->assertStringContainsString( 'cueflag-unavailable', $this->render( $embed ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertStringContainsString( 'Settings → Cueflag → Other sources', $this->render( $embed ) );
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		$this->assertStringContainsString( '<hlsjs-video src="' . $this->bunny_url() . '"', $this->render( $embed ) );
	}

	private function private_library(): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Filters\expectApplied( 'cueflag_bunny_signer' )->andReturn( new \Cueflag\Bunny\Signer( 'fake-bunny-token-key-0123456789ab' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_private_bunny_video_plays_with_a_token_and_prints_no_bare_address(): void {
		$this->private_library();
		$html = $this->render( array( 'playback_id' => $this->bunny_url() ) );
		$this->assertStringContainsString( '<hlsjs-video playsinline crossorigin="anonymous" preload="none" data-cueflag-signed></hlsjs-video>', $html );
		$signed = $this->config( $html )['signed'];
		$this->assertSame( array( 'bunny', 'vz-1/' . self::BUNNY ), array( $signed['provider'], $signed['playbackId'] ) );
		$this->assertStringStartsWith( 'bcdn_token=HS256-', $signed['tokens']['video'] );
		$this->assertStringEndsWith( '&expires=' . $signed['exp'], $signed['tokens']['video'] );
		$this->assertSame( 1, \Cueflag\Ref::open( $signed['ref'] )['s'] );
		// Every address of the library in the page carries the token: the poster.
		$text = html_entity_decode( $html );
		$this->assertStringNotContainsString( 'b-cdn.net/' . self::BUNNY, $text );
		$this->assertStringContainsString( 'https://vz-1.b-cdn.net/' . $signed['tokens']['video'] . '/' . self::BUNNY . '/thumbnail.jpg', $text );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_refused_viewer_gets_nothing_of_a_private_bunny_video(): void {
		$this->private_library();
		$this->refuse_signed();
		foreach ( array( '', 'https://vz-1.b-cdn.net/' . self::BUNNY . '/thumbnail.jpg' ) as $poster ) {
			$html = $this->render( array( 'playback_id' => $this->bunny_url(), 'poster' => $poster ) );
			$this->assertStringNotContainsString( 'b-cdn.net', $html );
			$this->assertStringNotContainsString( 'bcdn_token', $html );
			$this->assertStringNotContainsString( 'cueflag-controller', $html );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_private_bunny_video_whose_key_fails_is_unavailable_never_bare(): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'set_transient' )->justReturn( true );
		ini_set( 'error_log', '/dev/null' ); // this process only: BunnySignerTest reads what is logged
		Filters\expectApplied( 'cueflag_bunny_signer' )->andThrow( new \RuntimeException( 'x' ) );
		$html = $this->render( array( 'playback_id' => $this->bunny_url() ) );
		$this->assertSame( '<div class="cueflag cueflag-unavailable" role="note">This video is unavailable.</div>', $html );
		Functions\when( 'current_user_can' )->justReturn( true );
		$html = $this->render( array( 'playback_id' => $this->bunny_url() ) );
		$this->assertStringContainsString( 'its links can’t be signed', $html );
		$this->assertStringNotContainsString( 'b-cdn.net', $html );
	}

	/** The library's title isn't known yet: that page must not be cached, even when the player has its own chapters. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_page_waiting_for_a_bunny_title_is_not_cached(): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1', 'bunny_library' => '7' ) );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( time() ); // asked for already, and cron is late
		Filters\expectApplied( 'cueflag_bunny_credentials' )->andReturn( new \Cueflag\Bunny\Credentials( '7', 'fake-bunny-api-key-0123456789abcdef' ) );
		$args = array( 'playback_id' => $this->bunny_url(), 'chapters' => array( array( 'time' => '0:00', 'title' => 'One' ) ) );
		$this->render( $args + array( 'title_display' => 'hide' ) );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ), 'nothing of the library is on this page' );
		$this->render( $args + array( 'title_display' => 'mux' ) );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) );
	}

	public function test_the_captions_track_has_a_reference_of_its_own(): void {
		$this->transcript_env();
		$this->assertArrayNotHasKey( 'captionsTrack', $this->config( $this->render( array( 'captions' => '12' ) ) ) ); // Mux: the stream has them
		$this->assertArrayNotHasKey( 'captionsTrack', $this->config( $this->render( array( 'playback_id' => self::FILE ) ) ) ); // none anywhere
		$track = $this->config( $this->render( array( 'playback_id' => self::FILE, 'captions' => '12', 'transcript' => 'https://media.example.com/t.json' ) ) )['captionsTrack'];
		$this->assertSame( array( '/wp-json/cueflag/v1/cues/', 'Captions', true ), array( $track['endpoint'], $track['label'], $track['own'] ) );
		$this->assertArrayNotHasKey( 'nonce', $track );
		$claims = \Cueflag\Ref::open( $track['ref'] );
		$this->assertSame( array( '', 'a:12', 10 ), array( $claims['t'], $claims['c'], $claims['p'] ) ); // no transcript: the captions answer
		$this->assertStringStartsWith( 'file:', $claims['m'] );
		$bunny = $this->config( $this->render( array( 'playback_id' => $this->bunny_url() ) ) )['captionsTrack'];
		$this->assertFalse( $bunny['own'] );
		$live = $this->config( $this->render( array( 'playback_id' => 'https://media.example.com/live.m3u8', 'captions' => '12', 'mode' => 'live' ) ) );
		$this->assertArrayNotHasKey( 'captionsTrack', $live );
	}

	public function test_no_search_button_for_a_file_with_no_words(): void {
		$this->transcript_env();
		$this->assertStringNotContainsString( '<cueflag-search', $this->render( array( 'playback_id' => self::FILE ) ) );
		$this->assertStringNotContainsString( '<cueflag-search', $this->render( array( 'playback_id' => self::FILE, 'transcript' => 'captions' ) ) );
		foreach ( array( array( 'captions' => '12' ), array( 'transcript' => 'https://media.example.com/t.json' ), array( 'playback_id' => $this->bunny_url() ), array( 'playback_id' => 'SiHX00Vwg02X' ) ) as $args ) {
			$this->assertStringContainsString( '<cueflag-search', $this->render( $args + array( 'playback_id' => self::FILE ) ) );
		}
	}

	public function test_a_signed_transcript_stays_signed_beside_a_file(): void {
		$this->transcript_env();
		$sealed = fn( array $args ): int => \Cueflag\Ref::open( $this->transcript_config( Render::transcript( $args + array( 'src' => 'https://media.example.com/t.json', 'playback_id' => self::FILE ) ) )['ref'] )['s'] ?? 0;
		$this->assertSame( 1, $sealed( array( 'signed' => 'on' ) ) );
		$this->assertSame( 0, $sealed( array() ) );
	}
}
