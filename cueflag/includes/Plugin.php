<?php
namespace Cueflag;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function boot(): void {
		add_action( 'init', array( Assets::class, 'register' ) );
		add_action( 'init', array( Shortcodes::class, 'register' ) );
		add_action( 'init', array( Context::class, 'register' ) ); // which shortcodes a render runs inside
		add_action( 'init', array( Block::class, 'register' ) );
		add_action( 'init', array( Block::class, 'register_slots' ) ); // block players render in the shortcode pass
		add_action( 'enqueue_block_editor_assets', array( Block::class, 'editor_data' ) ); // the Mux picker's per-user data
		add_action( 'rest_api_init', array( Rest::class, 'register' ) ); // the transcript, cue, token and progress routes
		add_action( 'wp_enqueue_scripts', array( Assets::class, 'maybe_enqueue_early' ) );
		add_action( 'admin_menu', array( Admin::class, 'register' ) );
		add_action( 'admin_init', array( Admin::class, 'register_setting' ) ); // options.php saves only registered settings
		add_action( 'admin_post_cueflag_check_write_access', array( Admin::class, 'check_write_access' ) ); // the Mux API row's "Check again": logged-in users only (no _nopriv_)
		add_action( 'admin_post_cueflag_check_bunny', array( Admin::class, 'check_bunny' ) ); // Bunny Stream's "Check": likewise
		add_action( 'admin_post_' . KeyForms::SAVE, array( KeyForms::class, 'save' ) ); // a key saved from the settings page (Keys): likewise
		add_action( 'admin_post_' . KeyForms::REMOVE, array( KeyForms::class, 'remove' ) );
		add_action( 'admin_post_' . KeyForms::TEST, array( KeyForms::class, 'test' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CUEFLAG_FILE ), array( Admin::class, 'action_links' ) );
		add_action( 'admin_notices', array( Admin::class, 'missing_build_notice' ) );
		add_action( 'plugins_loaded', array( Progress\Schema::class, 'maybe_install' ), 5 ); // the progress table: installs, and upgrades, when the stored version is older
		add_action( Progress\Cleanup::HOOK, array( Progress\Cleanup::class, 'run' ) ); // old progress, when the site has it deleted
		add_action( 'admin_init', array( Progress\Cleanup::class, 'sync' ), 20 );
		add_action( 'deleted_user', array( Progress\Store::class, 'deleted_user' ) ); // a user's progress goes with them
		add_filter( 'wp_privacy_personal_data_exporters', array( Progress\Store::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( Progress\Store::class, 'erasers' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ) ); // the lesson records and the person's own choice
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ) );
		add_action( 'admin_init', array( Privacy::class, 'policy' ) );
		add_action( 'show_user_profile', array( Progress\History::class, 'field' ) ); // one's own profile, and someone else's
		add_action( 'edit_user_profile', array( Progress\History::class, 'field' ) );
		add_action( 'personal_options_update', array( Progress\History::class, 'save' ) );
		add_action( 'edit_user_profile_update', array( Progress\History::class, 'save' ) );
		add_action( 'wp_loaded', array( Progress\Choice::class, 'handle' ) ); // the same choice, from a page of the site
		add_action( Mux\Client::HOOK, array( Mux\Client::class, 'scheduled' ) ); // a cache miss's background lookup (Client::cached())
		add_action( Bunny\Client::HOOK, array( Bunny\Client::class, 'scheduled' ) ); // likewise for the Bunny library
		add_action( Embed::HOOK, array( Embed::class, 'scheduled' ) ); // and for a YouTube or Vimeo video
		add_action( Bunny\Uploads::HOOK, array( Bunny\Uploads::class, 'scheduled' ), 10, 2 ); // an uploaded Bunny video's captions, once it's encoded (video, try)
		add_action( Bunny\Uploads::TIDY_HOOK, array( Bunny\Uploads::class, 'tidy' ) ); // the empty video of an abandoned upload
		add_action( Mux\Tracks::HOOK, array( Mux\Tracks::class, 'scheduled' ), 10, 2 ); // a new captions track's checks at 1, 5 and 15 minutes (asset, try)
		add_filter( 'wp_check_filetype_and_ext', array( SrtUploads::class, 'check' ), 10, 5 ); // an .srt that PHP reads as application/x-subrip may be uploaded by those who can upload files
		add_filter( 'cueflag_progress_mux_duration', array( Mux\Client::class, 'progress_duration' ), 10, 2 ); // Mux's duration, from the cache, beats the player's
		add_filter( 'cueflag_progress_mux_duration', array( Bunny\Client::class, 'progress_duration' ), 10, 2 );
		add_filter( 'cueflag_progress_mux_duration', array( Embed::class, 'progress_duration' ), 10, 2 );
		add_action( 'plugins_loaded', array( Integrations\FluentCommunity::class, 'boot' ), 20 ); // FC's constant, whatever the load order
		add_action( 'acf/include_field_types', array( Integrations\Acf::class, 'field_type' ) ); // the "Cueflag video" field; ACF's hooks, so only with ACF
		add_action( 'acf/include_fields', array( Integrations\Acf::class, 'field_group' ) ); // Cueflag's fields on the post types chosen in the settings
		add_action( 'init', array( Integrations\FluentCrm::class, 'boot' ) ); // the Videos tab on a contact's profile, with FluentCRM
		add_action( 'init', array( Integrations\Kadence::class, 'boot' ), 20 ); // after Kadence adds its element filters (init 9)
	}
}
