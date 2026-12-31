<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Integrations\Kadence;
use Cueflag\Origin;
use Cueflag\Stamp;

/** Which shortcodes were written in the content, and which got into the page some other way. */
final class StampTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'shortcode_parse_atts' )->alias( self::atts( ... ) );
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		Functions\when( 'current_filter' )->alias( static fn() => end( $GLOBALS['wp_current_filter'] ) );
		Functions\when( 'did_action' )->justReturn( 0 );
		Block::add_pass( Kadence::HOOK );
		$GLOBALS['wp_current_filter'] = array();
	}

	/** WordPress's, for name="value" and name=value. */
	private static function atts( string $text ): array {
		preg_match_all( '/([\w-]+)\s*=\s*(?:"([^"]*)"|([^\s"]+))(?:\s|$)/', $text, $m, PREG_SET_ORDER );
		$atts = array();
		foreach ( $m as $a ) {
			$atts[ strtolower( $a[1] ) ] = ( $a[2] ?? '' ) . ( $a[3] ?? '' );
		}
		return $atts;
	}

	/** The origin of the first shortcode in $text, as do_shortcode() finds it: without the slash of a "/]". */
	private static function origin( string $text ): ?array {
		preg_match( '/\[(cueflag(?:_transcript)?)(?![\w-])([^\]]*)/', $text, $m );
		return Stamp::origin( self::atts( (string) preg_replace( '#/$#D', '', $m[2] ) ), $m[1] );
	}

	public function test_other_text_is_left_alone(): void {
		foreach ( array(
			'No shortcode, title_field="x"',
			'[cueflag_block_slot id="x_field"][cueflag_time time="1_field"][cueflag-x a_field="b"]',
			'[[cueflag title_field="x" /]]', // shown as an example
		) as $text ) {
			$this->assertSame( $text, Stamp::add( $text, array( 10 ) ) );
		}
		$this->assertSame( '[cueflag title_field="x" /]', Stamp::add( '[cueflag title_field="x" /]', array( 10, 0 ) ) ); // of unknown origin
	}

	public function test_a_stamp_says_where_it_was_written(): void {
		foreach ( array( '[cueflag title_field="x" /]', '[cueflag playback_id="a" title="b"]', '[cueflag /]', '[cueflag_transcript src_field="x"]', '[cueflag transcript="12"]c[/cueflag]', "[cueflag playback_id=\"a\"\n captions=\" 7 \" /]" ) as $text ) {
			$done = Stamp::add( $text, array( 10 ) );
			$this->assertSame( array( 10 ), self::origin( $done ), $text );
			$this->assertSame( $done, Stamp::add( $done, array() ) ); // it keeps its own
			$this->assertSame( $text, Stamp::remove( $done ) );
			$this->assertNull( self::origin( $text ) );
		}
		$this->assertSame( array(), self::origin( Stamp::add( '[cueflag title_field="x" /]', array() ) ) ); // the site's own
		$this->assertNotSame( Stamp::add( '[cueflag title_field="x" /]', array() ), Stamp::add( '[cueflag title_field="x" /]', array() ) );
	}

	/** [cueflag … "x"/]: WordPress takes the slash for the tag's end, not a part of its last value. */
	public function test_no_space_before_the_slash(): void {
		foreach ( array( '[cueflag title_field="x"/]', '[cueflag title_field=x/]' ) as $text ) {
			$this->assertSame( array( 10 ), self::origin( Stamp::add( $text, array( 10 ) ) ), $text );
		}
		$json = Stamp::add( '{"text":"[cueflag title_field=\\u0022x\\u0022/]"}', array( 10 ) );
		$this->assertSame( array( 10 ), self::origin( json_decode( $json, true )['text'] ) );
	}

	/** A comment's unclosed "[cueflag …" takes in everything to the next "]", another tag's stamp too. */
	public function test_a_stamp_is_worth_only_what_was_written_with_it(): void {
		$done = Stamp::add( '[cueflag title_field="x" /]', array( 10 ) );
		$this->assertNull( self::origin( '[cueflag poster_field="secret" </p>' . $done ) );
		$this->assertNull( self::origin( '[cueflag transcript="9" </p>' . $done ) );
		$this->assertNull( self::origin( '[cueflag playback_id="a" </p>' . $done ) );
		$this->assertNull( self::origin( '[cueflag signed=on </p>' . $done ) );
		$this->assertNull( self::origin( '[cueflag ' . Stamp::add( '[cueflag_transcript playback_id="a" /]', array( 10 ) ) ) ); // another shortcode's
		$bare = Stamp::add( '[cueflag playback_id="a" /]', array( 10 ) );
		$atts = self::atts( substr( $bare, 8, -3 ) );
		$this->assertSame( array( 10 ), Stamp::origin( $atts, 'cueflag' ) );
		$this->assertNull( Stamp::origin( $atts + array( 0 => 'Signed' ), 'cueflag' ) ); // the word alone signs it too
		$this->assertNull( self::origin( str_replace( '"x"', '"y"', $done ) ) );
		$this->assertNull( self::origin( '[cueflag cueflag_stamp=' . str_repeat( 'a', 32 ) . ' title_field="x" /]' ) );
		Stamp::reset(); // another request
		$this->assertNull( self::origin( $done ) );
	}

	public function test_text_kept_in_a_block_s_attributes(): void {
		$json = Stamp::add( '<!-- wp:x/y {"text":"[cueflag title_field=\u0022a\u002d\u002db\u0022 /]"} /-->', array( 10 ) );
		$text = json_decode( substr( $json, 12, -5 ), true )['text'];
		$this->assertSame( array( 10 ), self::origin( $text ) );

		$inner = array( 'blockName' => 'core/shortcode', 'innerHTML' => '[cueflag title_field="x" /]', 'innerContent' => array( '[cueflag title_field="x" /]', null ) );
		$block = array( 'blockName' => 'x/y', 'attrs' => array( 'n' => 5, 'a' => array( 'b' => '[cueflag title_field="x" /]' ) ), 'innerBlocks' => array( $inner ) );
		$deep  = Stamp::add_to_block( $block, array( 10 ), true );
		$this->assertSame( 5, $deep['attrs']['n'] );
		$this->assertSame( array( 10 ), self::origin( $deep['attrs']['a']['b'] ) );
		$this->assertSame( array( 10 ), self::origin( $deep['innerBlocks'][0]['innerHTML'] ) );
		$this->assertSame( array( 10 ), self::origin( $deep['innerBlocks'][0]['innerContent'][0] ) );
		$this->assertNull( $deep['innerBlocks'][0]['innerContent'][1] );
		$this->assertSame( array( $inner ), Stamp::add_to_block( $block, array( 10 ), false )['innerBlocks'] );
	}

	/** The whole of it, in an element: its own text is stamped before a block prints a comment, and no stamp is left. */
	public function test_in_a_content_filter(): void {
		$GLOBALS['wp_current_filter'] = array( Kadence::HOOK );
		$content = Block::open_pass( '[cueflag title_field="x" /]<!-- wp:latest-comments /-->' );
		$this->assertSame( array(), Origin::of_shortcode( self::atts( $content ), 'cueflag' ) );
		$this->assertSame( array( 0 ), Origin::of_shortcode( array( 'title_field' => 'x' ), 'cueflag' ) ); // the same, in a comment
		$this->assertStringNotContainsString( 'cueflag_stamp', Block::close_pass( $content ) );
	}

	/** Text that comes from a pattern or a card is that post's too; another shortcode's or block's is nobody's. */
	public function test_in_what_blocks_bring_in(): void {
		$GLOBALS['wp_current_filter'] = array( Kadence::HOOK );
		Block::open_pass( '' );
		$text = array( 'blockName' => null, 'innerHTML' => '[cueflag title_field="x" /]' );
		$from = static fn( $parent = null ) => self::origin( Origin::enter( $text, null, $parent )['innerHTML'] );
		$this->assertSame( array(), $from() );
		Origin::embed( 'core/block', 50, fn() => $this->assertSame( array( 50 ), $from( new \stdClass() ) ) );
		Context::enter( false, 'presto_player', array(), array( 5 => '' ) );
		$this->assertNull( $from() );
		Context::leave( '', 'presto_player' );
		Origin::enter( array( 'blockName' => 'x/video' ) );
		$this->assertNull( $from() );
	}

	/** A block theme's template runs its shortcodes before any block, and our filters never see its text. */
	public function test_in_a_block_theme_s_template(): void {
		$atts = array( 'title_field' => 'x' );
		Functions\when( 'wp_is_block_theme' )->justReturn( true );
		$GLOBALS['_wp_current_template_content'] = 'x';
		$this->assertSame( array(), Origin::of_shortcode( $atts, 'cueflag' ) );
		Context::enter( false, 'presto_player', array(), array( 5 => '' ) );
		$this->assertSame( array( 0 ), Origin::of_shortcode( $atts, 'cueflag' ) );
		Context::leave( '', 'presto_player' );
		Origin::enter( array( 'blockName' => 'core/template-part' ) );
		$this->assertSame( array(), Origin::of_shortcode( $atts, 'cueflag' ) );
		Origin::enter( array( 'blockName' => 'core/latest-comments' ) );
		$this->assertSame( array( 0 ), Origin::of_shortcode( $atts, 'cueflag' ) );
	}
}
