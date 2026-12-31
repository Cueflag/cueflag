<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Settings;
use PHPUnit\Framework\Attributes\DataProvider;

final class SettingsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array() ); // nothing stored, unless a test says
	}

	public function test_defaults_when_nothing_saved(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( Settings::defaults(), Settings::get() );
	}

	public function test_saved_values_override_defaults_and_unknown_keys_drop(): void {
		Functions\when( 'get_option' )->justReturn( array( 'pause_others' => false, 'nonsense' => 1 ) );
		$s = Settings::get();
		$this->assertFalse( $s['pause_others'] );
		$this->assertArrayNotHasKey( 'nonsense', $s );
	}

	public function test_overrides_accept_shortcode_strings(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$s = Settings::effective( array( 'captions_default' => 'off', 'back_to_start' => 'no', 'mux_data' => '0', 'pause_others' => null ) );
		$this->assertFalse( $s['captions_default'] );
		$this->assertFalse( $s['back_to_start'] );
		$this->assertFalse( $s['mux_data'] );
		$this->assertTrue( $s['pause_others'] ); // null = not overridden
	}

	public function test_sanitize(): void {
		$clean = Settings::sanitize( array( 'accent_color' => 'red;}', 'captions_default' => '1' ) );
		$this->assertSame( '', $clean['accent_color'] );
		$this->assertTrue( $clean['captions_default'] );
		$this->assertTrue( $clean['back_to_start'] ); // absent = not on that form: the default
	}

	public function test_sanitize_a_settings_page_post(): void {
		// What options.php hands over: every checkbox (an unticked one as its hidden '0'), the colour input's value, the selects'.
		$post = array(
			'accent_color' => '#e8611a', 'captions_default' => '0', 'back_to_start' => '1', 'pause_others' => '0', 'mux_data' => '0',
			'mux_data_cookies' => '1', 'time_stamp' => '0', 'search' => '0', 'transcript_below' => '0', 'title_display' => 'mux', 'transcript_load' => 'open',
			'fc_require_end' => '0', 'fc_auto_complete' => '1',
		);
		$this->assertSame( array(
			'accent_color'     => '#e8611a',
			'captions_default' => false,
			'back_to_start'    => true,
			'pause_others'     => false,
			'mux_data'         => false,
			'mux_data_cookies' => true,
			'time_stamp'       => false,
			'search'           => false,
			'transcript_below' => false,
			'fc_require_end'   => false,
			'fc_auto_complete' => true,
			'resume'           => true,
			'sticky'           => true,
			'mux_data_consent' => false,
			'upload_mp4'       => false,
			'upload_captions'  => false,
			'remember'         => true,
			'embed_thumbnails' => true,
			'history'          => true,
			'video_details'    => true,
			'fc_completion'    => 'playhead',
			'fc_threshold'     => 70,
			'title_display'    => 'mux',
			'transcript_load'  => 'open',
			'captions_language' => 'en', // not on the post: the site's language
			'upload_policy'    => 'public', // likewise, the upload settings
			'upload_quality'   => 'basic',
			'upload_max_gb'    => 10,
			'bunny_zone'       => '',
			'bunny_library'    => '',
			'upload_service'   => 'mux',
			'acf_post_types'   => array(),
			'progress_keep'    => 0,
			'signed_role'      => 'editor',
		), Settings::sanitize( $post ) );
	}

	public function test_how_long_progress_is_kept(): void {
		$keep = static fn( mixed $v ): mixed => Settings::sanitize( array( 'progress_keep' => $v ) )['progress_keep'];
		$this->assertSame( array( 6, 36, 0 ), array( $keep( '6' ), $keep( 36 ), $keep( '0' ) ) );
		foreach ( array( '1', '-6', '7', 'forever', '', null, array( 6 ) ) as $bad ) {
			$this->assertSame( 0, $keep( $bad ), 'anything else deletes nothing' );
		}
		// Neither it nor the viewer's choices can be changed by a block or shortcode.
		$s = Settings::effective( array( 'progress_keep' => '6', 'remember' => 'off' ) );
		$this->assertSame( array( 0, true ), array( $s['progress_keep'], $s['remember'] ) );
	}

	public function test_the_video_fields_post_types(): void {
		$types = static fn( array $input ): array => Settings::sanitize( $input )['acf_post_types'];
		$this->assertSame( array( 'talk', 'my-type_2' ), $types( array( 'acf_post_types' => array( '', 'talk', 'my-type_2', 'talk' ) ) ) ); // '' is the form's "none"
		$this->assertSame( array(), $types( array( 'acf_post_types' => array( 'Bad Type', '<b>', array( 'x' ), 7, str_repeat( 'a', 21 ) ) ) ) );
		$this->assertSame( array(), $types( array( 'acf_post_types' => 'talk' ) ) );
		// Not on the form (no ACF): the stored ones stay. On it with none ticked: none.
		Functions\when( 'get_option' )->justReturn( array( 'acf_post_types' => array( 'talk', 'x y' ) ) );
		$this->assertSame( array( 'talk' ), $types( array( 'search' => '1' ) ) );
		$this->assertSame( array(), $types( array( 'acf_post_types' => array( '' ) ) ) );
		$this->assertSame( array( 'talk' ), Settings::get()['acf_post_types'] );
		$this->assertSame( array( 'talk' ), Settings::effective( array( 'acf_post_types' => array( 'page' ) ) )['acf_post_types'], 'no player can change it' );
	}

	public function test_the_phase_2_defaults(): void {
		$d = Settings::defaults();
		$this->assertSame( array( true, true, false, 'playhead', 70 ), array( $d['resume'], $d['sticky'], $d['mux_data_consent'], $d['fc_completion'], $d['fc_threshold'] ) );
		$this->assertSame( array( 'playhead', 'seconds' ), Settings::FC_COMPLETIONS );
	}

	public function test_resume_and_sticky_take_an_override_either_way(): void {
		$s = Settings::effective( array( 'resume' => 'off', 'sticky' => 'no' ) );
		$this->assertSame( array( false, false ), array( $s['resume'], $s['sticky'] ) );
		Functions\when( 'get_option' )->justReturn( array( 'resume' => false, 'sticky' => false ) );
		$s = Settings::effective( array( 'resume' => 'on', 'sticky' => 'YES' ) );
		$this->assertSame( array( true, true ), array( $s['resume'], $s['sticky'] ) );
		$s = Settings::effective( array( 'resume' => '', 'sticky' => 'bogus' ) );
		$this->assertSame( array( false, false ), array( $s['resume'], $s['sticky'] ) ); // '' and an unknown word keep the site's
	}

	public function test_the_completion_measure_and_threshold_are_site_only(): void {
		$s = Settings::effective( array( 'fc_completion' => 'seconds', 'fc_threshold' => '10' ) );
		$this->assertSame( array( 'playhead', 70 ), array( $s['fc_completion'], $s['fc_threshold'] ) );
		Functions\when( 'get_option' )->justReturn( array( 'fc_completion' => 'seconds', 'fc_threshold' => 55 ) );
		$s = Settings::effective( array( 'fc_completion' => 'playhead', 'fc_threshold' => '99' ) );
		$this->assertSame( array( 'seconds', 55 ), array( $s['fc_completion'], $s['fc_threshold'] ) );
	}

	public function test_an_override_can_only_turn_consent_on(): void {
		$this->assertFalse( Settings::effective( array() )['mux_data_consent'] );
		foreach ( array( 'on', '1', 'yes', 'true', 'ON' ) as $word ) {
			$this->assertTrue( Settings::effective( array( 'mux_data_consent' => $word ) )['mux_data_consent'], $word );
		}
		foreach ( array( 'wait', 'enabled', 'bogus' ) as $word ) { // unrecognised: fail closed, which here is on
			$this->assertTrue( Settings::effective( array( 'mux_data_consent' => $word ) )['mux_data_consent'], $word );
		}
		foreach ( array( '', null ) as $word ) {
			$this->assertFalse( Settings::effective( array( 'mux_data_consent' => $word ) )['mux_data_consent'] );
		}
		foreach ( array( 'off', '0', 'no', 'false' ) as $word ) {
			$this->assertFalse( Settings::effective( array( 'mux_data_consent' => $word ) )['mux_data_consent'], $word ); // off over a site off
		}
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => true ) );
		foreach ( array( 'off', '0', 'no', 'false', 'bogus', '' ) as $word ) {
			$this->assertTrue( Settings::effective( array( 'mux_data_consent' => $word ) )['mux_data_consent'], $word ); // never turned off
		}
	}

	public function test_sanitize_the_completion_measure_and_threshold(): void {
		$this->assertSame( 'seconds', Settings::sanitize( array( 'fc_completion' => ' Seconds ' ) )['fc_completion'] );
		$this->assertSame( 'playhead', Settings::sanitize( array( 'fc_completion' => 'bogus' ) )['fc_completion'] );
		$this->assertSame( 'playhead', Settings::sanitize( array( 'fc_completion' => array( 'seconds' ) ) )['fc_completion'] );
		$this->assertSame( 100, Settings::sanitize( array( 'fc_threshold' => '250' ) )['fc_threshold'] );
		$this->assertSame( 1, Settings::sanitize( array( 'fc_threshold' => '0' ) )['fc_threshold'] );
		$this->assertSame( 1, Settings::sanitize( array( 'fc_threshold' => '-5' ) )['fc_threshold'] );
		$this->assertSame( 70, Settings::sanitize( array( 'fc_threshold' => 'abc' ) )['fc_threshold'] );
		$this->assertSame( 70, Settings::sanitize( array( 'fc_threshold' => array( 5 ) ) )['fc_threshold'] );
		$this->assertSame( 85, Settings::sanitize( array( 'fc_threshold' => '85' ) )['fc_threshold'] );
	}

	public function test_absent_phase_2_keys_keep_their_stored_values_then_the_default(): void {
		Functions\when( 'get_option' )->justReturn( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40, 'resume' => false, 'sticky' => false, 'mux_data_consent' => true ) );
		$clean = Settings::sanitize( array( 'search' => '1' ) );
		$this->assertSame( array( 'seconds', 40, false, false, true ), array( $clean['fc_completion'], $clean['fc_threshold'], $clean['resume'], $clean['sticky'], $clean['mux_data_consent'] ) );
		Functions\when( 'get_option' )->justReturn( array( 'fc_completion' => 'bogus', 'fc_threshold' => 'x' ) ); // garbage stored
		$clean = Settings::sanitize( array( 'search' => '1' ) );
		$this->assertSame( array( 'playhead', 70, true, true, false ), array( $clean['fc_completion'], $clean['fc_threshold'], $clean['resume'], $clean['sticky'], $clean['mux_data_consent'] ) );
	}

	public function test_consent_sanitizing_fails_closed(): void {
		$this->assertTrue( Settings::sanitize( array( 'mux_data_consent' => '1' ) )['mux_data_consent'] );
		$this->assertFalse( Settings::sanitize( array( 'mux_data_consent' => '0' ) )['mux_data_consent'] );
		$this->assertTrue( Settings::sanitize( array( 'mux_data_consent' => 'wait' ) )['mux_data_consent'] ); // an unrecognised word waits
		$this->assertTrue( Settings::sanitize( array( 'mux_data_consent' => array( 'x' ) ) )['mux_data_consent'] );
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => 'wait' ) );
		$this->assertTrue( Settings::get()['mux_data_consent'] );
	}

	public function test_the_lesson_completion_settings_default_on_and_are_site_only(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$d = Settings::defaults();
		$this->assertSame( array( true, true ), array( $d['fc_require_end'], $d['fc_auto_complete'] ) );
		$s = Settings::effective( array( 'fc_require_end' => 'off', 'fc_auto_complete' => '0' ) );
		$this->assertSame( array( true, true ), array( $s['fc_require_end'], $s['fc_auto_complete'] ) ); // a block or shortcode can't change them
		Functions\when( 'get_option' )->justReturn( array( 'fc_require_end' => false, 'fc_auto_complete' => false ) );
		$s = Settings::effective( array( 'fc_require_end' => 'on', 'fc_auto_complete' => 'yes' ) );
		$this->assertSame( array( false, false ), array( $s['fc_require_end'], $s['fc_auto_complete'] ) );
	}

	public function test_a_post_without_the_lesson_completion_keys_keeps_their_stored_values(): void {
		Functions\when( 'get_option' )->justReturn( array( 'fc_require_end' => false, 'fc_auto_complete' => false ) );
		$clean = Settings::sanitize( array( 'search' => '1' ) );
		$this->assertSame( array( false, false ), array( $clean['fc_require_end'], $clean['fc_auto_complete'] ) );
		Functions\when( 'get_option' )->justReturn( array() );
		$clean = Settings::sanitize( array( 'search' => '1' ) );
		$this->assertSame( array( true, true ), array( $clean['fc_require_end'], $clean['fc_auto_complete'] ) );
		$clean = Settings::sanitize( array( 'fc_require_end' => '0', 'fc_auto_complete' => '0' ) );
		$this->assertSame( array( false, false ), array( $clean['fc_require_end'], $clean['fc_auto_complete'] ) );
	}

	public function test_time_stamp_is_on_by_default_and_a_checkbox(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertTrue( Settings::defaults()['time_stamp'] );
		$this->assertTrue( Settings::get()['time_stamp'] );
		Functions\when( 'get_option' )->justReturn( array( 'time_stamp' => '0' ) );
		$this->assertFalse( Settings::get()['time_stamp'] );
		$this->assertTrue( Settings::sanitize( array( 'time_stamp' => '1' ) )['time_stamp'] );
		$this->assertFalse( Settings::sanitize( array( 'time_stamp' => '0' ) )['time_stamp'] ); // unticked: the hidden 0
	}

	public function test_a_saved_phase_0_array_reads_time_stamp_on(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '', 'captions_default' => true, 'back_to_start' => true, 'pause_others' => true, 'mux_data' => true, 'mux_data_cookies' => false, 'title_display' => 'hide' ) );
		$this->assertTrue( Settings::get()['time_stamp'] );
	}

	public function test_search_and_transcript_defaults(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$d = Settings::defaults();
		$this->assertSame( array( true, true, 'open' ), array( $d['search'], $d['transcript_below'], $d['transcript_load'] ) );
		$this->assertSame( array( 'open', 'visible', 'eager' ), Settings::TRANSCRIPT_LOADS );
	}

	public function test_search_and_transcript_overrides(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$s = Settings::effective( array( 'search' => 'off', 'transcript_below' => 'no', 'transcript_load' => 'EAGER' ) );
		$this->assertSame( array( false, false, 'eager' ), array( $s['search'], $s['transcript_below'], $s['transcript_load'] ) );
		$s = Settings::effective( array( 'search' => '', 'transcript_below' => 'bogus', 'transcript_load' => ' visible ' ) );
		$this->assertSame( array( true, true, 'visible' ), array( $s['search'], $s['transcript_below'], $s['transcript_load'] ) );
		Functions\when( 'get_option' )->justReturn( array( 'search' => false, 'transcript_below' => false ) );
		$s = Settings::effective( array( 'search' => 'on', 'transcript_below' => 'yes' ) );
		$this->assertSame( array( true, true ), array( $s['search'], $s['transcript_below'] ) ); // not tighten-only
	}

	public function test_an_unknown_transcript_load_falls_back_to_open(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( 'open', Settings::effective( array( 'transcript_load' => 'lazy' ) )['transcript_load'] );
		$this->assertSame( 'open', Settings::effective( array( 'transcript_load' => array( 'eager' ) ) )['transcript_load'] );
		$this->assertSame( 'open', Settings::sanitize( array( 'transcript_load' => 'lazy' ) )['transcript_load'] );
		$this->assertSame( 'eager', Settings::sanitize( array( 'transcript_load' => 'Eager' ) )['transcript_load'] );
		Functions\when( 'get_option' )->justReturn( array( 'transcript_load' => 'visible' ) );
		$this->assertSame( 'visible', Settings::effective( array( 'transcript_load' => 'lazy' ) )['transcript_load'] ); // the site's, like title_display
		Functions\when( 'get_option' )->justReturn( array( 'transcript_load' => 'nonsense' ) ); // saved from WP-CLI, past sanitize()
		$this->assertSame( 'open', Settings::get()['transcript_load'] );
	}

	public function test_a_saved_phase_0_array_reads_search_and_the_transcript_on(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '', 'captions_default' => true, 'back_to_start' => true, 'pause_others' => true, 'mux_data' => true, 'mux_data_cookies' => false, 'title_display' => 'hide' ) );
		$s = Settings::get();
		$this->assertTrue( $s['search'] );
		$this->assertTrue( $s['transcript_below'] );
		$this->assertSame( 'open', $s['transcript_load'] );
	}

	public function test_sanitize_clear_empties_the_accent(): void {
		// The colour input always submits a colour (#000000 when it had none); Clear wins over it.
		$this->assertSame( '', Settings::sanitize( array( 'accent_color' => '#000000', 'accent_clear' => '1' ) )['accent_color'] );
		$this->assertSame( '#000000', Settings::sanitize( array( 'accent_color' => '#000000', 'accent_clear' => '0' ) )['accent_color'] );
		$this->assertSame( '', Settings::sanitize( array( 'accent_color' => '' ) )['accent_color'] );
		$this->assertSame( '', Settings::sanitize( array( 'accent_color' => array( '#fff' ) ) )['accent_color'] );
		$this->assertSame( '#e8611a', Settings::sanitize( array( 'accent_color' => '#e8611a', 'accent_clear' => array( '1' ) ) )['accent_color'] ); // like the checkboxes: non-scalar = unticked
		$this->assertArrayNotHasKey( 'accent_clear', Settings::sanitize( array( 'accent_clear' => '1' ) ) );
	}

	public function test_sanitize_non_array_input_gives_the_defaults(): void {
		$this->assertSame( Settings::defaults(), Settings::sanitize( 'x' ) );
		$this->assertSame( Settings::defaults(), Settings::sanitize( null ) );
	}

	public function test_a_post_without_the_phase_1_fields_keeps_search_and_the_transcript_on(): void {
		// The Phase 0 form: no search, transcript_below, time_stamp or transcript_load.
		$clean = Settings::sanitize( array( 'accent_color' => '#e8611a', 'captions_default' => '1', 'back_to_start' => '0', 'pause_others' => '1', 'mux_data' => '1', 'title_display' => 'mux' ) );
		$this->assertTrue( $clean['search'] );
		$this->assertTrue( $clean['transcript_below'] );
		$this->assertTrue( $clean['time_stamp'] );
		$this->assertSame( 'open', $clean['transcript_load'] );
		$this->assertFalse( $clean['back_to_start'] ); // what the form did send is honored
	}

	public function test_an_absent_key_keeps_the_stored_value(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'mux_data' => false, 'accent_color' => '#e8611a', 'title_display' => 'mux', 'transcript_load' => 'eager', 'search' => false ) : $default );
		$clean = Settings::sanitize( array( 'search' => '1' ) );
		$this->assertFalse( $clean['mux_data'] ); // not turned back on (third-party analytics)
		$this->assertSame( '#e8611a', $clean['accent_color'] );
		$this->assertSame( 'mux', $clean['title_display'] );
		$this->assertSame( 'eager', $clean['transcript_load'] );
		$this->assertTrue( $clean['search'] ); // what was posted wins over what was stored
		$this->assertFalse( Settings::sanitize( array( 'search' => '0' ) )['mux_data'] );
	}

	public function test_non_array_input_gives_the_stored_values_sanitized(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'mux_data' => '0', 'accent_color' => 'red;}', 'pause_others' => false, 'transcript_load' => 'visible', 'title_display' => 'Custom' ) : $default );
		$clean = Settings::sanitize( null );
		$this->assertFalse( $clean['mux_data'] );
		$this->assertFalse( $clean['pause_others'] );
		$this->assertSame( '', $clean['accent_color'] );
		$this->assertSame( 'visible', $clean['transcript_load'] );
		$this->assertSame( 'custom', $clean['title_display'] );
		$this->assertTrue( $clean['search'] ); // not stored: the default
		$this->assertSame( $clean, Settings::sanitize( 'x' ) );
	}

	public function test_with_no_row_stored_an_empty_post_gives_the_defaults(): void {
		foreach ( array( false, array(), '', 'junk' ) as $stored ) {
			Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? $stored : $default );
			$this->assertSame( Settings::defaults(), Settings::sanitize( array() ) );
		}
	}

	public function test_get_does_not_read_the_option_twice_or_recurse(): void {
		$calls = 0;
		Functions\when( 'get_option' )->alias( static function ( $name, $default = false ) use ( &$calls ) {
			if ( 'cueflag_settings' !== $name ) {
				return $default;
			}
			++$calls;
			return array( 'search' => false );
		} );
		$this->assertFalse( Settings::get()['search'] );
		$this->assertSame( 1, $calls ); // every key is passed, so sanitize() never reads it
	}

	public static function stored_analytics_words(): array {
		return array(
			'disabled' => array( 'disabled', false ),
			'none'     => array( 'none', false ),
			'1'        => array( '1', true ),
			'int 1'    => array( 1, true ),
			'true'     => array( true, true ),
			'on'       => array( 'on', true ),
			'yes'      => array( 'yes', true ),
			'"true"'   => array( 'true', true ),
			'0'        => array( '0', false ),
			'false'    => array( false, false ),
		);
	}

	#[DataProvider( 'stored_analytics_words' )]
	public function test_a_stored_analytics_word_fails_closed( mixed $stored, bool $expected ): void {
		$option = array( 'mux_data' => $stored, 'mux_data_cookies' => $stored );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? $option : $default );
		foreach ( array( Settings::sanitize( array( 'search' => '1' ) ), Settings::get() ) as $s ) { // absent from the post; and get()'s path
			$this->assertSame( $expected, $s['mux_data'] );
			$this->assertSame( $expected, $s['mux_data_cookies'] );
		}
		// Posted the same way.
		$this->assertSame( $expected, Settings::sanitize( $option )['mux_data'] );
	}

	public function test_other_stored_bool_words_keep_the_old_reading(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'search' => 'whatever' ) : $default );
		$this->assertTrue( Settings::get()['search'] ); // only the analytics keys fail closed
	}

	public function test_a_stored_garbage_value_falls_back_to_the_default(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'search' => array( '0' ), 'transcript_load' => 'lazy', 'title_display' => array( 'mux' ), 'accent_color' => array( '#fff' ), 'mux_data' => false ) : $default );
		$clean = Settings::sanitize( array( 'back_to_start' => '1' ) );
		$this->assertTrue( $clean['search'] );
		$this->assertSame( 'open', $clean['transcript_load'] );
		$this->assertSame( 'hide', $clean['title_display'] );
		$this->assertSame( '', $clean['accent_color'] );
		$this->assertFalse( $clean['mux_data'] );
	}

	public function test_a_present_unticked_box_turns_the_setting_off(): void {
		$clean = Settings::sanitize( array( 'search' => '0', 'transcript_below' => '' ) );
		$this->assertFalse( $clean['search'] );
		$this->assertFalse( $clean['transcript_below'] );
	}

	public function test_sanitize_ignores_array_values(): void {
		$clean = Settings::sanitize( array(
			'captions_default' => array( '1' ), 'back_to_start' => array(), 'pause_others' => array( 'on' ),
			'mux_data' => array( true ), 'mux_data_cookies' => array( '1' ), 'title_display' => array( 'mux' ),
		) );
		foreach ( array( 'captions_default', 'back_to_start', 'pause_others', 'mux_data', 'mux_data_cookies' ) as $key ) {
			$this->assertFalse( $clean[ $key ], $key );
		}
		$this->assertSame( 'hide', $clean['title_display'] );
	}

	public static function accent_clear_values(): array {
		return array(
			'on'      => array( 'on', '' ),
			'yes'     => array( 'yes', '' ),
			'padded'  => array( ' 1 ', '' ),
			'true'    => array( true, '' ),
			'off'     => array( 'off', '#e8611a' ),
			'empty'   => array( '', '#e8611a' ),
			'zero'    => array( '0', '#e8611a' ),
			'no'      => array( 'no', '#e8611a' ),
		);
	}

	#[DataProvider( 'accent_clear_values' )]
	public function test_accent_clear_reads_like_a_checkbox( mixed $clear, string $accent ): void {
		$this->assertSame( $accent, Settings::sanitize( array( 'accent_color' => '#e8611a', 'accent_clear' => $clear ) )['accent_color'] );
	}

	public function test_sanitize_is_idempotent(): void {
		// add_option() runs the callback a second time on its own output.
		$once = Settings::sanitize( array( 'accent_color' => '#e8611a', 'accent_clear' => '1', 'pause_others' => '1', 'title_display' => 'nope' ) );
		$this->assertSame( $once, Settings::sanitize( $once ) );
		$this->assertSame( 'hide', $once['title_display'] );
	}

	public function test_get_sanitizes_saved_values(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => 'red;background:url(x)', 'pause_others' => 'false' ) );
		$s = Settings::get();
		$this->assertSame( '', $s['accent_color'] );
		$this->assertFalse( $s['pause_others'] );
		$this->assertTrue( $s['captions_default'] );
	}

	public function test_get_keeps_valid_saved_color(): void {
		Functions\when( 'get_option' )->justReturn( array( 'accent_color' => '#1a2b3c' ) );
		$this->assertSame( '#1a2b3c', Settings::get()['accent_color'] );
	}

	public function test_non_array_option_gives_defaults(): void {
		Functions\when( 'get_option' )->justReturn( 'x' );
		$this->assertSame( Settings::defaults(), Settings::get() );
	}

	public function test_sanitize_reads_false_strings_as_false(): void {
		$clean = Settings::sanitize( array( 'pause_others' => 'false', 'mux_data' => 'off' ) );
		$this->assertFalse( $clean['pause_others'] );
		$this->assertFalse( $clean['mux_data'] );
	}

	public function test_override_on_beats_global_false(): void {
		Functions\when( 'get_option' )->justReturn( array( 'pause_others' => false ) );
		$this->assertTrue( Settings::effective( array( 'pause_others' => 'on' ) )['pause_others'] );
	}

	public function test_override_bool_false(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertFalse( Settings::effective( array( 'mux_data' => false ) )['mux_data'] );
	}

	public function test_unrecognised_override_keeps_global(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data' => false ) );
		$s = Settings::effective( array( 'mux_data' => 'disabled', 'pause_others' => 'disabled' ) );
		$this->assertFalse( $s['mux_data'] );
		$this->assertTrue( $s['pause_others'] );
	}

	public function test_int_overrides_are_recognised(): void {
		Functions\when( 'get_option' )->justReturn( array( 'back_to_start' => false ) );
		$this->assertTrue( Settings::effective( array( 'back_to_start' => 2 ) )['back_to_start'] );
		$this->assertFalse( Settings::effective( array( 'pause_others' => 0 ) )['pause_others'] );
	}

	public function test_title_display_defaults_to_hide(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( 'hide', Settings::get()['title_display'] );
	}

	public function test_saved_title_display_is_validated(): void {
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'custom' ) );
		$this->assertSame( 'custom', Settings::get()['title_display'] );
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'sideways' ) );
		$this->assertSame( 'hide', Settings::get()['title_display'] );
		$this->assertSame( 'hide', Settings::sanitize( array( 'title_display' => array( 'mux' ) ) )['title_display'] );
		$this->assertSame( 'mux', Settings::sanitize( array( 'title_display' => ' MUX ' ) )['title_display'] );
	}

	public function test_title_display_override(): void {
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'mux' ) );
		$this->assertSame( 'custom', Settings::effective( array( 'title_display' => 'custom' ) )['title_display'] );
		$this->assertSame( 'hide', Settings::effective( array( 'title_display' => 'Hide' ) )['title_display'] );
	}

	public function test_unknown_or_empty_title_display_override_keeps_global(): void {
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'mux' ) );
		$this->assertSame( 'mux', Settings::effective( array( 'title_display' => 'sideways' ) )['title_display'] );
		$this->assertSame( 'mux', Settings::effective( array( 'title_display' => '' ) )['title_display'] );
		$this->assertSame( 'mux', Settings::effective( array( 'title_display' => array( 'custom' ) ) )['title_display'] );
	}

	public function test_mux_data_cookies_default_off(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertFalse( Settings::get()['mux_data_cookies'] );
		$this->assertTrue( Settings::sanitize( array( 'mux_data_cookies' => '1' ) )['mux_data_cookies'] );
		$this->assertFalse( Settings::sanitize( array() )['mux_data_cookies'] );
	}

	public static function analytics_keys(): array {
		return array( 'mux_data' => array( 'mux_data' ), 'mux_data_cookies' => array( 'mux_data_cookies' ) );
	}

	/** Design §13 R9: a contributor's per-player "on" can't undo the site owner's "off". */
	#[DataProvider( 'analytics_keys' )]
	public function test_analytics_override_cannot_turn_a_site_off_setting_on( string $key ): void {
		Functions\when( 'get_option' )->justReturn( array( $key => false ) );
		foreach ( array( 'yes', 'on', '1', true, 1 ) as $on ) {
			$this->assertFalse( Settings::effective( array( $key => $on ) )[ $key ], var_export( $on, true ) );
		}
	}

	#[DataProvider( 'analytics_keys' )]
	public function test_analytics_override_can_turn_a_site_on_setting_off( string $key ): void {
		Functions\when( 'get_option' )->justReturn( array( $key => true ) );
		$this->assertFalse( Settings::effective( array( $key => 'no' ) )[ $key ] );
		$this->assertTrue( Settings::effective( array( $key => 'yes' ) )[ $key ] );
		$this->assertTrue( Settings::effective( array() )[ $key ] );
	}

	/** Fail closed: an override that means nothing ("disabled", "none") on a tighten-only key is off. */
	#[DataProvider( 'analytics_keys' )]
	public function test_an_unrecognised_analytics_override_turns_it_off( string $key ): void {
		Functions\when( 'get_option' )->justReturn( array( $key => true ) );
		foreach ( array( 'disabled', 'none', 'nope', 2.5, array( 'x' ) ) as $odd ) {
			$this->assertFalse( Settings::effective( array( $key => $odd ) )[ $key ], var_export( $odd, true ) );
		}
		$this->assertTrue( Settings::effective( array( $key => '' ) )[ $key ] ); // '' is "site default"
		$this->assertTrue( Settings::effective( array( $key => null ) )[ $key ] );
	}

	public function test_other_unrecognised_overrides_still_keep_the_site_setting(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertTrue( Settings::effective( array( 'pause_others' => 'disabled', 'captions_default' => 'none' ) )['pause_others'] );
		$this->assertTrue( Settings::effective( array( 'captions_default' => 'none' ) )['captions_default'] );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function locales(): array {
		return array(
			'en_US'        => array( 'en_US', 'en' ),
			'pt_BR'        => array( 'pt_BR', 'pt' ),
			'formal'       => array( 'de_DE_formal', 'de' ),
			'language only' => array( 'fr', 'fr' ),
			'three letters' => array( 'ast', 'ast' ),
			'dash'         => array( 'es-MX', 'es' ),
			'empty'        => array( '', 'en' ),
			'garbage'      => array( '1_X', 'en' ),
		);
	}

	#[DataProvider( 'locales' )]
	public function test_the_captions_language_defaults_to_the_site_s_language( string $locale, string $expected ): void {
		Functions\when( 'get_locale' )->justReturn( $locale );
		$this->assertSame( $expected, Settings::defaults()['captions_language'] );
		$this->assertSame( $expected, Settings::get()['captions_language'] );
	}

	public function test_the_captions_language_is_a_language_tag_mux_takes(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$this->assertSame( 'es', Settings::sanitize( array( 'captions_language' => 'es' ) )['captions_language'] );
		$this->assertSame( 'pt-BR', Settings::sanitize( array( 'captions_language' => ' pt-BR ' ) )['captions_language'] );
		foreach ( array( '', 'english', 'e', 'en_US', '<b>', 'en-', "en\n", 5, array( 'es' ), null ) as $bad ) {
			$this->assertSame( 'en', Settings::sanitize( array( 'captions_language' => $bad ) )['captions_language'], var_export( $bad, true ) );
		}
	}

	public function test_a_damaged_analytics_switch_stays_as_it_was_read_when_another_tab_is_saved(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data' => array( 'x' ), 'mux_data_consent' => null ) );
		$before = Settings::get();
		$after  = Settings::sanitize( array( 'title_display' => 'custom' ) );
		foreach ( array( 'mux_data' => false, 'mux_data_consent' => true ) as $key => $expected ) {
			$this->assertSame( $expected, $before[ $key ], $key );
			$this->assertSame( $expected, $after[ $key ], $key );
		}
	}

	public function test_an_absent_captions_language_keeps_the_stored_one_else_the_site_s(): void {
		Functions\when( 'get_locale' )->justReturn( 'fr_FR' );
		Functions\when( 'get_option' )->justReturn( array( 'captions_language' => 'es' ) );
		$this->assertSame( 'es', Settings::sanitize( array() )['captions_language'] );
		Functions\when( 'get_option' )->justReturn( array( 'captions_language' => array( 'x' ) ) );
		$this->assertSame( 'fr', Settings::sanitize( array() )['captions_language'] );
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( 'fr', Settings::sanitize( array() )['captions_language'] );
	}

	// Uploading video to Mux (upload plan Task 5): site-wide only.

	public function test_the_upload_defaults(): void {
		$d = Settings::defaults();
		$this->assertSame( array( 'public', 'basic', false, false, 10 ), array( $d['upload_policy'], $d['upload_quality'], $d['upload_mp4'], $d['upload_captions'], $d['upload_max_gb'] ) );
		$this->assertSame( $d['upload_max_gb'], Settings::get()['upload_max_gb'] );
	}

	public function test_the_upload_choices_fall_back_to_the_default(): void {
		$this->assertSame( 'signed', Settings::sanitize( array( 'upload_policy' => ' Signed ' ) )['upload_policy'] );
		$this->assertSame( 'plus', Settings::sanitize( array( 'upload_quality' => 'PLUS' ) )['upload_quality'] );
		foreach ( array( 'drm', '', 'premium', array( 'signed' ), 5, null ) as $bad ) {
			$clean = Settings::sanitize( array( 'upload_policy' => $bad, 'upload_quality' => $bad ) );
			$this->assertSame( array( 'public', 'basic' ), array( $clean['upload_policy'], $clean['upload_quality'] ), var_export( $bad, true ) );
		}
		// Stored garbage reads as the default; an absent key keeps what's stored.
		Functions\when( 'get_option' )->justReturn( array( 'upload_policy' => 'signed', 'upload_quality' => 'premium' ) );
		$clean = Settings::sanitize( array() );
		$this->assertSame( array( 'signed', 'basic' ), array( $clean['upload_policy'], $clean['upload_quality'] ) );
	}

	public function test_the_upload_checkboxes_are_booleans(): void {
		$this->assertTrue( Settings::sanitize( array( 'upload_mp4' => '1', 'upload_captions' => 'on' ) )['upload_mp4'] );
		$this->assertTrue( Settings::sanitize( array( 'upload_captions' => '1' ) )['upload_captions'] );
		$this->assertFalse( Settings::sanitize( array( 'upload_mp4' => '0', 'upload_captions' => '0' ) )['upload_mp4'] );
		$this->assertFalse( Settings::sanitize( array( 'upload_captions' => array( 1 ) ) )['upload_captions'], 'garbage that is posted reads as off' );
	}

	public function test_the_largest_upload_is_an_int_from_1_to_1000(): void {
		foreach ( array( '25' => 25, '1' => 1, '1000' => 1000, '0' => 1, '-5' => 1, '1001' => 1000, '5000' => 1000, '12.9' => 12, ' 7 ' => 7 ) as $in => $out ) {
			$gb = Settings::sanitize( array( 'upload_max_gb' => (string) $in ) )['upload_max_gb'];
			$this->assertSame( $out, $gb, "'$in'" );
		}
		$this->assertSame( 40, Settings::sanitize( array( 'upload_max_gb' => 40 ) )['upload_max_gb'] );
		foreach ( array( 'abc', '', array( 5 ), null ) as $bad ) {
			$this->assertSame( 10, Settings::sanitize( array( 'upload_max_gb' => $bad ) )['upload_max_gb'], var_export( $bad, true ) );
		}
	}

	public function test_no_block_attribute_or_shortcode_argument_changes_the_upload_settings(): void {
		Functions\when( 'get_option' )->justReturn( array( 'upload_policy' => 'signed', 'upload_mp4' => true, 'upload_max_gb' => 40 ) );
		$s = Settings::effective( array( 'upload_policy' => 'public', 'upload_quality' => 'plus', 'upload_mp4' => 'off', 'upload_captions' => 'on', 'upload_max_gb' => '999' ) );
		$this->assertSame( array( 'signed', 'basic', true, false, 40 ), array( $s['upload_policy'], $s['upload_quality'], $s['upload_mp4'], $s['upload_captions'], $s['upload_max_gb'] ) );
	}

	public function test_the_minimum_role_for_signed_videos(): void {
		$this->assertSame( 'editor', Settings::defaults()['signed_role'] );
		$this->assertSame( 'editor', Settings::get()['signed_role'], 'a site that never saved it' );
		foreach ( array( 'administrator', 'editor', 'author', 'contributor' ) as $role ) {
			$this->assertSame( $role, Settings::sanitize( array( 'signed_role' => $role ) )['signed_role'] );
		}
		$this->assertSame( 'author', Settings::sanitize( array( 'signed_role' => ' Author ' ) )['signed_role'] );
		Functions\when( 'get_option' )->justReturn( array( 'signed_role' => 'administrator' ) );
		$this->assertSame( 'administrator', Settings::sanitize( array( 'search' => '1' ) )['signed_role'], 'saving another tab keeps it' );
		foreach ( array( 'subscriber', 'anyone', '', 0, null, array( 'author' ) ) as $bad ) {
			$this->assertSame( 'editor', Settings::sanitize( array( 'signed_role' => $bad ) )['signed_role'], var_export( $bad, true ) );
		}
		// No block or shortcode lowers it.
		$this->assertSame( 'administrator', Settings::effective( array( 'signed_role' => 'contributor' ) )['signed_role'] );
	}

	public function test_bunny_zone_is_cleaned(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$this->assertSame( '', Settings::defaults()['bunny_zone'] );
		foreach ( array(
			'vz-1a2b3c4d-567'                        => 'vz-1a2b3c4d-567',
			' VZ-1a2b3c4d-567.b-cdn.net '            => 'vz-1a2b3c4d-567',
			'https://vz-1a2b3c4d-567.b-cdn.net/x?y' => 'vz-1a2b3c4d-567',
			'video.example.com'                      => '',
			'a b'                                    => '',
			'"><script>'                             => '',
		) as $typed => $zone ) {
			$this->assertSame( $zone, Settings::sanitize( array( 'bunny_zone' => $typed ) )['bunny_zone'], $typed );
		}
		$this->assertSame( '', Settings::sanitize( array( 'bunny_zone' => array( 'x' ) ) )['bunny_zone'] );
	}

	public function test_the_bunny_library_is_digits_and_uploads_go_to_a_known_service(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		foreach ( array( ' 123456 ' => '123456', '0' => '', '12/videos' => '', '-1' => '' ) as $typed => $library ) {
			$this->assertSame( $library, Settings::sanitize( array( 'bunny_library' => $typed ) )['bunny_library'], (string) $typed );
		}
		$this->assertSame( 'bunny', Settings::sanitize( array( 'upload_service' => 'bunny' ) )['upload_service'] );
		$this->assertSame( 'mux', Settings::sanitize( array( 'upload_service' => 'vimeo' ) )['upload_service'] );
	}
}
