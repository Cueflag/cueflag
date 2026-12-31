<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Context;
use Cueflag\Shortcodes;

final class ContextTest extends TestCase {
	/** @var list<bool> what each probe saw: Context::gated() inside its callback */
	private array $seen = array();

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$this->seen = array();
	}

	/**
	 * FakeShortcodes with Context's three filters at the priorities register() gives them, and
	 * [cueflag_transcript] (a probe, standing in for any of Cueflag's own tags) that records
	 * whether a render there would count as gated. Each gate runs its content as shortcodes.
	 */
	private function shortcodes(): void {
		FakeShortcodes::install();
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'enter' ), PHP_INT_MIN );
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'settle' ), PHP_INT_MAX );
		FakeShortcodes::filter( 'do_shortcode_tag', array( Context::class, 'leave' ), PHP_INT_MAX );
		$gate = static fn( $atts, $content = null ) => do_shortcode( (string) $content );
		add_shortcode( 'wlm_private', $gate );
		add_shortcode( 'columns', $gate );
		add_shortcode( 'cueflag_transcript', function ( $atts, $content = null ) {
			$this->seen[] = Context::gated( array() );
			return do_shortcode( (string) $content );
		} );
	}

	public function test_register_hooks_first_and_last(): void {
		Context::register();
		$this->assertTrue( has_filter( 'pre_do_shortcode_tag', array( Context::class, 'enter' ), PHP_INT_MIN ) );
		$this->assertTrue( has_filter( 'pre_do_shortcode_tag', array( Context::class, 'settle' ), PHP_INT_MAX ) );
		$this->assertTrue( has_filter( 'do_shortcode_tag', array( Context::class, 'leave' ), PHP_INT_MAX ) );
	}

	public function test_gated_only_when_enclosed(): void {
		Context::enter( false, 'cueflag' );
		$this->assertFalse( Context::gated( array() ) ); // the tag that called us is not a gate
		Context::leave( '', 'cueflag' );

		Context::enter( false, 'wlm_private' );
		Context::enter( false, 'cueflag' );
		$this->assertTrue( Context::gated( array() ) );
		Context::leave( '', 'cueflag' );
		Context::leave( '', 'wlm_private' );
		$this->assertFalse( Context::gated( array() ) );
	}

	public function test_a_short_circuited_tag_is_popped(): void {
		$this->assertFalse( Context::enter( false, 'wlm_private' ) );
		$this->assertSame( 'cached', Context::settle( 'cached', 'wlm_private' ) );
		Context::enter( false, 'cueflag' );
		$this->assertFalse( Context::gated( array() ) );
	}

	public function test_a_tag_that_runs_is_kept_by_settle(): void {
		Context::enter( false, 'wlm_private' );
		$this->assertFalse( Context::settle( false, 'wlm_private' ) );
		$this->assertTrue( Context::gated( array() ) );
	}

	public function test_transparent_shortcodes_and_explicit_flag(): void {
		Filters\expectApplied( 'cueflag_transparent_shortcodes' )->andReturn( array( 'jjtranscript' ) );
		Context::enter( false, 'jjtranscript' );
		Context::enter( false, 'cueflag_transcript' );
		$this->assertFalse( Context::gated( array() ) );
		$this->assertTrue( Context::gated( array( 'gated' => true ) ) ); // a template or block gate says so
	}

	public function test_cueflag_tags_never_gate_but_anything_unlisted_does(): void {
		Filters\expectApplied( 'cueflag_transparent_shortcodes' )->andReturn( array( 'jjtranscript', 7, array() ) ); // junk ignored
		foreach ( array( 'cueflag', 'cueflag_time', 'cueflag_transcript', 'cueflag_chapter' ) as $tag ) {
			Context::enter( false, $tag );
		}
		$this->assertFalse( Context::gated( array() ) );
		Context::enter( false, 'presto_player' ); // a PHP caller's own shortcode: list it, or it counts
		$this->assertTrue( Context::gated( array() ) );
	}

	public function test_a_php_caller_inside_a_gate_is_gated(): void {
		// e.g. a gate's callback that renders a block, or calls Render::player() itself
		Context::enter( false, 'wlm_private' );
		$this->assertTrue( Context::gated( array() ) );
	}

	public function test_through_do_shortcode(): void {
		$this->shortcodes();
		do_shortcode( '[cueflag_transcript /][wlm_private][cueflag_transcript /][columns][cueflag_transcript /][/columns][/wlm_private][cueflag_transcript /]' );
		$this->assertSame( array( false, true, true, false ), $this->seen );
	}

	public function test_nested_players_from_leftover_are_not_gated(): void {
		$this->shortcodes();
		add_shortcode( 'cueflag', static fn( $atts, $content = null ) => do_shortcode( (string) $content ) ); // as leftover() does
		do_shortcode( '[cueflag][cueflag_transcript /][/cueflag]' );
		$this->assertSame( array( false ), $this->seen );
	}

	public function test_a_gate_that_renders_in_pre_do_shortcode_tag_still_gates(): void {
		$this->shortcodes();
		// A bypass written as a short-circuit: it renders the gated content before the callback.
		FakeShortcodes::filter( 'pre_do_shortcode_tag', static fn( $r, $tag, $atts, $m ) => 'wlm_private' === $tag ? do_shortcode( $m[5] ) : $r );
		do_shortcode( '[wlm_private][cueflag_transcript /][/wlm_private][cueflag_transcript /]' );
		$this->assertSame( array( true, false ), $this->seen );
	}

	public function test_a_short_circuit_that_prints_cached_output_leaves_nothing_behind(): void {
		$this->shortcodes();
		FakeShortcodes::filter( 'pre_do_shortcode_tag', static fn( $r, $tag ) => 'columns' === $tag ? '<div>cached</div>' : $r, 50 );
		$out = do_shortcode( '[columns][cueflag_transcript /][/columns][cueflag_transcript /]' );
		$this->assertSame( '<div>cached</div>', $out );
		$this->assertSame( array( false ), $this->seen );
	}

	public function test_a_callback_that_throws_is_cleared_by_its_parent(): void {
		$this->shortcodes();
		add_shortcode( 'boom', static function () {
			throw new \RuntimeException( 'boom' );
		} );
		add_shortcode( 'safe', static function ( $atts, $content = null ) {
			try {
				return do_shortcode( (string) $content );
			} catch ( \RuntimeException ) {
				return '';
			}
		} );
		do_shortcode( '[safe][boom /][/safe][cueflag_transcript /]' );
		$this->assertSame( array( false ), $this->seen ); // [boom] left no entry behind
	}

	public function test_a_throw_nobody_catches_fails_safe(): void {
		$this->shortcodes();
		add_shortcode( 'boom', static function () {
			throw new \RuntimeException( 'boom' );
		} );
		try {
			do_shortcode( '[boom /]' );
		} catch ( \RuntimeException ) {
		}
		do_shortcode( '[cueflag_transcript /]' );
		$this->assertSame( array( true ), $this->seen ); // a stale entry only ever makes a render more gated
	}

	public function test_a_stray_leave_pops_nothing(): void {
		Context::enter( false, 'wlm_private' );
		Context::leave( 'x', 'columns' ); // e.g. a plugin applying do_shortcode_tag by hand
		$this->assertTrue( Context::gated( array() ) );
	}

	public function test_close_unclosed_keeps_the_gated_player_gated(): void {
		$this->shortcodes();
		add_shortcode( 'cueflag', function ( $atts, $content = null ) {
			$this->seen[] = Context::gated( array() );
			return '';
		} );
		// Unpaired, the first player would take the gate's opener and leave the gated one outside.
		$content = Shortcodes::close_unclosed( '[cueflag playback_id="a"] [wlm_private][cueflag playback_id="b"][/cueflag][/wlm_private]' );
		do_shortcode( $content );
		$this->assertSame( array( false, true ), $this->seen );
	}

	public function test_post_id_in_content_outside_the_loop(): void {
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'get_the_ID' )->justReturn( 12030 );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		$this->assertSame( 0, Context::post_id( array() ) );
		Filters\expectApplied( 'the_content' )->once()->andReturnUsing( static fn() => Context::post_id( array() ) );
		$this->assertSame( 12030, apply_filters( 'the_content', '' ) ); // e.g. a page builder's content
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true ); // rest_do_request( '/wp/v2/pages/12030' )
		$this->assertSame( 12030, Context::post_id( array() ) );
		Functions\when( 'get_the_ID' )->justReturn( false ); // no current post: the queried one, if any
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 9 );
		$this->assertSame( 9, Context::post_id( array() ) );
	}

	public function test_content_gated_reads_the_post_s_raw_content(): void {
		$content = '';
		Functions\when( 'get_post' )->alias( static function () use ( &$content ) {
			return (object) array( 'post_content' => $content );
		} );
		Functions\when( 'shortcode_exists' )->alias( static fn( $t ) => in_array( $t, array( 'wlm_private', 'jjtranscript', 'cueflag', 'gallery' ), true ) );
		Filters\expectApplied( 'cueflag_transparent_shortcodes' )->andReturn( array( 'jjtranscript' ) );
		$cases = array(
			''                                                => false,
			'Footnote [1] and [unregistered] text'            => false,
			'[cueflag playback_id="a" /][jjtranscript]x[/jjtranscript]' => false,
			'<!-- wp:shortcode -->[wlm_private "Full"]<!-- /wp:shortcode -->' => true,
			'[/wlm_private] only a closer'                    => false,
			'[gallery ids="1"]'                               => true, // the filter's list replaced the core media tags
		);
		foreach ( $cases as $content => $gated ) {
			$this->assertSame( $gated, Context::content_gated(), $content );
		}
		Functions\when( 'get_post' )->justReturn( null );
		$this->assertFalse( Context::content_gated() );
	}

	public function test_core_media_shortcodes_are_transparent_by_default(): void {
		$content = '[caption id="a1"]<img src="x.jpg"> A caption[/caption] [gallery ids="1,2"] [embed]https://example.com/v[/embed] [audio src="a.mp3"] [video src="v.mp4"] [playlist ids="3"] [wp_caption]x[/wp_caption]';
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_content' => $content ) );
		Functions\when( 'shortcode_exists' )->justReturn( true );
		$this->assertFalse( Context::content_gated() );
		foreach ( Context::CORE_TRANSPARENT as $tag ) {
			Context::enter( false, $tag );
		}
		Context::enter( false, 'cueflag' );
		$this->assertFalse( Context::gated( array() ) );
	}

	public function test_a_site_can_take_a_core_media_tag_out(): void {
		Filters\expectApplied( 'cueflag_transparent_shortcodes' )
			->with( Context::CORE_TRANSPARENT )
			->andReturnUsing( static fn( $tags ) => array_values( array_diff( $tags, array( 'gallery' ) ) ) );
		Context::enter( false, 'caption' );
		$this->assertFalse( Context::gated( array() ) );
		Context::enter( false, 'gallery' );
		$this->assertTrue( Context::gated( array() ) );
	}

	public function test_no_scope_by_default(): void {
		$this->assertSame( '', Context::scope( array() ) );
	}

	public function test_the_render_scope_filter_answers_with_a_valid_scope_only(): void {
		Filters\expectApplied( 'cueflag_render_scope' )->once()->with( '', array( 'playback_id' => 'abc' ) )->andReturn( 'fc_lesson:9' );
		$this->assertSame( 'fc_lesson:9', Context::scope( array( 'playback_id' => 'abc' ) ) );
		foreach ( array( 'bad scope', 'FC:9', 'fc_lesson:0', 'fc_lesson:09', 'fc_lesson:', 9, null, array( 'fc_lesson:9' ), true ) as $answer ) {
			Filters\expectApplied( 'cueflag_render_scope' )->once()->andReturn( $answer );
			$this->assertSame( '', Context::scope( array() ), var_export( $answer, true ) );
		}
	}

	public function test_a_php_caller_s_scope_wins_and_the_filter_is_not_asked(): void {
		Filters\expectApplied( 'cueflag_render_scope' )->never();
		$this->assertSame( 'acme_session:3', Context::scope( array( 'scope' => 'acme_session:3' ) ) );
	}

	public function test_an_invalid_explicit_scope_is_ignored(): void {
		Functions\when( '_doing_it_wrong' )->justReturn( null );
		foreach ( array( 'acme session:3', 'acme_session:0', 'x:', 3, array( 'acme_session:3' ), "acme_session:3\n" ) as $bad ) {
			$this->assertSame( '', Context::scope( array( 'scope' => $bad ) ), var_export( $bad, true ) );
		}
		Filters\expectApplied( 'cueflag_render_scope' )->once()->andReturn( 'fc_lesson:9' );
		$this->assertSame( 'fc_lesson:9', Context::scope( array( 'scope' => 'nope' ) ) ); // then the filter's, as with none
	}

	public function test_an_invalid_explicit_scope_is_flagged_once_without_echoing_it(): void {
		$calls = array();
		Functions\when( '_doing_it_wrong' )->alias( static function ( ...$a ) use ( &$calls ) {
			$calls[] = $a;
		} );
		Filters\expectApplied( 'cueflag_render_scope' )->twice()->andReturn( '' );
		Context::scope( array( 'scope' => 'secret value:0' ) );
		Context::scope( array( 'scope' => array( 'x' ) ) );
		$this->assertCount( 1, $calls );
		$this->assertSame( 'cueflag_player', $calls[0][0] );
		$this->assertFalse( str_contains( $calls[0][1], 'secret value' ), 'the message echoes the scope' );
		$this->assertNotSame( '', $calls[0][1] );
	}

	public function test_no_or_a_valid_explicit_scope_is_not_flagged(): void {
		Functions\expect( '_doing_it_wrong' )->never();
		Filters\expectApplied( 'cueflag_render_scope' )->twice()->andReturn( '' );
		$this->assertSame( '', Context::scope( array() ) );
		$this->assertSame( '', Context::scope( array( 'scope' => '' ) ) );
		$this->assertSame( 'acme_session:3', Context::scope( array( 'scope' => 'acme_session:3' ) ) );
	}

	public function test_post_id(): void {
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 12032 );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		$this->assertSame( 12032, Context::post_id( array() ) );
		$this->assertSame( 7, Context::post_id( array( 'post_id' => '7' ) ) );
		$this->assertSame( 12032, Context::post_id( array( 'post_id' => '7abc' ) ) ); // not an ID
		$this->assertSame( 12032, Context::post_id( array( 'post_id' => -3 ) ) );
		Functions\when( 'is_singular' )->justReturn( false );
		$this->assertSame( 0, Context::post_id( array() ) );
		Functions\when( 'in_the_loop' )->justReturn( true );
		Functions\when( 'get_the_ID' )->justReturn( 55 );
		$this->assertSame( 55, Context::post_id( array() ) );
	}
}
