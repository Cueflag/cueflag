<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Access;
use Cueflag\Assets;
use Cueflag\Block;
use Cueflag\Integrations\FluentCommunity;
use Cueflag\Integrations\Requirement;
use Cueflag\Progress\Policy;
use Cueflag\Progress\Store;
use Cueflag\Ref;
use Cueflag\Render;
use Cueflag\Resource;
use Cueflag\Rest;
use FluentCommunity\App\Models\User;
use FluentCommunity\App\Services\Helper;
use FluentCommunity\Modules\Course\Model\Course;
use FluentCommunity\Modules\Course\Model\CourseLesson;
use FluentCommunity\Modules\Course\Services\CourseHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

require_once __DIR__ . '/stubs/fluent-community.php';

final class FluentCommunityTest extends TestCase {
	use ThrowawayKey;
	use FakeMuxCache;
	use FakeMuxCache;

	/** @var array<string, list<array>> what parse_blocks() returns for each body */
	private array $parsed = array();
	private int $parses = 0;
	/** @var array<string, mixed> */
	private array $options = array();
	private int $user = 0;
	/** @var array<int, array<string, mixed>> user meta, by user and key */
	private array $meta = array();
	/** @var list<array{0: int, 1: string, 2: mixed}> */
	private array $writes = array();
	/** @var list<array{0: int, 1: string}> */
	private array $cleared = array();
	/** @var list<array> delete_metadata()'s arguments */
	private array $deleted = array();
	/** @var array<string, array> */
	private array $routes = array();
	/** How many fake the_content filters are running (doing_filter() reads it). */
	private int $content = 0;
	/** The progress table (seconds mode reads it). */
	private FakeProgressDb $db;
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		$this->parsed  = array();
		$this->parses  = 0;
		$this->options = array();
		$this->user    = 0;
		$this->meta    = array();
		$this->writes  = array();
		$this->cleared = array();
		$this->deleted = array();
		$this->routes  = array();
		Store::reset_cache();
		$this->db        = new FakeProgressDb();
		$GLOBALS['wpdb'] = $this->db;
		$this->was_log   = (string) ini_set( 'error_log', '/dev/null' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true ); // FC serves lessons over REST
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'parse_blocks' )->alias(
			function ( $m ) {
				++$this->parses;
				return $this->parsed[ $m ] ?? array();
			}
		);
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->user > 0 );
		Functions\when( 'get_user_meta' )->alias( fn( $u, $k = '', $single = false ) => $this->meta[ $u ][ $k ] ?? '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( $u, $k, $v ) {
				$this->writes[]        = array( $u, $k, $v );
				$this->meta[ $u ][ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_user_meta' )->alias(
			function ( $u, $k ) {
				$this->cleared[] = array( $u, $k );
				unset( $this->meta[ $u ][ $k ] );
				return true;
			}
		);
		Functions\when( 'delete_metadata' )->alias(
			function ( ...$args ) {
				$this->deleted[] = $args;
				return true;
			}
		);
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) {
				$this->routes[ $ns . $route ] = $args;
				return true;
			}
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		// FC renders a lesson body through the_content: in_content() stands in for it.
		$this->content = 0;
		Functions\when( 'doing_filter' )->alias( fn( $hook = null ) => 'the_content' === $hook && $this->content > 0 );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		unset( $GLOBALS['wpdb'] );
		FluentCommunity::reset();
		Helper::reset();
		Course::reset();
		CourseLesson::reset();
		CourseHelper::reset();
		\FluentCommunity\Modules\Course\Services\LessonVideoGateService::reset();
		parent::tearDown();
	}

	/** A lesson body holding $blocks (parse_blocks() is faked: it returns them for this body). */
	private function body( array ...$blocks ): string {
		$body                  = '<!-- wp:cueflag/player /--><!-- body ' . count( $this->parsed ) . ' -->';
		$this->parsed[ $body ] = $blocks;
		return $body;
	}

	private static function player( array $attrs ): array {
		return array( 'blockName' => 'cueflag/player', 'attrs' => $attrs, 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() );
	}

	private static function columns( array ...$inner ): array {
		$column = array( 'blockName' => 'core/column', 'attrs' => array(), 'innerBlocks' => $inner, 'innerHTML' => '', 'innerContent' => array() );
		return array( 'blockName' => 'core/columns', 'attrs' => array(), 'innerBlocks' => array( $column ), 'innerHTML' => '', 'innerContent' => array() );
	}

	/** The site's settings, as saved. */
	private function settings( array $saved ): void {
		$this->options['cueflag_settings'] = $saved;
	}

	/**
	 * Course 7 (published), its lesson 21 (published) requiring mux:abc, and student 5, enrolled,
	 * logged in, not a course admin, with no record yet.
	 *
	 * @return array{0: Course, 1: CourseLesson}
	 */
	private function course(): array {
		$course              = new Course( 7 );
		Course::$rows[7]     = $course;
		$lesson              = new CourseLesson( 21, 7, $this->body( self::player( array( 'playbackId' => 'abc' ) ) ), course: $course );
		CourseLesson::$rows[21] = $lesson;
		CourseHelper::$enrolled = array( 7 );
		$this->user          = 5;
		Helper::$user        = (object) array( 'ID' => 5 );
		return array( $course, $lesson );
	}

	/**
	 * FC's un-complete, as its completion route runs it: the completion filter with "incomplete"
	 * while the lesson is still completed, then FC's lesson_marked_incomplete.
	 */
	private function uncomplete( CourseLesson $lesson, mixed $user = 5 ): void {
		CourseHelper::$completed = array( $lesson->id );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'incomplete' ) );
		CourseHelper::$completed = array();
		FluentCommunity::lesson_incomplete( $lesson, $user );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_boot_without_fluentcommunity_adds_nothing(): void {
		FluentCommunity::boot();
		$this->assertFalse( has_action( 'fluent_community/portal_head', array( FluentCommunity::class, 'portal_head' ) ) );
		$this->assertFalse( has_action( 'fluent_community/portal_footer', array( FluentCommunity::class, 'portal_footer' ) ) );
		$this->assertFalse( has_filter( 'fluent_community/allowed_block_types', array( FluentCommunity::class, 'allowed_blocks' ) ) );
		$this->assertFalse( has_action( 'fluent_enqueue_block_editor_assets', array( FluentCommunity::class, 'editor_assets' ) ) );
		$this->assertFalse( has_filter( 'fluent_com_editor/asset_listed_slugs', array( FluentCommunity::class, 'editor_slugs' ) ) );
		$this->assertFalse( has_filter( 'fluent_community/asset_listed_slugs', array( FluentCommunity::class, 'editor_slugs' ) ) );
		$this->assertFalse( has_filter( 'fluent_community/is_allowed_to_complete_lesson', array( FluentCommunity::class, 'allowed' ) ) );
		$this->assertFalse( has_action( 'rest_api_init', array( FluentCommunity::class, 'register_route' ) ) );
		$this->assertFalse( has_filter( 'fluent_community/course/lesson_access_info', array( FluentCommunity::class, 'lesson_access' ) ) );
		$this->assertFalse( has_filter( 'cueflag_render_scope', array( FluentCommunity::class, 'render_scope' ) ) );
		$this->assertFalse( has_filter( 'cueflag_can_view', array( FluentCommunity::class, 'can_view' ) ) );
		$this->assertFalse( has_filter( 'rest_post_dispatch', array( FluentCommunity::class, 'end_of_response' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_boot_with_fluentcommunity_adds_the_hooks(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.16.0' );
		FluentCommunity::boot();
		$this->assertNotFalse( has_action( 'fluent_community/portal_head', array( FluentCommunity::class, 'portal_head' ) ) );
		$this->assertNotFalse( has_action( 'fluent_community/portal_footer', array( FluentCommunity::class, 'portal_footer' ) ) );
		$this->assertNotFalse( has_filter( 'fluent_community/allowed_block_types', array( FluentCommunity::class, 'allowed_blocks' ) ) );
		$this->assertNotFalse( has_action( 'fluent_enqueue_block_editor_assets', array( FluentCommunity::class, 'editor_assets' ) ) );
		$this->assertNotFalse( has_filter( 'fluent_com_editor/asset_listed_slugs', array( FluentCommunity::class, 'editor_slugs' ) ) );
		$this->assertNotFalse( has_filter( 'fluent_community/asset_listed_slugs', array( FluentCommunity::class, 'editor_slugs' ) ) );
		// Completion: after FC's own gate (meta at 10, completion at 11).
		$this->assertSame( 20, has_filter( 'fluent_community/lesson/get_public_meta', array( FluentCommunity::class, 'public_meta' ) ) );
		$this->assertSame( 20, has_filter( 'fluent_community/is_allowed_to_complete_lesson', array( FluentCommunity::class, 'allowed' ) ) );
		$this->assertNotFalse( has_filter( 'fluent_community/course_lesson_api_response', array( FluentCommunity::class, 'lesson_response' ) ) );
		$this->assertNotFalse( has_filter( 'fluent_community/course_api_response', array( FluentCommunity::class, 'course_response' ) ) );
		$this->assertNotFalse( has_action( 'fluent_community/course/lesson_marked_incomplete', array( FluentCommunity::class, 'lesson_incomplete' ) ) );
		$this->assertNotFalse( has_action( 'fluent_community/course/progress_reset', array( FluentCommunity::class, 'progress_reset' ) ) );
		$this->assertNotFalse( has_action( 'fluent_community/lesson/before_deleted', array( FluentCommunity::class, 'lesson_deleted' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( FluentCommunity::class, 'register_route' ) ) );
		// Lesson binding: the window sees FC's final answer; FC's decision comes before other integrations'.
		$this->assertSame( PHP_INT_MAX, has_filter( 'fluent_community/course/lesson_access_info', array( FluentCommunity::class, 'lesson_access' ) ) );
		$this->assertSame( PHP_INT_MIN, has_filter( 'the_content', array( FluentCommunity::class, 'body_begins' ) ) ); // before anything changes the body
		$this->assertSame( 10, has_filter( 'cueflag_render_scope', array( FluentCommunity::class, 'render_scope' ) ) );
		$this->assertSame( 5, has_filter( 'cueflag_can_view', array( FluentCommunity::class, 'can_view' ) ) );
		// The window closes when a REST response is done, after everything else has seen it.
		$this->assertSame( PHP_INT_MAX, has_filter( 'rest_post_dispatch', array( FluentCommunity::class, 'end_of_response' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_boot_takes_every_argument_the_binding_hooks_pass(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.16.0' );
		\Brain\Monkey\Filters\expectAdded( 'fluent_community/course/lesson_access_info' )->once()->with( array( FluentCommunity::class, 'lesson_access' ), PHP_INT_MAX, 5 );
		\Brain\Monkey\Filters\expectAdded( 'cueflag_render_scope' )->once()->with( array( FluentCommunity::class, 'render_scope' ), 10, 2 );
		\Brain\Monkey\Filters\expectAdded( 'cueflag_can_view' )->once()->with( array( FluentCommunity::class, 'can_view' ), 5, 4 );
		FluentCommunity::boot();
		$this->addToAssertionCount( 3 ); // Mockery checks the three expectations at tear-down
	}

	public function test_portal_head_prints_the_critical_css_once(): void {
		ob_start();
		FluentCommunity::portal_head();
		$out = (string) ob_get_clean();
		$this->assertSame( '<style id="cueflag-fc-critical">' . Assets::critical_css() . '</style>', trim( $out ) );
		$this->assertSame( 1, substr_count( $out, '<style' ) );
	}

	public function test_config_urls_and_strings(): void {
		$config = FluentCommunity::config();
		$this->assertSame( add_query_arg( 'ver', Assets::version(), CUEFLAG_URL . 'assets/build/cueflag.js' ), $config['js'] );
		$this->assertSame( add_query_arg( 'ver', Assets::version(), CUEFLAG_URL . 'assets/build/cueflag.css' ), $config['css'] );
		$this->assertSame( 'https://site.test/wp-json/cueflag/v1/fc/ended', $config['rest'] );
		// Phase 2 (Task 6) adds the seconds-mode strings after Phase 3's five.
		$this->assertSame( array( 'pending', 'pendingNamed', 'done', 'completing', 'retrying', 'failed', 'secondsPending', 'secondsPendingNamed', 'secondsMinutes', 'secondsSeconds', 'unsaved', 'unsavedStopped' ), array_keys( $config['i18n'] ) );
		$this->assertSame( 'Watch at least %s%% of this video to complete the lesson.', $config['i18n']['secondsPending'] );
		$this->assertSame( '%1$s of %2$s minutes so far.', $config['i18n']['secondsMinutes'] );
		$this->assertSame( '%1$s of %2$s seconds so far.', $config['i18n']['secondsSeconds'] );
		$this->assertSame( 'Your progress couldn’t be saved yet. It will try again.', $config['i18n']['unsaved'] );
		$this->assertSame( 'Your progress couldn’t be saved. Reload the page to keep saving your progress.', $config['i18n']['unsavedStopped'] );
		$this->assertSame( 'Watch this video to the end to complete this lesson.', $config['i18n']['pending'] );
		$this->assertSame( 'Video watched. You can now complete this lesson.', $config['i18n']['done'] );
		$this->assertSame( 'Video watched. The lesson will be marked complete.', $config['i18n']['completing'] );
		$this->assertSame( 'Couldn’t save that you watched this video. Trying again…', $config['i18n']['retrying'] );
		$this->assertSame( 'Couldn’t save that you watched this video. Reload the page and try again.', $config['i18n']['failed'] );
	}

	public function test_portal_footer_prints_the_config_then_the_module(): void {
		ob_start();
		FluentCommunity::portal_footer();
		$out = (string) ob_get_clean();
		$config = FluentCommunity::config();
		$json   = \Cueflag\Html::json( $config );
		$module = '<script type="module" src="' . CUEFLAG_URL . 'assets/build/cueflag-fc.js?ver=' . Assets::version() . '" id="cueflag-fc-js"></script>';
		$this->assertStringContainsString( '<script type="application/json" id="cueflag-fc-config">' . $json . '</script>', $out );
		$this->assertStringContainsString( $module, $out );
		$this->assertLessThan( strpos( $out, 'id="cueflag-fc-js"' ), strpos( $out, 'id="cueflag-fc-config"' ) );
		$this->assertSame( $config, json_decode( $json, true ) );
	}

	public function test_portal_footer_prints_nothing_without_a_build(): void {
		Assets::reset( sys_get_temp_dir() . '/cueflag-no-such-build/' );
		ob_start();
		FluentCommunity::portal_footer();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_portal_footer_prints_nothing_without_the_portal_loader(): void {
		$this->without_portal_loader(
			function (): void {
				ob_start();
				FluentCommunity::portal_footer();
				$this->assertSame( '', (string) ob_get_clean() );
			}
		);
	}

	/**
	 * Runs $test with a build that has cueflag.js but no cueflag-fc.js: players render, but
	 * nothing in the portal could report a video's end.
	 */
	private function without_portal_loader( callable $test ): void {
		$dir = sys_get_temp_dir() . '/cueflag-build-' . uniqid() . '/';
		mkdir( $dir );
		file_put_contents( $dir . 'cueflag.js', '//' );
		Assets::reset( $dir );
		try {
			$this->assertTrue( Assets::built() );
			$test();
		} finally {
			unlink( $dir . 'cueflag.js' );
			rmdir( $dir );
		}
	}

	public function test_allowed_blocks_adds_ours_once(): void {
		$once = FluentCommunity::allowed_blocks( array( 'core/paragraph' ) );
		$this->assertSame( array( 'core/paragraph', 'cueflag/player', 'cueflag/playlist', 'cueflag/history' ), $once );
		$this->assertSame( $once, FluentCommunity::allowed_blocks( $once ) );
		$this->assertSame( 'all', FluentCommunity::allowed_blocks( 'all' ) );
		$this->assertNull( FluentCommunity::allowed_blocks( null ) );
	}

	public function test_editor_assets_enqueues_the_block_scripts(): void {
		Functions\when( 'generate_block_asset_handle' )->alias( static fn( $block, $field, $i = 0 ) => str_replace( '/', '-', $block ) . '-editor-script' . ( $i ? '-' . ( $i + 1 ) : '' ) );
		$enqueued = array();
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle ) use ( &$enqueued ) {
			$enqueued[] = $handle;
		} );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_add_inline_script' )->justReturn( true );
		FluentCommunity::editor_assets();
		$this->assertSame( array( Block::HELPERS_HANDLE, 'cueflag-player-editor-script-2', 'cueflag-playlist-editor-script', 'cueflag-history-editor-script' ), $enqueued );
	}

	public function test_editor_assets_bootstraps_only_our_block_definition_after_wp_blocks(): void {
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'cueflag-player-editor-script-2' );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'get_block_editor_server_block_settings' )->justReturn( array(
			'cueflag/player' => array( 'title' => 'Cueflag Player', 'attributes' => array( 'playbackId' => array( 'type' => 'string' ) ) ),
			'other/block'    => array( 'title' => 'Other plugin' ),
		) );
		$calls = array();
		Functions\when( 'wp_add_inline_script' )->alias( static function ( ...$args ) use ( &$calls ) {
			$calls[] = $args;
			return true;
		} );
		Functions\when( 'current_user_can' )->justReturn( false );
		FluentCommunity::editor_assets();
		// The bootstrap, then the Mux picker's data (Block::editor_data(): FC's editor page doesn't
		// fire enqueue_block_editor_assets).
		$this->assertCount( 2, $calls );
		$this->assertSame( 'cueflag-player-editor-script-2', $calls[1][0] );
		$this->assertStringStartsWith( 'window.cueflagEditor = Object.assign(', $calls[1][1] );
		$this->assertSame( 'wp-blocks', $calls[0][0] );
		$this->assertSame( 'after', $calls[0][2] );
		$this->assertStringStartsWith( 'wp.blocks.unstable__bootstrapServerSideBlockDefinitions({"cueflag\/player":', $calls[0][1] );
		$this->assertStringContainsString( 'Cueflag Player', $calls[0][1] );
		$this->assertStringNotContainsString( 'other', $calls[0][1] );
	}

	public function test_editor_assets_bootstrap_cannot_close_its_script(): void {
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'x' );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'get_block_editor_server_block_settings' )->justReturn( array(
			'cueflag/player' => array( 'description' => '</script><script>alert(1)</script>' ),
		) );
		Functions\when( 'current_user_can' )->justReturn( false );
		$js = '';
		Functions\when( 'wp_add_inline_script' )->alias( static function ( $h, $code ) use ( &$js ) {
			$js = 'wp-blocks' === $h ? $code : $js;
			return true;
		} );
		FluentCommunity::editor_assets();
		$this->assertNotSame( '', $js );
		$this->assertStringNotContainsString( '</script', $js );
		$this->assertStringNotContainsString( '<script', $js );
	}

	public function test_editor_assets_bootstrap_skips_a_missing_entry(): void {
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'x' );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'get_block_editor_server_block_settings' )->justReturn( array( 'other/block' => array() ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		$called = false;
		Functions\when( 'wp_add_inline_script' )->alias( static function ( $h ) use ( &$called ) {
			$called = $called || 'wp-blocks' === $h;
			return true;
		} );
		FluentCommunity::editor_assets();
		$this->assertFalse( $called );
	}

	public function test_editor_slugs_appends_the_plugin_folder_pattern(): void {
		$slugs = FluentCommunity::editor_slugs( array( '\/gutenberg\/' ) );
		$this->assertSame( array( '\/gutenberg\/', '\/cueflag\/' ), $slugs );
		// FC joins them with "|" inside #...#, as a regex.
		$this->assertSame( 1, preg_match( '#' . implode( '|', $slugs ) . '#', '//x.test/wp-content/plugins/cueflag/blocks/player/editor.js' ) );
		$this->assertSame( 0, preg_match( '#' . implode( '|', $slugs ) . '#', '//x.test/wp-content/plugins/other/a.js' ) );
	}

	public function test_portal_footer_config_cannot_close_its_script(): void {
		// A translation or URL holding "</script><!--" must not end the JSON block or open a comment.
		Functions\when( '__' )->alias( static fn( $t ) => $t . '</script><!--' );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p . '?x=</script><!--' );
		ob_start();
		FluentCommunity::portal_footer();
		$out   = (string) ob_get_clean();
		$open  = '<script type="application/json" id="cueflag-fc-config">';
		$start = strpos( $out, $open );
		$this->assertNotFalse( $start );
		$start += strlen( $open );
		$end    = strpos( $out, "</script>\n<script type=\"module\"", $start );
		$this->assertNotFalse( $end );
		$json = substr( $out, $start, $end - $start );
		$this->assertStringNotContainsString( '</script', $json );
		$this->assertStringNotContainsString( '<!--', $json );
		$this->assertStringNotContainsString( '<', $json );
		$decoded = json_decode( $json, true );
		$this->assertSame( FluentCommunity::config(), $decoded );
		$this->assertStringEndsWith( '</script><!--', $decoded['i18n']['pending'] );
	}

	// required(): the one media key a lesson needs (owner, Q2: the first counted video only).

	public function test_required_is_empty_without_a_player_block(): void {
		$this->assertSame( '', FluentCommunity::required( '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->' ) );
		$this->assertSame( '', FluentCommunity::required( '' ) );
		$this->assertSame( 0, $this->parses, 'no parse without a player block' );
	}

	public function test_required_matches_whatever_spacing_parse_blocks_accepts(): void {
		$body                  = "<!--\n\twp:cueflag/player {\"playbackId\":\"abc\"} /-->";
		$this->parsed[ $body ] = array( self::player( array( 'playbackId' => 'abc' ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $body ) );
	}

	public function test_required_skips_a_live_block_and_takes_the_next_on_demand_one(): void {
		$body = $this->body( self::player( array( 'playbackId' => 'abc', 'mode' => 'live', 'completion' => 'on' ) ), self::player( array( 'playbackId' => 'def' ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $body ) );
		$this->assertSame( '', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc', 'mode' => ' Live ' ) ) ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc', 'mode' => 'vod' ) ) ) ) );
	}

	public function test_required_uses_the_site_default(): void {
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc' ) ) ) ) );
		$this->settings( array( 'fc_require_end' => false ) );
		FluentCommunity::reset();
		$this->assertSame( '', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc' ) ) ) ) );
	}

	public function test_required_block_on_wins_over_the_site_default_off(): void {
		$this->settings( array( 'fc_require_end' => false ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc', 'completion' => 'on' ) ) ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'def', 'completion' => ' YES ' ) ) ) ) );
	}

	public function test_required_block_off_wins_over_the_site_default_on(): void {
		$this->assertSame( '', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc', 'completion' => 'off' ) ) ) ) );
	}

	public function test_required_unrecognised_completion_word_uses_the_site_default(): void {
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'abc', 'completion' => 'maybe' ) ) ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'def', 'completion' => array( 'off' ) ) ) ) ) );
	}

	public function test_required_finds_a_player_nested_in_columns(): void {
		$body = $this->body( array( 'blockName' => 'core/paragraph', 'attrs' => array(), 'innerBlocks' => array() ), self::columns( self::player( array( 'playbackId' => 'abc' ) ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $body ) );
	}

	public function test_required_first_counted_video_only(): void {
		$body = $this->body( self::player( array( 'playbackId' => 'abc' ) ), self::player( array( 'playbackId' => 'def' ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $body ) );
	}

	/** FluentCommunity goes on to the next lesson once this one is complete: not halfway through a playlist. */
	public function test_a_playlist_is_done_at_its_last_video_that_counts(): void {
		$list = static fn( array ...$players ) => array( 'blockName' => 'cueflag/playlist', 'attrs' => array(), 'innerBlocks' => $players, 'innerHTML' => '', 'innerContent' => array() );
		$a    = self::player( array( 'playbackId' => 'abc' ) );
		$b    = self::player( array( 'playbackId' => 'def' ) );
		$off  = self::player( array( 'playbackId' => 'ghi', 'completion' => 'off' ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( $list( $a, $b, $off ) ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( self::columns( $list( $a, $b ) ), $a ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( $a, $list( $a, $b ) ) ), 'the first in the lesson still comes first' );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( $list( $a, $b, $a ) ) ), 'its end is reported the first time' );
		$a_off = self::player( array( 'playbackId' => 'abc', 'completion' => 'off' ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( $list( $a_off, $b, $a ) ) ), 'also by the copy that does not count' );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( $list( $a_off, $a ) ) ) );
	}

	public function test_a_youtube_video_is_never_required_and_a_vimeo_one_is(): void {
		$youtube = self::player( array( 'playbackId' => 'https://youtu.be/aqz-KE-bpKQ', 'completion' => 'on' ) );
		$this->assertSame( '', FluentCommunity::required( $this->body( $youtube ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( $youtube, self::player( array( 'playbackId' => 'abc' ) ) ) ) );
		$this->assertSame( 'vimeo:76979871', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'https://vimeo.com/76979871/0a1b2c3d4e' ) ) ) ) );
	}

	public function test_required_depth_first_order(): void {
		// The nested player comes first in the document, so it is the one.
		$body = $this->body( self::columns( self::player( array( 'playbackId' => 'abc' ) ) ), self::player( array( 'playbackId' => 'def' ) ) );
		$this->assertSame( 'mux:abc', FluentCommunity::required( $body ) );
	}

	public function test_required_passes_over_a_key_the_route_would_refuse(): void {
		// A key the route can't accept could never be reported, so it doesn't count: no permanent lock.
		$long = str_repeat( 'a', 129 );
		$this->assertSame( '', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => $long ) ) ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => $long ) ), self::player( array( 'playbackId' => 'def' ) ) ) ) );
		$max = str_repeat( 'a', 128 );
		$this->assertSame( 'mux:' . $max, FluentCommunity::required( $this->body( self::player( array( 'playbackId' => $max ) ) ) ) );
	}

	public function test_required_and_the_route_share_one_pattern(): void {
		$this->assertSame( \Cueflag\Progress\Store::KEY, FluentCommunity::MEDIA_KEY );
		foreach ( self::medias() as [ $value, $ok ] ) {
			$this->assertSame( $ok, is_string( $value ) && 1 === preg_match( FluentCommunity::MEDIA_KEY, $value ) );
		}
	}

	public function test_required_can_be_a_video_that_is_not_on_mux(): void {
		$file = 'https://media.example.com/talk.mp4';
		$this->assertSame( \Cueflag\Resolver::url_key( $file ), FluentCommunity::required( $this->body( self::player( array( 'playbackId' => $file ) ) ) ) );
		$this->assertSame( 'bunny:vz-1/' . self::BUNNY, FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'https://vz-1.b-cdn.net/' . self::BUNNY . '/playlist.m3u8' ) ) ) ) );
	}

	public function test_required_first_off_so_the_second_counts(): void {
		$body = $this->body( self::player( array( 'playbackId' => 'abc', 'completion' => 'off' ) ), self::player( array( 'playbackId' => 'def' ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $body ) );
	}

	public function test_required_passes_over_players_without_a_key(): void {
		$body = $this->body(
			self::player( array() ),
			self::player( array( 'playbackId' => '' ) ),
			self::player( array( 'playbackId' => 'not valid!' ) ),
			self::player( array( 'playbackId' => 'def' ) )
		);
		$this->assertSame( 'mux:def', FluentCommunity::required( $body ) );
	}

	public function test_required_matches_the_rendered_key_for_a_pasted_url(): void {
		$this->assertSame( 'mux:abc', FluentCommunity::required( $this->body( self::player( array( 'playbackId' => 'https://stream.mux.com/abc.m3u8' ) ) ) ) );
	}

	public function test_required_ignores_malformed_blocks(): void {
		$body = $this->body( array( 'blockName' => 'cueflag/player', 'attrs' => 'x' ), array( 'innerBlocks' => 'x' ), self::player( array( 'playbackId' => 'def' ) ) );
		$this->assertSame( 'mux:def', FluentCommunity::required( $body ) );
	}

	public function test_required_is_memoized_per_body(): void {
		$body = $this->body( self::player( array( 'playbackId' => 'abc' ) ) );
		FluentCommunity::required( $body );
		FluentCommunity::required( $body );
		$this->assertSame( 1, $this->parses );
	}

	// fluent_community/lesson/get_public_meta

	public function test_public_meta_for_a_lesson_with_a_required_video(): void {
		[ , $lesson ] = $this->course();
		$meta = FluentCommunity::public_meta( array( 'media' => array( 'type' => 'oembed' ), 'is_video_gated' => false, 'video_watched' => false ), $lesson );
		$this->assertTrue( $meta['is_video_gated'] );
		$this->assertFalse( $meta['video_watched'] );
		$this->assertTrue( $meta['video_auto_complete'] );
		$this->assertSame( 100, $meta['video_completion_threshold'] );
		$this->assertSame( array( 'type' => 'oembed' ), $meta['media'] );

		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$this->settings( array( 'fc_auto_complete' => false ) );
		$meta = FluentCommunity::public_meta( array(), $lesson );
		$this->assertTrue( $meta['video_watched'] );
		$this->assertFalse( $meta['video_auto_complete'] );
	}

	public function test_public_meta_combines_with_fcs_own_gate(): void {
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$fc   = array( 'is_video_gated' => true, 'video_watched' => false, 'video_completion_threshold' => 80 );
		$meta = FluentCommunity::public_meta( $fc, $lesson );
		$this->assertTrue( $meta['is_video_gated'] );
		$this->assertFalse( $meta['video_watched'], "FC's video isn't watched yet" );
		$this->assertSame( 80, $meta['video_completion_threshold'], "FC's threshold stays" );

		$meta = FluentCommunity::public_meta( array_merge( $fc, array( 'video_watched' => true ) ), $lesson );
		$this->assertTrue( $meta['video_watched'] );

		unset( $this->meta[5]['cueflag_fc_ended_21'] );
		$meta = FluentCommunity::public_meta( array_merge( $fc, array( 'video_watched' => true ) ), $lesson );
		$this->assertFalse( $meta['video_watched'], "Cueflag's video isn't watched yet" );
		$this->assertSame( 80, $meta['video_completion_threshold'] );
	}

	public function test_public_meta_ands_fcs_auto_complete_in_the_combined_case(): void {
		[ , $lesson ] = $this->course();
		$this->assertFalse( FluentCommunity::public_meta( array( 'is_video_gated' => true, 'video_auto_complete' => false ), $lesson )['video_auto_complete'] );
		$this->assertTrue( FluentCommunity::public_meta( array( 'is_video_gated' => true, 'video_auto_complete' => true ), $lesson )['video_auto_complete'] );
		$this->settings( array( 'fc_auto_complete' => false ) );
		$this->assertFalse( FluentCommunity::public_meta( array( 'is_video_gated' => true, 'video_auto_complete' => true ), $lesson )['video_auto_complete'] );
	}

	public function test_public_meta_untouched_without_a_required_video(): void {
		// FC's own gate (FluentPlayer) set these at 10: they stay.
		$this->course();
		$fc = array( 'require_video_completion' => 'yes', 'is_video_gated' => true, 'video_watched' => false, 'video_auto_complete' => true, 'video_completion_threshold' => 80 );
		$this->assertSame( $fc, FluentCommunity::public_meta( $fc, new CourseLesson( 22, 7, '<p>FluentPlayer lesson</p>' ) ) );
		$this->assertSame( $fc, FluentCommunity::public_meta( $fc, new CourseLesson( 23, 7, $this->body( self::player( array( 'playbackId' => 'abc', 'completion' => 'off' ) ) ) ) ) );
		$this->assertSame( 'x', FluentCommunity::public_meta( 'x', new CourseLesson( 22, 7 ) ) );
		$this->assertSame( $fc, FluentCommunity::public_meta( $fc, null ) );
	}

	public function test_public_meta_untouched_without_the_portal_loader(): void {
		// Nothing could unlock the button: fail open (playhead mode is a convenience).
		[ , $lesson ] = $this->course();
		$fc = array( 'is_video_gated' => false, 'video_watched' => false );
		$this->without_portal_loader( fn() => $this->assertSame( $fc, FluentCommunity::public_meta( $fc, $lesson ) ) );
	}

	// fluent_community/is_allowed_to_complete_lesson

	public function test_allowed_does_not_refuse_without_the_portal_loader(): void {
		[ , $lesson ] = $this->course();
		$this->without_portal_loader( fn() => $this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) ) );
	}

	public function test_allowed_never_blocks_incomplete(): void {
		[ , $lesson ] = $this->course();
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'incomplete' ) );
	}

	public function test_allowed_blocks_until_watched(): void {
		[ , $lesson ] = $this->course();
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_allowed_blocks_a_record_for_a_replaced_video(): void {
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:old';
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_allowed_course_admin_passes(): void {
		[ , $lesson ] = $this->course();
		Course::$admins = array( 5 );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_allowed_false_stays_false(): void {
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$this->assertFalse( FluentCommunity::allowed( false, $lesson, 'completed' ) );
		$this->assertSame( 0, FluentCommunity::allowed( 0, $lesson, 'completed' ) );
	}

	public function test_allowed_without_a_required_video_is_unchanged(): void {
		$this->course();
		$this->assertTrue( FluentCommunity::allowed( true, new CourseLesson( 22, 7, '<p>Reading</p>' ), 'completed' ) );
	}

	public function test_allowed_checks_any_truthy_value_and_any_state_but_incomplete(): void {
		// Fail closed: a filter before us returning 1, or a caller with another state, is still checked.
		[ , $lesson ] = $this->course();
		$this->assertFalse( FluentCommunity::allowed( 1, $lesson, 'completed' ) );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, '' ) );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson ) );
	}

	public function test_allowed_fails_closed_on_an_exception(): void {
		[ , $lesson ] = $this->course();
		Functions\when( 'get_user_meta' )->alias( static fn() => throw new \RuntimeException( 'db' ) );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	// POST /cueflag/v1/fc/ended

	private function route(): array {
		FluentCommunity::register_route();
		$this->assertArrayHasKey( 'cueflag/v1/fc/ended', $this->routes );
		return $this->routes['cueflag/v1/fc/ended'];
	}

	private function ended( array $params ): mixed {
		$request = new \WP_REST_Request( 'POST', '/cueflag/v1/fc/ended' );
		$request->set_query_params( $params );
		return ( $this->route()['callback'] )( $request );
	}

	private function assertRefused( mixed $result, string $code, int $status ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
		$this->assertSame( array(), $this->writes, 'nothing written' );
	}

	public function test_route_registration(): void {
		$route = $this->route();
		$this->assertSame( 'POST', $route['methods'] );
		$this->assertArrayNotHasKey( 'allow_batch', $route );
		$this->assertFalse( ( $route['permission_callback'] )( new \WP_REST_Request( 'POST' ) ), 'logged out: 401' );
		$this->user = 5;
		$this->assertTrue( ( $route['permission_callback'] )( new \WP_REST_Request( 'POST' ) ) );
		$this->assertSame( array( 'course', 'lesson', 'media' ), array_keys( $route['args'] ) );
		foreach ( $route['args'] as $arg ) {
			$this->assertTrue( $arg['required'] );
		}
	}

	public static function ids(): array {
		return array(
			'int'          => array( 5, true ),
			'digits'       => array( '21', true ),
			'zero'         => array( 0, false ),
			'zero string'  => array( '0', false ),
			'negative'     => array( -1, false ),
			'negative str' => array( '-1', false ),
			'leading zero' => array( '05', false ),
			'trailing'     => array( '5abc', false ),
			'float'        => array( 5.0, false ),
			'empty'        => array( '', false ),
			'array'        => array( array( 5 ), false ),
			'too long'     => array( '1234567890123456789', false ),
			'bool'         => array( true, false ),
		);
	}

	#[DataProvider( 'ids' )]
	public function test_route_id_args( mixed $value, bool $ok ): void {
		$args = $this->route()['args'];
		foreach ( array( 'course', 'lesson' ) as $name ) {
			$this->assertSame( $ok, ( $args[ $name ]['validate_callback'] )( $value, new \WP_REST_Request( 'POST' ), $name ), $name );
		}
		$this->assertSame( 21, ( $args['lesson']['sanitize_callback'] )( '21', new \WP_REST_Request( 'POST' ), 'lesson' ) );
	}

	private const BUNNY = 'eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';

	public static function medias(): array {
		return array(
			'mux'       => array( 'mux:MadeUp00Another02Id00ForTestsOnly01AbCdEf02Xy', true ),
			'128'       => array( 'mux:' . str_repeat( 'a', 128 ), true ),
			'129'       => array( 'mux:' . str_repeat( 'a', 129 ), false ),
			'empty id'  => array( 'mux:', false ),
			'file'      => array( 'file:' . str_repeat( '0f', 16 ), true ),
			'file, 31'  => array( 'file:' . str_repeat( '0', 31 ), false ),
			'file, URL' => array( 'file:https://media.example.com/a.mp4', false ),
			'bunny'     => array( 'bunny:vz-1/' . self::BUNNY, true ),
			'no zone'   => array( 'bunny:' . self::BUNNY, false ),
			'youtube'   => array( 'youtube:aqz-KE-bpKQ', true ),
			'youtube 12' => array( 'youtube:aqz-KE-bpKQQ', false ),
			'vimeo'     => array( 'vimeo:76979871', true ),
			'vimeo hash' => array( 'vimeo:76979871/0a1b2c3d4e', false ),
			'bunny \\n' => array( 'bunny:vz-1/' . self::BUNNY . "\n", false ),
			'provider'  => array( 'youtube:abc', false ),
			'dash'      => array( 'mux:a-b', false ),
			'newline'   => array( "mux:abc\n", false ),
			'case'      => array( 'MUX:abc', false ),
			'not text'  => array( array( 'mux:abc' ), false ),
			'nothing'   => array( '', false ),
		);
	}

	#[DataProvider( 'medias' )]
	public function test_route_media_arg( mixed $value, bool $ok ): void {
		$this->assertSame( $ok, ( $this->route()['args']['media']['validate_callback'] )( $value, new \WP_REST_Request( 'POST' ), 'media' ) );
	}

	public function test_route_refuses_a_missing_or_unpublished_course(): void {
		$this->course();
		$this->assertRefused( $this->ended( array( 'course' => 8, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'cueflag_fc_not_found', 404 );
		Course::$rows[7]->status = 'draft';
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'cueflag_fc_not_found', 404 );
	}

	public function test_route_refuses_a_student_not_enrolled_before_looking_at_the_lesson(): void {
		$this->course();
		CourseHelper::$enrolled = array();
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 999, 'media' => 'mux:abc' ) ), 'cueflag_fc_not_enrolled', 403 );
	}

	public function test_route_refuses_a_lesson_not_in_that_course_or_unpublished(): void {
		[ $course, $lesson ] = $this->course();
		$params              = array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' );
		$this->assertRefused( $this->ended( array( 'lesson' => 22 ) + $params ), 'cueflag_fc_not_found', 404 );
		Course::$rows[8]        = new Course( 8 );
		CourseHelper::$enrolled = array( 7, 8 );
		$this->assertRefused( $this->ended( array( 'course' => 8 ) + $params ), 'cueflag_fc_not_found', 404 );
		$lesson->type = 'feed';
		$this->assertRefused( $this->ended( $params ), 'cueflag_fc_not_found', 404 );
		$lesson->type   = 'course_lesson';
		$lesson->status = 'draft';
		$this->assertRefused( $this->ended( $params ), 'cueflag_fc_not_found', 404 );
	}

	public function test_route_refuses_a_locked_lesson(): void {
		[ $course, $lesson ] = $this->course();
		CourseHelper::$locked = array( 21 );
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'cueflag_fc_locked', 403 );
		// FC's own arguments: the lesson, the course, FC's current user and the enrollment.
		[ $l, $c, $u, $e ] = CourseHelper::$access_calls[0];
		$this->assertSame( $lesson, $l );
		$this->assertSame( $course, $c );
		$this->assertSame( Helper::$user, $u );
		$this->assertSame( 7, $e->space_id );
	}

	public function test_route_refuses_media_that_is_not_the_required_video(): void {
		[ , $lesson ] = $this->course();
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:def' ) ), 'cueflag_fc_not_counted', 404 );
		$lesson->message = '<p>Reading</p>';
		FluentCommunity::reset();
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'cueflag_fc_not_counted', 404 );
	}

	public function test_route_records_the_end(): void {
		$this->course();
		$response = $this->ended( array( 'course' => '7', 'lesson' => '21', 'media' => 'mux:abc' ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'watched' => true, 'auto' => true ), $response->get_data() );
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21', 'mux:abc' ) ), $this->writes );
		$this->assertTrue( FluentCommunity::allowed( true, CourseLesson::$rows[21], 'completed' ) );
	}

	public function test_route_auto_follows_the_setting(): void {
		$this->course();
		$this->settings( array( 'fc_auto_complete' => false ) );
		$this->assertSame( array( 'watched' => true, 'auto' => false ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_data() );
	}

	public function test_route_with_fcs_own_gate_unsatisfied_is_not_watched(): void {
		$this->course();
		$gate          = \FluentCommunity\Modules\Course\Services\LessonVideoGateService::class;
		$gate::$gated   = true;
		$gate::$blocked = true;
		$this->assertSame( array( 'watched' => false, 'auto' => true ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_data() );
		$gate::$blocked = false;
		$gate::$auto    = false;
		$this->assertSame( array( 'watched' => true, 'auto' => false ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_data(), "FC's own auto-complete setting is ANDed" );
	}

	public function test_route_repeat_is_a_no_op(): void {
		$this->course();
		$params = array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' );
		$first  = $this->ended( $params )->get_data();
		$second = $this->ended( $params )->get_data();
		$this->assertSame( $first, $second );
		$this->assertSame( array( 'cueflag_fc_ended_21' => 'mux:abc' ), $this->meta[5] );
	}

	public function test_route_replaces_a_stale_key(): void {
		$this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:old';
		$this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) );
		$this->assertSame( 'mux:abc', $this->meta[5]['cueflag_fc_ended_21'] );
	}

	public function test_route_fails_closed_on_an_exception(): void {
		$this->course();
		Functions\when( 'update_user_meta' )->alias( static fn() => throw new \RuntimeException( 'db is down at /var/secret' ) );
		$result = $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cueflag_fc_error', $result->get_error_code() );
		$this->assertSame( array( 'status' => 500 ), $result->get_error_data() );
		$this->assertStringNotContainsString( 'secret', $result->get_error_message() );
	}

	public function test_route_gets_the_cueflag_v1_headers(): void {
		$response = Rest::post_dispatch( new \WP_REST_Response( array( 'watched' => true ) ), null, new \WP_REST_Request( 'POST', '/cueflag/v1/fc/ended' ) );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'noindex', $response->get_headers()['X-Robots-Tag'] );
	}

	// fluent_community/course_lesson_api_response and course_api_response

	private static function formatted( int $id, int $course, string $content ): array {
		return array( 'id' => $id, 'title' => 'T', 'content' => $content, 'course_id' => $course, 'meta' => array() );
	}

	/** The marker's JSON, or null when the content has none. */
	private static function marker( string $content ): ?array {
		if ( ! preg_match( '#^<template data-cueflag-fc-lesson="([^"]*)"></template>#', $content, $m ) ) {
			return null;
		}
		return json_decode( htmlspecialchars_decode( $m[1], ENT_QUOTES ), true );
	}

	public function test_lesson_response_marks_a_gated_lesson(): void {
		[ , $lesson ] = $this->course();
		FluentCommunity::public_meta( array(), $lesson ); // FC formats the lesson first: the message is remembered
		unset( CourseLesson::$rows[21] );                 // so no lesson query
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<div class="cueflag"></div>' ) ) );
		$this->assertSame( array( 'lesson' => 21, 'course' => 7, 'media' => 'mux:abc', 'done' => false, 'auto' => true, 'relock' => false ), self::marker( $data['lesson']['content'] ) );
		$this->assertStringEndsWith( '</template><div class="cueflag"></div>', $data['lesson']['content'] );
	}

	public function test_lesson_response_prints_no_marker_without_the_portal_loader(): void {
		[ , $lesson ] = $this->course();
		$this->without_portal_loader(
			function () use ( $lesson ): void {
				FluentCommunity::public_meta( array(), $lesson );
				$lesson_data = self::formatted( 21, 7, '<div class="cueflag"></div>' );
				$this->assertSame( array( 'lesson' => $lesson_data ), FluentCommunity::lesson_response( array( 'lesson' => $lesson_data ) ) );
			}
		);
	}

	public function test_lesson_response_marks_a_lesson_already_completed_in_fc_as_done(): void {
		$this->course();
		CourseHelper::$completed = array( '21' );
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertTrue( self::marker( $data['lesson']['content'] )['done'] );
		$this->assertFalse( FluentCommunity::allowed( true, CourseLesson::$rows[21], 'completed' ), 'the completion filter is unchanged' );
	}

	public function test_lesson_response_loads_the_lesson_when_not_seen(): void {
		$this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$this->settings( array( 'fc_auto_complete' => false ) );
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertSame( array( 'lesson' => 21, 'course' => 7, 'media' => 'mux:abc', 'done' => true, 'auto' => false, 'relock' => false ), self::marker( $data['lesson']['content'] ) );
	}

	public function test_lesson_response_marker_json_is_escaped(): void {
		$this->course();
		$data    = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$content = $data['lesson']['content'];
		$this->assertMatchesRegularExpression( '#^<template data-cueflag-fc-lesson="[^"<>]*"></template><p>x</p>$#', $content );
		$this->assertStringContainsString( '&quot;media&quot;', $content );
	}

	public function test_lesson_response_only_for_a_gated_viewer(): void {
		$this->course();
		$plain = array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) );

		Course::$admins = array( 5 );
		$this->assertSame( $plain, FluentCommunity::lesson_response( $plain ), 'course admin' );
		Course::$admins = array();

		CourseHelper::$enrolled = array();
		$this->assertSame( $plain, FluentCommunity::lesson_response( $plain ), 'not enrolled' );
		CourseHelper::$enrolled = array( 7 );

		$this->user   = 0;
		Helper::$user = false;
		$this->assertSame( $plain, FluentCommunity::lesson_response( $plain ), 'logged out' );
		$this->user   = 5;
		Helper::$user = (object) array( 'ID' => 5 );

		$empty = array( 'lesson' => self::formatted( 21, 7, '' ) );
		$this->assertSame( $empty, FluentCommunity::lesson_response( $empty ), 'no content (locked or lazy)' );

		CourseLesson::$rows[22] = new CourseLesson( 22, 7, '<p>Reading</p>' );
		$reading                = array( 'lesson' => self::formatted( 22, 7, '<p>Reading</p>' ) );
		$this->assertSame( $reading, FluentCommunity::lesson_response( $reading ), 'no required video' );

		$missing = array( 'lesson' => self::formatted( 99, 7, '<p>x</p>' ) );
		$this->assertSame( $missing, FluentCommunity::lesson_response( $missing ), 'lesson not found' );

		$elsewhere = array( 'lesson' => self::formatted( 21, 8, '<p>x</p>' ) );
		$this->assertSame( $elsewhere, FluentCommunity::lesson_response( $elsewhere ), 'not that course\'s lesson' );
	}

	public static function shapes(): array {
		return array(
			'null'             => array( null ),
			'string'           => array( 'x' ),
			'no lesson'        => array( array( 'other' => 1 ) ),
			'lesson not array' => array( array( 'lesson' => 'x' ) ),
			'no id'            => array( array( 'lesson' => array( 'content' => '<p>x</p>', 'course_id' => 7 ) ) ),
			'bad id'           => array( array( 'lesson' => array( 'id' => 'x', 'content' => '<p>x</p>', 'course_id' => 7 ) ) ),
			'content array'    => array( array( 'lesson' => array( 'id' => 21, 'content' => array( 'x' ), 'course_id' => 7 ) ) ),
			'no sections'      => array( array( 'course' => null ) ),
			'sections string'  => array( array( 'sections' => 'x' ) ),
			'section string'   => array( array( 'sections' => array( 'x' ) ) ),
			'lessons string'   => array( array( 'sections' => array( array( 'lessons' => 'x' ) ) ) ),
		);
	}

	#[DataProvider( 'shapes' )]
	public function test_responses_leave_unexpected_shapes_untouched( mixed $data ): void {
		$this->course();
		$this->assertSame( $data, FluentCommunity::lesson_response( $data ) );
		$this->assertSame( $data, FluentCommunity::course_response( $data ) );
	}

	public function test_course_response_marks_only_the_lesson_with_content(): void {
		[ $course ] = $this->course();
		CourseLesson::$rows[22] = new CourseLesson( 22, 7, $this->body( self::player( array( 'playbackId' => 'def' ) ) ) );
		unset( Course::$rows[7] ); // the response's own course is used
		$data = array(
			'course'   => $course,
			'sections' => array(
				array( 'id' => 1, 'lessons' => array( self::formatted( 21, 7, '<p>open</p>' ), self::formatted( 22, 7, '' ) ) ),
				array( 'id' => 2, 'lessons' => array() ),
			),
			'track'    => array( 'progress' => 0 ),
		);
		$out = FluentCommunity::course_response( $data );
		$this->assertSame( 'mux:abc', self::marker( $out['sections'][0]['lessons'][0]['content'] )['media'] );
		$this->assertSame( '', $out['sections'][0]['lessons'][1]['content'] );
		$data['sections'][0]['lessons'][0]['content'] = $out['sections'][0]['lessons'][0]['content'];
		$this->assertSame( $data, $out, 'nothing else changes' );
	}

	public function test_course_response_loads_the_course_when_the_response_has_none(): void {
		$this->course();
		$out = FluentCommunity::course_response( array( 'sections' => array( array( 'lessons' => array( self::formatted( 21, 7, '<p>x</p>' ) ) ) ) ) );
		$this->assertNotNull( self::marker( $out['sections'][0]['lessons'][0]['content'] ) );
	}

	// Clearing records

	public function test_lesson_marked_incomplete_keeps_the_pass_and_turns_auto_complete_off(): void {
		// Owner, plan Q5 (replaces Phase 3's "un-completing locks it again"): completable by hand, no new watching.
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		$this->uncomplete( $lesson, 5 );
		$this->assertSame( array(), $this->cleared, 'nothing cleared' );
		$this->assertSame( array( array( 5, 'cueflag_fc_manual_21', 1 ) ), $this->writes, 'the record stays; the flag is set' );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_progress_reset_clears_every_lesson_in_the_course(): void {
		[ $course ] = $this->course();
		CourseLesson::$rows[22] = new CourseLesson( 22, 7 );
		CourseLesson::$rows[30] = new CourseLesson( 30, 8 );
		FluentCommunity::progress_reset( $course, '5' );
		// Each lesson's record and, since Phase 2 (plan Q5), its manual flag.
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21' ), array( 5, 'cueflag_fc_manual_21' ), array( 5, 'cueflag_fc_ended_22' ), array( 5, 'cueflag_fc_manual_22' ) ), $this->cleared );
		$this->assertSame( array( array( 'space_id', 7 ) ), CourseLesson::$wheres, 'one query' );
	}

	public function test_lesson_deleted_clears_every_users_record(): void {
		[ , $lesson ] = $this->course();
		FluentCommunity::lesson_deleted( $lesson );
		$this->assertSame( array( array( 'user', 0, 'cueflag_fc_ended_21', '', true ), array( 'user', 0, 'cueflag_fc_manual_21', '', true ) ), $this->deleted );
	}

	public function test_clearing_ignores_bad_input(): void {
		FluentCommunity::lesson_incomplete( null, 5 );
		FluentCommunity::lesson_incomplete( new CourseLesson( 21, 7 ), 0 );
		FluentCommunity::lesson_incomplete( new CourseLesson( 0, 7 ), 5 );
		FluentCommunity::progress_reset( null, 5 );
		FluentCommunity::progress_reset( new Course( 7 ), 0 );
		FluentCommunity::lesson_deleted( null );
		FluentCommunity::lesson_deleted( new CourseLesson( 0, 7 ) );
		$this->assertSame( array(), $this->cleared );
		$this->assertSame( array(), $this->deleted );
		$this->assertSame( array(), CourseLesson::$wheres );
	}

	// ---- Lesson binding (Phase 4, Task 8): the render window and FC's access decision ------------

	/**
	 * Course 7 with lessons 20, 21 and 22, published, each body naming its players' playback IDs
	 * the way a block's attributes do (lesson 21 holds two players: vid21 and vid21x), and student
	 * 5, enrolled and logged in.
	 */
	private function lessons(): Course {
		$course          = new Course( 7 );
		Course::$rows[7] = $course;
		foreach ( array( 20 => array( 'vid20' ), 21 => array( 'vid21', 'vid21x' ), 22 => array( 'vid22' ) ) as $id => $videos ) {
			$body = '';
			foreach ( $videos as $video ) {
				$body .= '<!-- wp:cueflag/player {"playbackId":"' . $video . '"} /-->' . "\n";
			}
			CourseLesson::$rows[ $id ] = new CourseLesson( $id, 7, $body, course: $course );
		}
		CourseHelper::$enrolled = array( 7 );
		$this->user             = 5;
		Helper::$user           = (object) array( 'ID' => 5 );
		return $course;
	}

	/** FC's lesson_access_info for lesson $id of course 7 as the student, answered $can. */
	private static function checked( int $id, bool $can = true ): void {
		$access = array( 'can_view' => $can, 'lock_type' => '' );
		self::assertSame( $access, FluentCommunity::lesson_access( $access, CourseLesson::$rows[ $id ], Course::$rows[7], Helper::$user, array() ) );
	}

	/** Runs $render as FC's the_content does: inside the filter. */
	private function in_content( callable $render ): mixed {
		++$this->content;
		try {
			return $render();
		} finally {
			--$this->content;
		}
	}

	/** The scope a render inside the_content would get from the integration now. */
	private function scope_in_content(): string {
		return $this->in_content( static fn() => FluentCommunity::render_scope( '', array( 'playback_id' => 'vid21' ) ) );
	}

	/** A resource lesson $lesson's body rendered. */
	private static function in_lesson( int $lesson, string $media = 'mux:vid21', bool $signed = false, string $transcript = '' ): Resource {
		return new Resource( 0, $media, $transcript, '', false, $signed, 'fc_lesson:' . $lesson );
	}

	/**
	 * Routes the hooks the integration uses to its callbacks, as boot() adds them; cueflag_can_view
	 * through $can_view if given. $binding false: FC dropped or renamed lesson_access_info.
	 */
	private function route_hooks( ?callable $can_view = null, bool $binding = true ): void {
		if ( $binding ) {
			Filters\expectApplied( 'fluent_community/course/lesson_access_info' )->andReturnUsing( array( FluentCommunity::class, 'lesson_access' ) );
		}
		Filters\expectApplied( 'fluent_community/lesson/get_public_meta' )->andReturnUsing( array( FluentCommunity::class, 'public_meta' ) );
		Filters\expectApplied( 'fluent_community/course_lesson_api_response' )->andReturnUsing( array( FluentCommunity::class, 'lesson_response' ) );
		Filters\expectApplied( 'fluent_community/course_api_response' )->andReturnUsing( array( FluentCommunity::class, 'course_response' ) );
		Filters\expectApplied( 'cueflag_render_scope' )->andReturnUsing( array( FluentCommunity::class, 'render_scope' ) );
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( $can_view ?? array( FluentCommunity::class, 'can_view' ) );
	}

	// The window

	public function test_a_lesson_s_scope_is_answered_only_inside_the_content_after_an_allowed_check(): void {
		$this->lessons();
		$this->assertSame( '', $this->scope_in_content() ); // no lesson checked yet
		self::checked( 21 );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		// Not consumed: every player and transcript in the body, each asked more than once, gets it.
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		$this->assertSame( 'fc_lesson:21', $this->in_content( static fn() => FluentCommunity::render_scope( '', array() ) ) );
	}

	public function test_no_scope_outside_the_content(): void {
		$this->lessons();
		self::checked( 21 );
		$this->assertSame( '', FluentCommunity::render_scope( '', array() ) );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() ); // still open for the body
	}

	public function test_no_scope_after_a_refused_check(): void {
		$this->lessons();
		self::checked( 21 );
		self::checked( 22, false ); // FC won't render 22's body: nothing to bind, and 21's window is over
		$this->assertSame( '', $this->scope_in_content() );
		self::checked( 21 );
		self::checked( 21, false );
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_a_later_lesson_s_check_replaces_the_window(): void {
		$this->lessons();
		self::checked( 20 );
		self::checked( 21 );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
	}

	public function test_public_meta_closes_the_window_for_its_own_lesson_only(): void {
		$this->lessons();
		self::checked( 21 );
		FluentCommunity::public_meta( array(), CourseLesson::$rows[20] );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		FluentCommunity::public_meta( array(), CourseLesson::$rows[21] );
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_public_meta_closes_the_window_without_the_portal_loader_or_a_meta_array(): void {
		$this->lessons();
		$this->without_portal_loader(
			function (): void {
				self::checked( 21 );
				FluentCommunity::public_meta( array(), CourseLesson::$rows[21] );
				$this->assertSame( '', $this->scope_in_content() );
			}
		);
		self::checked( 21 );
		$this->assertNull( FluentCommunity::public_meta( null, CourseLesson::$rows[21] ) );
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_the_response_filters_close_the_window(): void {
		$this->lessons();
		foreach ( array( 'lesson_response', 'course_response' ) as $filter ) {
			foreach ( array( null, array(), array( 'lesson' => self::formatted( 21, 7, '' ) ), array( 'sections' => array() ) ) as $data ) {
				self::checked( 21 );
				FluentCommunity::$filter( $data );
				$this->assertSame( '', $this->scope_in_content(), $filter );
			}
		}
	}

	public function test_the_window_opens_only_in_a_rest_request(): void {
		// FC renders lesson bodies over REST. On a page, a theme widget or shortcode may ask FC about
		// a lesson (getLessonAccess()) before the_content runs for an unrelated post: no window then,
		// and an open one closes.
		$this->lessons();
		self::checked( 21 );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		self::checked( 21 );
		$this->assertSame( '', $this->scope_in_content() );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		self::checked( 21 );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
	}

	public function test_another_integration_s_scope_is_kept(): void {
		$this->lessons();
		self::checked( 21 );
		$this->assertSame( 'acme_session:3', $this->in_content( static fn() => FluentCommunity::render_scope( 'acme_session:3', array() ) ) );
	}

	public function test_lesson_access_returns_fc_s_answer_unchanged_and_binds_only_a_well_formed_lesson(): void {
		$this->lessons();
		foreach ( array( null, 'x', array(), array( 'can_view' => 1 ) ) as $access ) {
			$this->assertSame( $access, FluentCommunity::lesson_access( $access, CourseLesson::$rows[21], Course::$rows[7], Helper::$user ) );
		}
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() ); // a truthy can_view, as FC's own check reads it
		$yes = array( 'can_view' => true );
		foreach ( array(
			array( null, Course::$rows[7] ),                         // no lesson
			array( new CourseLesson( 0, 7 ), Course::$rows[7] ),     // no ID
			array( CourseLesson::$rows[21], null ),                  // no course
			array( CourseLesson::$rows[21], new Course( 8 ) ),       // not the lesson's course
		) as $i => [ $lesson, $course ] ) {
			self::checked( 21 );
			$this->assertSame( $yes, FluentCommunity::lesson_access( $yes, $lesson, $course, Helper::$user ) );
			$this->assertSame( '', $this->scope_in_content(), (string) $i );
		}
	}

	public function test_the_window_opens_only_for_the_current_user(): void {
		$this->lessons();
		$yes = array( 'can_view' => true );
		// FC asking about someone else (a notification, an admin screen), or about no one while a
		// user is logged in, renders nothing for this viewer: no window, and an open one closes.
		foreach ( array(
			'another user'    => (object) array( 'ID' => 6 ),
			'no user'         => null,
			'FC\'s visitor'   => false,
			'no ID'           => (object) array(),
			'a bad ID'        => (object) array( 'ID' => '05' ),
			'not an object'   => 5,
		) as $case => $user ) {
			self::checked( 21 );
			$this->assertSame( $yes, FluentCommunity::lesson_access( $yes, CourseLesson::$rows[21], Course::$rows[7], $user ) );
			$this->assertSame( '', $this->scope_in_content(), $case );
		}
		// The current user, whether FC's model holds the ID as an int or as a string.
		foreach ( array( (object) array( 'ID' => 5 ), (object) array( 'ID' => '5' ) ) as $user ) {
			FluentCommunity::lesson_access( $yes, CourseLesson::$rows[21], Course::$rows[7], $user );
			$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
			FluentCommunity::end_of_response( null );
		}
	}

	public function test_a_visitor_s_window_opens_only_for_no_user(): void {
		$this->lessons();
		$this->user   = 0; // a visitor on a free preview lesson
		Helper::$user = false;
		$yes          = array( 'can_view' => true );
		foreach ( array( false, null ) as $user ) {
			FluentCommunity::lesson_access( $yes, CourseLesson::$rows[21], Course::$rows[7], $user );
			$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		}
		FluentCommunity::lesson_access( $yes, CourseLesson::$rows[21], Course::$rows[7], (object) array( 'ID' => 5 ) );
		$this->assertSame( '', $this->scope_in_content() );
		FluentCommunity::lesson_access( $yes, CourseLesson::$rows[21], Course::$rows[7], (object) array( 'ID' => 0 ) );
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_the_end_of_a_rest_response_closes_the_window(): void {
		$this->lessons();
		$this->route_hooks();
		// A route that only asked FC (canAccessLesson(), isLockedLesson(), /fc/ended) leaves an
		// open window behind; the response's end closes it, whatever the result.
		foreach ( array( new \WP_REST_Response( array( 'ok' => true ) ), new \WP_Error( 'x', 'y' ), null, array() ) as $result ) {
			self::checked( 21 );
			$this->assertSame( $result, FluentCommunity::end_of_response( $result, null, null ) );
			$this->assertSame( '', $this->scope_in_content() );
		}
		// A later request in the same process (a batch, an embedded one) starts closed, and FC's
		// next check opens it again.
		$this->assertSame( '', $this->scope_in_content() );
		self::checked( 22 );
		$this->assertSame( 'fc_lesson:22', $this->scope_in_content() );
	}

	public function test_a_rest_preload_inside_the_lesson_body_keeps_the_window_open(): void {
		$this->lessons();
		self::checked( 21 );
		// rest_preload_api_request() applies rest_post_dispatch by hand, from inside the body.
		$result = new \WP_REST_Response( array( 'preloaded' => true ) );
		$this->assertSame( $result, $this->in_content( static fn() => FluentCommunity::end_of_response( $result ) ) );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() ); // the rest of the body is still bound
		FluentCommunity::end_of_response( $result ); // the lesson's own response ends: closed
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_the_decision_s_own_fc_check_never_moves_the_window(): void {
		$this->lessons();
		$this->route_hooks();
		self::checked( 21 );
		// Deciding for lesson 22 runs FC's getLessonAccess(), which runs lesson_access_info: allowed...
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 22, 'mux:vid22' ), 5, 'render' ) );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		// ...or refused.
		CourseHelper::$locked = array( 20 );
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 20, 'mux:vid20' ), 5, 'render' ) );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() );
		$this->assertCount( 2, CourseHelper::$lesson_access_calls );
		// Once the decision is over, FC's own checks move it again.
		self::checked( 22 );
		$this->assertSame( 'fc_lesson:22', $this->scope_in_content() );
	}

	public function test_the_decision_is_re_entrant(): void {
		$this->lessons();
		$nested = null;
		Filters\expectApplied( 'fluent_community/course/lesson_access_info' )->andReturnUsing(
			function ( ...$args ) use ( &$nested ) {
				if ( null === $nested ) { // another plugin's lesson_access_info callback asks Cueflag again
					$nested = false;
					$nested = FluentCommunity::can_view( false, self::in_lesson( 22, 'mux:vid22' ), 5, 'cues' );
				}
				return FluentCommunity::lesson_access( ...$args );
			}
		);
		self::checked( 21 );
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 20, 'mux:vid20' ), 5, 'playback' ) );
		$this->assertTrue( $nested );
		$this->assertSame( 'fc_lesson:21', $this->scope_in_content() ); // neither the outer nor the nested check moved it
		self::checked( 20 );
		$this->assertSame( 'fc_lesson:20', $this->scope_in_content() ); // and the guard is down again
	}

	// The decision

	public function test_an_enrolled_student_may_view_the_lesson_s_video_for_every_purpose(): void {
		$this->lessons();
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, $purpose ), $purpose );
			$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21, 'mux:vid21x' ), 5, $purpose ), $purpose );
		}
		$this->assertCount( 1, CourseHelper::$lesson_access_calls, 'FC asked once per lesson and user in a request' );
		[ $lesson, $course, $user, $enrollment ] = CourseHelper::$lesson_access_calls[0];
		$this->assertSame( array( CourseLesson::$rows[21], Course::$rows[7], Helper::$user ), array( $lesson, $course, $user ) );
		$this->assertSame( 7, $enrollment->space_id );
	}

	public function test_a_signed_video_in_the_lesson_is_allowed_for_an_enrolled_student(): void {
		$this->lessons();
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21, 'mux:vid21', true ), 5, 'playback' ) );
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21, 'mux:vid21', true, 'captions' ), 5, 'transcript' ) );
	}

	/** Lesson 21 with this body, and whether a resource of it with the key of $url may be seen. */
	private function lesson_names( string $body, string $url ): bool {
		$this->lessons();
		CourseLesson::$rows[21] = new CourseLesson( 21, 7, $body, course: Course::$rows[7] );
		FluentCommunity::reset();
		$key = \Cueflag\Resolver::url_key( $url );
		$this->assertNotSame( '', $key );
		return true === FluentCommunity::can_view( false, self::in_lesson( 21, $key ), 5, 'render' );
	}

	public function test_a_video_elsewhere_must_be_in_the_lesson_too(): void {
		Functions\when( 'get_option' )->justReturn( array( 'bunny_zone' => 'vz-1' ) );
		$file   = 'https://media.example.com/a--b/talk.mp4?x=1&y=2';
		$block  = static fn( string $url ) => '<!-- wp:cueflag/player ' . str_replace( array( '--', '&' ), array( '\\u002d\\u002d', '\\u0026' ), (string) json_encode( array( 'playbackId' => $url ), JSON_UNESCAPED_SLASHES ) ) . ' /-->';
		$stream = 'https://vz-1.b-cdn.net/' . self::BUNNY . '/playlist.m3u8';
		$this->assertStringNotContainsString( 'a--b', $block( $file ) );
		foreach ( array(
			$block( $file ),
			'<!-- wp:cueflag/player ' . json_encode( array( 'playbackId' => $file ) ) . ' /-->', // escaped slashes
			'[cueflag id="' . htmlspecialchars( $file ) . '"]',
			'<p>[cueflag id=' . 'https://media.example.com/a--b/talk.mp4' . ']</p>', // the same file, whatever its query
		) as $body ) {
			$this->assertTrue( $this->lesson_names( $body, $file ), $body );
		}
		$this->assertTrue( $this->lesson_names( $block( 'https://iframe.mediadelivery.net/embed/7/' . self::BUNNY . '?autoplay=true' ), $stream ) );
		foreach ( array( '', $block( 'https://media.example.com/a--b/talk2.mp4' ), $block( 'https://media.example.com/talk.mp4' ), $block( 'vid21' ), $block( $stream ) ) as $body ) {
			$this->assertFalse( $this->lesson_names( $body, $file ), $body );
		}
		$this->assertFalse( $this->lesson_names( $block( $file ), $stream ) );
	}

	public function test_a_student_not_enrolled_is_refused(): void {
		$this->lessons();
		CourseHelper::$enrolled = array();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		$this->user   = 0; // a visitor
		Helper::$user = false;
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 0, 'render' ) );
	}

	public function test_a_section_locked_by_drip_is_refused(): void {
		$this->lessons();
		CourseHelper::$locked = array( 21 );
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'cues' ) );
	}

	public function test_an_unpublished_lesson_or_course_is_refused_except_to_a_course_admin(): void {
		$this->lessons();
		CourseLesson::$rows[21]->status = 'draft';
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		Course::$admins = array( 5 );
		FluentCommunity::reset(); // a new request
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );

		CourseLesson::$rows[21]->status = 'published';
		Course::$rows[7]->status        = 'draft';
		Course::$admins                 = array();
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		Course::$admins = array( 5 );
		FluentCommunity::reset();
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
	}

	public function test_unpublished_is_refused_even_if_fc_s_rule_says_yes(): void {
		// Not FC 2.16.0's behaviour (getLessonAccess() refuses drafts first), but the status check
		// mustn't depend on it: a future FC, or a filter, that lets a draft through.
		$this->lessons();
		CourseHelper::$answer = array( 'can_view' => true );
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		foreach ( array( CourseLesson::$rows[21], Course::$rows[7] ) as $row ) {
			$row->status = 'draft';
			FluentCommunity::reset();
			$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ), get_class( $row ) );
			$row->status = 'published';
		}
	}

	public function test_a_lesson_of_another_course_or_no_lesson_is_refused(): void {
		$this->lessons();
		Course::$rows[8]                  = new Course( 8 ); // published, but the student isn't enrolled
		CourseLesson::$rows[21]->space_id = 8;
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		CourseLesson::$rows[21]->space_id = 9; // no such course
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		CourseLesson::$rows[21]->space_id = 7;
		CourseLesson::$rows[21]->type     = 'course_section';
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 99, 'mux:vid99' ), 5, 'render' ) ); // no such lesson
	}

	public function test_a_video_the_lesson_body_does_not_name_is_refused(): void {
		$this->lessons();
		// A stale window can't bind another page's video to a lesson this student may open.
		foreach ( array( 'mux:vid22', 'mux:vid2', 'mux:id21', 'mux:vid21xy', 'mux:VID21', 'youtube:vid21', 'mux:' ) as $media ) {
			$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21, $media ), 5, 'render' ), $media );
			$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21, $media, true ), 5, 'playback' ), $media );
		}
		$this->assertCount( 1, CourseHelper::$lesson_access_calls );
	}

	public function test_a_lone_transcript_in_the_lesson_is_allowed_unless_signed(): void {
		$this->lessons();
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21, '', false, 'u:https://media.example.com/t.json' ), 5, 'transcript' ) );
		// Signed with no video to look for in the body: nothing ties it to this lesson.
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21, '', true, 'u:https://media.example.com/t.json' ), 5, 'transcript' ) );
	}

	public function test_another_user_s_question_is_refused(): void {
		$this->lessons();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 6, 'render' ) );
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 0, 'render' ) );
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), '5', 'render' ) );
		$this->assertSame( array(), CourseHelper::$lesson_access_calls );
	}

	public function test_a_user_change_in_the_request_asks_fc_again(): void {
		$this->lessons();
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		$this->user             = 6;
		Helper::$user           = (object) array( 'ID' => 6 );
		CourseHelper::$enrolled = array();
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 6, 'render' ) );
		$this->assertCount( 2, CourseHelper::$lesson_access_calls );
	}

	public function test_an_exception_refuses_and_leaves_the_guard_down(): void {
		$this->lessons();
		$this->route_hooks();
		CourseHelper::$throws = new \RuntimeException( 'database gone' );
		$this->assertFalse( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		$this->assertFalse( FluentCommunity::can_view( true, self::in_lesson( 21 ), 5, 'render' ) );
		CourseHelper::$throws = null;
		self::checked( 22 );
		$this->assertSame( 'fc_lesson:22', $this->scope_in_content() );
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) ); // an error isn't remembered
	}

	public function test_anything_but_a_lesson_scope_is_passed_through_untouched(): void {
		$this->lessons();
		self::checked( 21 ); // even inside an open window
		$others = array(
			new Resource( 0, 'mux:vid21', '', '' ),                                  // unscoped
			new Resource( 10, 'mux:vid21', '', '', false, true ),                    // unscoped signed media
			new Resource( 0, 'mux:vid21', '', '', false, true, 'acme_session:3' ),   // another integration's
			new Resource( 0, 'mux:vid21', '', '', false, false, 'fc_lessons:21' ),
			new Resource( 0, 'mux:vid21', '', '', false, false, 'fc_lesson:021' ),
			new Resource( 0, 'mux:vid21', '', '', false, false, 'fc_lesson:21 ' ),
			new Resource( 0, 'mux:vid21', '', '', false, false, 'xfc_lesson:21' ),
		);
		foreach ( array( true, false, null, 'yes' ) as $allowed ) {
			foreach ( $others as $i => $r ) {
				$this->assertSame( $allowed, $this->in_content( static fn() => FluentCommunity::can_view( $allowed, $r, 5, 'playback' ) ), $i . ' ' . var_export( $allowed, true ) );
			}
			$this->assertSame( $allowed, FluentCommunity::can_view( $allowed, null, 5, 'render' ) );
			$this->assertSame( $allowed, FluentCommunity::can_view( $allowed, array( 'scope' => 'fc_lesson:21' ), 5, 'render' ) );
			$this->assertSame( $allowed, FluentCommunity::can_view( $allowed ) );
		}
		$this->assertSame( array(), CourseHelper::$lesson_access_calls );
	}

	public function test_fc_s_yes_replaces_whatever_came_before_for_its_own_scope(): void {
		$this->lessons();
		$this->assertTrue( FluentCommunity::can_view( false, self::in_lesson( 21 ), 5, 'render' ) );
		CourseHelper::$enrolled = array();
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::can_view( true, self::in_lesson( 21 ), 5, 'render' ) ); // an earlier bare true can't open it
	}

	// End to end in PHP: FC's own request paths, with Render and Access

	/** Render and Access as they run in a lesson: no post, the student's settings and user. */
	private function render_env( ?callable $can_view = null, bool $binding = true ): void {
		$this->stub_player_context();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true ); // FC's lesson and course routes
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'get_option' )->alias( fn( $k, $d = false ) => $this->options[ $k ] ?? $d );
		Functions\when( 'get_the_ID' )->justReturn( false ); // FC leaves the global $post unset
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_create_nonce' )->justReturn( 'n0nce' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Render::reset();
		$this->route_hooks( $can_view, $binding );
	}

	/** FC's the_content over a lesson body, reduced to its Cueflag players. */
	private function the_content( CourseLesson $lesson, array $args = array() ): string {
		preg_match_all( '/"playbackId":"([A-Za-z0-9]+)"/', (string) $lesson->message, $m );
		$html = '';
		foreach ( $m[1] as $id ) {
			$html .= Render::player( array( 'playback_id' => $id, 'mux_data' => 'off' ) + $args );
		}
		return $html;
	}

	/** FC's CourseHelper::formatLessonData(): the body through the_content only when FC may show and parse it; then the public meta. */
	private function format( Course $course, CourseLesson $lesson, bool $can_view, bool $parse, array $args = array() ): array {
		$content = $parse && $can_view ? $this->in_content( function () use ( $lesson, $args ) {
			FluentCommunity::body_begins( $lesson->message );
			return $this->the_content( $lesson, $args );
		} ) : '';
		return array(
			'id'        => $lesson->id,
			'course_id' => $lesson->space_id,
			'content'   => $content,
			'meta'      => apply_filters( 'fluent_community/lesson/get_public_meta', array(), $lesson ),
		);
	}

	/** processCourse() since FC 2.19: every lesson checked first, then each formatted. */
	private function course_by_slug_2_19( Course $course, int $intended, array $args = array() ): array {
		$access = array();
		foreach ( CourseLesson::$rows as $lesson ) {
			$access[ $lesson->id ] = CourseHelper::getLessonAccess( $lesson, $course, Helper::getCurrentUser(), CourseHelper::getCourseEnrollment( $course->id ) );
		}
		$lessons = array();
		foreach ( CourseLesson::$rows as $lesson ) {
			$lessons[ $lesson->id ] = $this->format( $course, $lesson, (bool) $access[ $lesson->id ]['can_view'], $intended === $lesson->id, $args );
		}
		apply_filters( 'fluent_community/course_api_response', array( 'course' => $course ), array() );
		return $lessons;
	}

	/** FC's CourseController::getLessonBySlug(), reduced. */
	private function lesson_by_slug( Course $course, CourseLesson $lesson, array $args = array() ): array {
		$access = CourseHelper::getLessonAccess( $lesson, $course, Helper::getCurrentUser(), CourseHelper::getCourseEnrollment( $course->id ) );
		$data   = array( 'lesson' => $this->format( $course, $lesson, (bool) $access['can_view'], (bool) $access['can_view'], $args ) );
		return apply_filters( 'fluent_community/course_lesson_api_response', $data, array() );
	}

	/** FC's CourseController::processCourse() and getCourseBySlug(), reduced: every lesson checked and formatted in order, only the intended one parsed. */
	private function course_by_slug( Course $course, int $intended ): array {
		$lessons = array();
		foreach ( CourseLesson::$rows as $lesson ) {
			if ( $lesson->space_id !== $course->id ) {
				continue;
			}
			$access    = CourseHelper::getLessonAccess( $lesson, $course, Helper::getCurrentUser(), CourseHelper::getCourseEnrollment( $course->id ) );
			$lessons[] = $this->format( $course, $lesson, (bool) $access['can_view'], $intended === $lesson->id );
		}
		$data = array( 'course' => $course, 'sections' => array( array( 'lessons' => $lessons ) ) );
		return apply_filters( 'fluent_community/course_api_response', $data, array() );
	}

	/** @return list<array> the claims of every reference in $html */
	private static function refs( string $html ): array {
		preg_match_all( '/"ref":"([A-Za-z0-9_-]+)"/', $html, $m );
		return array_map( static fn( $ref ) => Ref::open( $ref ), $m[1] );
	}

	/** Every reference in $html is the student's, schema 2, on no post, and bound to $lesson (0: to nothing). */
	private static function assert_bound( string $html, int $lesson, int $count ): void {
		$claims = self::refs( $html );
		self::assertCount( $count, $claims );
		foreach ( $claims as $c ) {
			self::assertSame( array( 2, 0, 5, $lesson > 0 ? 'fc_lesson:' . $lesson : '' ), array( $c['v'], $c['p'], $c['u'], $c['k'] ) );
		}
	}

	public function test_a_lesson_opened_by_slug_binds_every_reference_to_the_lesson(): void {
		$course = $this->lessons();
		$this->render_env();
		$data = $this->lesson_by_slug( $course, CourseLesson::$rows[21] );
		// Two players, each with its search and the transcript under it.
		self::assert_bound( $data['lesson']['content'], 21, 4 );
		$this->assertSame( 2, substr_count( $data['lesson']['content'], '<video-player' ) );
		// The window is closed: a render after the response (or anywhere else) is unbound.
		self::assert_bound( Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off', 'search' => 'off' ) ), 0, 1 );
	}

	public function test_a_course_opened_at_a_lesson_binds_only_that_lesson_s_body(): void {
		$course = $this->lessons();
		$this->render_env();
		$data    = $this->course_by_slug( $course, 21 );
		$lessons = array_column( $data['sections'][0]['lessons'], null, 'id' );
		$this->assertSame( '', $lessons[20]['content'] );
		$this->assertSame( '', $lessons[22]['content'] );
		self::assert_bound( $lessons[21]['content'], 21, 4 ); // not 20's, checked just before; not 22's, checked after
		$this->assertSame( '', $this->scope_in_content() );
	}

	public function test_every_lesson_checked_before_the_body_binds_the_lesson_opened(): void {
		$course = $this->lessons();
		$this->render_env();
		foreach ( array( 20 => 2, 21 => 4, 22 => 2 ) as $id => $references ) {
			$lessons = $this->course_by_slug_2_19( $course, $id );
			self::assert_bound( $lessons[ $id ]['content'], $id, $references );
			$this->assertStringNotContainsString( 'cueflag-unavailable', $lessons[ $id ]['content'] );
			$this->assertSame( '', $this->scope_in_content() ); // over with the response
		}
	}

	public function test_a_locked_last_lesson_takes_nothing_from_the_one_opened(): void {
		$course               = $this->lessons();
		CourseHelper::$locked = array( 22 );
		$this->render_env();
		self::assert_bound( $this->course_by_slug_2_19( $course, 21 )[21]['content'], 21, 4 );
		$this->assertSame( '', $this->course_by_slug_2_19( $course, 22 )[22]['content'] );
	}

	public function test_the_body_tells_which_lesson_is_rendered(): void {
		$this->lessons();
		Functions\when( 'strip_shortcodes' )->alias( static fn( $text ) => str_replace( '[gallery]', '', $text ) );
		CourseLesson::$rows[22]->message .= '[gallery]';
		$scope = fn( string $body ) => $this->in_content( static function () use ( $body ) {
			FluentCommunity::body_begins( $body );
			return FluentCommunity::render_scope( '', array() );
		} );
		self::checked( 21 );
		$this->assertSame( 'fc_lesson:21', $scope( 'changed by another plugin' ) ); // the only one checked
		self::checked( 22 );
		$this->assertSame( 'fc_lesson:21', $scope( CourseLesson::$rows[21]->message ) );
		$this->assertSame( '', $scope( 'changed by another plugin' ) ); // either could be it
		$this->assertSame( 'fc_lesson:22', $scope( CourseLesson::$rows[22]->message ) );
		$this->assertSame( 'fc_lesson:22', $scope( str_replace( '[gallery]', '', CourseLesson::$rows[22]->message ) ) ); // its author may not edit posts
		self::checked( 21, false );
		$this->assertNotSame( 'fc_lesson:21', $scope( CourseLesson::$rows[21]->message ) ); // refused since
	}

	public function test_a_content_inside_the_body_keeps_its_lesson(): void {
		$this->lessons();
		self::checked( 21 );
		self::checked( 22 );
		$was = $GLOBALS['wp_current_filter'] ?? null;
		try {
			$this->in_content( function () {
				$GLOBALS['wp_current_filter'] = array( 'the_content' );
				FluentCommunity::body_begins( CourseLesson::$rows[21]->message );
				$GLOBALS['wp_current_filter'] = array( 'the_content', 'the_content' );
				foreach ( array( 'an excerpt', CourseLesson::$rows[22]->message ) as $inner ) {
					FluentCommunity::body_begins( $inner );
					$this->assertSame( 'fc_lesson:21', FluentCommunity::render_scope( '', array() ) );
				}
			} );
		} finally {
			$GLOBALS['wp_current_filter'] = $was ?? array();
		}
	}

	public function test_lessons_with_one_body_are_each_bound_to_themselves(): void {
		$course = $this->lessons();
		$this->render_env();
		CourseLesson::$rows[20]->message = CourseLesson::$rows[22]->message = CourseLesson::$rows[21]->message;
		foreach ( array( 20, 21, 22 ) as $id ) {
			self::assert_bound( $this->course_by_slug_2_19( $course, $id )[ $id ]['content'], $id, 4 );
		}
	}

	public function test_a_signed_player_in_a_course_checked_whole_is_bound_and_plays(): void {
		$course = $this->lessons();
		$this->render_env();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new \Cueflag\Mux\Signer( 'FcTestKid01', \Cueflag\Mux\Signer::parse_key( self::throwaway()[0] ) ) );
		$html = $this->course_by_slug_2_19( $course, 20, array( 'signed' => true ) )[20]['content'];
		$this->assertStringContainsString( 'data-cueflag-signed', $html );
		$this->assertStringNotContainsString( 'cueflag-unavailable', $html );
		self::assert_bound( $html, 20, 3 );
	}

	public function test_a_check_made_inside_a_body_moves_nothing(): void {
		$this->lessons();
		self::checked( 21 );
		$this->in_content( function () {
			FluentCommunity::body_begins( CourseLesson::$rows[21]->message );
			self::checked( 22 ); // FC's course block, above the lesson's own player
			$this->assertSame( 'fc_lesson:21', FluentCommunity::render_scope( '', array() ) );
		} );
		FluentCommunity::reset();
		$this->in_content( function () {
			self::checked( 22 ); // a page that is no lesson's, with a course block above its player
			$this->assertSame( '', FluentCommunity::render_scope( '', array() ) );
		} );
	}

	public function test_a_course_opened_at_a_locked_lesson_renders_and_binds_nothing(): void {
		$course               = $this->lessons();
		CourseHelper::$locked = array( 21 );
		$this->render_env();
		$data = $this->course_by_slug( $course, 21 );
		foreach ( $data['sections'][0]['lessons'] as $lesson ) {
			$this->assertSame( array(), self::refs( $lesson['content'] ) );
		}
		$this->assertSame( '', $this->lesson_by_slug( $course, CourseLesson::$rows[21] )['lesson']['content'] );
	}

	public function test_a_render_outside_the_window_is_unbound(): void {
		$this->lessons();
		$this->render_env();
		// Before any lesson, or inside the_content of anything else.
		self::assert_bound( Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off' ) ), 0, 2 );
		$this->assertSame( array( '' ), array_unique( array_column( self::refs( $this->in_content( static fn() => Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off' ) ) ) ), 'k' ) ) );
		// A lesson checked but not rendering: outside the_content.
		self::checked( 21 );
		$this->assertSame( array( '' ), array_unique( array_column( self::refs( Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off' ) ) ), 'k' ) ) );
	}

	public function test_a_lesson_bound_reference_rechecks_fc_on_every_request(): void {
		$course = $this->lessons();
		$this->render_env();
		$html = $this->lesson_by_slug( $course, CourseLesson::$rows[21] )['lesson']['content'];
		preg_match( '/"ref":"([A-Za-z0-9_-]+)"/', $html, $m );
		// A later REST request: still enrolled.
		FluentCommunity::reset();
		$resource = Access::check( $m[1], 'cues' );
		$this->assertInstanceOf( Resource::class, $resource );
		$this->assertSame( 'fc_lesson:21', $resource->scope );
		// Un-enrolled since: refused, though the reference is the student's own and unexpired.
		FluentCommunity::reset();
		CourseHelper::$enrolled = array();
		$denied = Access::check( $m[1], 'cues' );
		$this->assertInstanceOf( \WP_Error::class, $denied );
		$this->assertSame( array( 'cueflag_denied', array( 'status' => 403 ) ), array( $denied->get_error_code(), $denied->get_error_data() ) );
	}

	public function test_a_signed_lesson_video_asks_fc_for_render_and_playback_and_stays_bound(): void {
		$course = $this->lessons();
		$asked  = array();
		$this->render_env(
			static function ( ...$args ) use ( &$asked ) {
				$asked[] = $args[3];
				return FluentCommunity::can_view( ...$args );
			}
		);
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new \Cueflag\Mux\Signer( 'FcTestKid01', \Cueflag\Mux\Signer::parse_key( self::throwaway()[0] ) ) );
		$html = $this->lesson_by_slug( $course, CourseLesson::$rows[21], array( 'signed' => true ) )['lesson']['content'];
		$this->assertSame( 2, substr_count( $html, 'data-cueflag-signed' ) ); // both players: the first's checks left the window open
		self::assert_bound( $html, 21, 6 ); // each player's signed config, search and transcript
		foreach ( self::refs( $html ) as $c ) {
			$this->assertSame( 1, $c['s'] );
		}
		$this->assertSame( array( 'render', 'playback', 'render' ), array_slice( $asked, 0, 3 ) );
		$this->assertCount( 2, CourseHelper::$lesson_access_calls, 'FC\'s own check, then one of Cueflag\'s for the whole body' );
		// Un-enrolled: the token route's check refuses.
		FluentCommunity::reset();
		CourseHelper::$enrolled = array();
		preg_match( '/"ref":"([A-Za-z0-9_-]+)"/', $html, $m );
		$this->assertSame( 'cueflag_denied', Access::check( $m[1], 'playback' )->get_error_code() );
	}

	// Degraded mode (review I3): where lesson binding fails, a signed video is refused, not unbound

	/** An unscoped resource: what a lesson body's player is when nothing bound it. */
	private static function unbound( bool $signed = true, int $post = 0 ): Resource {
		return new Resource( $post, 'mux:vid21', '', '', false, $signed );
	}

	public function test_without_lesson_access_info_a_signed_lesson_video_is_refused(): void {
		// FC dropped or renamed the hook: the window never opens, and the body renders unscoped.
		$course = $this->lessons();
		$this->render_env( null, false );
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new \Cueflag\Mux\Signer( 'FcTestKid01', \Cueflag\Mux\Signer::parse_key( self::throwaway()[0] ) ) );
		$html = $this->lesson_by_slug( $course, CourseLesson::$rows[21], array( 'signed' => true ) )['lesson']['content'];
		$this->assertSame( 2, substr_count( $html, 'This video isn’t available to you.' ) );
		$this->assertStringNotContainsString( 'data-cueflag-signed', $html );
		$this->assertStringNotContainsString( 'eyJhbGci', $html ); // no token
		$this->assertSame( array(), self::refs( $html ) );
		// Unsigned players there still play, unbound, as before.
		$html = $this->lesson_by_slug( $course, CourseLesson::$rows[21] )['lesson']['content'];
		$this->assertSame( 2, substr_count( $html, '<video-player' ) );
		self::assert_bound( $html, 0, 4 );
	}

	public function test_a_signed_video_rendered_in_a_lesson_body_outside_the_window_is_refused(): void {
		$this->lessons();
		$this->render_env();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new \Cueflag\Mux\Signer( 'FcTestKid01', \Cueflag\Mux\Signer::parse_key( self::throwaway()[0] ) ) );
		// FC renders a body with no lesson_access_info before it (or after the window closed).
		$html = $this->in_content( static fn() => Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off', 'signed' => true ) ) );
		$this->assertStringContainsString( 'This video isn’t available to you.', $html );
		$this->assertSame( array(), self::refs( $html ) );
		// Inside the window it is bound, and FC decides.
		self::checked( 21 );
		$html = $this->in_content( static fn() => Render::player( array( 'playback_id' => 'vid21', 'mux_data' => 'off', 'signed' => true ) ) );
		$this->assertStringContainsString( 'data-cueflag-signed', $html );
		self::assert_bound( $html, 21, 3 );
	}

	public function test_an_unscoped_signed_video_is_refused_only_in_the_content_of_a_rest_request_with_no_post(): void {
		// The exact condition: unscoped, signed, the_content, a REST request, no post.
		$this->assertFalse( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound(), 5, 'render' ) ) );
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertFalse( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound(), 0, $purpose ) ), $purpose );
		}
		$this->assertTrue( FluentCommunity::can_view( true, self::unbound(), 5, 'playback' ) ); // not in the_content: Cueflag's own routes
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound( false ), 5, 'render' ) ) ); // unsigned
		$this->assertFalse( $this->in_content( static fn() => FluentCommunity::can_view( false, self::unbound( false ), 5, 'render' ) ) ); // passed through
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound( true, 10 ), 5, 'render' ) ) ); // the REST API's copy of a post
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound(), 5, 'render' ) ) ); // a page: a widget, a template
		$this->assertSame( 'x', FluentCommunity::can_view( 'x', self::unbound(), 5, 'render' ) );
	}

	public function test_an_unscoped_signed_video_on_a_post_is_refused_in_fc_s_own_routes(): void {
		// Something left a global post set while FC rendered a lesson body: FC's route still says so.
		$on_post = static fn() => FluentCommunity::can_view( true, self::unbound( true, 10 ), 5, 'render' );
		$fc = new \WP_REST_Request( 'GET', '/fluent-community/v2/courses/intro/lessons/one' );
		\Cueflag\Rest::enter( null, array(), $fc );
		$this->assertFalse( $this->in_content( $on_post ) );
		$this->assertTrue( $on_post() ); // not in the_content
		\Cueflag\Rest::leave( null, array(), $fc );
		$this->assertTrue( $this->in_content( $on_post ) );
		foreach ( array( '/wp/v2/posts/10', '/fluent-community-x/v2/feeds', '/cueflag/v1/token/abc' ) as $route ) {
			$request = new \WP_REST_Request( 'GET', $route );
			\Cueflag\Rest::enter( null, array(), $request );
			$this->assertTrue( $this->in_content( $on_post ), $route );
			\Cueflag\Rest::leave( null, array(), $request );
		}
		\Cueflag\Rest::enter( null, array(), new \WP_REST_Request( 'GET', '/Fluent-Community/v2/courses' ) ); // routes match case-insensitively
		$this->assertFalse( $this->in_content( $on_post ) );
	}

	public function test_an_unscoped_video_whose_mux_id_is_still_pending_is_refused_there_too(): void {
		// Re-check M1: unsigned now, but the lookup may say signed, and its reference would follow.
		$this->fake_mux_cache();
		$this->assertTrue( \Cueflag\Mux\Client::pending( 'vid21' ) );
		$this->assertFalse( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound( false ), 5, 'render' ) ) );
		$this->assertTrue( FluentCommunity::can_view( true, self::unbound( false ), 5, 'render' ) ); // not in the_content
		$this->put_mux( 'vid21', array( 'policy' => 'public' ) ); // known public: plays unbound, as before
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, self::unbound( false ), 5, 'render' ) ) );
		$this->mux_credentials = null; // no API: nothing is pending
		\Cueflag\Mux\Credentials::reset();
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, new Resource( 0, 'mux:vid99', '', '' ), 5, 'render' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fc_s_own_namespace_is_read_from_its_constant(): void {
		define( 'FLUENT_COMMUNITY_REST_NAMESPACE', 'community' );
		$on_post = static fn() => FluentCommunity::can_view( true, self::unbound( true, 10 ), 5, 'render' );
		$community = new \WP_REST_Request( 'GET', '/community/v2/courses' );
		\Cueflag\Rest::enter( null, array(), $community );
		$this->assertFalse( $this->in_content( $on_post ) );
		\Cueflag\Rest::leave( null, array(), $community );
		\Cueflag\Rest::enter( null, array(), new \WP_REST_Request( 'GET', '/fluent-community/v2/courses' ) );
		$this->assertTrue( $this->in_content( $on_post ) );
	}

	public function test_a_lesson_s_own_scope_is_still_fc_s_to_decide_in_the_content(): void {
		$this->lessons();
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( false, self::in_lesson( 21, 'mux:vid21', true ), 5, 'playback' ) ) );
		$this->assertTrue( $this->in_content( static fn() => FluentCommunity::can_view( true, new Resource( 0, 'mux:vid21', '', '', false, true, 'other:4' ), 5, 'render' ) ) ); // another integration's scope: passed through
	}

	public function test_completion_is_unchanged_by_lesson_binding(): void {
		[ , $lesson ] = $this->course();
		self::assertSame( 'mux:abc', FluentCommunity::required( $lesson->message ) );
		$this->route_hooks();
		FluentCommunity::lesson_access( array( 'can_view' => true ), $lesson, Course::$rows[7] );
		$meta = FluentCommunity::public_meta( array(), $lesson );
		$this->assertTrue( $meta['is_video_gated'] );
		$this->assertFalse( $meta['video_watched'] );
	}

	// ---- Seconds-watched completion (Phase 2, Task 6) --------------------------------------------

	/** The progress table, installed, with student $user's row for $media: watched and duration in ds. */
	private function row( int $watched_ds, int $duration_ds, string $media = 'mux:abc', array $more = array(), int $user = 5 ): void {
		$this->options['cueflag_db_version'] = '2';
		$this->db->put(
			$user,
			$media,
			array_merge(
				Policy::blank(),
				array(
					'watched_ds'    => $watched_ds,
					'duration_ds'   => $duration_ds,
					'duration_from' => $duration_ds > 0 ? 'client' : '',
					'ranges'        => $watched_ds > 0 ? array( array( 0, $watched_ds ) ) : array(),
					'position_ds'   => 40,
					'version'       => 3,
					'written_at'    => 1796000000,
				),
				$more
			)
		);
	}

	/** course(), with the site in seconds mode (threshold 70) and the progress table installed. */
	private function seconds_lesson( array $settings = array() ): CourseLesson {
		[ , $lesson ] = $this->course();
		$this->settings( array( 'fc_completion' => 'seconds' ) + $settings );
		$this->options['cueflag_db_version'] = '2';
		return $lesson;
	}

	/** The SELECTs the store ran. */
	private function reads(): array {
		return array_values( array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'SELECT * FROM wp_cueflag_progress' ) ) );
	}

	// requirement()

	public function test_requirement_follows_the_site_by_default(): void {
		$this->assertEquals( new Requirement( 'mux:abc', 'playhead', 70 ), FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc' ) ) ) ) );
		$this->settings( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 ) );
		$this->assertEquals( new Requirement( 'mux:abc', 'seconds', 40 ), FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc' ) ) ) ) );
	}

	public function test_requirement_the_block_s_mode_and_threshold_win(): void {
		$this->assertEquals(
			new Requirement( 'mux:abc', 'seconds', 25 ),
			FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionMode' => 'seconds', 'completionThreshold' => '25' ) ) ) )
		);
		$this->settings( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 ) );
		$this->assertEquals(
			new Requirement( 'mux:abc', 'playhead', 40 ),
			FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionMode' => ' Playhead ' ) ) ) )
		);
		$this->assertEquals(
			new Requirement( 'mux:abc', 'seconds', 100 ),
			FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => 100 ) ) ) )
		);
		$this->assertEquals(
			new Requirement( 'mux:abc', 'seconds', 30 ),
			FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => ' 30 ' ) ) ) )
		);
	}

	public function test_requirement_unrecognised_block_values_follow_the_site(): void {
		$this->settings( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 ) );
		foreach ( array( '', 'x', 'end', 5, null, array( 'playhead' ) ) as $mode ) {
			$this->assertSame( 'seconds', FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionMode' => $mode ) ) ) )->mode, var_export( $mode, true ) );
		}
		foreach ( array( '', ' ', 'abc', '50%', true, array( '50' ), null ) as $threshold ) {
			$this->assertSame( 40, FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => $threshold ) ) ) )->threshold, var_export( $threshold, true ) );
		}
	}

	public function test_requirement_a_numeric_block_threshold_is_clamped_like_the_setting(): void {
		$this->settings( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 ) );
		$cases = array( '150' => 100, '101' => 100, '0' => 1, '-3' => 1, '70.5' => 70, '7.5' => 7, '05' => 5, ' 30 ' => 30, '1e2' => 100 );
		foreach ( $cases as $threshold => $expected ) {
			$this->assertSame( $expected, FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => (string) $threshold ) ) ) )->threshold, (string) $threshold );
		}
		foreach ( array( 150 => 100, 0 => 1, 25 => 25 ) as $threshold => $expected ) {
			$this->assertSame( $expected, FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => $threshold ) ) ) )->threshold, 'int ' . $threshold );
		}
		$this->assertSame( 70, FluentCommunity::requirement( $this->body( self::player( array( 'playbackId' => 'abc', 'completionThreshold' => 70.9 ) ) ) )->threshold, 'a float' );
	}

	public function test_requirement_without_a_video_is_empty_and_required_is_its_key(): void {
		$this->settings( array( 'fc_completion' => 'seconds' ) );
		$none = FluentCommunity::requirement( '<p>Reading</p>' );
		$this->assertSame( '', $none->key );
		$this->assertFalse( $none->seconds() );
		$body = $this->body( self::player( array( 'playbackId' => 'abc' ) ) );
		$this->assertSame( FluentCommunity::requirement( $body )->key, FluentCommunity::required( $body ) );
		$this->assertSame( 1, $this->parses, 'one parse for both' );
	}

	// done(), through allowed() and public_meta()

	public function test_seconds_refuses_until_the_threshold_is_reached(): void {
		$lesson = $this->seconds_lesson();
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ), 'no row' );
		$this->row( 300, 1000 );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ), 'short credit' );
		$this->row( 699, 1000 );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->row( 700, 1000 );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ), 'enough' );
	}

	public function test_seconds_refuses_without_a_duration(): void {
		$lesson = $this->seconds_lesson();
		$this->row( 700, 0 );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_seconds_never_reads_completed_at(): void {
		$lesson = $this->seconds_lesson();
		$this->row( 100, 1000, 'mux:abc', array( 'completed_at' => 1796000000 ) );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_seconds_an_ended_record_alone_never_satisfies_it(): void {
		$lesson = $this->seconds_lesson();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc'; // from playhead mode, or a reported end
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertFalse( FluentCommunity::public_meta( array(), $lesson )['video_watched'] );
	}

	public function test_seconds_fails_closed_on_a_database_error(): void {
		$lesson = $this->seconds_lesson();
		$this->row( 1000, 1000 );
		$this->db->fail = array( '/^SELECT/' => 'gone away' );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertFalse( FluentCommunity::public_meta( array(), $lesson )['video_watched'] );
	}

	public function test_seconds_public_meta_follows_the_row(): void {
		$lesson = $this->seconds_lesson();
		$meta   = FluentCommunity::public_meta( array(), $lesson );
		$this->assertSame( array( true, false, true, 100 ), array( $meta['is_video_gated'], $meta['video_watched'], $meta['video_auto_complete'], $meta['video_completion_threshold'] ) );
		$this->row( 700, 1000 );
		FluentCommunity::reset(); // a new request
		$this->assertTrue( FluentCommunity::public_meta( array(), $lesson )['video_watched'] );
	}

	public function test_seconds_uses_the_block_s_threshold(): void {
		[ , $lesson ] = $this->course();
		$lesson->message = $this->body( self::player( array( 'playbackId' => 'abc', 'completionMode' => 'seconds', 'completionThreshold' => '25' ) ) );
		$this->row( 249, 1000 );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->row( 250, 1000 );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_seconds_course_admin_still_passes_without_reading_progress(): void {
		$lesson         = $this->seconds_lesson();
		Course::$admins = array( 5 );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertSame( array(), $this->reads() );
	}

	public function test_seconds_without_watch_history_asks_for_the_video_s_end_instead(): void {
		$lesson = $this->seconds_lesson();
		$this->meta[5]['cueflag_history'] = 'off';
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertFalse( FluentCommunity::public_meta( array(), $lesson )['video_watched'] );
		$response = FluentCommunity::lesson_response( array( 'lesson' => array( 'id' => 21, 'course_id' => 7, 'content' => 'body' ) ) );
		$this->assertStringContainsString( 'data-cueflag-fc-lesson', $response['lesson']['content'] );
		$this->assertStringNotContainsString( 'seconds', $response['lesson']['content'] );
		$this->assertInstanceOf( \WP_REST_Response::class, $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ) );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertTrue( FluentCommunity::public_meta( array(), $lesson )['video_watched'] );
		$this->assertSame( array(), $this->reads() );
		$this->meta[5]['cueflag_history'] = 'on'; // the site's rule again: an end alone isn't enough
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	// POST /fc/ended in seconds mode

	public function test_seconds_route_answers_409_with_the_server_s_numbers_and_records_nothing(): void {
		$this->seconds_lesson();
		$this->row( 300, 1000 );
		// A crafted body claiming more is ignored: only course, lesson and media are read.
		$result = $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc', 'watched' => 9999, 'duration' => 1, 'needed' => 0 ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cueflag_fc_not_enough', $result->get_error_code() );
		$this->assertSame( array( 'status' => 409, 'watched' => 30.0, 'needed' => 70 ), $result->get_error_data() );
		$this->assertSame( array(), $this->writes );
		$this->assertArrayNotHasKey( 5, $this->meta );
	}

	public function test_seconds_route_needed_rounds_up_to_a_whole_second_and_is_0_without_a_duration(): void {
		$this->seconds_lesson();
		$this->assertSame( array( 'status' => 409, 'watched' => 0.0, 'needed' => 0 ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_error_data(), 'no row' );
		$this->row( 125, 5555 ); // 70 % of 555.5 s is 388.85 s
		$this->assertSame( array( 'status' => 409, 'watched' => 12.5, 'needed' => 389 ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_error_data() );
		$this->row( 3889, 5555 );
		$this->assertInstanceOf( \WP_REST_Response::class, $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'watched ≥ needed passes on the server too' );
	}

	public function test_seconds_route_passes_on_mux_s_duration_for_a_row_with_none(): void {
		$this->seconds_lesson();
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'duration_ds' => 6000 ) );
		$this->row( 100, 0 ); // 10 s watched, no duration in the row yet: 420 s needed
		$result = $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) );
		$this->assertSame( array( 'status' => 409, 'watched' => 10.0, 'needed' => 420 ), $result->get_error_data() );
		$this->row( 4200, 0 );
		$this->assertInstanceOf( \WP_REST_Response::class, $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ) );
	}

	/** Before the browser reports a length: Bunny's, from the cache, less the second it may have rounded up. */
	public function test_a_bunny_lesson_s_length_comes_from_the_library(): void {
		$this->seconds_lesson( array( 'bunny_zone' => 'vz-1', 'bunny_library' => '7' ) );
		$credentials = new \Cueflag\Bunny\Credentials( '7', 'fake-bunny-api-key-0123456789abcdef' );
		Filters\expectApplied( 'cueflag_bunny_credentials' )->andReturn( $credentials );
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_bunny_' . $credentials->environment() . '_' . self::BUNNY === $k
			? array( 'data' => array( 'length' => 601, 'title' => '', 'captions' => array(), 'chapters' => array(), 'status' => 'ready' ) ) : false );
		$length = new \ReflectionMethod( FluentCommunity::class, 'duration_ds' );
		$this->assertSame( 6000, $length->invoke( null, null, new Requirement( 'bunny:vz-1/' . self::BUNNY, 'seconds', 70 ) ) );
		$this->assertSame( 0, $length->invoke( null, null, new Requirement( 'bunny:vz-2/' . self::BUNNY, 'seconds', 70 ) ) );
	}

	public function test_seconds_route_records_a_pass(): void {
		$this->seconds_lesson();
		$this->row( 700, 1000 );
		$response = $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( array( 'watched' => true, 'auto' => true ), $response->get_data() );
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21', 'mux:abc' ) ), $this->writes, 'recorded, so a later switch to playhead mode still sees it' );
	}

	public function test_seconds_route_answers_500_on_a_database_error(): void {
		$this->seconds_lesson();
		$this->row( 700, 1000 );
		$this->db->fail = array( '/^SELECT/' => 'gone away at /var/secret' );
		$result = $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array( 'cueflag_fc_error', array( 'status' => 500 ) ), array( $result->get_error_code(), $result->get_error_data() ) );
		$this->assertStringNotContainsString( 'secret', $result->get_error_message() );
		$this->assertSame( array(), $this->writes );
	}

	public function test_seconds_route_checks_access_before_reading_progress(): void {
		$this->seconds_lesson();
		$this->row( 700, 1000 );
		CourseHelper::$locked = array( 21 );
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) ), 'cueflag_fc_locked', 403 );
		CourseHelper::$locked = array();
		$this->assertRefused( $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:def' ) ), 'cueflag_fc_not_counted', 404 );
		$this->assertSame( array(), $this->reads() );
	}

	// The marker

	public function test_seconds_marker_carries_mode_threshold_needed_watched_and_duration(): void {
		$this->seconds_lesson();
		$this->row( 300, 5555 );
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertSame(
			array( 'lesson' => 21, 'course' => 7, 'media' => 'mux:abc', 'done' => false, 'auto' => true, 'relock' => false, 'mode' => 'seconds', 'threshold' => 70, 'needed' => 389, 'watched' => 30, 'duration' => 555.5 ), // JSON numbers: 30.0 prints as 30
			self::marker( $data['lesson']['content'] )
		);
		$this->assertCount( 1, $this->reads(), 'one read for done and the numbers' );
		FluentCommunity::public_meta( array(), CourseLesson::$rows[21] );
		$this->assertCount( 1, $this->reads(), 'the meta in the same response reads no more' );
		FluentCommunity::allowed( true, CourseLesson::$rows[21], 'completed' );
		$this->assertCount( 2, $this->reads(), 'the completion lock reads afresh' );
	}

	public function test_seconds_course_page_reads_every_seconds_lesson_s_row_in_one_select(): void {
		[ $course ] = $this->course();
		$this->settings( array( 'fc_completion' => 'seconds' ) );
		$this->options['cueflag_db_version'] = '2';
		CourseLesson::$rows[22] = new CourseLesson( 22, 7, $this->body( self::player( array( 'playbackId' => 'def' ) ) ) );
		CourseLesson::$rows[23] = new CourseLesson( 23, 7, $this->body( self::player( array( 'playbackId' => 'ghi' ) ) ) );
		CourseLesson::$rows[24] = new CourseLesson( 24, 7, '<p>Reading</p>' );
		CourseLesson::$rows[30] = new CourseLesson( 30, 8, $this->body( self::player( array( 'playbackId' => 'zzz' ) ) ) ); // another course
		$this->row( 700, 1000, 'mux:abc' );
		$this->row( 300, 1000, 'mux:ghi' );
		$this->row( 900, 1000, 'mux:zzz' );
		$data = array(
			'course'   => $course,
			'sections' => array( array( 'lessons' => array( self::formatted( 21, 7, '<p>a</p>' ), self::formatted( 22, 7, '<p>b</p>' ), self::formatted( 23, 7, '<p>c</p>' ) ) ) ),
		);
		$out     = FluentCommunity::course_response( $data );
		$markers = array_map( static fn( $l ) => self::marker( $l['content'] ), $out['sections'][0]['lessons'] );
		$this->assertSame( array( true, false, false ), array_column( $markers, 'done' ) );
		$this->assertSame( array( 70, 0, 30 ), array_column( $markers, 'watched' ) );
		$selects = array_values( array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'SELECT' ) && str_contains( $q, 'cueflag_progress' ) ) );
		$this->assertCount( 1, $selects, 'one SELECT for the three lessons' );
		$this->assertStringContainsString( "media_key IN ('mux:abc','mux:def','mux:ghi')", $selects[0] );
		$this->assertSame( array( array( 'space_id', 7 ) ), CourseLesson::$wheres, 'one query for the bodies' );
		FluentCommunity::allowed( true, CourseLesson::$rows[22], 'completed' );
		$this->assertCount( 2, $this->reads(), 'the completion lock still reads afresh' );
	}

	public function test_seconds_batch_falls_back_to_one_row_at_a_time(): void {
		[ $course ] = $this->course();
		$this->settings( array( 'fc_completion' => 'seconds' ) );
		$this->options['cueflag_db_version'] = '2';
		CourseLesson::$rows[22] = new CourseLesson( 22, 7, $this->body( self::player( array( 'playbackId' => 'def' ) ) ) );
		$this->row( 700, 1000, 'mux:abc' );
		$this->db->fail = array( '/ IN \\(/' => 'odd' );
		$out = FluentCommunity::course_response( array( 'course' => $course, 'sections' => array( array( 'lessons' => array( self::formatted( 21, 7, '<p>a</p>' ), self::formatted( 22, 7, '<p>b</p>' ) ) ) ) ) );
		$this->assertTrue( self::marker( $out['sections'][0]['lessons'][0]['content'] )['done'] );
		$this->assertFalse( self::marker( $out['sections'][0]['lessons'][1]['content'] )['done'] );
		$this->assertCount( 1, array_filter( $this->reads(), static fn( $q ) => str_contains( $q, ' IN (' ) ), 'the batch is tried once' );
		$this->assertCount( 2, array_filter( $this->reads(), static fn( $q ) => ! str_contains( $q, ' IN (' ) ), 'then one read per lesson' );
	}

	public function test_seconds_marker_without_a_row_or_on_an_error(): void {
		$this->seconds_lesson();
		$empty = array( 'done' => false, 'needed' => 0, 'watched' => 0, 'duration' => 0 );
		$data  = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertSame( $empty, array_intersect_key( self::marker( $data['lesson']['content'] ), $empty ) );
		$this->row( 1000, 1000 );
		FluentCommunity::reset(); // a new request
		$this->db->fail = array( '/^SELECT/' => 'gone away' );
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertSame( $empty, array_intersect_key( self::marker( $data['lesson']['content'] ), $empty ), 'an error reads as nothing watched' );
	}

	public function test_seconds_marker_uses_mux_s_cached_duration_before_a_row_exists(): void {
		$this->seconds_lesson();
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'duration_ds' => 6000 ) );
		$marker = self::marker( FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) )['lesson']['content'] );
		$this->assertSame( array( 420, 0, 600 ), array( $marker['needed'], $marker['watched'], $marker['duration'] ) );
		$this->assertFalse( $marker['done'] );
		$this->assertSame( array(), $this->mux_scheduled );
	}

	public function test_a_progress_row_s_duration_still_wins_over_the_cache_in_the_marker(): void {
		$this->seconds_lesson();
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'duration_ds' => 6000 ) );
		$this->row( 300, 5555 );
		$marker = self::marker( FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) )['lesson']['content'] );
		$this->assertSame( array( 389, 555.5 ), array( $marker['needed'], $marker['duration'] ) );
	}

	public function test_a_live_or_unknown_mux_duration_leaves_the_marker_at_0(): void {
		$this->seconds_lesson();
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'type' => 'live_stream', 'duration_ds' => null ) );
		$marker = self::marker( FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) )['lesson']['content'] );
		$this->assertSame( array( 0, 0 ), array( $marker['needed'], $marker['duration'] ) );
	}

	public function test_the_409_before_a_row_exists_names_the_needed_seconds_from_mux(): void {
		$this->seconds_lesson();
		$this->fake_mux_cache();
		$this->put_mux( 'abc', array( 'duration_ds' => 6000 ) );
		$this->assertSame( array( 'status' => 409, 'watched' => 0.0, 'needed' => 420 ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_error_data() );
	}

	public function test_seconds_marker_is_done_once_reached(): void {
		$this->seconds_lesson();
		$this->row( 700, 1000 );
		$data = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$this->assertTrue( self::marker( $data['lesson']['content'] )['done'] );
	}

	// Un-completing (owner, plan Q5)

	public function test_un_completing_writes_the_record_when_only_fc_s_completion_existed(): void {
		[ , $lesson ] = $this->course();
		$this->uncomplete( $lesson, '5' );
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21', 'mux:abc' ), array( 5, 'cueflag_fc_manual_21', 1 ) ), $this->writes );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_un_completing_turns_auto_complete_off_in_the_meta_the_marker_and_the_route(): void {
		[ , $lesson ] = $this->course();
		$this->uncomplete( $lesson, 5 );
		$meta = FluentCommunity::public_meta( array(), $lesson );
		$this->assertTrue( $meta['video_watched'] );
		$this->assertFalse( $meta['video_auto_complete'] );
		$data   = FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) );
		$marker = self::marker( $data['lesson']['content'] );
		$this->assertSame( array( true, false ), array( $marker['done'], $marker['auto'] ) );
		// Watching to the end again changes nothing: still by hand.
		$this->assertSame( array( 'watched' => true, 'auto' => false ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_data() );
		$this->assertSame( 1, $this->meta[5]['cueflag_fc_manual_21'] );
	}

	public function test_un_completing_in_seconds_mode_keeps_the_lesson_completable_without_watching(): void {
		$lesson = $this->seconds_lesson();
		$this->row( 100, 1000 ); // short of 70 %
		$before = $this->db->row( 5, 'mux:abc' );
		$this->uncomplete( $lesson, 5 );
		$this->assertSame( $before, $this->db->row( 5, 'mux:abc' ), 'watched ranges untouched' );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$meta = FluentCommunity::public_meta( array(), $lesson );
		$this->assertSame( array( true, false ), array( $meta['video_watched'], $meta['video_auto_complete'] ) );
		$marker = self::marker( FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) )['lesson']['content'] );
		$this->assertSame( array( true, false ), array( $marker['done'], $marker['auto'] ) );
		$this->assertSame( array( 'watched' => true, 'auto' => false ), $this->ended( array( 'course' => 7, 'lesson' => 21, 'media' => 'mux:abc' ) )->get_data(), 'no 409' );
	}

	public function test_un_completing_with_no_row_in_seconds_mode_writes_the_record(): void {
		$lesson = $this->seconds_lesson();
		$this->uncomplete( $lesson, 5 );
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21', 'mux:abc' ), array( 5, 'cueflag_fc_manual_21', 1 ) ), $this->writes );
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ) );
	}

	public function test_a_replaced_video_locks_the_lesson_again_after_un_completing(): void {
		foreach ( array( 'playhead', 'seconds' ) as $mode ) {
			$this->meta = array();
			[ , $lesson ] = $this->course();
			$this->settings( array( 'fc_completion' => $mode ) );
			$this->options['cueflag_db_version'] = '2';
			$this->uncomplete( $lesson, 5 );
			$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'completed' ), $mode );
			$lesson->message = $this->body( self::player( array( 'playbackId' => 'def' ) ) );
			$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ), $mode );
			$this->assertFalse( FluentCommunity::public_meta( array(), $lesson )['video_auto_complete'], $mode . ': still by hand' );
		}
	}

	public function test_un_completing_keeps_a_record_for_a_replaced_video(): void {
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:old';
		$this->uncomplete( $lesson, 5 );
		$this->assertSame( 'mux:old', $this->meta[5]['cueflag_fc_ended_21'] );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ), 'the new video must be watched' );
	}

	public function test_un_completing_a_lesson_without_a_required_video_writes_nothing(): void {
		$this->course();
		$this->uncomplete( new CourseLesson( 22, 7, '<p>Reading</p>' ), 5 );
		$this->assertSame( array(), $this->writes );
	}

	public function test_un_completing_a_lesson_that_wasn_t_completed_grants_nothing(): void {
		// FC fires lesson_marked_incomplete for any completion reaction, one already "incomplete" too.
		$lesson          = $this->seconds_lesson();
		$lesson->message = $this->body( self::player( array( 'playbackId' => 'def' ) ) ); // a seconds video added since
		CourseHelper::$completed = array();
		$this->assertTrue( FluentCommunity::allowed( true, $lesson, 'incomplete' ) );
		FluentCommunity::lesson_incomplete( $lesson, 5 );
		$this->assertSame( array(), $this->writes, 'no record and no flag' );
		$this->assertFalse( FluentCommunity::allowed( true, $lesson, 'completed' ) );
		$this->assertTrue( FluentCommunity::public_meta( array(), $lesson )['video_auto_complete'], 'still automatic' );
	}

	public function test_un_completing_without_fc_s_completion_filter_first_grants_nothing(): void {
		// Not through FC's completion route (another plugin, WP-CLI): nothing says it was completed.
		[ , $lesson ] = $this->course();
		CourseHelper::$completed = array( 21 );
		FluentCommunity::lesson_incomplete( $lesson, 5 );
		$this->assertSame( array(), $this->writes );
	}

	public function test_un_completing_remembers_the_state_per_user_and_once(): void {
		[ , $lesson ] = $this->course();
		CourseHelper::$completed = array( 21 );
		FluentCommunity::allowed( true, $lesson, 'incomplete' );
		CourseHelper::$completed = array();
		FluentCommunity::lesson_incomplete( $lesson, 6 ); // not the user the filter ran for
		$this->assertSame( array(), $this->writes );
		FluentCommunity::lesson_incomplete( $lesson, 5 );
		$this->assertSame( array( array( 5, 'cueflag_fc_ended_21', 'mux:abc' ), array( 5, 'cueflag_fc_manual_21', 1 ) ), $this->writes );
		$this->meta    = array();
		$this->writes  = array();
		FluentCommunity::lesson_incomplete( $lesson, 5 ); // a second hook call: used up
		$this->assertSame( array(), $this->writes );
	}

	// relock: whether un-completing leaves the lesson completable (the client unlocks FC's button only then)

	private function relock(): bool {
		return self::marker( FluentCommunity::lesson_response( array( 'lesson' => self::formatted( 21, 7, '<p>x</p>' ) ) )['lesson']['content'] )['relock'];
	}

	public function test_relock_is_false_for_a_lesson_kept_by_un_completing(): void {
		[ , $lesson ] = $this->course();
		$this->assertFalse( $this->relock(), 'nothing recorded yet' );
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		FluentCommunity::reset();
		$this->assertFalse( $this->relock(), 'the record for this video' );
	}

	public function test_relock_with_fc_s_own_video_gate(): void {
		[ , $lesson ] = $this->course();
		$this->meta[5]['cueflag_fc_ended_21'] = 'mux:abc';
		\FluentCommunity\Modules\Course\Services\LessonVideoGateService::$gated = true;
		$this->assertTrue( $this->relock(), 'the lesson loaded by the marker' );
		FluentCommunity::reset();
		FluentCommunity::public_meta( array( 'is_video_gated' => true ), $lesson );
		unset( CourseLesson::$rows[21] ); // the body and the gate from public_meta(): no lookup
		$this->assertTrue( $this->relock(), 'the lesson public_meta() saw' );
	}

	public function test_relock_after_the_video_was_replaced(): void {
		foreach ( array( 'playhead', 'seconds' ) as $mode ) {
			FluentCommunity::reset();
			$this->seconds_lesson( array( 'fc_completion' => $mode ) );
			$this->meta[5]['cueflag_fc_ended_21'] = 'mux:old';
			$this->assertTrue( $this->relock(), $mode );
		}
		// Seconds mode with enough of the new video watched: the server would complete it anyway.
		$this->row( 700, 1000 );
		FluentCommunity::reset();
		$this->assertFalse( $this->relock(), 'seconds, reached' );
	}

	// Resetting and deleting

	public function test_progress_reset_starts_the_watched_seconds_of_seconds_lessons_again(): void {
		[ $course ] = $this->course();
		CourseLesson::$rows[21]->message = $this->body( self::player( array( 'playbackId' => 'abc', 'completionMode' => 'seconds' ) ) );
		CourseLesson::$rows[22]          = new CourseLesson( 22, 7, $this->body( self::player( array( 'playbackId' => 'def' ) ) ) ); // playhead
		$this->row( 700, 1000, 'mux:abc' );
		$this->row( 700, 1000, 'mux:def' );
		$this->meta[5] = array( 'cueflag_fc_ended_21' => 'mux:abc', 'cueflag_fc_manual_21' => 1, 'cueflag_fc_ended_22' => 'mux:def' );
		FluentCommunity::progress_reset( $course, 5 );
		$this->assertSame( array(), $this->meta[5] );
		$this->assertSame( '0', $this->db->row( 5, 'mux:abc' )['watched_ds'] );
		$this->assertSame( '[]', $this->db->row( 5, 'mux:abc' )['ranges'] );
		$this->assertSame( '700', $this->db->row( 5, 'mux:def' )['watched_ds'], 'a playhead lesson keeps its resume data' );
		$this->assertFalse( FluentCommunity::allowed( true, CourseLesson::$rows[21], 'completed' ) );
	}

	public function test_progress_reset_survives_a_progress_failure_and_logs_once(): void {
		[ $course ] = $this->course();
		$this->settings( array( 'fc_completion' => 'seconds' ) );
		CourseLesson::$rows[22] = new CourseLesson( 22, 7, $this->body( self::player( array( 'playbackId' => 'def' ) ) ) );
		$this->row( 700, 1000, 'mux:abc' );
		$log = tempnam( sys_get_temp_dir(), 'cueflag-log' );
		ini_set( 'error_log', $log );
		try {
			$this->db->fail = array( '/^UPDATE/' => 'gone away' );
			FluentCommunity::progress_reset( $course, 5 );
			$this->assertCount( 4, $this->cleared, 'the records and flags are cleared anyway' );
			// A drop-in that throws instead: caught, logged once.
			$GLOBALS['wpdb'] = new class() {
				public string $prefix = 'wp_';
				public function suppress_errors( bool $s = true ): bool {
					return false;
				}
				public function prepare( string $q, ...$args ): string {
					return $q;
				}
				public function query( string $q ): never {
					throw new \RuntimeException( 'drop-in' );
				}
			};
			FluentCommunity::progress_reset( $course, 5 );
			$this->assertCount( 8, $this->cleared );
			$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );
			$this->assertCount( 2, $lines, 'the store\'s one line, and ours once' );
			$this->assertStringContainsString( 'video progress could not be reset (database error)', $lines[0] );
			$this->assertStringContainsString( 'could not be reset for a FluentCommunity lesson', $lines[1] );
		} finally {
			unlink( $log );
		}
	}

	public function test_progress_reset_without_the_table_touches_no_progress(): void {
		[ $course ] = $this->course();
		$this->settings( array( 'fc_completion' => 'seconds' ) );
		FluentCommunity::progress_reset( $course, 5 );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_lesson_deleted_keeps_every_progress_row_in_either_mode(): void {
		// Rows are per member and video, and the video may be used in other lessons and pages.
		foreach ( array( 'seconds', 'playhead' ) as $mode ) {
			$lesson = $this->seconds_lesson( array( 'fc_completion' => $mode ) );
			$this->row( 700, 1000, 'mux:abc', array(), 5 );
			$this->row( 500, 1000, 'mux:abc', array(), 6 );
			$this->db->log = array();
			$this->deleted = array();
			FluentCommunity::lesson_deleted( $lesson );
			$this->assertSame( array( '700', '500' ), array( $this->db->row( 5, 'mux:abc' )['watched_ds'], $this->db->row( 6, 'mux:abc' )['watched_ds'] ), $mode );
			$this->assertSame( array(), $this->db->log, $mode . ': no statement' );
			$this->assertSame( array( array( 'user', 0, 'cueflag_fc_ended_21', '', true ), array( 'user', 0, 'cueflag_fc_manual_21', '', true ) ), $this->deleted, $mode . ': the meta only' );
		}
	}

	// cueflag_progress_required

	public function test_progress_required_for_a_seconds_lesson_s_required_video_only(): void {
		$this->seconds_lesson();
		$this->assertTrue( FluentCommunity::progress_required( false, self::in_lesson( 21, 'mux:abc' ) ) );
		$this->assertFalse( FluentCommunity::progress_required( false, self::in_lesson( 21, 'mux:def' ) ), 'another video in the lesson' );
		$this->assertFalse( FluentCommunity::progress_required( false, self::in_lesson( 99, 'mux:abc' ) ), 'no such lesson' );
		$this->assertFalse( FluentCommunity::progress_required( false, new Resource( 0, 'mux:abc', '', '', false, false, '' ) ), 'not in a lesson' );
		$this->assertTrue( FluentCommunity::progress_required( true, new Resource( 0, 'mux:x', '', '', false, false, '' ) ), 'another integration\'s yes stays' );
		$this->assertSame( 'x', FluentCommunity::progress_required( 'x', null ) );
		$this->settings( array( 'fc_completion' => 'playhead' ) );
		FluentCommunity::reset();
		$this->assertFalse( FluentCommunity::progress_required( false, self::in_lesson( 21, 'mux:abc' ) ), 'playhead mode' );
	}

	public function test_progress_required_reuses_the_body_the_render_s_access_check_read(): void {
		$this->seconds_lesson();
		FluentCommunity::can_view( false, self::in_lesson( 21, 'mux:abc' ), 5, 'render' );
		unset( CourseLesson::$rows[21] ); // no second lookup
		$this->assertTrue( FluentCommunity::progress_required( false, self::in_lesson( 21, 'mux:abc' ) ) );
	}

	public function test_progress_required_fails_to_false(): void {
		$this->seconds_lesson();
		Functions\when( 'get_option' )->alias( static fn() => throw new \RuntimeException( 'db' ) );
		$this->assertFalse( FluentCommunity::progress_required( false, self::in_lesson( 21, 'mux:abc' ) ) );
	}

	public function test_a_seconds_lesson_s_player_records_progress_with_resume_off_but_never_resumes(): void {
		$course = $this->lessons();
		$body   = '<!-- wp:cueflag/player {"playbackId":"vid21","completionMode":"seconds"} /-->';
		$this->parsed[ $body ]           = array( self::player( array( 'playbackId' => 'vid21', 'completionMode' => 'seconds' ) ) );
		CourseLesson::$rows[21]->message = $body;
		$this->settings( array( 'resume' => false, 'search' => false ) );
		$this->options['cueflag_db_version'] = '2';
		$this->render_env();
		Filters\expectApplied( 'cueflag_progress_required' )->andReturnUsing( array( FluentCommunity::class, 'progress_required' ) );
		$content = $this->lesson_by_slug( $course, CourseLesson::$rows[21] )['lesson']['content'];
		$this->assertSame( 1, preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#', $content, $m ) );
		$progress = json_decode( $m[1], true )['progress'];
		$this->assertFalse( $progress['resume'] );
		$this->assertSame( 'fc_lesson:21', Ref::open( $progress['ref'] )['k'] );
		// The same lesson in playhead mode: resume off means no progress at all, as before.
		CourseLesson::$rows[21]->message = '<!-- wp:cueflag/player {"playbackId":"vid21"} /-->';
		$this->parsed[ CourseLesson::$rows[21]->message ] = array( self::player( array( 'playbackId' => 'vid21' ) ) );
		FluentCommunity::reset();
		$content = $this->lesson_by_slug( $course, CourseLesson::$rows[21] )['lesson']['content'];
		preg_match( '#<cueflag-controller><script type="application/json">(.*?)</script>#', $content, $m );
		$this->assertArrayNotHasKey( 'progress', json_decode( $m[1], true ) );
	}

	// Who may manage a lesson (upload plan Task 2: the owner's answer Q2, as FC's CourseAdminPolicy)

	/**
	 * Lesson 21 in course 7, created by user 9; the current user is 5, with FC permissions
	 * $permissions (FC's getRolePermissions() shape).
	 */
	private function manage( array $permissions ): User {
		$course                 = new Course( 7, created_by: 9 );
		Course::$rows[7]        = $course;
		CourseLesson::$rows[21] = new CourseLesson( 21, 7, '', course: $course );
		$this->user             = 5;
		$user                   = new User( 5, $permissions );
		Helper::$user           = $user;
		return $user;
	}

	private const CREATOR = array( 'read' => true, 'course_creator' => true );
	private const ADMIN   = array( 'read' => true, 'course_creator' => true, 'course_admin' => true );

	public function test_a_course_creator_may_manage_a_lesson_in_their_own_course_only(): void {
		$this->manage( self::CREATOR );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ), 'someone else\'s course' );
		Course::$rows[7]->created_by = 5;
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ), 'their own course' );
	}

	public function test_a_course_admin_may_manage_a_lesson_in_any_course(): void {
		$this->manage( self::ADMIN );
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_site_admin_may_manage_any_lesson_without_being_its_course_s_admin(): void {
		// FC makes a super admin a community admin, so course_creator; isCourseAdmin() isn't asked.
		$this->manage( self::CREATOR );
		Helper::$super = true;
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_site_admin_without_course_creator_access_is_refused(): void {
		// As FC's policy: hasCourseCreatorAccess() comes first (a permissions filter may drop it).
		$this->manage( array( 'read' => true ) );
		Helper::$super = true;
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_member_without_course_permissions_is_refused_even_as_a_listed_admin(): void {
		$this->manage( array( 'read' => true ) );
		Course::$admins = array( 5 ); // isCourseAdmin() would say yes; hasCourseCreatorAccess() doesn't
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_visitor_or_a_user_fc_can_t_find_is_refused(): void {
		$this->manage( self::ADMIN );
		Helper::$user = false;
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
		Helper::$user = null;
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
		Helper::$user = (object) array( 'ID' => 5 ); // no hasCourseCreatorAccess(): an Error, caught
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_an_inactive_profile_is_refused_and_an_active_or_missing_one_passes(): void {
		$this->manage( self::ADMIN );
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ), 'no profile: FC lets them through' );
		Helper::$profile = (object) array( 'user_id' => 5, 'status' => 'active' );
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
		foreach ( array( 'blocked', 'pending', '' ) as $status ) {
			Helper::$profile = (object) array( 'user_id' => 5, 'status' => $status );
			$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ), $status );
		}
	}

	public function test_a_cached_profile_of_another_user_is_read_again(): void {
		// FC's getCurrentProfile() cache isn't keyed by user: after a user switch it holds the old one.
		$this->manage( self::ADMIN );
		Helper::$profile       = (object) array( 'user_id' => 8, 'status' => 'active' );
		Helper::$fresh_profile = (object) array( 'user_id' => 5, 'status' => 'blocked' );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
		$this->assertSame( array( true, false ), Helper::$profile_calls );
		Helper::$fresh_profile = (object) array( 'user_id' => 5, 'status' => 'active' );
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_cached_profile_of_another_user_with_no_fresh_one_is_allowed(): void {
		// The fresh read finds no profile for this user: FC lets them through, as with no profile at all.
		$this->manage( self::ADMIN );
		Helper::$profile       = (object) array( 'user_id' => 8, 'status' => 'blocked' );
		Helper::$fresh_profile = null;
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
		$this->assertSame( array( true, false ), Helper::$profile_calls );
	}

	public function test_a_course_creator_flag_is_read_as_fc_reads_it(): void {
		// FC's Arr::isTrue(): "false", "0" and "no" are off, "yes" and "1" on.
		$this->manage( array( 'read' => true, 'course_creator' => 'false', 'course_admin' => true ) );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
		Helper::$user->permissions['course_creator'] = 'yes';
		$this->assertTrue( FluentCommunity::can_manage_lesson( 21 ) );
	}

	public function test_a_missing_lesson_course_or_id_is_refused(): void {
		$this->manage( self::ADMIN );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 22 ), 'no such lesson' );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 0 ) );
		$this->assertFalse( FluentCommunity::can_manage_lesson( -21 ) );
		CourseLesson::$rows[21]->course = null;
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ), 'a lesson with no course' );
		CourseLesson::$rows[21]->course = Course::$rows[7];
		CourseLesson::$rows[21]->type   = 'text';
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ), 'not a lesson' );
	}

	public function test_can_manage_lesson_fails_closed_when_fc_throws(): void {
		$user = $this->manage( self::ADMIN );
		CourseLesson::$throws = new \RuntimeException( 'database gone' );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
		CourseLesson::$throws = null;
		$user->throws         = new \Error( 'renamed in an FC update' );
		$this->assertFalse( FluentCommunity::can_manage_lesson( 21 ) );
	}

	// Which lesson FC's block editor is editing (a hint only)

	/** @var array<string, mixed>|null $_REQUEST before the test */
	private ?array $request = null;

	private function editor_request( array $params ): int {
		$this->request ??= $_REQUEST;
		$_REQUEST        = $params;
		Functions\when( 'wp_unslash' )->alias( static fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v );
		try {
			return FluentCommunity::editor_lesson();
		} finally {
			$_REQUEST = $this->request;
		}
	}

	public function test_editor_lesson_reads_fc_s_lesson_editor_request(): void {
		$this->assertSame( 21, $this->editor_request( array( 'fluent_community_block_editor' => '1', 'context' => 'course_lesson', 'lesson_id' => '21' ) ) );
		$this->assertSame( 21, $this->editor_request( array( 'fluent_community_block_editor' => '', 'context' => 'course_lesson', 'lesson_id' => '21' ) ), 'FC checks isset() only' );
	}

	public static function not_a_lesson_editor(): array {
		$ok = array( 'fluent_community_block_editor' => '1', 'context' => 'course_lesson', 'lesson_id' => '21' );
		return array(
			'no request'        => array( array() ),
			'not FC\'s editor'  => array( array_diff_key( $ok, array( 'fluent_community_block_editor' => 1 ) ) ),
			'no context'        => array( array_diff_key( $ok, array( 'context' => 1 ) ) ),
			'lock screen'       => array( array( 'context' => 'lockscreen' ) + $ok ),
			'context as array'  => array( array( 'context' => array( 'course_lesson' ) ) + $ok ),
			'no lesson'         => array( array_diff_key( $ok, array( 'lesson_id' => 1 ) ) ),
			'lesson 0'          => array( array( 'lesson_id' => '0' ) + $ok ),
			'negative'          => array( array( 'lesson_id' => '-21' ) + $ok ),
			'leading zero'      => array( array( 'lesson_id' => '021' ) + $ok ),
			'trailing text'     => array( array( 'lesson_id' => '21abc' ) + $ok ),
			'decimal'           => array( array( 'lesson_id' => '21.5' ) + $ok ),
			'blank'             => array( array( 'lesson_id' => '' ) + $ok ),
			'array'             => array( array( 'lesson_id' => array( '21' ) ) + $ok ),
			'past PHP_INT_MAX'  => array( array( 'lesson_id' => '99999999999999999999' ) + $ok ),
		);
	}

	#[DataProvider( 'not_a_lesson_editor' )]
	public function test_editor_lesson_is_0_for_any_other_request( array $params ): void {
		$this->assertSame( 0, $this->editor_request( $params ) );
	}

	// The lesson editor's upload data (upload plan Task 5)

	/** Runs editor_assets() as FC's lesson editor for $lesson ('' for a request that names none); the decoded window.cueflagEditor. */
	private function lesson_editor( string $lesson, array $caps = array( 'upload_files', 'edit_others_posts' ) ): array {
		\Cueflag\Mux\Credentials::reset();
		\Cueflag\Mux\Signer::reset();
		\Brain\Monkey\Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) );
		$env = ( new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) )->environment();
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_mux_' . $env . '__write' === $k ? 'yes' : false );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'cueflag-player-editor-script-2' );
		Functions\when( 'get_block_editor_server_block_settings' )->justReturn( array() );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'wp_unslash' )->alias( static fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v );
		$js = '';
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code ) use ( &$js ) {
				if ( str_starts_with( $code, 'window.cueflagEditor' ) ) {
					$js = $code;
				}
				return true;
			}
		);
		$this->request ??= $_REQUEST;
		$_REQUEST        = '' === $lesson ? array() : array( 'fluent_community_block_editor' => '1', 'context' => 'course_lesson', 'lesson_id' => $lesson );
		try {
			FluentCommunity::editor_assets();
		} finally {
			$_REQUEST = $this->request;
		}
		$this->assertSame( 1, preg_match( '/, (.*) \);$/', $js, $m ) );
		return json_decode( $m[1], true );
	}

	public function test_a_lesson_s_manager_gets_the_upload_button_and_the_lesson_id(): void {
		$this->manage( self::ADMIN );
		$data = $this->lesson_editor( '21' );
		$this->assertSame( 21, $data['fcLesson'] );
		$this->assertTrue( $data['mux']['upload'] );
		$this->assertSame( 'nonce123', $data['mux']['restNonce'] );
		$this->assertSame( 'https://site.test/wp-json/', $data['mux']['restRoot'] );
		$this->assertStringContainsString( 'cueflag-upload.js', $data['mux']['uploadModule'] );
	}

	public function test_someone_who_may_not_manage_the_lesson_gets_no_upload(): void {
		$this->manage( self::CREATOR ); // someone else's course
		$data = $this->lesson_editor( '21' );
		$this->assertSame( 21, $data['fcLesson'] );
		$this->assertFalse( $data['mux']['upload'] );
		$this->assertArrayNotHasKey( 'restNonce', $data['mux'] );
		// A manager without upload_files, or the filter's default (edit_others_posts), is refused too.
		$this->manage( self::ADMIN );
		$this->assertFalse( $this->lesson_editor( '21', array( 'edit_others_posts' ) )['mux']['upload'] );
		$this->assertFalse( $this->lesson_editor( '21', array( 'upload_files' ) )['mux']['upload'] );
	}

	public function test_a_request_naming_no_lesson_has_no_upload(): void {
		$this->manage( self::ADMIN );
		$data = $this->lesson_editor( '' );
		$this->assertSame( 0, $data['fcLesson'] );
		$this->assertFalse( $data['mux']['upload'] );
	}
}
