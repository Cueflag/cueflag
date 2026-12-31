<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Plugin;
use Cueflag\Privacy;
use Cueflag\Progress\History;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** WordPress's privacy tools (Privacy) and each person's watch history choice (Progress\History). */
final class PrivacyTest extends TestCase {
	/** @var array<int, array<string, mixed>> */
	private array $meta = array();
	/** @var array<string, mixed> */
	private array $settings = array();
	private bool $may = true;
	private int $me = 1;

	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => 'cueflag_settings' === $name ? $this->settings : $default );
		Functions\when( 'get_user_meta' )->alias( fn( $u, $k = '', $single = false ) => '' === $k ? array_map( static fn( $v ) => array( $v ), $this->meta[ $u ] ?? array() ) : $this->meta[ $u ][ $k ] ?? '' );
		Functions\when( 'update_user_meta' )->alias( function ( $u, $k, $v ) {
			$this->meta[ $u ][ $k ] = $v;
			return true;
		} );
		Functions\when( 'delete_user_meta' )->alias( function ( $u, $k ) {
			$had = isset( $this->meta[ $u ][ $k ] );
			unset( $this->meta[ $u ][ $k ] );
			return $had;
		} );
		Functions\when( 'current_user_can' )->alias( fn( $cap, $id = 0 ) => 'edit_user' === $cap && $id > 0 && $this->may );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->me );
		Functions\when( 'get_user_by' )->alias( static fn( $f, $v ) => 'email' === $f && 'a@example.test' === $v ? (object) array( 'ID' => 7 ) : false );
		Functions\when( 'selected' )->alias( static fn( $a, $b, $echo = true ) => (string) $a === (string) $b ? ' selected' : '' );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'wp_kses_post' )->returnArg();
	}

	protected function tearDown(): void {
		unset( $_POST['cueflag_history'] );
		parent::tearDown();
	}

	public function test_a_person_s_choice_comes_before_the_site_s(): void {
		$this->assertTrue( History::on( 7 ) ); // on, as it has always been
		$this->assertFalse( History::on( 0 ) ); // a visitor has none on the server
		$this->meta[7]['cueflag_history'] = 'off';
		$this->assertFalse( History::on( 7 ) );
		$this->assertTrue( History::on( 8 ) );
		$this->settings = array( 'history' => false );
		$this->assertFalse( History::on( 8 ) );
		$this->meta[8]['cueflag_history'] = 'on';
		$this->assertTrue( History::on( 8 ) );
		foreach ( array( 'yes', '1', true, array( 'on' ), null ) as $garbage ) {
			$this->meta[8]['cueflag_history'] = $garbage;
			$this->assertFalse( History::on( 8 ) ); // not a choice: the site's setting
		}
	}

	private function field( int $id = 7 ): string {
		ob_start();
		History::field( (object) array( 'ID' => $id ) );
		return (string) ob_get_clean();
	}

	public function test_the_profile_shows_the_choice_to_those_who_may_edit_the_person(): void {
		$html = $this->field();
		$this->assertMatchesRegularExpression( '#<option value="" selected>Site default \(on\)</option>#', $html );
		$this->assertStringContainsString( 'this person watches', $html );
		$this->me                         = 7;
		$this->meta[7]['cueflag_history'] = 'off';
		$this->settings                   = array( 'history' => false );
		$html                             = $this->field();
		$this->assertStringContainsString( 'Site default (off)', $html );
		$this->assertStringContainsString( '<option value="off" selected>', $html );
		$this->assertStringContainsString( 'you watch', $html );
		$this->may = false;
		$this->assertSame( '', $this->field() );
	}

	public function test_saving_the_profile_stores_only_the_two_words_and_only_when_allowed(): void {
		History::save( 7 ); // not on the form
		$this->assertSame( array(), $this->meta );
		$_POST['cueflag_history'] = 'off';
		$this->may                = false;
		History::save( 7 );
		$this->assertSame( array(), $this->meta );
		$this->may = true;
		History::save( 7 );
		$this->assertSame( 'off', $this->meta[7]['cueflag_history'] );
		foreach ( array( 'maybe', array( 'on' ) ) as $garbage ) {
			$_POST['cueflag_history'] = $garbage;
			History::save( 7 );
			$this->assertSame( 'off', $this->meta[7]['cueflag_history'] );
		}
		$_POST['cueflag_history'] = '';
		History::save( 7 );
		$this->assertSame( array(), $this->meta[7] );
	}

	public function test_the_export_holds_the_choice_and_the_lesson_records(): void {
		$this->assertSame( array( 'data' => array(), 'done' => true ), Privacy::export( 'nobody@example.test' ) );
		$this->assertSame( array( 'data' => array(), 'done' => true ), Privacy::export( 'a@example.test' ) );
		$this->meta[7] = array( 'nickname' => 'Al', 'cueflag_history' => 'off', 'cueflag_fc_ended_21' => 'mux:abc', 'cueflag_fc_manual_21' => '1' );
		$data          = Privacy::export( 'a@example.test' )['data'];
		$this->assertSame( array( 'cueflag-history', 'cueflag_fc_ended_21', 'cueflag_fc_manual_21' ), array_column( $data, 'item_id' ) );
		$this->assertSame( array( array( 'name' => 'Watch history', 'value' => 'Off' ) ), $data[0]['data'] );
		$this->assertSame( array( array( 'name' => 'Lesson', 'value' => '21' ), array( 'name' => 'Video finished', 'value' => 'mux:abc' ) ), $data[1]['data'] ); // no FluentCommunity here: its number
		$this->assertSame( array( 'name' => 'Marked incomplete by the student', 'value' => 'Yes' ), $data[2]['data'][1] );
	}

	public function test_erasing_takes_the_lesson_records_and_keeps_an_off(): void {
		$this->meta[7] = array( 'nickname' => 'Al', 'cueflag_history' => 'off', 'cueflag_fc_ended_21' => 'mux:abc', 'cueflag_fc_manual_21' => '1' );
		$this->meta[8] = array( 'cueflag_fc_ended_21' => 'mux:abc' );
		$result        = Privacy::erase( 'a@example.test' );
		$this->assertSame( array( true, false, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ) );
		$this->assertStringContainsString( 'was kept', $result['messages'][0] );
		$this->assertSame( array( 'nickname' => 'Al', 'cueflag_history' => 'off' ), $this->meta[7] );
		$this->assertCount( 1, $this->meta[8] );
		$this->assertSame( array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ), Privacy::erase( 'nobody@example.test' ) );
	}

	public function test_a_record_that_can_t_be_erased_is_said_to_be_kept(): void {
		$this->meta[7] = array( 'cueflag_fc_ended_21' => 'mux:abc' );
		Functions\when( 'delete_user_meta' )->justReturn( false );
		$result = Privacy::erase( 'a@example.test' );
		$this->assertSame( array( false, true ), array( $result['items_removed'], $result['items_retained'] ) );
		$this->assertCount( 1, $result['messages'] );
	}

	public function test_the_policy_text_follows_the_settings(): void {
		$text = Privacy::text();
		foreach ( array( 'You can turn this off under', 'a code that stands for your account', 'until your account is deleted', 'Mux Data', 'may be loaded from that service before you play it' ) as $said ) {
			$this->assertStringContainsString( $said, $text );
		}
		$this->assertStringNotContainsString( 'sets a cookie', $text );
		$this->assertStringNotContainsString( 'course lesson', $text ); // no FluentCommunity
		$this->settings = array( 'history' => false, 'progress_keep' => 12, 'mux_data' => false, 'embed_thumbnails' => false );
		$text           = Privacy::text();
		$this->assertStringContainsString( 'only if “Watch history” is turned on', $text );
		$this->assertStringContainsString( 'for 12 months', $text );
		$this->assertStringNotContainsString( 'Mux Data', $text );
		$this->assertStringNotContainsString( 'before you play it', $text );
		$this->settings = array( 'mux_data_cookies' => true, 'mux_data_consent' => true );
		$text           = Privacy::text();
		$this->assertStringContainsString( 'sets a cookie', $text );
		$this->assertStringContainsString( 'only after you agree', $text );
	}

	#[RunInSeparateProcess]
	public function test_the_policy_text_is_suggested_where_wordpress_has_the_guide(): void {
		Privacy::policy(); // no such function: nothing happens
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->with( 'Cueflag', Privacy::text() );
		Privacy::policy();
		$this->addToAssertionCount( 1 );
	}

	public function test_everything_is_hooked(): void {
		Functions\when( 'plugin_basename' )->justReturn( 'cueflag/cueflag.php' );
		Plugin::boot();
		foreach ( array( 'show_user_profile' => 'field', 'edit_user_profile' => 'field', 'personal_options_update' => 'save', 'edit_user_profile_update' => 'save' ) as $hook => $method ) {
			$this->assertNotFalse( has_action( $hook, array( History::class, $method ) ), $hook );
		}
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ) ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'policy' ) ) );
		$this->assertSame( array( 'cueflag-lessons' ), array_keys( Privacy::exporters( array() ) ) );
		$this->assertSame( array( 'cueflag-lessons' ), array_keys( Privacy::erasers( array() ) ) );
		$this->assertNull( Privacy::exporters( null ) ); // another plugin's mistake is left as it is
	}
}
