<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Admin;
use Cueflag\Assets;
use Cueflag\Block;
use Cueflag\Context;
use Cueflag\Plugin;
use Cueflag\Render;
use Cueflag\Rest;
use Cueflag\Shortcodes;

final class PluginTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
		Functions\when( 'plugin_basename' )->justReturn( 'cueflag/cueflag.php' );
	}

	public function test_boot_hooks_assets_and_shortcodes(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'init', array( Assets::class, 'register' ) ) );
		$this->assertNotFalse( has_action( 'init', array( Shortcodes::class, 'register' ) ) );
		$this->assertNotFalse( has_action( 'wp_enqueue_scripts', array( Assets::class, 'maybe_enqueue_early' ) ) );
	}

	public function test_boot_hooks_the_shortcode_context(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'init', array( Context::class, 'register' ) ) );
	}

	public function test_boot_hooks_the_block(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'init', array( Block::class, 'register' ) ) );
		$this->assertNotFalse( has_action( 'init', array( Block::class, 'register_slots' ) ) );
		// The Mux picker's per-user data, only where the block editor loads.
		$this->assertNotFalse( has_action( 'enqueue_block_editor_assets', array( Block::class, 'editor_data' ) ) );
	}

	public function test_boot_hooks_acf(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'acf/include_field_types', array( \Cueflag\Integrations\Acf::class, 'field_type' ) ) );
		$this->assertNotFalse( has_action( 'acf/include_fields', array( \Cueflag\Integrations\Acf::class, 'field_group' ) ) );
	}

	public function test_boot_hooks_the_settings_page(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'admin_menu', array( Admin::class, 'register' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( Admin::class, 'register_setting' ) ) );
		$this->assertNotFalse( has_filter( 'plugin_action_links_cueflag/cueflag.php', array( Admin::class, 'action_links' ) ) );
		$this->assertNotFalse( has_action( 'admin_notices', array( Admin::class, 'missing_build_notice' ) ) );
	}

	public function test_boot_hooks_mux_s_duration_into_progress(): void {
		Plugin::boot();
		$this->assertNotFalse( has_filter( 'cueflag_progress_mux_duration', array( \Cueflag\Mux\Client::class, 'progress_duration' ) ) );
		$this->assertNotFalse( has_filter( 'cueflag_progress_mux_duration', array( \Cueflag\Bunny\Client::class, 'progress_duration' ) ) );
		$this->assertNotFalse( has_action( 'cueflag_bunny_lookup', array( \Cueflag\Bunny\Client::class, 'scheduled' ) ) );
		$this->assertNotFalse( has_action( 'cueflag_bunny_captions', array( \Cueflag\Bunny\Uploads::class, 'scheduled' ) ) );
		$this->assertNotFalse( has_action( 'cueflag_bunny_tidy', array( \Cueflag\Bunny\Uploads::class, 'tidy' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_cueflag_check_bunny', array( Admin::class, 'check_bunny' ) ) );
	}

	public function test_boot_hooks_the_progress_clean_up(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'cueflag_progress_cleanup', array( \Cueflag\Progress\Cleanup::class, 'run' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( \Cueflag\Progress\Cleanup::class, 'sync' ) ) );
	}

	public function test_boot_hooks_the_rest_routes(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'rest_api_init', array( Rest::class, 'register' ) ) );
	}

	public function test_boot_hooks_fluentcommunity_late(): void {
		Plugin::boot();
		$this->assertSame( 20, has_action( 'plugins_loaded', array( \Cueflag\Integrations\FluentCommunity::class, 'boot' ) ) );
	}

	public function test_boot_hooks_progress_privacy_and_user_deletion(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'deleted_user', array( \Cueflag\Progress\Store::class, 'deleted_user' ) ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', array( \Cueflag\Progress\Store::class, 'exporters' ) ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', array( \Cueflag\Progress\Store::class, 'erasers' ) ) );
	}

	public function test_boot_hooks_the_background_mux_lookup(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'cueflag_mux_lookup', array( \Cueflag\Mux\Client::class, 'scheduled' ) ) );
	}

	public function test_boot_hooks_the_captions_track_checks_with_both_arguments(): void {
		Plugin::boot();
		$this->assertNotFalse( has_action( 'cueflag_mux_track_check', array( \Cueflag\Mux\Tracks::class, 'scheduled' ) ) );
		// The event's two arguments (asset, try) reach the callback only when the hook asks for both.
		$this->assertMatchesRegularExpression( "/add_action\(\s*Mux\\\\Tracks::HOOK,\s*array\(\s*Mux\\\\Tracks::class,\s*'scheduled'\s*\),\s*10,\s*2\s*\)/", (string) file_get_contents( CUEFLAG_DIR . 'includes/Plugin.php' ) );
	}

	public function test_boot_installs_the_progress_table_early(): void {
		Plugin::boot();
		$this->assertSame( 5, has_action( 'plugins_loaded', array( \Cueflag\Progress\Schema::class, 'maybe_install' ) ) );
	}

	public function test_the_plugin_boots_before_priority_5(): void {
		// boot() adds the table install at 5: WordPress won't run a lower priority added from a higher one.
		$this->assertMatchesRegularExpression( "/add_action\(\s*'plugins_loaded',\s*array\(\s*\\\\Cueflag\\\\Plugin::class,\s*'boot'\s*\),\s*([0-9]+)\s*\)/", (string) file_get_contents( CUEFLAG_DIR . 'cueflag.php' ) );
		preg_match( "/'boot'\s*\),\s*([0-9]+)/", (string) file_get_contents( CUEFLAG_DIR . 'cueflag.php' ), $m );
		$this->assertLessThan( 5, (int) $m[1] );
	}

	public function test_cueflag_player_helper(): void {
		require_once CUEFLAG_DIR . 'includes/functions.php';
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$this->assertStringContainsString( '<video-player', \cueflag_player( array( 'playback_id' => 'abc123' ) ) );
	}
}
