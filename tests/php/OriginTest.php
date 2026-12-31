<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Integrations\Kadence;
use Cueflag\Origin;
use Cueflag\Shortcodes;

/** Whose content a player is in. Post 10 is by user 3, pattern 50 by user 5, card 60 by user 6. */
final class OriginTest extends TestCase {
	private const AUTHORS = array( 10 => '3', 20 => '4', 50 => '5', 60 => '6' );
	private int $current = 10;

	protected function setUp(): void {
		parent::setUp();
		Block::add_pass( Kadence::HOOK );
		Functions\when( 'get_the_ID' )->alias( fn() => $this->current );
		Functions\when( 'current_filter' )->alias( static fn() => end( $GLOBALS['wp_current_filter'] ) );
		Functions\when( 'get_post_field' )->alias( static fn( $f, $id ) => self::AUTHORS[ $id ] ?? '' );
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'shortcode_parse_atts' )->alias( FakeShortcodes::atts( ... ) );
		$GLOBALS['wp_current_filter'] = array();
	}

	/** A block that embeds post $id, holding $run. */
	private function embed( string $name, int $id, \Closure $run, string $html = '' ): void {
		$block = array( 'blockName' => $name, 'attrs' => array( 'id' => $id ) );
		Origin::enter( $block );
		Origin::embed( $name, $id, static function () use ( $run, $html ): string {
			$run();
			return $html;
		} );
		Origin::leave( $html, $block );
	}

	private function start( string $hook, bool $marked = true ): void {
		$GLOBALS['wp_current_filter'][] = $hook;
		if ( $marked ) {
			Block::open_pass( '' );
		}
	}

	private function stop( bool $marked = true ): void {
		if ( $marked ) {
			Block::close_pass( '' );
		}
		array_pop( $GLOBALS['wp_current_filter'] );
	}

	public function test_only_known_places_are_the_site_s_own(): void {
		$this->assertSame( array( 0 ), Origin::posts() ); // a bare do_blocks()
		$this->start( 'template_redirect', false );
		$this->assertSame( array( 0 ), Origin::posts() ); // a plugin's page (FluentCommunity's lock screen)
		$this->start( Kadence::HOOK );
		$this->assertSame( array(), Origin::posts() );
		$this->stop();
		$this->start( 'widget_block_content' );
		$this->assertSame( array(), Origin::posts() );
		$this->stop();
		$this->start( 'the_content' );
		$this->current = 21; // a query block in it moves the loop on
		$this->assertSame( array( 10 ), Origin::posts() );
	}

	public function test_a_block_theme_s_template(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( true );
		$this->assertSame( array( 0 ), Origin::posts() ); // no template rendering: REST, WP-CLI
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:cueflag/player /-->';
		$this->assertSame( array(), Origin::posts() );
		$this->start( 'template_redirect', false );
		$this->assertSame( array( 0 ), Origin::posts() );
		$this->stop( false );
		Functions\when( 'did_action' )->justReturn( 1 ); // wp_head is done, and so is the template
		$this->assertSame( array( 0 ), Origin::posts() );
	}

	public function test_nested_filters_and_passes(): void {
		$this->start( Kadence::HOOK );
		$this->start( 'the_content', false );
		$this->assertSame( array( 0 ), Origin::posts() ); // before our marker
		Block::open_pass( '' );
		$this->assertSame( array( 10 ), Origin::posts() );
		Block::close_pass( '' );
		$this->assertSame( array( 0 ), Origin::posts() ); // a late filter: not the element's
		$this->stop( false );
		$this->assertSame( array(), Origin::posts() );

		$this->start( 'the_content' );
		$this->current = 20;
		$this->start( 'the_content' );
		$this->assertSame( array( 20 ), Origin::posts() );
		array_pop( $GLOBALS['wp_current_filter'] ); // it threw: its pass is still open
		$this->assertSame( array( 10 ), Origin::posts() );
	}

	public function test_patterns_and_cards_count_with_what_holds_them(): void {
		$this->start( Kadence::HOOK );
		$this->embed( 'core/block', 50, function (): void {
			$this->assertSame( array( 50 ), Origin::posts() );
			$this->embed( 'kadence/query-card', 60, fn() => $this->assertSame( array( 50, 60 ), Origin::posts() ) );
			$this->assertSame( array( 50 ), Origin::posts() );
		} );
		$this->assertSame( array(), Origin::posts() );
		$this->stop();
		$this->start( 'the_content' );
		$this->embed( 'core/block', 0, fn() => $this->assertSame( array( 10, 0 ), Origin::posts() ) );
		try {
			Origin::embed( 'core/block', 50, static fn() => throw new \RuntimeException() );
		} catch ( \RuntimeException ) {
			$this->assertSame( array( 10 ), Origin::posts() );
		}
	}

	/** WordPress runs render_block twice for a synced pattern: once for its blocks, once for itself. */
	public function test_a_pattern_in_a_pattern_leaves_the_outer_one_running(): void {
		$block = array( 'blockName' => 'core/block', 'attrs' => array( 'ref' => 1 ) );
		$this->start( Kadence::HOOK );
		$this->embed( 'core/block', 50, function () use ( $block ): void {
			Origin::enter( $block );
			Origin::embed( 'core/block', 60, static fn() => Origin::leave( '', $block ) );
			Origin::leave( '', $block );
			$this->assertSame( array( 50 ), Origin::posts() );
		} );
		$this->assertSame( array(), Origin::posts() );
		$this->assertSame( 0, Origin::marks()[1] ); // nothing left behind
	}

	/** [presto_player id="…"] in an element: that video is a post its author can still edit. */
	public function test_what_another_shortcode_brings_in_is_unknown(): void {
		$block = array( 'blockName' => 'cueflag/player' );
		foreach ( array( Kadence::HOOK, 'template' ) as $where ) {
			if ( 'template' === $where ) {
				Functions\when( 'wp_is_block_theme' )->justReturn( true );
				$GLOBALS['_wp_current_template_content'] = 'x';
			} else {
				$this->start( $where );
			}
			Context::enter( false, 'presto_player', array(), array( 5 => '' ) );
			$this->assertSame( array( 0 ), Origin::posts( 'wp:cueflag/player' ), $where );
			$this->assertSame( array( 0 ), Origin::posts( '[cueflag' ), $where );
			$this->assertSame( array(), Origin::posts(), $where ); // PHP code asks: that shortcode's own callback
			Context::leave( '', 'presto_player' );

			// A gate around the player as written, and one with a player of another's inside.
			Context::enter( false, 'gate', array(), array( 5 => '<p>[cueflag title_field="x" /]</p>' ) );
			$this->assertSame( array(), Origin::posts( '[cueflag' ), $where );
			$this->assertSame( array( 0 ), Origin::posts( 'wp:cueflag/player' ), $where );
			Context::enter( false, 'presto_player', array(), array( 5 => '' ) );
			$this->assertSame( array( 0 ), Origin::posts( '[cueflag' ), $where );
			Context::leave( '', 'gate' );
			$this->assertSame( array(), Origin::posts( '[cueflag' ), $where );
			'template' === $where || $this->stop();
		}
	}

	public function test_an_element_s_own_shortcode_is_the_element_s(): void {
		$this->start( 'the_content' );
		Context::enter( false, 'kadence_element', array(), array( 5 => '' ) );
		$this->start( Kadence::HOOK );
		$this->assertSame( array(), Origin::posts( 'wp:cueflag/player' ) );
		$this->stop();
		$this->assertSame( array( 10, 0 ), Origin::posts( 'wp:cueflag/player' ) );
	}

	/** the_content run by a shortcode or a plugin's block, with the page still the current post. */
	public function test_the_content_on_something_else_is_unknown(): void {
		Functions\when( 'get_post_field' )->justReturn( "Its own\n" );
		$open = function ( string $content ): array {
			$GLOBALS['wp_current_filter'][] = 'the_content';
			Block::open_pass( $content );
			$posts = Origin::posts( 'wp:cueflag/player' );
			$this->stop();
			return $posts;
		};
		$this->assertSame( array( 10 ), $open( 'Changed by an earlier filter' ) );
		Context::enter( false, 'show', array(), array( 5 => '' ) );
		$this->assertSame( array( 10 ), $open( 'Its own' ) );
		$this->assertSame( array( 10, 0 ), $open( 'Another' ) );
		Context::leave( '', 'show' );
		$plugin = array( 'blockName' => 'x/video' );
		Origin::enter( $plugin );
		$this->assertSame( array( 10, 0 ), $open( 'Another' ) );
		Origin::leave( '', $plugin );
		Origin::enter( array( 'blockName' => 'core/post-content' ) );
		$this->assertSame( array( 10 ), $open( 'With block hooks' ) );
	}

	/** A plugin's block that calls do_blocks() on a post of its own, against one that renders what is written in it. */
	public function test_what_another_block_brings_in_is_unknown(): void {
		$player = array( 'blockName' => 'cueflag/player' );
		$short  = array( 'blockName' => 'core/shortcode', 'innerHTML' => '[cueflag title_field="x" /]' );
		$tabs   = array( 'blockName' => 'x/tabs', 'innerBlocks' => array( array( 'blockName' => 'x/tab', 'innerBlocks' => array( $player, $short ) ) ) );
		$video  = array( 'blockName' => 'x/video', 'innerBlocks' => array(), 'innerHTML' => '' );
		$seen   = static function ( array $holder, $parent = null ) use ( $player ): array {
			Origin::enter( $holder );
			Origin::enter( $player, null, $parent );
			$block = Origin::posts( 'wp:cueflag/player' );
			Origin::leave( '', $player );
			Origin::leave( '', $holder );
			return $block;
		};
		$this->start( Kadence::HOOK );
		$this->assertSame( array( 0 ), $seen( $video ) );
		$this->assertSame( array(), $seen( $tabs ) );
		$this->assertSame( array(), $seen( array( 'blockName' => 'core/group' ), new \stdClass() ) ); // written in it
		$this->assertSame( array(), $seen( array( 'blockName' => 'core/template-part' ) ) );
	}

	/** Kadence's Query asks its own route for its first page, from whichever of its blocks comes first. */
	public function test_a_route_inside_an_element(): void {
		$count   = array( 'blockName' => 'kadence/query-result-count' );
		$player  = array( 'blockName' => 'cueflag/player' );
		$request = new \WP_REST_Request( 'GET', '/' );
		$this->start( Kadence::HOOK );
		Origin::enter( $count );
		Origin::enter_route( $request, 60 );
		Origin::enter( $player );
		$this->assertSame( array( 60 ), Origin::posts( 'wp:cueflag/player' ) );
		$this->start( 'the_content' ); // an item's own content
		$this->assertSame( array( 10 ), Origin::posts( 'wp:cueflag/player' ) );
		$this->stop();
		Origin::leave( '', $player );
		Origin::leave_route( $request );
		Origin::enter( $player );
		$this->assertSame( array( 0 ), Origin::posts( 'wp:cueflag/player' ) );
	}

	/** A Navigation or Widget Group renders its inner blocks itself: they leave, and never entered. */
	public function test_a_block_that_never_entered_ends_no_other(): void {
		$outer = array( 'blockName' => 'core/post-template', 'attrs' => array( 'a' => 1 ) );
		$this->start( 'the_content' );
		Origin::enter( array( 'blockName' => 'x/video' ) );
		Origin::enter( $outer ); // unknown: x/video brought it in
		Origin::leave( '', array( 'blockName' => 'core/post-template', 'attrs' => array( 'a' => 2 ) ) );
		$this->assertSame( array( 10, 0 ), Origin::posts() );
		Origin::leave( '', $outer );
		$this->assertSame( array( 10 ), Origin::posts() );
	}

	public function test_embedding_blocks_are_wrapped(): void {
		$type = (object) array( 'render_callback' => fn( $attributes, $content ) => implode( ',', Origin::posts() ) . $content );
		\WP_Block_Type_Registry::$types = array( 'core/block' => $type, 'kadence/query' => (object) array( 'render_callback' => null ) );
		Origin::wrap_embeds();
		$this->start( Kadence::HOOK );
		$this->assertSame( '50!', ( $type->render_callback )( array( 'ref' => 50 ), '!' ) );
		$this->assertSame( '0', ( $type->render_callback )( array(), '' ) );
		$this->assertSame( array(), Origin::posts() );
		\WP_Block_Type_Registry::$types = array();
	}

	public function test_a_route_that_threw_ends_with_its_request_and_a_nested_one_restores(): void {
		$outer = new \WP_REST_Request( 'GET', '/' );
		$inner = new \WP_REST_Request( 'GET', '/' );
		Origin::enter_route( $outer, 60 );
		Origin::enter_route( $inner, 50 );
		$this->assertSame( array( 50 ), Origin::posts() );
		Origin::leave_route( $inner );
		$this->assertSame( array( 60 ), Origin::posts() );
		unset( $outer ); // it threw, and what caught that is done with it
		$this->assertSame( array( 0 ), Origin::posts() );
	}

	public function test_every_author_must_be_able_to_edit_the_post_read(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap, $id ) => in_array( $user, array( 3, 4 ), true ) && 'edit_post' === $cap && 20 === $id );
		$this->assertTrue( Origin::may_read_fields( array(), 20 ) );
		$this->assertTrue( Origin::may_read_fields( array( 20 ), 20 ) );
		$this->assertTrue( Origin::may_read_fields( array( 10 ), 20 ) );
		$this->assertFalse( Origin::may_read_fields( array( 10, 50 ), 20 ) );
		$this->assertFalse( Origin::may_read_fields( array( 0 ), 20 ) );
		$this->assertFalse( Origin::may_read_fields( array( 99 ), 20 ) ); // no author
	}

	/** A typed media ID in a query's item: the reference checks it as the item's author, who isn't who typed it. */
	public function test_a_typed_file_in_an_item_needs_its_own_author_s_rights(): void {
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'get_post_mime_type' )->justReturn( 'application/json' );
		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		Functions\when( 'is_post_status_viewable' )->justReturn( false );
		Functions\when( 'wp_get_post_parent_id' )->justReturn( 0 );
		Functions\when( 'user_can' )->justReturn( false );
		Functions\when( 'wp_get_upload_dir' )->justReturn( array( 'basedir' => '/nowhere', 'baseurl' => 'https://site.test/wp-content/uploads' ) );
		Functions\when( 'home_url' )->justReturn( 'https://site.test' );
		Functions\when( 'site_url' )->justReturn( 'https://site.test' );
		$item = array( 'blockName' => 'core/post-template' );
		$args = array( 'transcript' => '123', 'captions' => 'https://site.test/a.vtt' );
		$this->start( 'the_content' );
		$this->assertSame( $args + array( 'signed_by' => array( array( 10 ), 'php' ) ), Origin::bind( $args, array( 'transcript', 'captions' ), Origin::posts() ) ); // the page's own: checked as its author later
		$this->assertSame( array( '', array( array( 10, 0 ), 'php' ) ), array_values( Origin::bind( array( 'transcript' => '123' ), array( 'transcript' ), array( 10, 0 ) ) ) ); // of unknown origin: nobody's rights
		Origin::enter( $item );
		$this->current = 20;
		$this->assertSame( array( 'transcript' => '', 'captions' => 'https://site.test/a.vtt', 'post_id' => 20, 'signed_by' => array( array( 10 ), 'core/post-template' ) ), Origin::bind( $args, array( 'transcript', 'captions' ), Origin::posts() ) );
		Origin::leave( '', $item );
		$this->stop();
		$this->start( Kadence::HOOK );
		Origin::enter( $item );
		$this->assertSame( '123', Origin::bind( $args, array( 'transcript' ), Origin::posts() )['transcript'] ); // the site's own
	}

	public function test_a_shortcode_in_an_item_belongs_to_it(): void {
		$seen = array();
		\Patchwork\redefine( array( \Cueflag\Render::class, 'player' ), static function ( array $args ) use ( &$seen ) {
			$seen[] = array( $args['post_id'] ?? null, $args['origin'] ?? null );
			return '';
		} );
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		$this->start( Kadence::HOOK );
		$this->embed( 'kadence/query-card', 60, function (): void {
			$this->current = 20;
			$text = Origin::enter( array( 'blockName' => 'core/shortcode', 'innerHTML' => '[cueflag title_field="x" /]' ) )['innerHTML'];
			Shortcodes::player( FakeShortcodes::atts( str_replace( 'stamp=', 'stamp="', str_replace( ' title', '" title', $text ) ) ) + array( 'post_id' => '9', 'origin' => 'x' ) );
		} );
		Shortcodes::player( array( 'playback_id' => 'a' ) );
		$this->assertSame( array( array( 20, array( 60 ) ), array( null, null ) ), $seen );
	}

	public function test_kadence_s_query_route_renders_its_card_s_content(): void {
		Functions\when( 'get_post' )->alias( static fn( $id ) => 70 === $id ? (object) array( 'post_content' => 'x' ) : null );
		Functions\when( 'parse_blocks' )->justReturn( array( array( 'blockName' => 'kadence/query', 'innerBlocks' => array( array( 'blockName' => 'kadence/query-card', 'attrs' => array( 'id' => 60 ) ) ) ) ) );
		$ask = function ( string $route, string $id ): array {
			$request = new \WP_REST_Request( 'GET', $route );
			$request->set_query_params( array( 'ql_id' => $id ) );
			Kadence::enter_route( null, null, $request );
			$posts         = Origin::posts();
			$this->current = 20;
			$bound         = Origin::bind( array( 'fields' => array( 'title' => 'x' ) ), array(), array( 60 ) );
			$this->assertSame( str_contains( $route, 'kadence' ) ? 20 : null, $bound['post_id'] ?? null );
			Kadence::leave_route( null, null, $request );
			return $posts;
		};
		$this->assertSame( array( 60 ), $ask( '/wp/v2/kadence_query/query', '70' ) );
		$this->assertSame( array( 0 ), $ask( '/wp/v2/kadence_query/query', '71' ) );
		$this->assertSame( array( 0 ), $ask( '/wp/v2/posts', '70' ) );
		$this->assertSame( array( 0 ), Origin::posts() );
	}
}
