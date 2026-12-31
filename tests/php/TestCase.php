<?php
namespace Cueflag\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;

abstract class TestCase extends \PHPUnit\Framework\TestCase {
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();   // esc_html, esc_attr, esc_url …
		Functions\stubTranslationFunctions();
		// WordPress's own small helpers, as it does them.
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_unslash' )->alias( static fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ) );
		Functions\when( 'wp_print_script_tag' )->alias( static function ( array $attributes ): void {
			$html = '';
			foreach ( $attributes as $name => $value ) {
				$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
			echo '<script' . $html . "></script>\n";
		} );
		// VideoDetails: a post with no title is described to no search engine.
		Functions\when( 'get_the_title' )->justReturn( '' );
		Functions\when( 'get_post_time' )->justReturn( '' );
		Functions\when( 'get_the_post_thumbnail_url' )->justReturn( false );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'esc_url_raw' )->returnArg();
		// Settings::get() sanitizes on read, and Render reaches it.
		// WordPress's own test: #rgb or #rrggbb.
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $c ) => preg_match( '|^#([A-Fa-f0-9]{3}){1,2}$|', $c ) ? $c : null );
		// Render's per-request salt, and the request type it checks.
		Functions\when( 'wp_rand' )->alias( static fn( $min = 0, $max = 0 ) => random_int( $min, $max ) );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $default ); // nothing saved: a key may be in an option (Keys)
		Functions\when( 'wp_create_nonce' )->alias( static fn( $action = -1 ) => 'nonce-' . $action );
		Functions\when( 'is_ssl' )->justReturn( true );
		// Settings::defaults() reads the site's language (the captions language default).
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_user_locale' )->justReturn( 'en_US' );
		// Signed renders send no-store headers (when none are sent yet): never really, in a test.
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'is_wp_error' )->alias( static fn( $x ) => $x instanceof \WP_Error );
		// Nobody has chosen anything about their watch history (Progress\History).
		Functions\when( 'get_user_meta' )->justReturn( '' );
		// Ref scopes its key to the site (multisite shares salts).
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		// The site a player's progress config is keyed by (Render::progress_local()). Tests that
		// care stub it again.
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://site.test' . $path );
		// A stand-in build, so tests don't depend on `npm run build` (Render refuses without one).
		\Cueflag\Assets::reset( __DIR__ . '/fixtures/build/' );
	}

	/**
	 * What Render::player() reaches since Task 11 (its resource, reference, search and transcript),
	 * for a visitor outside any post: Context::post_id() is 0, so no post checks run. RenderTest
	 * sets up post 10 instead.
	 *
	 * It pins get_option() (no saved settings, so the defaults) and get_transient() (an empty
	 * cache). A class that needs saved options or a working transient store must stub them again
	 * after calling this.
	 */
	protected function stub_player_context(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'in_the_loop' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'rest_url' )->alias( static fn( $p = '' ) => 'https://site.test/wp-json/' . $p );
		Functions\when( 'wp_make_link_relative' )->alias( static fn( $u ) => preg_replace( '#^https?://[^/]+#', '', $u ) );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'local' );
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_user_locale' )->justReturn( 'en_US' );
	}

	/** Whether WordPress's own role of that name has $cap, of the ones Settings::SIGNED_ROLES asks about. */
	protected static function role_has( string $role, string $cap ): bool {
		return in_array( $cap, array(
			'administrator' => array( 'manage_options', 'edit_others_posts', 'publish_posts', 'edit_posts' ),
			'editor'        => array( 'edit_others_posts', 'publish_posts', 'edit_posts' ),
			'author'        => array( 'publish_posts', 'edit_posts' ),
			'contributor'   => array( 'edit_posts' ),
		)[ $role ] ?? array(), true );
	}

	protected function tearDown(): void {
		\Cueflag\Fetch::reset();
		\Cueflag\Integrations\Acf::$active = false; // whatever ACF functions an earlier test stubbed
		\Cueflag\Playlist::reset();
		\Cueflag\VideoDetails::reset();
		\Cueflag\Block::reset(); // its test hook and request-local slots
		\Cueflag\Rest::reset(); // the REST routes being served (Rest::serving())
		\Cueflag\Context::reset();
		\Cueflag\Origin::reset();
		\Cueflag\Stamp::reset();
		unset( $GLOBALS['wp_current_filter'], $GLOBALS['_wp_current_template_content'] );
		\Cueflag\Access::reset();
		\Cueflag\Mux\Signer::reset(); // this request's signer
		\Cueflag\Bunny\Signer::reset();
		\Cueflag\Bunny\Credentials::reset();
		\Cueflag\Bunny\Client::reset();
		\Cueflag\Mux\Credentials::reset(); // this request's Mux API token
		\Cueflag\Mux\Client::reset(); // its last error and what it has logged
		\Cueflag\Mux\Tracks::reset(); // its clock
		\Cueflag\Tokens::reset();
		Monkey\tearDown();
		parent::tearDown();
	}
}
