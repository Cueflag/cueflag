<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Playlist;
use Cueflag\Render;
use Cueflag\Resolver;
use Cueflag\Shortcodes;

/** The playlist (U-14): which players are in it, how they are printed, and what the list says of each. */
final class PlaylistTest extends TestCase {
	private bool $feed = false;

	protected function setUp(): void {
		parent::setUp();
		Render::reset();
		$this->stub_player_context();
		FakeShortcodes::install();
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'enter' ), PHP_INT_MIN );
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'settle' ), PHP_INT_MAX );
		FakeShortcodes::filter( 'do_shortcode_tag', array( Context::class, 'leave' ), PHP_INT_MAX );
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_intersect_key( array_merge( $d, (array) $a ), $d ) );
		Functions\when( 'is_feed' )->alias( fn() => $this->feed );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => trim( strip_tags( $s ) ) );
		Functions\when( 'force_balance_tags' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'baseurl' => 'https://site.test/wp-content/uploads', 'basedir' => '/tmp' ) );
		Shortcodes::register();
		add_shortcode( Block::SLOT, array( Block::class, 'slot' ) );
	}

	private static function file( string $name, string $more = '' ): string {
		return "[cueflag src=\"https://media.example.com/$name.mp4\" title=\"$name\" id=\"$name\"$more /]";
	}

	private static function key( string $name ): string {
		return Resolver::media_key( array( 'src' => "https://media.example.com/$name.mp4" ) );
	}

	/** @return list<string> the names in the list, in order */
	private static function names( string $html ): array {
		preg_match_all( '#<span class="cueflag-playlist-name">(.*?)</span>#', $html, $m );
		return $m[1];
	}

	public function test_the_first_player_is_in_the_page_and_the_others_wait_in_templates(): void {
		$html = do_shortcode( "[cueflag_playlist title=\"The <b>course</b>\"]<br />\n" . self::file( 'one' ) . "<br />\n" . self::file( 'two' ) . self::file( 'three' ) . '[/cueflag_playlist]' );
		$this->assertStringStartsWith( '<div><cueflag-playlist class="cueflag-playlist" role="group" aria-label="The course" data-count="%1$s of %2$s" data-next>', $html );
		$this->assertSame( 1, preg_match( '#<div class="cueflag-playlist-item"><div class="cueflag" id="one"#', $html ) );
		$this->assertSame( 2, substr_count( $html, '<div class="cueflag-playlist-item" hidden><template><div class="cueflag" id="' ) );
		$this->assertSame( 2, substr_count( $html, '</template></div>' ) );
		$this->assertSame( array( 'one', 'two', 'three' ), self::names( $html ) );
		$this->assertSame( 1, substr_count( $html, 'aria-current="true"' ) );
		$this->assertStringContainsString( ' data-player="two" data-media="' . self::key( 'two' ) . '"', $html );
		$this->assertStringContainsString( '<span class="cueflag-playlist-count">1 of 3</span>', $html );
		$this->assertStringNotContainsString( 'cueflag:item', $html );
		$this->assertStringNotContainsString( 'cueflag-playlist-rest', $html );
	}

	public function test_a_name_is_text_and_a_video_without_one_has_its_place(): void {
		$html = do_shortcode( '[cueflag_playlist next="off"][cueflag src="https://media.example.com/a.mp4" title="A &#091;gallery&#093; <i>x</i>" /][cueflag src="https://media.example.com/b.mp4" /][/cueflag_playlist]' );
		$this->assertStringNotContainsString( '[gallery', $html );
		$this->assertStringNotContainsString( '<i>x', $html );
		$this->assertSame( 'Video 2', self::names( $html )[1] );
		$this->assertStringNotContainsString( 'data-next', $html );
		$this->assertStringContainsString( 'aria-label="Playlist"', $html );
	}

	public function test_loop_does_nothing_in_it_and_only_the_first_may_start_by_itself(): void {
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one', ' autoplay="on" loop="on"' ) . self::file( 'two', ' autoplay="on" loop="on"' ) . '[/cueflag_playlist]' . self::file( 'after', ' loop="on"' ) );
		$this->assertSame( 1, substr_count( $html, '"autoplay":true' ) );
		$this->assertLessThan( strpos( $html, 'hidden><template>' ), strpos( $html, '"autoplay":true' ) );
		$this->assertSame( 1, substr_count( $html, '"loop":true' ), 'the player after the playlist' );
	}

	public function test_one_video_is_just_a_player_and_none_is_nothing(): void {
		$this->assertStringStartsWith( '<div><div class="cueflag" id="one"', do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . '[/cueflag_playlist]' ) );
		$this->assertSame( '', do_shortcode( '[cueflag_playlist] <br /> [/cueflag_playlist]' ) );
	}

	/** A membership shortcode in it: some run what they enclose and throw it away. */
	public function test_a_gate_that_drops_its_content_drops_its_video_and_its_message_is_kept(): void {
		add_shortcode( 'members', static function ( $a, $content = '' ) {
			do_shortcode( (string) $content );
			return '<p>Join to watch the rest.</p>';
		} );
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . '[members]' . self::file( 'secret' ) . '[/members]' . self::file( 'three' ) . '[/cueflag_playlist]' );
		$this->assertSame( array( 'one', 'three' ), self::names( $html ) );
		$this->assertStringNotContainsString( 'secret', $html );
		$this->assertStringEndsWith( '</cueflag-playlist><div class="cueflag-playlist-rest"><p>Join to watch the rest.</p></div></div>', $html );
	}

	/** An image that links to the join page says something too. */
	public function test_a_gates_message_without_words_is_kept(): void {
		add_shortcode( 'members', static fn() => '<a href="/join"><img src="/join.png" alt=""></a>' );
		$this->assertStringContainsString( '/join.png', do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . '[members]x[/members]' . self::file( 'two' ) . '[/cueflag_playlist]' ) );
	}

	/** A gate typed between the players of a playlist block: as between any blocks, whether a shortcode pass follows or not. */
	public function test_a_gate_among_a_blocks_players_decides_on_them(): void {
		$html   = '';
		$render = static function () use ( &$html ): void {
			$player = static fn( string $id ): string => Block::render( array( 'playbackId' => $id ), 'class="w"' );
			\WP_Block::$inner = static fn(): string => $player( 'open' ) . '[members]' . $player( 'secret' ) . '[/members]' . $player( 'last' );
			$html             = Playlist::block( array(), 'class="pl"', new \WP_Block( array( 'blockName' => 'cueflag/playlist' ) ) );
		};
		Functions\when( 'current_filter' )->justReturn( 'the_content' );
		Functions\when( 'has_filter' )->justReturn( 11 );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_post' )->justReturn( null );
		$seen          = array();
		Block::$render = static function ( array $args ) use ( &$seen ): string {
			$seen[] = $args['playback_id'] . ( Context::gated( $args ) ? ' gated' : '' );
			return '<p>' . $args['playback_id'] . '</p>';
		};
		$pass = static function () use ( $render, &$html ): void {
			Filters\expectApplied( 'the_content' )->once()->andReturnUsing( static function ( $c ) use ( $render, &$html ) {
				Block::open_pass( $c );
				$render();
				Block::blocks_done( $html );
				$html = Block::close_pass( do_shortcode( $html ) );
				return $c;
			} );
			apply_filters( 'the_content', '' );
		};
		foreach ( array( $pass, $render ) as $how ) {
			$seen = array();
			add_shortcode( 'members', static fn() => '<p>Join</p>' );
			$how();
			$this->assertSame( array( 'open', 'last' ), $seen );
			$this->assertStringNotContainsString( 'secret', $html );
			$this->assertStringNotContainsString( 'members]', $html );
			$this->assertStringEndsWith( '<div class="cueflag-playlist-rest"><p>Join</p></div></div>', $html );
			$seen = array();
			add_shortcode( 'members', static fn( $a, $content = '' ) => do_shortcode( $content ) );
			$how();
			$this->assertSame( array( 'open', 'secret gated', 'last' ), $seen );
			$this->assertSame( 3, substr_count( $html, 'cueflag-playlist-pick' ) );
		}
	}

	/** Refused: its place in the list, not its title, and nothing to open it with. */
	public function test_a_refused_video_keeps_its_place_and_says_nothing_of_itself(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static fn( $can, $resource ) => $resource->media !== self::key( 'two' ) );
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . self::file( 'two' ) . '[/cueflag_playlist]' );
		$this->assertSame( array( 'one', 'Video 2' ), self::names( $html ) );
		$this->assertSame( 1, substr_count( $html, 'data-player=' ) );
		$this->assertStringNotContainsString( 'two.mp4', $html );
	}

	public function test_a_feed_has_each_videos_link_and_no_list(): void {
		$this->feed = true;
		Functions\when( 'get_permalink' )->justReturn( 'https://site.test/post/' );
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . self::file( 'two' ) . '[/cueflag_playlist]' );
		$this->assertStringNotContainsString( 'cueflag-playlist', $html );
		$this->assertStringNotContainsString( '<template', $html );
	}

	public function test_it_is_never_a_gate_and_a_playlist_in_a_playlist_is_one(): void {
		$gated = array();
		Block::$render = static function ( array $args ) use ( &$gated ): string {
			$gated[] = Context::gated( $args );
			return '<p>' . $args['playback_id'] . '</p>';
		};
		$slot = static function ( string $id ): string {
			Filters\expectApplied( 'the_content' )->once()->andReturnUsing( static function ( $c ) use ( $id ) {
				Block::open_pass( $c );
				return Block::render( array( 'playbackId' => $id ), 'class="w"' );
			} );
			return apply_filters( 'the_content', '' );
		};
		Functions\when( 'current_filter' )->justReturn( 'the_content' );
		Functions\when( 'has_filter' )->justReturn( 11 );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Functions\when( 'get_post' )->justReturn( null );
		$html = do_shortcode( '[cueflag_playlist]' . $slot( 'a' ) . '[cueflag_playlist]' . $slot( 'b' ) . '[/cueflag_playlist]' );
		$this->assertSame( array( false, false ), array_slice( $gated, 0, 2 ) );
		$this->assertLessThanOrEqual( 1, substr_count( $html, '<cueflag-playlist' ) );
	}

	/** Block::later(): the playlist and its players wait for the shortcode pass together. */
	public function test_what_waits_in_slots_is_collected_when_the_playlist_prints(): void {
		$slots  = array();
		Functions\when( 'current_filter' )->justReturn( 'the_content' );
		Functions\when( 'has_filter' )->justReturn( 11 );
		Functions\when( 'get_the_ID' )->justReturn( 10 );
		Functions\when( 'get_post_field' )->justReturn( '' );
		Block::$render = static fn( array $args ): string => '<p>' . $args['playback_id'] . '</p>';
		Filters\expectApplied( 'the_content' )->once()->andReturnUsing( static function ( $c ) use ( &$slots ) {
			Block::open_pass( $c );
			$slots = array( Block::render( array( 'playbackId' => 'a' ), 'class="w"' ), Block::render( array( 'playbackId' => 'b' ), 'class="w"' ) );
			return $c;
		} );
		apply_filters( 'the_content', '' );
		$this->assertStringStartsWith( '[' . Block::SLOT, $slots[0] );
		$html = Playlist::shortcode( array(), implode( "\n", $slots ) );
		$this->assertStringContainsString( '<div class="cueflag-playlist-item"><div class="w"><p>a</p></div></div><div class="cueflag-playlist-item" hidden><template><div class="w"><p>b</p></div></template></div>', $html );
		$this->assertSame( array( 'Video 1', 'Video 2' ), self::names( $html ) );
		$this->assertSame( '', Block::fill( $slots[0], false ), 'each once' );
	}

	/** do_shortcode( do_blocks() ), as some themes run it: what a shortcode in the playlist printed isn't run too. */
	public function test_shortcodes_among_a_blocks_players_run_once(): void {
		$ran = 0;
		add_shortcode( 'secret', static function () use ( &$ran ) {
			++$ran;
			return '';
		} );
		add_shortcode( 'visitor', static fn() => '<p>Called [secret]</p><script>a[0] = "[x]";</script><p>[secret]</p>' );
		$player           = static fn( string $id ): string => Block::render( array( 'playbackId' => $id ), 'class="w"' );
		Block::$render    = static fn( array $args ): string => '<p>' . $args['playback_id'] . '</p>';
		\WP_Block::$inner = static fn(): string => $player( 'a' ) . '[visitor][[secret]]' . $player( 'b' );
		Functions\when( 'get_post' )->justReturn( null );
		$html = do_shortcode( Playlist::block( array(), 'class="pl"', new \WP_Block( array( 'blockName' => 'cueflag/playlist' ) ) ) );
		$this->assertSame( 0, $ran );
		$this->assertStringContainsString( '<p>Called &#091;secret&#093;</p><script>a[0] = "[x]";</script>', $html );
	}

	/** What a member has seen comes from the server, on whatever device they are. */
	public function test_a_members_list_shows_what_they_have_watched(): void {
		$GLOBALS['wpdb'] = $db = new FakeProgressDb();
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_db_version' === $name ? \Cueflag\Progress\Schema::VERSION : $default );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n' );
		$row = static fn( string $name, int $watched, ?string $done ) => array( 'media_key' => self::key( $name ), 'position_ds' => 0, 'duration_ds' => 600, 'duration_from' => 'client', 'ranges' => '[]', 'watched_ds' => $watched, 'completed_at' => $done, 'version' => 1, 'written_at' => '2026-01-01 00:00:00', 'credit_at' => null );
		$db->rows = array( '7|' . self::key( 'one' ) => $row( 'one', 600, '2026-01-01 00:00:00' ), '7|' . self::key( 'two' ) => $row( 'two', 150, null ) );
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . self::file( 'two' ) . self::file( 'three' ) . '[/cueflag_playlist]' );
		$this->assertSame( 1, substr_count( $html, '<span class="cueflag-playlist-seen">Watched</span>' ) );
		$this->assertSame( 1, substr_count( $html, 'style="--cueflag-watched:0.250"' ) );
		// With their watch history off, what was saved before isn't shown either.
		Functions\when( 'get_user_meta' )->alias( static fn( $u, $k ) => 'cueflag_history' === $k ? 'off' : '' );
		$html = do_shortcode( '[cueflag_playlist]' . self::file( 'one' ) . self::file( 'two' ) . '[/cueflag_playlist]' );
		$this->assertStringContainsString( 'cueflag-playlist-list', $html );
		$this->assertStringNotContainsString( '<span class="cueflag-playlist-seen">Watched</span>', $html );
		$this->assertStringNotContainsString( '--cueflag-watched', $html );
		unset( $GLOBALS['wpdb'] );
	}
}
