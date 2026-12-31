<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Embed;
use Cueflag\Fetch;
use Cueflag\Media;
use Cueflag\Render;
use Cueflag\Resolver;

/** YouTube and Vimeo videos: what is asked of them, and what is printed. Nothing leaves the machine. */
final class EmbedTest extends TestCase {
	private const YOUTUBE = 'https://www.youtube.com/watch?v=aqz-KE-bpKQ';
	private const VIMEO   = 'https://vimeo.com/76979871';
	private const PICTURE = 'https://i.vimeocdn.com/video/452001751-d_1280?region=us';

	/** @var array<string, mixed> */
	private array $store = array();
	/** @var array<string, int> */
	private array $ttl = array();
	/** @var list<array> */
	private array $events = array();
	/** @var list<string> */
	private array $asked = array();
	private array $settings = array();
	private int $no_store = 0;

	protected function setUp(): void {
		parent::setUp();
		Render::reset();
		$this->stub_player_context();
		Functions\when( 'get_option' )->alias( fn( $name ) => 'cueflag_settings' === $name ? $this->settings : false );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias( function ( $k, $v, $ttl = 0 ) {
			$this->assertLessThanOrEqual( 172, strlen( $k ) );
			$this->store[ $k ] = $v;
			$this->ttl[ $k ]   = $ttl;
			return true;
		} );
		Functions\when( 'delete_transient' )->alias( function ( $k ) {
			unset( $this->store[ $k ] );
			return true;
		} );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->alias( function ( ...$event ) {
			$this->events[] = $event;
			return true;
		} );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( $s ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'baseurl' => 'https://site.test/wp-content/uploads', 'basedir' => '/tmp' ) );
		Functions\when( 'nocache_headers' )->alias( function () {
			++$this->no_store;
		} );
		$this->answer( 200, array( 'title' => 'Big <b>Buck</b> Bunny', 'account_type' => 'enterprise', 'duration' => 62, 'thumbnail_url' => self::PICTURE ) );
	}

	private function answer( int $status, array|string $body ): void {
		Fetch::$fake = function ( string $url ) use ( $status, $body ): array {
			$this->asked[] = $url;
			return array( 'ok' => 200 === $status, 'status' => $status, 'body' => is_array( $body ) ? (string) json_encode( $body ) : $body, 'error' => 200 === $status ? '' : 'http_' . $status );
		};
	}

	/** Runs the lookups scheduled so far, as cron would. */
	private function cron(): void {
		foreach ( array_splice( $this->events, 0 ) as [ , $hook, $args ] ) {
			$this->assertSame( Embed::HOOK, $hook );
			Embed::scheduled( ...$args );
		}
	}

	private function render( string $link, array $args = array() ): string {
		return Render::player( $args + array( 'playback_id' => $link ) );
	}

	private function config( string $html ): array {
		$this->assertSame( 1, preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#s', $html, $m ) );
		return json_decode( $m[1], true );
	}

	public function test_a_render_asks_nobody_and_schedules_one_lookup(): void {
		$media = Resolver::resolve( array( 'playback_id' => self::VIMEO . '/0a1b2c3d4e' ) );
		$this->assertTrue( Embed::pending( $media ) );
		$this->assertNull( Embed::known( $media->key(), $media->src ) );
		$this->assertSame( array(), $this->asked );
		$this->assertSame( array( array( Embed::HOOK, array( self::VIMEO . '/0a1b2c3d4e' ) ) ), array_map( static fn( $e ) => array_slice( $e, 1 ), $this->events ) );
		$this->cron();
		$this->assertSame( array( 'https://vimeo.com/api/oembed.json?width=1280&url=https%3A%2F%2Fvimeo.com%2F76979871%2F0a1b2c3d4e' ), $this->asked );
		$this->assertFalse( Embed::pending( $media ) );
		$this->assertSame( array( 'title' => 'Big Buck Bunny', 'thumbnail' => self::PICTURE, 'length' => 62, 'controls' => true ), Embed::known( 'vimeo:76979871' ), 'by its key alone, as the progress list asks' );
		$this->assertLessThanOrEqual( 30 * DAY_IN_SECONDS, max( $this->ttl ) );
	}

	public function test_only_youtube_and_vimeo_addresses_are_looked_up(): void {
		foreach ( array( null, 7, 'https://example.com/a.mp4', self::YOUTUBE, 'https://vimeo.com/76979871?x=1', 'http://localhost/' ) as $src ) {
			Embed::scheduled( $src ); // a watch link isn't what known() schedules
		}
		$this->assertSame( array(), $this->asked );
		$this->assertNull( Embed::known( 'mux:abc' ) );
		$this->assertNull( Embed::known( "youtube:aqz-KE-bpKQ\n" ) );
		$this->assertSame( array(), $this->events );
		Embed::scheduled( 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ' );
		$this->assertSame( array( 'https://www.youtube.com/oembed?format=json&url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3Daqz-KE-bpKQ' ), $this->asked );
		$this->assertSame( array( 'title' => 'Big Buck Bunny', 'thumbnail' => '', 'length' => 62, 'controls' => false ), Embed::known( 'youtube:aqz-KE-bpKQ' ) );
	}

	public function test_a_failure_keeps_the_last_good_answer_and_a_missing_video_doesnt(): void {
		Embed::scheduled( self::VIMEO );
		unset( $this->store['cueflag_embed_vimeo_76979871'] );
		$this->answer( 500, '' );
		Embed::scheduled( self::VIMEO );
		$this->assertSame( 'Big Buck Bunny', Embed::known( 'vimeo:76979871' )['title'] );
		unset( $this->store['cueflag_embed_vimeo_76979871'] );
		$this->answer( 404, '' );
		Embed::scheduled( self::VIMEO );
		$this->assertNull( Embed::known( 'vimeo:76979871' ) );
		$this->assertFalse( Embed::pending( Resolver::resolve( array( 'playback_id' => self::VIMEO ) ) ) );
		$this->assertTrue( Embed::pending( Resolver::resolve( array( 'playback_id' => self::VIMEO . '/0a1b2c3d4e' ) ) ), 'not found without its hash says nothing about it with one' );
	}

	/** Its code is in the address, not in the key progress and lessons know it by. */
	public function test_an_unlisted_video_keeps_what_is_known_once_the_answer_is_a_day_old(): void {
		Embed::scheduled( self::VIMEO . '/0a1b2c3d4e' );
		unset( $this->store['cueflag_embed_vimeo_76979871'] );
		$this->assertSame( 610, Embed::progress_duration( null, 'vimeo:76979871' ) );
		$this->assertSame( array(), $this->events, 'the key alone asks nothing' );
		$this->answer( 404, '' );
		Embed::scheduled( self::VIMEO ); // a page that links it without its code
		$media = Resolver::resolve( array( 'playback_id' => self::VIMEO . '/0a1b2c3d4e' ) );
		$this->assertTrue( Embed::known( $media->key(), $media->src )['controls'] );
		$this->assertCount( 1, $this->events );
	}

	public function test_a_lookup_that_failed_is_no_answer_for_a_page_cache_to_keep(): void {
		$media = Resolver::resolve( array( 'playback_id' => self::VIMEO ) );
		$this->answer( 503, '' );
		Embed::scheduled( $media->src );
		$this->assertTrue( Embed::pending( $media ) );
		$this->assertSame( array(), $this->events, 'but it isn’t asked again at once' );
	}

	public function test_a_chapter_title_never_runs_as_a_shortcode(): void {
		$html = $this->render( self::YOUTUBE, array( 'chapters' => array( array( 'time' => '0:00', 'title' => 'Hi [gallery ids="1"] there' ) ) ) );
		$this->assertStringNotContainsString( '[gallery', $html );
		$this->assertStringContainsString( 'Hi &#091;gallery ids=', $html );
	}

	public function test_a_strange_answer_is_a_failure_and_a_strange_picture_is_none(): void {
		$this->answer( 200, '<html>' );
		Embed::scheduled( self::VIMEO );
		$this->assertNull( Embed::known( 'vimeo:76979871' ) );
		$this->store = array();
		$this->answer( 200, array( 'title' => 'T', 'thumbnail_url' => 'https://evil.example/x.jpg', 'duration' => 'x', 'account_type' => array() ) );
		Embed::scheduled( self::VIMEO );
		$this->assertSame( array( 'title' => 'T', 'thumbnail' => '', 'length' => null, 'controls' => false ), Embed::known( 'vimeo:76979871' ) );
	}

	public function test_a_vimeo_videos_length_beats_the_players_less_a_second(): void {
		$this->assertSame( 5, Embed::progress_duration( 5, 'vimeo:76979871' ) );
		Embed::scheduled( self::VIMEO );
		$this->assertSame( 610, Embed::progress_duration( 5, 'vimeo:76979871' ) );
		$this->assertSame( 5, Embed::progress_duration( 5, 'youtube:aqz-KE-bpKQ' ) );
		$this->assertSame( 5, Embed::progress_duration( 5, 'mux:abc' ) );
	}

	/** YouTube's rules: nothing in front of any part of its player. */
	public function test_a_youtube_player_has_nothing_over_it(): void {
		$html = $this->render( self::YOUTUBE, array(
			'title' => 'Ours & <theirs>', 'title_display' => 'custom', 'autoplay' => 'on', 'sticky' => 'on', 'search' => 'on', 'mode' => 'live',
			'transcript' => 'https://media.example.com/t.vtt', 'captions' => 'https://media.example.com/c.vtt',
			'chapters' => array( array( 'time' => '0:00', 'title' => 'Start' ), array( 'time' => '1:05', 'title' => 'A &amp; B' ) ),
		) );
		$this->assertStringContainsString( '<youtube-video src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ" playsinline preload="none" referrerpolicy="strict-origin-when-cross-origin"></youtube-video>', $html );
		$this->assertStringContainsString( ' data-cueflag-media="youtube:aqz-KE-bpKQ"', $html );
		foreach ( array( '<media-controls', '<media-title', '<media-poster', '<media-error-dialog', 'cueflag-search', 'data-cueflag-sticky', 'mux-data', 'live-video-player', '{{' ) as $none ) {
			$this->assertStringNotContainsString( $none, $html );
		}
		$config = $this->config( $html );
		foreach ( array( 'autoplay', 'sticky', 'remember', 'captionsTrack', 'live' ) as $none ) {
			$this->assertArrayNotHasKey( $none, $config );
		}
		$this->assertFalse( $config['backToStart'] );
		$this->assertFalse( $config['captionsDefault'], 'the viewer’s own choice at YouTube stands' );
		$this->assertArrayHasKey( 'progress', $config );
		// The start button, with the title and YouTube's picture, is what goes when the player comes.
		$this->assertMatchesRegularExpression( '#<button type="button" class="cueflag-embed-start" aria-label="Play video: Ours &amp; &lt;theirs&gt;"><img class="cueflag-embed-picture" src="https://i\.ytimg\.com/vi/aqz-KE-bpKQ/hqdefault\.jpg"[^>]*><span class="cueflag-embed-title">Ours &amp; &lt;theirs&gt;</span>#', $html );
		// Chapters and the transcript come after the player, not in it.
		$after = substr( $html, (int) strpos( $html, '</video-player>' ) );
		$this->assertStringContainsString( '<nav class="cueflag-embed-chapters" aria-label="Chapters"><ol><li><cueflag-time class="cueflag-time" time="0" for="cueflag-aqz-ke-b">', $after );
		$this->assertStringContainsString( ' <span>A &amp; B</span></cueflag-time></li></ol></nav>', $after );
		$this->assertStringContainsString( '<cueflag-transcript', $after );
		$this->assertLessThan( strpos( $after, '<nav' ), strpos( $after, '<cueflag-transcript' ), 'the transcript right under the player, then the chapters' );
	}

	public function test_vimeo_gets_cueflags_controls_only_once_its_plan_is_known_to_allow_them(): void {
		$html = $this->render( self::VIMEO );
		$this->assertStringContainsString( 'cueflag-embed-start', $html );
		$this->assertStringNotContainsString( '<media-controls', $html );
		$this->assertSame( 1, $this->no_store, 'not for a page cache to keep' );
		$this->cron();
		$html = $this->render( self::VIMEO, array( 'title_display' => 'mux', 'autoplay' => 'on', 'chapters' => array( array( 'time' => 0, 'title' => 'Start' ) ) ) );
		$this->assertSame( 1, $this->no_store );
		$this->assertStringContainsString( '<vimeo-video src="' . self::VIMEO . '" playsinline preload="none"', $html );
		$this->assertStringContainsString( '<media-controls', $html );
		$this->assertStringContainsString( ' content-title="Big Buck Bunny"', $html );
		$this->assertStringContainsString( ' poster="' . self::PICTURE . '"', $html );
		$this->assertStringContainsString( ' default-playback-rates="0.5 0.75 1 1.25 1.5 1.75 2"', $html );
		$this->assertStringNotContainsString( 'cueflag-embed', $html );
		$this->assertArrayNotHasKey( 'autoplay', $this->config( $html ) );
		$this->store = array();
		$this->answer( 200, array( 'title' => 'T', 'account_type' => 'basic' ) );
		Embed::scheduled( self::VIMEO );
		$this->assertStringContainsString( 'cueflag-embed-start', $this->render( self::VIMEO ) );
	}

	public function test_without_the_thumbnail_setting_nothing_is_loaded_from_either(): void {
		$this->settings = array( 'embed_thumbnails' => false );
		$html           = $this->render( self::YOUTUBE );
		$this->assertStringNotContainsString( 'ytimg.com', $html );
		$this->assertStringNotContainsString( '<img', $html );
		Embed::scheduled( self::VIMEO );
		$this->assertStringNotContainsString( 'vimeocdn.com', $this->render( self::VIMEO ) );
		$this->assertStringContainsString( '<img class="cueflag-embed-picture" src="https://site.test/p.jpg"', $this->render( self::YOUTUBE, array( 'poster' => 'https://site.test/p.jpg' ) ) );
	}

	public function test_the_services_title_names_a_player_that_shows_none(): void {
		$this->render( self::YOUTUBE );
		$this->cron();
		$html = $this->render( self::YOUTUBE );
		$this->assertStringContainsString( 'aria-label="Play video: Big Buck Bunny"', $html );
		$this->assertStringNotContainsString( 'cueflag-embed-title', $html );
		$this->assertStringContainsString( '<span class="cueflag-embed-title">Big Buck Bunny</span>', $this->render( self::YOUTUBE, array( 'title_display' => 'mux' ) ) );
	}

	public function test_mux_and_files_are_not_embeds(): void {
		$this->assertFalse( ( new Media( 'abc', 'https://stream.mux.com/abc.m3u8' ) )->is_embed() );
		$file = Resolver::resolve( array( 'playback_id' => 'https://media.example.com/a.mp4' ) );
		$this->assertFalse( Embed::own_controls( $file ) || Embed::pending( $file ) );
		$this->assertSame( array(), $this->events );
	}
}
