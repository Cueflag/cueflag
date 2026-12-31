<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Integrations\Kadence;
use Cueflag\Plugin;
use Cueflag\Shortcodes;
use PHPUnit\Framework\Attributes\DataProvider;

/** Kadence elements: ktp_the_content, with do_blocks at 10 and do_shortcode at 11, as a content pass. */
final class KadenceTest extends TestCase {
	private function kadence( int $blocks = 10, int $shortcodes = 11 ): void {
		add_filter( Kadence::HOOK, 'do_blocks', $blocks );
		add_filter( Kadence::HOOK, 'do_shortcode', $shortcodes );
	}

	private function hooked(): bool {
		return has_filter( Kadence::HOOK, array( Block::class, 'open_pass' ) )
			|| has_filter( Kadence::HOOK, array( Shortcodes::class, 'close_unclosed' ) );
	}

	public function test_boots_after_kadence_adds_its_filters(): void {
		$this->stub_player_context();
		Functions\when( 'plugin_basename' )->justReturn( 'cueflag/cueflag.php' );
		Plugin::boot();
		$this->assertSame( 20, has_action( 'init', array( Kadence::class, 'boot' ) ) );
	}

	public function test_marks_elements_as_a_content_pass(): void {
		$this->kadence();
		Kadence::boot();
		$this->assertSame( 8, has_filter( Kadence::HOOK, array( Block::class, 'open_pass' ) ) );
		$this->assertSame( 10, has_filter( Kadence::HOOK, array( Block::class, 'blocks_done' ) ) );
		$this->assertSame( 12, has_filter( Kadence::HOOK, array( Block::class, 'close_pass' ) ) );
		$this->assertSame( 10, has_filter( Kadence::HOOK, array( Shortcodes::class, 'close_unclosed' ) ) );
	}

	/** @return array<string, array{0: ?int, 1: ?int}> */
	public static function unexpected(): array {
		return array(
			'no Kadence'                     => array( null, null ),
			'blocks before our marker'       => array( 8, 11 ),
			'blocks after our marker'        => array( 11, 11 ),
			'shortcodes at another priority' => array( 10, 9 ),
			'no shortcode pass'              => array( 10, null ),
		);
	}

	#[DataProvider( 'unexpected' )]
	public function test_hooks_nothing_when_the_passes_are_not_where_expected( ?int $blocks, ?int $shortcodes ): void {
		if ( null !== $blocks ) {
			add_filter( Kadence::HOOK, 'do_blocks', $blocks );
		}
		if ( null !== $shortcodes ) {
			add_filter( Kadence::HOOK, 'do_shortcode', $shortcodes );
		}
		Kadence::boot();
		$this->assertFalse( $this->hooked() );
	}

	/** A membership shortcode in Shortcode blocks around the player, in the element itself. */
	public function test_a_gate_in_an_element_gates_its_player(): void {
		FakeShortcodes::install();
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'enter' ), PHP_INT_MIN );
		FakeShortcodes::filter( 'pre_do_shortcode_tag', array( Context::class, 'settle' ), PHP_INT_MAX );
		FakeShortcodes::filter( 'do_shortcode_tag', array( Context::class, 'leave' ), PHP_INT_MAX );
		add_shortcode( Block::SLOT, array( Block::class, 'slot' ) );
		$this->kadence();
		Kadence::boot();
		Functions\when( 'current_filter' )->justReturn( Kadence::HOOK );
		Functions\when( 'get_post' )->justReturn( (object) array( 'post_content' => 'The post has no shortcodes.' ) );
		$GLOBALS['wp_current_filter'] = array( Kadence::HOOK );
		$seen          = array();
		Block::$render = static function ( array $args ) use ( &$seen ): string {
			$seen[] = array( $args['playback_id'], Context::gated( $args ), $args['origin'] ?? null );
			return '<p>' . $args['playback_id'] . '</p>';
		};
		$element = static function ( $c ): string { // what the filter runs, in order
			Block::open_pass( $c );
			$c = '[wlm_private]' . Block::render( array( 'playbackId' => 'in', 'fields' => array( 'title' => 'f' ) ), 'class="w"' ) . '[/wlm_private]' . Block::render( array( 'playbackId' => 'out', 'fields' => array( 'title' => 'f' ) ), 'class="w"' );
			return Block::close_pass( do_shortcode( Shortcodes::close_unclosed( Block::blocks_done( $c ) ) ) );
		};
		Filters\expectApplied( Kadence::HOOK )->twice()->andReturnUsing( $element );

		add_shortcode( 'wlm_private', static fn( $atts, $content = null ) => do_shortcode( (string) $content ) );
		$html = (string) apply_filters( Kadence::HOOK, '' );
		$this->assertSame( array( array( 'in', true, array() ), array( 'out', false, array() ) ), $seen );
		$this->assertSame( '<div class="w"><p>in</p></div><div class="w"><p>out</p></div>', $html );

		$seen = array();
		add_shortcode( 'wlm_private', static fn() => '' ); // someone without access
		$this->assertSame( '<div class="w"><p>out</p></div>', (string) apply_filters( Kadence::HOOK, '' ) );
		$this->assertSame( array( array( 'out', false, array() ) ), $seen );
	}
}
