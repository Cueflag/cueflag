<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Progress\Choice;
use Cueflag\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** A member's own watch history choice on a page of the site (Progress\Choice). */
final class ChoiceTest extends TestCase {
	/** @var array<int, array<string, mixed>> */
	private array $meta = array();
	/** @var array<string, mixed> */
	private array $settings = array();
	private int $me = 7;
	/** @var list<array{string, int}> */
	private array $went = array();

	protected function setUp(): void {
		parent::setUp();
		Choice::reset();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => 'cueflag_settings' === $name ? $this->settings : $default );
		Functions\when( 'get_user_meta' )->alias( fn( $u, $k = '', $single = false ) => $this->meta[ $u ][ $k ] ?? '' );
		Functions\when( 'update_user_meta' )->alias( function ( $u, $k, $v ) {
			$this->meta[ $u ][ $k ] = $v;
			return true;
		} );
		Functions\when( 'delete_user_meta' )->alias( function ( $u, $k ) {
			unset( $this->meta[ $u ][ $k ] );
			return true;
		} );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->me );
		Functions\when( 'wp_create_nonce' )->alias( fn( $action ) => "nonce-$action-{$this->me}" );
		Functions\when( 'wp_verify_nonce' )->alias( fn( $nonce, $action ) => "nonce-$action-{$this->me}" === $nonce ? 1 : false );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'sanitize_url' )->returnArg();
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_safe_redirect' )->alias( function ( $to, $status ) {
			$this->went[] = array( $to, $status );
			return false; // as when another plugin stops it: handle() returns instead of exiting
		} );
		$_SERVER['REQUEST_URI'] = '/account/?tab=videos';
	}

	protected function tearDown(): void {
		unset( $_POST[ Choice::FIELD ], $_POST[ Choice::NONCE ], $_SERVER['REQUEST_URI'] );
		parent::tearDown();
	}

	private function send( mixed $value, mixed $nonce = 'nonce-cueflag_history_choice-7' ): void {
		$_POST[ Choice::FIELD ] = $value;
		$_POST[ Choice::NONCE ] = $nonce;
		Choice::handle();
	}

	public function test_the_button_offers_the_other_choice(): void {
		$on = Choice::shortcode();
		$this->assertStringContainsString( 'Your watch history is on.', $on );
		$this->assertStringContainsString( 'name="cueflag_history_choice" value="off">Turn watch history off</button>', $on );
		$this->assertStringContainsString( 'value="nonce-cueflag_history_choice-7"', $on );
		$this->assertStringContainsString( '<div class="cueflag-history"><form method="post" action="#cueflag-history" id="cueflag-history">', $on );
		$this->assertStringNotContainsString( 'role="alert"', $on );
		$this->meta[7]['cueflag_history'] = 'off';
		$off = Choice::html( 'class="wp-block-cueflag-history"' );
		$this->assertStringContainsString( '<div class="wp-block-cueflag-history"><form method="post" action="#cueflag-history">', $off ); // one id a page
		$this->assertStringContainsString( 'Your watch history is off.', $off );
		$this->assertStringContainsString( 'value="on">Turn watch history on</button>', $off );
	}

	public function test_a_visitor_and_a_feed_get_nothing(): void {
		$this->me = 0;
		$this->assertSame( '', Choice::shortcode() );
		$this->me = 7;
		Functions\when( 'is_feed' )->justReturn( true );
		$this->assertSame( '', Choice::shortcode() );
	}

	public function test_over_rest_the_form_posts_to_the_page_as_it_is(): void {
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( true );
		$this->assertStringContainsString( '<form method="post" action=""', Choice::shortcode() );
	}

	public function test_someone_signed_out_meanwhile_is_told_nothing_was_saved(): void {
		$this->me = 0;
		$this->send( 'off' );
		$this->assertSame( array(), $this->meta );
		$html = Choice::shortcode();
		$this->assertStringContainsString( 'you are no longer signed in', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	#[RunInSeparateProcess]
	public function test_with_fluentcommunity_it_says_lessons_are_saved_either_way_and_no_cache_keeps_the_page(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.19.0' );
		$this->assertStringContainsString( 'The lessons you finish are saved either way.', Choice::shortcode() );
		$this->meta[7]['cueflag_history'] = 'off';
		$this->assertStringContainsString( 'The lessons you finish are saved either way.', Choice::shortcode() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
	}

	public function test_it_is_hooked(): void {
		Functions\when( 'plugin_basename' )->returnArg();
		Plugin::boot();
		$this->assertNotFalse( has_action( 'wp_loaded', array( Choice::class, 'handle' ) ) );
		$added = array();
		Functions\when( 'add_shortcode' )->alias( static function ( $tag, $call ) use ( &$added ) {
			$added[ $tag ] = $call;
		} );
		\Cueflag\Shortcodes::register();
		$this->assertSame( array( Choice::class, 'shortcode' ), $added['cueflag_history'] );
	}

	public function test_off_is_kept_and_the_browser_goes_back_to_the_page(): void {
		$this->send( 'off' );
		$this->assertSame( array( 7 => array( 'cueflag_history' => 'off' ) ), $this->meta ); // theirs, and nobody else's
		$this->assertSame( array( array( '/account/?tab=videos', 303 ) ), $this->went );
	}

	public function test_on_follows_the_site_again_or_is_kept_where_the_site_has_it_off(): void {
		$this->meta[7]['cueflag_history'] = 'off';
		$this->send( 'on' );
		$this->assertSame( array( 7 => array() ), $this->meta );
		$this->settings = array( 'history' => false );
		$this->send( 'on' );
		$this->assertSame( 'on', $this->meta[7]['cueflag_history'] );
		$this->send( 'off' ); // kept as "off", so turning the site's on later leaves them out
		$this->assertSame( 'off', $this->meta[7]['cueflag_history'] );
	}

	/** @return array<string, array{mixed, mixed}> */
	public static function refused(): array {
		return array(
			'an old nonce'            => array( 'off', 'old' ),
			'another person’s nonce'  => array( 'off', 'nonce-cueflag_history_choice-8' ),
			'no nonce'                => array( 'off', null ),
			'a nonce that is a list'  => array( 'off', array( 'x' ) ),
		);
	}

	#[DataProvider( 'refused' )]
	public function test_a_refused_choice_changes_nothing_and_the_page_says_so( mixed $value, mixed $nonce ): void {
		$this->send( $value, $nonce );
		$this->assertSame( array(), $this->meta );
		$this->assertSame( array(), $this->went );
		$this->assertStringContainsString( '<p role="alert">That wasn’t saved', Choice::shortcode() );
	}

	public function test_other_words_and_visitors_change_nothing(): void {
		foreach ( array( 'maybe', '', array( 'off' ), '1' ) as $value ) {
			$this->send( $value );
		}
		$this->me = 0;
		$this->send( 'off', 'nonce-cueflag_history_choice-0' );
		$this->assertSame( array(), $this->meta );
		$this->assertSame( array(), $this->went );
	}

	public function test_the_way_back_stays_on_this_site(): void {
		$_SERVER['REQUEST_URI'] = '//elsewhere.test/x';
		$this->send( 'off' );
		$this->assertSame( '/elsewhere.test/x', $this->went[0][0] );
	}
}
