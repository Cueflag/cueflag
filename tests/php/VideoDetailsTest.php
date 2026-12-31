<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Render;
use Cueflag\VideoDetails;

/** What search engines are told, through the player that is printed. */
final class VideoDetailsTest extends TestCase {
	/** @var array<string, mixed> */
	private array $settings = array();
	private int $viewer     = 0;
	private int $queried    = 10;
	private string $title   = 'Cooking &#038; <em>baking</em>';
	private string $featured = '';
	private string $excerpt = '';
	private string $password = '';
	/** What the players printed since told() was last asked. */
	private string $html = '';

	protected function setUp(): void {
		parent::setUp();
		Render::reset();
		$this->stub_player_context();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => 'cueflag_settings' === $name ? $this->settings : $default );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->viewer );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->viewer > 0 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->alias( fn() => $this->queried );
		Functions\when( 'get_post' )->justReturn( (object) array( 'ID' => 10, 'post_status' => 'publish' ) );
		Functions\when( 'post_password_required' )->justReturn( false );
		Functions\when( 'is_post_publicly_viewable' )->justReturn( true );
		Functions\when( 'get_post_modified_time' )->justReturn( 1796000000 );
		Functions\when( 'get_post_field' )->alias( fn( $field ) => 'post_password' === $field ? $this->password : '3' );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'get_the_title' )->alias( fn() => $this->title );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'get_post_time' )->justReturn( '2026-12-24T10:00:00+00:00' );
		Functions\when( 'has_excerpt' )->alias( fn() => '' !== $this->excerpt );
		Functions\when( 'get_the_excerpt' )->alias( fn() => $this->excerpt );
		Functions\when( 'get_the_post_thumbnail_url' )->alias( fn() => $this->featured );
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/talk/' );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
	}

	private function play( array $args = array() ): void {
		$this->html .= Render::player( $args + array( 'playback_id' => 'SiHX00Vwg02X', 'post_id' => 10 ) );
	}

	/** What the players printed for search engines, read back. @return list<array> */
	private function all(): array {
		preg_match_all( '#<script type="application/ld\+json"[^>]*>([^<>]*)</script>#', $this->html, $m );
		$this->html = '';
		return array_map( static fn( $json ) => json_decode( $json, true, 512, JSON_THROW_ON_ERROR ), $m[1] );
	}

	/** The only one; null for nothing. */
	private function told(): ?array {
		$all = $this->all();
		$this->assertLessThan( 2, count( $all ) );
		return $all[0] ?? null;
	}

	public function test_a_public_video_is_described(): void {
		$this->excerpt = 'About <b>bread</b> &amp; cake.';
		$this->play( array( 'chapters' => array( array( 'time' => '0:00', 'title' => 'Start' ), array( 'time' => '3:41', 'title' => 'The </script> [part]' ) ) ) );
		$this->assertSame( array(
			'@context'     => 'https://schema.org',
			'@type'        => 'VideoObject',
			'name'         => 'Cooking & baking',
			'thumbnailUrl' => 'https://image.mux.com/SiHX00Vwg02X/thumbnail.jpg',
			'uploadDate'   => '2026-12-24T10:00:00+00:00',
			'contentUrl'   => 'https://stream.mux.com/SiHX00Vwg02X.m3u8',
			'description'  => 'About bread & cake.',
			'hasPart'      => array(
				array( '@type' => 'Clip', 'name' => 'Start', 'startOffset' => 0, 'endOffset' => 221, 'url' => 'https://site.test/talk/?cueflag_t=0' ),
				array( '@type' => 'Clip', 'name' => 'The [part]', 'startOffset' => 221, 'url' => 'https://site.test/talk/?cueflag_t=221' ),
			),
		), $this->told() );
	}

	public function test_its_own_title_and_poster_come_first(): void {
		$this->play( array( 'title' => 'My talk', 'poster' => 'https://site.test/p.jpg' ) );
		$told = $this->told();
		$this->assertSame( array( 'My talk', 'https://site.test/p.jpg' ), array( $told['name'], $told['thumbnailUrl'] ) );
		$this->assertArrayNotHasKey( 'duration', $told );
		$this->assertArrayNotHasKey( 'hasPart', $told );
	}

	public function test_a_file_needs_a_picture_from_somewhere(): void {
		$file = array( 'playback_id' => 'https://cdn.test/talk.mp4' );
		$this->play( $file );
		$this->assertNull( $this->told() );
		$this->featured = 'https://site.test/featured.jpg';
		$this->play( $file );
		$this->assertSame( array( 'https://site.test/featured.jpg', 'https://cdn.test/talk.mp4' ), array_values( array_intersect_key( $this->told(), array( 'thumbnailUrl' => 1, 'contentUrl' => 1 ) ) ) );
	}

	public function test_an_embed_gives_the_services_address(): void {
		$this->play( array( 'playback_id' => 'https://youtu.be/aaaaaaaaaaa' ) );
		$told = $this->told();
		$this->assertSame( 'https://www.youtube-nocookie.com/embed/aaaaaaaaaaa', $told['embedUrl'] );
		$this->assertArrayNotHasKey( 'contentUrl', $told );
	}

	public function test_the_length_a_cache_knows_ends_the_last_chapter(): void {
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_embed_vimeo_123' === $k
			? array( 'src' => 'https://vimeo.com/123', 'data' => array( 'title' => 'T', 'thumbnail' => 'https://i.vimeocdn.com/x.jpg', 'length' => 3725, 'controls' => true ) ) : false );
		$this->play( array( 'playback_id' => 'https://vimeo.com/123', 'chapters' => array( array( 'time' => '0:00', 'title' => 'A' ), array( 'time' => '1:00:00', 'title' => 'B' ), array( 'time' => '2:00:00', 'title' => 'Past the end' ) ) ) );
		$told = $this->told();
		$this->assertSame( 'PT1H2M5S', $told['duration'] );
		$this->assertSame( array( 3600, 3725 ), array_column( $told['hasPart'], 'endOffset' ) );
	}

	/** A chapter's link opens the page's first player, and only its first page. */
	public function test_only_the_first_player_has_moments(): void {
		$chapters = array( 'chapters' => array( array( 'time' => '0:00', 'title' => 'A' ) ) );
		$this->play( $chapters );
		$this->play( $chapters + array( 'playback_id' => 'Other00Vwg02X' ) );
		$this->play( $chapters ); // an SEO plugin may have rendered the content once before
		$this->assertSame( array( true, false, true ), array_map( static fn( $told ) => isset( $told['hasPart'] ), $this->all() ) );
		VideoDetails::reset();
		$this->play( array( 'playback_id' => 'https://cdn.test/no-picture.mp4' ) ); // nothing is said about this one
		$this->play( $chapters );
		$this->assertArrayNotHasKey( 'hasPart', $this->told() );
		VideoDetails::reset();
		Functions\when( 'get_query_var' )->justReturn( 2 );
		$this->play( $chapters );
		$this->assertArrayNotHasKey( 'hasPart', $this->told() );
	}

	/** @return array<string, array{0: array, 1: ?callable}> */
	public static function untold(): array {
		return array(
			'signed'             => array( array( 'signed' => true ) ),
			'gated'              => array( array( 'gated' => true ) ),
			'scoped'             => array( array( 'scope' => 'fc_lesson:3' ) ),
			'live'               => array( array( 'mode' => 'live' ) ),
			'a member looking'   => array( array(), static function ( self $t ): void { $t->viewer = 5; } ),
			'a list of posts'    => array( array(), static function (): void { Functions\when( 'is_singular' )->justReturn( false ); } ),
			'another post'       => array( array(), static function ( self $t ): void { $t->queried = 11; } ),
			'a password'         => array( array(), static function (): void { Functions\when( 'post_password_required' )->justReturn( true ); } ),
			'a password given'   => array( array(), static function ( self $t ): void { $t->password = 'x'; } ),
			'a widget'           => array( array(), static function (): void { do_action( 'dynamic_sidebar_before', 'footer', true ); } ),
			'refused'            => array( array(), static function (): void { Filters\expectApplied( 'cueflag_can_view' )->andReturn( false ); } ),
			'the setting is off' => array( array(), static function ( self $t ): void { $t->settings = array( 'video_details' => false ); } ),
			'a filter says none' => array( array(), static function (): void { Filters\expectApplied( 'cueflag_video_details' )->andReturn( false ); } ),
			'no name'            => array( array(), static function ( self $t ): void { $t->title = ''; } ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'untold' )]
	public function test_nothing_is_said_about( array $args, ?callable $before = null ): void {
		null === $before || $before( $this );
		$this->play( $args );
		$this->assertNull( $this->told() );
	}
}
