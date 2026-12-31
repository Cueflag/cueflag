<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Origin;
use Cueflag\Shortcodes;

/**
 * Block players render in the shortcode pass, so a gate opened and closed in Shortcode blocks
 * around one gates it (page 12032's layout). The pipeline is the_content's: do_blocks at 9,
 * close_unclosed at 10, do_shortcode at 11, with Block's markers at 8, 10 and 12.
 */
final class BlockSlotTest extends TestCase {
	/** @var list<array{0: string, 1: bool}> each player rendered: [ playback id, Context::gated() ] */
	private array $seen = array();
	private string $raw = ''; // the current post's post_content
	private int $current = 10; // the current post
	private string $hook = 'the_content'; // what current_filter() answers: Brain Monkey's own stack keeps nested filters' names

	protected function setUp(): void {
		parent::setUp();
		Block::reset();
		Context::reset();
		$this->seen = array();
		$this->raw  = '';
		FakeShortcodes::install();
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'enter' ), PHP_INT_MIN );
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'settle' ), PHP_INT_MAX );
		FakeShortcodes::filter( 'do_shortcode_tag', array( Context::class, 'leave' ), PHP_INT_MAX );
		add_shortcode( 'wlm_private', static fn( $atts, $content = null ) => do_shortcode( (string) $content ) );
		add_shortcode( Block::SLOT, array( Block::class, 'slot' ) );
		add_filter( 'the_content', 'do_shortcode', 11 );
		$this->hook = 'the_content';
		Functions\when( 'current_filter' )->alias( fn() => $this->hook );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( 'class="wp-block-cueflag-player"' );
		Functions\when( 'get_the_ID' )->alias( fn() => $this->current );
		Functions\when( 'get_post' )->alias( fn() => (object) array( 'post_content' => $this->raw ) );
		Block::$render = function ( array $args ): string {
			$this->seen[] = array( $args['playback_id'], Context::gated( $args ) );
			return '<p>' . $args['playback_id'] . '</p>';
		};
	}

	private static function shortcode_block( string $text ): string {
		return "<!-- wp:shortcode -->\n" . $text . "\n<!-- /wp:shortcode -->\n";
	}

	private static function player_block( string $id ): string {
		return '<!-- wp:cueflag/player {"playbackId":"' . $id . '"} /-->' . "\n";
	}

	/** do_blocks(), for these two blocks: a Shortcode block prints its text, a player block runs render.php. */
	public function do_blocks( string $content ): string {
		$content = (string) preg_replace( '#<!-- /?wp:shortcode -->\n?#', '', $content );
		return (string) preg_replace_callback( '#<!-- wp:cueflag/player (\{.*?\}) /-->#', static function ( array $m ): string {
			$attributes = json_decode( $m[1], true );
			ob_start();
			require CUEFLAG_DIR . 'blocks/player/render.php';
			return (string) ob_get_clean();
		}, $content );
	}

	/** apply_filters( $hook ) through the content pipeline. */
	private function filter( string $content, string $hook = 'the_content' ): string {
		$this->hook = $hook;
		Filters\expectApplied( $hook )->once()->andReturnUsing( function ( $c ) {
			$c = Block::open_pass( $c );
			$c = $this->do_blocks( $c );
			$c = Block::blocks_done( $c );
			$c = Shortcodes::close_unclosed( $c );
			$c = do_shortcode( $c );
			return Block::close_pass( $c );
		} );
		return (string) apply_filters( $hook, $content );
	}

	/** Page 12032: the gate's halves in Shortcode blocks, a player block between them. */
	public function test_a_block_between_gate_halves_renders_inside_the_gate(): void {
		$this->raw = self::shortcode_block( '[wlm_private "Full Membership|Group Training Only"]' )
			. self::player_block( 'in' )
			. self::shortcode_block( '[/wlm_private]' )
			. self::player_block( 'out' );
		$html = $this->filter( $this->raw );
		$this->assertSame( array( array( 'in', true ), array( 'out', false ) ), $this->seen );
		$this->assertStringContainsString( '<div class="wp-block-cueflag-player"><p>in</p></div>', $html );
		$this->assertStringContainsString( '<div class="wp-block-cueflag-player"><p>out</p></div>', $html );
		$this->assertStringNotContainsString( Block::SLOT, $html );
	}

	public function test_a_gate_that_hides_its_content_never_renders_the_block(): void {
		add_shortcode( 'wlm_private', static fn() => '' ); // a visitor without the key
		$html = $this->filter( self::shortcode_block( '[wlm_private]' ) . self::player_block( 'in' ) . self::shortcode_block( '[/wlm_private]' ) . self::player_block( 'out' ) );
		$this->assertSame( array( array( 'out', false ) ), $this->seen );
		$this->assertStringNotContainsString( '<p>in</p>', $html );
		$this->assertStringNotContainsString( Block::SLOT, $html );
	}

	public function test_the_slot_is_one_line_with_a_random_token(): void {
		$slots = array();
		Filters\expectApplied( 'the_content' )->twice()->andReturnUsing( function ( $c ) use ( &$slots ) {
			Block::open_pass( $c );
			$slots[] = trim( $this->do_blocks( $c ) );
			Block::blocks_done( $c );
			return Block::close_pass( '' );
		} );
		apply_filters( 'the_content', self::player_block( 'a' ) );
		apply_filters( 'the_content', self::player_block( 'a' ) );
		foreach ( $slots as $slot ) {
			$this->assertMatchesRegularExpression( '#^\[cueflag_block_slot id="[0-9a-f]{32}"\]$#D', $slot );
		}
		$this->assertNotSame( $slots[0], $slots[1] );
	}

	public function test_a_typed_or_replayed_slot_renders_nothing(): void {
		$replay = '';
		Filters\expectApplied( 'the_content' )->once()->andReturnUsing( function ( $c ) use ( &$replay ) {
			Block::open_pass( $c );
			$c = $this->do_blocks( $c );
			Block::blocks_done( $c );
			$replay = $c;
			$c      = do_shortcode( $c );
			return Block::close_pass( $c . do_shortcode( $replay ) ); // the same slot again
		} );
		$html = (string) apply_filters( 'the_content', '[' . Block::SLOT . ' id="' . str_repeat( 'a', 32 ) . '"]' . self::player_block( 'x' ) );
		$this->assertSame( array( array( 'x', false ) ), $this->seen );
		$this->assertSame( 1, substr_count( $html, '<p>x</p>' ) );
		$this->assertStringNotContainsString( Block::SLOT, $html );
		$this->assertSame( '', Block::slot( array( 'id' => str_repeat( 'b', 32 ) ) ) );
		$this->assertSame( '', Block::slot( '' ) );
	}

	public function test_widget_block_content_defers_too(): void {
		add_filter( 'widget_block_content', 'do_shortcode', 11 );
		$this->filter( self::shortcode_block( '[wlm_private]' ) . self::player_block( 'in' ) . self::shortcode_block( '[/wlm_private]' ), 'widget_block_content' );
		$this->assertSame( array( array( 'in', true ) ), $this->seen );
	}

	public function test_with_no_shortcode_pass_to_come_it_renders_now_gated_by_the_raw_content(): void {
		// No do_shortcode on this hook: the block renders in do_blocks, where no stack can help.
		$this->raw = self::shortcode_block( '[wlm_private]' ) . self::player_block( 'in' ) . self::shortcode_block( '[/wlm_private]' );
		$html      = $this->filter( $this->raw, 'some_builder_content' );
		$this->assertSame( array( array( 'in', true ) ), $this->seen );
		$this->assertStringContainsString( '<p>in</p>', $html );
	}

	public function test_outside_content_filters_it_renders_now(): void {
		$this->raw = '[wlm_private]members[/wlm_private]'; // a template's player on a gated post
		$this->assertSame( '<div class="w"><p>t</p></div>', Block::render( array( 'playbackId' => 't' ), 'class="w"' ) );
		$this->raw = 'No shortcodes here';
		Block::render( array( 'playbackId' => 'u' ), 'class="w"' );
		$this->assertSame( array( array( 't', true ), array( 'u', false ) ), $this->seen );
	}

	public function test_a_slot_that_survives_the_shortcode_pass_renders_after_it(): void {
		add_shortcode( 'rawgate', static fn( $atts, $content = null ) => (string) $content ); // returns its content unrun
		$this->raw = self::shortcode_block( '[rawgate]' ) . self::player_block( 'in' ) . self::shortcode_block( '[/rawgate]' );
		$html      = $this->filter( $this->raw );
		$this->assertSame( array( array( 'in', true ) ), $this->seen ); // by the raw content: rawgate isn't transparent
		$this->assertStringContainsString( '<p>in</p>', $html );
		$this->assertStringNotContainsString( Block::SLOT, $html );
	}

	public function test_close_unclosed_leaves_the_slot_alone(): void {
		add_shortcode( 'cueflag', function ( $atts ) {
			$this->seen[] = array( $atts['playback_id'], Context::gated( array() ) );
			return '';
		} );
		// Unpaired, "a" would take the slot and "c" into its content, and neither would render.
		$this->filter( '[cueflag playback_id="a"]' . "\n" . self::player_block( 'b' ) . '[cueflag playback_id="c"][/cueflag]' );
		$this->assertSame( array( array( 'a', false ), array( 'b', false ), array( 'c', false ) ), $this->seen );
	}

	/** A pass a caught throw left open inside another: the outer pass's markers close it. */
	private function stale_inner_pass(): void {
		$running = array( 'the_content' );
		Functions\when( 'doing_filter' )->alias( static function ( $h = null ) use ( &$running ) {
			return in_array( $h, $running, true );
		} );
		$this->hook = 'the_content';
		Block::open_pass( '' );
		$running[]  = 'widget_block_content';
		add_filter( 'widget_block_content', 'do_shortcode', 11 );
		$this->hook = 'widget_block_content';
		Block::open_pass( '' ); // …and it throws before blocks_done and close_pass
		$this->hook = 'the_content';
		$running    = array( 'the_content', 'widget_block_content' ); // still "running": a throw leaves no trace
	}

	public function test_blocks_done_closes_a_pass_left_open_inside_it(): void {
		$this->stale_inner_pass();
		Block::blocks_done( '' );
		// In the_content's shortcode pass now: a block here renders where it is.
		$this->assertSame( '<div class="w"><p>n</p></div>', Block::render( array( 'playbackId' => 'n' ), 'class="w"' ) );
	}

	public function test_close_pass_closes_its_own_pass_and_any_left_open_inside_it(): void {
		$this->stale_inner_pass();
		Block::close_pass( '' ); // the_content's: a blind pop would have closed only the inner one
		$this->assertSame( '<div class="w"><p>n</p></div>', Block::render( array( 'playbackId' => 'n' ), 'class="w"' ) );
		$this->hook = 'the_content';
		Block::open_pass( '' ); // a new pass still defers
		$this->assertStringStartsWith( '[' . Block::SLOT . ' ', Block::render( array( 'playbackId' => 'm' ), 'class="w"' ) );
	}

	public function test_close_pass_for_a_hook_with_no_open_pass_closes_nothing(): void {
		$this->hook = 'the_content';
		Filters\expectApplied( 'the_content' )->once()->andReturnUsing( function ( $c ) {
			Block::open_pass( $c );
			$this->hook = 'some_other_filter';
			Block::close_pass( '' );
			$this->hook = 'the_content';
			return Block::render( array( 'playbackId' => 'k' ), 'class="w"' ); // still before do_blocks ends
		} );
		$this->assertStringStartsWith( '[' . Block::SLOT . ' ', (string) apply_filters( 'the_content', '' ) );
	}

	public function test_register_slots(): void {
		Block::register_slots();
		$this->assertTrue( shortcode_exists( Block::SLOT ) );
		foreach ( array( 'the_content', 'widget_block_content' ) as $hook ) {
			$this->assertTrue( has_filter( $hook, array( Block::class, 'open_pass' ), 8 ) );
			$this->assertTrue( has_filter( $hook, array( Block::class, 'blocks_done' ), 10 ) );
			$this->assertTrue( has_filter( $hook, array( Block::class, 'close_pass' ), 12 ) );
		}
		$this->assertTrue( has_filter( 'render_block_data', array( Origin::class, 'enter' ), PHP_INT_MAX ) );
		$this->assertTrue( has_filter( 'render_block', array( Origin::class, 'leave' ), PHP_INT_MIN ) );
	}

	/** @return list<int|string> the post_id each player got ('' = none given) */
	private function posts( callable $run ): array {
		$ids           = array();
		Block::$render = static function ( array $args ) use ( &$ids ): string {
			$ids[] = $args['post_id'] ?? '';
			return '';
		};
		$run();
		return $ids;
	}

	/** A query block's item template, whose items are these posts. */
	private function items( string $name, array $posts, callable $item ): string {
		$block = array( 'blockName' => $name );
		$outer = $this->current;
		Origin::enter( $block );
		$html = '';
		foreach ( $posts as $id ) {
			$this->current = $id;
			$html         .= $item();
		}
		$this->current = $outer; // wp_reset_postdata()
		return Origin::leave( $html, $block );
	}

	public function test_a_query_block_gives_each_player_its_own_post(): void {
		$player = static fn() => Block::render( array( 'playbackId' => 'a' ), 'class="w"' );
		$ids    = $this->posts( function () use ( $player ): void {
			$this->items( 'core/post-template', array( 21, 22 ), $player );
			$player(); // after it: the page's, as Context::post_id() says
			// Kadence's, with a Query Loop in each card.
			$this->items( 'kadence/query-card', array( 31 ), fn() => $this->items( 'core/post-template', array( 41 ), $player ) . $player() );
			$player();
		} );
		$this->assertSame( array( 21, 22, '', 41, 31, '' ), $ids );
	}

	public function test_a_deferred_player_keeps_the_query_s_post(): void {
		$ids = $this->posts( function (): void {
			Filters\expectApplied( 'the_content' )->once()->andReturnUsing( function ( $c ) {
				Block::open_pass( $c );
				$c = $this->items( 'core/post-template', array( 21, 22 ), static fn() => Block::render( array( 'playbackId' => 'a' ), 'class="w"' ) );
				return Block::close_pass( do_shortcode( Block::blocks_done( $c ) ) );
			} );
			apply_filters( 'the_content', '' );
		} );
		$this->assertSame( array( 21, 22 ), $ids );
	}

	public function test_only_a_query_s_items_name_a_post(): void {
		$ids = $this->posts( function (): void {
			Origin::enter( array( 'blockName' => 'core/group' ) );
			Block::render( array( 'playbackId' => 'a' ), 'class="w"' );
			Block::render( array( 'playbackId' => 'a', 'postId' => 10, 'post_id' => 10 ), 'class="w"' ); // attributes are the author's
			// One a caught throw left open closes with the one around it.
			Origin::enter( array( 'blockName' => 'kadence/query-card' ) );
			Origin::enter( array( 'blockName' => 'core/post-template' ) );
			Origin::leave( '', array( 'blockName' => 'kadence/query-card' ) );
			Block::render( array( 'playbackId' => 'a' ), 'class="w"' );
			Origin::leave( '', array( 'blockName' => 'core/post-template' ) ); // a stray one
		} );
		$this->assertSame( array( '', '', '' ), $ids );
	}
}
