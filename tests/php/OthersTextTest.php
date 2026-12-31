<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Mux\Signer;
use Cueflag\Origin;
use Cueflag\Ref;
use Cueflag\Render;
use Cueflag\Shortcodes;

/**
 * Text on the page that its author didn't write: WordPress runs a post's shortcodes after its blocks, so
 * also those in what a block printed, such as a visitor's comment in Latest Comments. On post 10, by user
 * 3, an editor; user 4 is an author.
 */
final class OthersTextTest extends TestCase {
	use FakeMuxCache;
	use ThrowawayKey;

	private const SIGNED = '[cueflag playback_id="SiHX00Vwg02X" signed="on"]';
	private string $role = 'editor';

	protected function setUp(): void {
		parent::setUp();
		Render::reset();
		$this->stub_player_context();
		FakeShortcodes::install();
		foreach ( array(
			'current_user_can'           => false,
			'is_user_logged_in'          => false,
			'wp_enqueue_script_module'   => null,
			'wp_enqueue_style'           => null,
			'is_singular'                => true,
			'get_queried_object_id'      => 10,
			'get_the_ID'                 => 10,
			'post_password_required'     => false,
			'is_post_publicly_viewable'  => true,
			'get_post_modified_time'     => 1796000000,
			'wp_is_block_theme'          => false,
			'did_action'                 => 0,
			'is_multisite'               => false,
			'has_filter'                 => 11,
			'get_post'                   => (object) array( 'ID' => 10, 'post_status' => 'publish', 'post_content' => '' ),
			// Media 123: a transcript on someone's draft, which an editor may read.
			'get_post_type'              => 'attachment',
			'get_post_mime_type'         => 'application/json',
			'get_post_status'            => 'draft',
			'is_post_status_viewable'    => false,
			'wp_get_post_parent_id'      => 77,
			'get_attached_file'          => '/uploads/t.json',
			'wp_get_upload_dir'          => array( 'basedir' => '/uploads', 'baseurl' => 'https://site.test/uploads' ),
			'site_url'                   => 'https://site.test',
		) as $name => $value ) {
			Functions\when( $name )->justReturn( $value );
		}
		Functions\when( 'get_option' )->alias( static fn( $n, $d = false ) => $d );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_filter' )->alias( static fn() => end( $GLOBALS['wp_current_filter'] ) );
		Functions\when( 'shortcode_parse_atts' )->alias( FakeShortcodes::atts( ... ) );
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, array_intersect_key( (array) $a, $d ) ) );
		Functions\when( 'get_post_field' )->alias( static fn( $f, $id ) => 'post_author' === $f ? array( 10 => 3, 50 => 4, 51 => 3, 52 => 5 )[ $id ] ?? '' : '' );
		Functions\when( 'user_can' )->alias( fn( $user, $cap, $id = null ) => null === $id
			? self::role_has( array( 3 => $this->role, 4 => 'author', 5 => 'administrator' )[ $user ] ?? '', $cap )
			: 3 === $user && 'editor' === $this->role );
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( 'RenderTestKid01', Signer::parse_key( self::throwaway()[0] ) ) );
		Shortcodes::register();
	}

	/** the_content of post 10: what a block of this name prints, and $content. $from: the synced pattern it is, if one. */
	private function page( string $content, string $printed = '', int $from = 0, string $name = 'x/titles' ): string {
		$GLOBALS['wp_current_filter'] = array( 'the_content' );
		$text = (string) Block::open_pass( $content );
		$html = '';
		if ( $from ) {
			$html = Origin::embed( 'core/block', $from, static fn() => Origin::enter( array( 'blockName' => null, 'innerHTML' => $printed ), null, new \stdClass() )['innerHTML'] );
		} elseif ( '' !== $printed ) {
			$block = array( 'blockName' => $name, 'attrs' => array(), 'innerHTML' => '' );
			Origin::enter( $block );
			$html = Origin::leave( '<ol><li><p>' . $printed . '</p></li></ol>', $block );
		}
		$html = (string) Block::close_pass( do_shortcode( Shortcodes::close_unclosed( Block::blocks_done( $html . $text ) ) ) );
		$GLOBALS['wp_current_filter'] = array();
		return $html;
	}

	/** @return list<bool> for each player in it, whether it holds tokens */
	private static function players( string $html ): array {
		preg_match_all( '#<cueflag-controller>|cueflag-unavailable#', $html, $all );
		preg_match_all( '#"tokens":\{"video"#', $html, $signed );
		return array( count( $all[0] ), count( $signed[0] ) );
	}

	public function test_the_author_s_own_signed_player_plays(): void {
		foreach ( array( self::SIGNED, '[cueflag playback_id="SiHX00Vwg02X" signed /]', '<!-- wp:shortcode -->' . self::SIGNED . '<!-- /wp:shortcode -->' ) as $content ) {
			$this->assertSame( array( 1, 1 ), self::players( $this->page( $content ) ), $content );
		}
		$this->role = 'author';
		$this->assertSame( array( 1, 0 ), self::players( $this->page( self::SIGNED ) ) );
	}

	public function test_a_comment_s_signed_player_does_not(): void {
		foreach ( array( self::SIGNED, '[cueflag playback_id="SiHX00Vwg02X" signed]', '[cueflag cueflag_stamp="' . str_repeat( 'a', 32 ) . '" playback_id="SiHX00Vwg02X" signed="on"]' ) as $comment ) {
			$html = $this->page( '', $comment );
			$this->assertSame( array( 1, 0 ), self::players( $html ), $comment );
			$this->assertStringNotContainsString( '"ref"', $html );
		}
		// The author's own, beside it, still plays.
		$this->assertSame( array( 2, 1 ), self::players( $this->page( self::SIGNED, self::SIGNED ) ) );
		// An unclosed one takes the author's in: neither its text nor its stamp is what was written.
		$this->assertSame( 0, self::players( $this->page( '', '[cueflag playback_id="SiHX00Vwg02X" signed="on" ' ) )[1] );
	}

	public function test_a_comment_s_transcript_of_a_signed_video_does_not_open(): void {
		$comment = '[cueflag_transcript src="captions" playback_id="SiHX00Vwg02X" signed="on"]';
		$this->assertStringNotContainsString( '"ref"', $this->page( '', $comment ) );
		$this->assertStringContainsString( '"ref"', $this->page( $comment ) );
		$this->assertStringNotContainsString( '"ref"', $this->page( '', '[cueflag_transcript src="https://site.test/uploads/t.json" signed="on"]' ) );
	}

	public function test_a_comment_can_t_name_a_file_only_the_author_may_read(): void {
		$claims = static fn( string $html ) => preg_match( '/"ref":"([A-Za-z0-9_-]+)"/', $html, $m ) ? (string) json_encode( Ref::open( $m[1] ) ) : '';
		$this->assertStringContainsString( 'a:123', $claims( $this->page( '[cueflag_transcript src="123"]' ) ) );
		$this->assertSame( '', $claims( $this->page( '', '[cueflag_transcript src="123"]' ) ) );
		$this->assertStringNotContainsString( 'a:123', $claims( $this->page( '', '[cueflag playback_id="SiHX00Vwg02X" transcript="123"]' ) ) );
	}

	public function test_a_comment_s_public_player_still_shows(): void {
		$html = $this->page( '', '[cueflag playback_id="SiHX00Vwg02X"]' );
		$this->assertStringContainsString( '<cueflag-controller>', $html );
	}

	/** Its editor chose it: someone else may write a synced pattern, and change it later. */
	public function test_a_synced_pattern_s_author_needs_the_role_too(): void {
		$this->assertSame( array( 1, 1 ), self::players( $this->page( '', self::SIGNED, 51 ) ) );
		$this->assertSame( array( 1, 0 ), self::players( $this->page( '', self::SIGNED, 50 ) ) );
	}

	public function test_a_site_can_vouch_for_what_a_plugin_prints(): void {
		Filters\expectApplied( 'cueflag_signed_source_allowed' )->once()->with( false, array( 0 ), \Mockery::type( \Cueflag\Resource::class ), '' )->andReturn( true );
		$this->assertSame( array( 1, 1 ), self::players( $this->page( '', self::SIGNED ) ) );
	}

	/** A theme's or a plugin's own do_shortcode(), outside the content: its code decides, as before. */
	public function test_a_theme_s_own_php_is_not_asked(): void {
		$this->assertSame( array( 1, 1 ), self::players( do_shortcode( self::SIGNED ) ) );
	}

	/** What $text prints, as a synced pattern by an author, outside any content. */
	private static function by_an_author( string $text ): string {
		return Origin::embed( 'core/block', 50, static fn() => do_shortcode( Origin::enter( array( 'blockName' => null, 'innerHTML' => $text ), null, new \stdClass() )['innerHTML'] ) );
	}

	/** A comment's text can't reach the content's shortcodes: a gate stays whole, whatever it leaves open. */
	public function test_a_comment_can_t_open_a_gate_below_it(): void {
		add_shortcode( 'members', static fn() => 'JOIN' );
		add_shortcode( 'gallery', static fn() => 'GALLERY' );
		foreach ( array( 'core/latest-comments', 'core/latest-posts', 'core/post-comments', 'core/avatar', 'core/comment-reply-link', 'core/post-comments-form', 'core/search', 'core/post-excerpt', 'core/post-navigation-link', 'core/post-author-name', 'core/breadcrumbs', 'core/read-more', 'core/post-content', 'core/footnotes', 'core/page-list', 'core/post-terms', 'core/tag-cloud', 'core/categories', 'core/term-name', 'core/term-description', 'kadence/posts' ) as $name ) {
			$this->assertStringEndsWith( 'JOIN', $this->page( '[members level="x"]' . self::SIGNED . '[/members]', '[gallery', 0, $name ), $name );
		}
		foreach ( array( 'nice', '[gallery', '[cueflag', '[cueflag_playlist', '[cueflag_playlist]', self::SIGNED ) as $comment ) {
			$html = $this->page( '[members level="x"][cueflag_playlist]' . self::SIGNED . '[/cueflag][/cueflag_playlist][/members]', $comment, 0, 'core/latest-comments' );
			$this->assertSame( array( 0, 0 ), self::players( $html ), $comment );
			$this->assertStringEndsWith( 'JOIN', $html, $comment );
		}
		$slot  = '[' . Block::SLOT . ' id="' . str_repeat( 'a', 32 ) . '"]';
		$block = array( 'blockName' => 'core/latest-posts', 'attrs' => array(), 'innerHTML' => '' );
		Origin::enter( $block );
		$this->assertSame( '[x]', Origin::leave( '[x]', $block ), 'outside any content' );
		$GLOBALS['wp_current_filter'] = array( 'the_content' );
		Block::open_pass( 'x' );
		$legacy = array( 'blockName' => 'core/comments', 'attrs' => array( 'legacy' => true ), 'innerHTML' => '' );
		$modern = array( 'blockName' => 'core/comments', 'attrs' => array(), 'innerHTML' => '' );
		Origin::enter( $legacy );
		$this->assertSame( '&#091;gallery<script>a=[1]</script>&#091;', Origin::leave( '[gallery<script>a=[1]</script>[', $legacy ), 'a script is left as it is' );
		foreach ( array( array( array( 'idBase' => 'recent-comments' ), '&#091;x]' ), array( array( 'id' => 'recent-comments-2' ), '&#091;x]' ), array( array( 'idBase' => 'tag_cloud' ), '&#091;x]' ), array( array( 'idBase' => 'text' ), '[x]' ), array( array( 'id' => array() ), '[x]' ), array( array(), '[x]' ) ) as list( $attrs, $printed ) ) {
			$widget = array( 'blockName' => 'core/legacy-widget', 'attrs' => $attrs, 'innerHTML' => '' );
			Origin::enter( $widget );
			$this->assertSame( $printed, Origin::leave( '[x]', $widget ), (string) wp_json_encode( $attrs ) );
		}
		Origin::enter( $modern );
		$this->assertSame( '[members]', Origin::leave( '[members]', $modern ), 'its own blocks answer for themselves' );
		Origin::enter( $block );
		$this->assertSame( '&#091;x]' . $slot . '&#091;' . Block::SLOT . ' ', Origin::leave( '[x]' . $slot . '[' . Block::SLOT . ' ', $block ) );
	}

	/** Another site's answer for a link: WordPress puts it in the content before the blocks, unmarked. */
	public function test_an_embed_s_text_is_not_the_author_s(): void {
		add_shortcode( 'members', static fn() => 'JOIN' );
		add_shortcode( 'gallery', static fn() => 'GALLERY' );
		$embed = static fn( string $title ) => '<blockquote class="wp-embedded-content"><a href="https://other.test/p/">' . $title . '</a></blockquote>';
		$this->assertSame( array( 1, 1 ), self::players( $this->page( $embed( self::SIGNED ) ) ), 'as it would be' );
		foreach ( array( self::SIGNED, '[cueflag playback_id=SiHX00Vwg02X signed=1]' ) as $title ) {
			$this->assertSame( array( 0, 0 ), self::players( $this->page( Origin::embedded( $embed( $title ) ) ) ), $title );
			$this->assertSame( array( 1, 1 ), self::players( $this->page( Origin::embedded( $embed( $title ) ) . self::SIGNED ) ), 'the author’s own, below it' );
		}
		$this->assertStringEndsWith( 'JOIN', $this->page( Origin::embedded( $embed( '[gallery' ) ) . '[members level="x"]' . self::SIGNED . '[/members]' ) );
		$this->assertSame( '<iframe title="&#091;a]"></iframe><script>a=[1]</script>', Origin::embedded( '<iframe title="[a]"></iframe><script>a=[1]</script>' ) );
		$this->assertFalse( Origin::embedded( false ), 'no answer' );
	}

	public function test_an_embed_is_asked_about_before_any_plugin_changes_it(): void {
		Filters\expectAdded( 'embed_oembed_html' )->once()->with( array( Origin::class, 'embedded' ), PHP_INT_MIN );
		Filters\expectAdded( 'embed_handler_html' )->never(); // WordPress's own answers [video] there
		Origin::register();
		$this->addToAssertionCount( 2 );
	}

	/** WordPress runs [embed] with a do_shortcode() of its own, which ends by making brackets of &#91;. */
	public function test_an_embed_s_text_stays_text_through_another_pass(): void {
		$html = Origin::embedded( '<a>[gallery [cueflag playback_id=SiHX00Vwg02X signed=1]</a>' );
		$this->assertSame( $html, strtr( $html, array( '&#91;' => '[', '&#93;' => ']' ) ) );
	}

	/** Longer than PCRE's limit for one that backtracks: the script would be broken, and the slot lost. */
	public function test_a_very_long_script_is_left_alone(): void {
		$slot = '[' . Block::SLOT . ' id="' . str_repeat( 'a', 32 ) . '"]';
		$long = '<script>' . str_repeat( 'a=[1];if(a<2){}', 200000 ) . '</script>' . $slot;
		$this->assertTrue( $long . '&#091;x' === Origin::embedded( $long . '[x' ) );
	}

	/** A block can show a term's name or, in a query, a field of someone else's post: only that is changed. */
	public function test_text_bound_to_something_else(): void {
		$bound = static fn( string $source, string $attribute = 'content' ) => Origin::bound( '[x]', $source, array(), null, $attribute );
		$this->assertSame( '[x]', $bound( 'core/term-data' ), 'outside any content' );
		$GLOBALS['wp_current_filter'] = array( 'the_content' );
		Block::open_pass( 'x' );
		$this->assertSame( '&#091;x]', $bound( 'core/term-data' ) );
		$this->assertSame( '[x]', $bound( 'core/term-data', 'url' ), 'an attribute' );
		$this->assertSame( '[x]', $bound( 'core/post-meta' ), 'the post’s own field' );
		Origin::enter( array( 'blockName' => 'core/post-template', 'attrs' => array(), 'innerHTML' => '' ) );
		$this->assertSame( '&#091;x]', $bound( 'core/post-meta' ), 'another post’s field' );
		$this->assertSame( '[x]', $bound( 'core/pattern-overrides' ), 'typed in this post' );
		$this->assertNull( Origin::bound( null, 'core/post-meta', array(), null, 'content' ) );
	}

	/** What the block prints, inside a block of this name with these attributes. */
	private static function inside( array $in, string $name, array $attrs, string $html = '[x]' ): string {
		Origin::reset();
		$GLOBALS['wp_current_filter'] = array( 'the_content' );
		Block::open_pass( 'x' );
		Origin::enter( array( 'blockName' => $in[0], 'attrs' => $in[1] ?? array(), 'innerHTML' => '' ) );
		return Origin::leave( $html, array( 'blockName' => $name, 'attrs' => $attrs, 'innerHTML' => '' ) );
	}

	public function test_blocks_that_print_others_text_only_at_times(): void {
		$library = array( 'dynamicContent' => array( 'source' => 'x' ) );
		$this->assertSame( '&#091;x]', self::inside( array( 'core/gallery', $library ), 'core/image', array() ), 'a caption from the library' );
		$this->assertSame( '[x]', self::inside( array( 'core/gallery' ), 'core/image', array() ), 'a typed one' );
		$this->assertSame( '[members]x[/members]', self::inside( array( 'core/group' ), 'core/gallery', $library, '[members]x[/members]' ), 'the gallery’s own caption' );
		foreach ( array(
			array( 'dynamiclist', array(), true ), array( 'dynamiclist', array( 'type' => 'meta' ), false ),
			array( 'dynamichtml', array( 'field' => 'post|post_title' ), true ), array( 'dynamichtml', array( 'field' => 'post|post_custom_field' ), false ),
			array( 'dynamichtml', array( 'field' => 'post|post_title', 'useRepeaterContext' => true ), false ), array( 'dynamichtml', array( 'field' => array() ), false ),
		) as list( $name, $attrs, $others ) ) {
			$this->assertSame( $others ? '&#091;x]' : '[x]', self::inside( array( 'core/post-template' ), "kadence/$name", $attrs ), $name . wp_json_encode( $attrs ) );
			$this->assertSame( '[x]', self::inside( array( 'core/group' ), "kadence/$name", $attrs ), 'this post’s own' );
		}
	}

	/** An open "[cueflag" in front of the author's transcript would make a player of it, with the author's stamp. */
	public function test_a_stamp_is_no_use_to_another_shortcode(): void {
		$transcript = '[cueflag_transcript src="captions" playback_id="SiHX00Vwg02X" signed="on" /]';
		$this->assertSame( 0, self::players( $this->page( $transcript, '[cueflag ' ) )[1] );
	}

	/** A block theme's template: its own text is the site's, but not what a pattern or another block brings in. */
	public function test_in_a_block_theme_s_template(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( true );
		Functions\when( 'current_filter' )->justReturn( false );
		$GLOBALS['_wp_current_template_content'] = 'x';
		$this->assertSame( array( 1, 1 ), self::players( do_shortcode( self::SIGNED ) ) );
		$this->assertSame( array( 1, 0 ), self::players( self::by_an_author( self::SIGNED ) ) );
		$this->assertStringNotContainsString( '"ref"', self::by_an_author( '[cueflag_transcript src="123"]' ) );
		// Latest Posts, whole posts: it runs their shortcodes itself.
		Origin::enter( array( 'blockName' => 'core/latest-posts', 'attrs' => array(), 'innerHTML' => '' ) );
		$this->assertSame( array( 1, 0 ), self::players( do_shortcode( self::SIGNED ) ) );
	}

	/** A site that runs shortcodes in comments, outside any content. */
	public function test_in_a_comment_s_own_filter(): void {
		$GLOBALS['wp_current_filter'] = array( 'comment_text' );
		$this->assertSame( array( 1, 0 ), self::players( do_shortcode( self::SIGNED ) ) );
	}

	/** Mux hasn't said, or couldn't: a reference given out now would be a signed one's later. */
	public function test_a_video_mux_may_yet_call_signed(): void {
		$this->fake_mux_cache();
		$id         = 'SiHX00Vwg02X';
		$player     = '[cueflag playback_id="' . $id . '"]';
		$shown      = fn( string $content, string $printed = '', int $from = 0 ) => str_contains( $this->page( $content, $printed, $from ), '"ref"' );
		$this->role = 'author'; // the post's own, by an author: Access::check() asks about them later
		$this->assertSame( array( true, false, false ), array( $shown( $player ), $shown( '', $player ), $shown( '', $player, 50 ) ), 'not asked yet' );
		$this->put_mux_error( $id, 'unavailable' );
		$this->assertSame( array( true, false ), array( $shown( $player ), $shown( '', $player ) ), 'a failed lookup' );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		$this->assertFalse( $shown( '', $player ), 'outside any post' );
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 10 );
		$this->assertTrue( $shown( '', $player, 52 ), 'an administrator’s pattern in an author’s post' );
		$this->put_mux_error( $id, 'not_found' );
		$this->assertTrue( $shown( '', $player ), 'not one of this account' );
		$this->put_mux( $id, array( 'policy' => 'public' ) );
		$this->assertSame( array( true, true, true ), array( $shown( $player ), $shown( '', $player ), $shown( '', $player, 50 ) ), 'public' );
	}

	/** What cueflag_signed_source_allowed is told, so a site can vouch for one plugin and not for comments. */
	public function test_what_printed_it(): void {
		$seen = array();
		Filters\expectApplied( 'cueflag_signed_source_allowed' )->andReturnUsing( static function ( $allowed, $posts, $resource, $by ) use ( &$seen ) {
			$seen[] = $by;
			return $allowed;
		} );
		$this->page( '', self::SIGNED );
		$GLOBALS['wp_current_filter'] = array( 'the_content' );
		Block::open_pass( 'x' );
		do_shortcode( self::SIGNED ); // a builder's code, before the blocks
		$block = array( 'blockName' => 'x/video', 'attrs' => array(), 'innerHTML' => '' );
		Origin::enter( $block );
		do_shortcode( self::SIGNED );
		Origin::leave( '', $block );
		\Cueflag\Context::enter( false, 'lesson_video' );
		do_shortcode( self::SIGNED );
		$this->assertSame( array( '', 'php', 'x/video', 'lesson_video' ), $seen );
	}
}
