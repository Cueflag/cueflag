<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Admin;
use Cueflag\Mux\Signer;
use Cueflag\Settings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class AdminTest extends TestCase {
	use ThrowawayKey;

	private const KID = 'AdminKid0123456789abcdefQRST';
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array() ); // nothing stored, unless a test says
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_options' === $cap );
		Functions\when( 'settings_fields' )->alias( static function ( $group ) {
			echo '<input type="hidden" name="option_page" value="' . $group . '">';
		} );
		Functions\when( 'submit_button' )->alias( static function () {
			echo '<input type="submit" name="submit" class="button button-primary">';
		} );
		// WordPress compares both as strings.
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? " checked='checked'" : '' );
		// WordPress prints the tag (with the CSP nonce attributes filters add) and returns nothing.
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $js ) {
			echo '<script>' . $js . '</script>';
		} );
		// Credentials' once-an-hour log throttle: an empty store.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action ) {
				echo '<input type="hidden" name="_wpnonce" value="nonce-for-' . $action . '">';
			}
		);
		Functions\when( 'selected' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? " selected='selected'" : '' );
	}

	private const TABS = array( 'player', 'search', 'mux', 'sources', 'lessons', 'progress', 'analytics', 'help' );

	/** One tab of the page; every tab it has, one after another, for what doesn't depend on which. */
	private function page( array $saved = array(), ?string $tab = null ): string {
		Functions\when( 'get_option' )->justReturn( $saved );
		return $this->print_page( $tab );
	}

	private function print_page( ?string $tab = null ): string {
		$html = '';
		foreach ( null === $tab ? self::TABS : array( $tab ) as $slug ) {
			if ( null === $tab && 'lessons' === $slug && ! defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) ) {
				continue; // its address shows the first tab
			}
			$_GET['tab'] = $slug;
			ob_start();
			Admin::page();
			$html .= (string) ob_get_clean();
		}
		unset( $_GET['tab'] );
		return $html;
	}

	/** The tag of the element named cueflag_settings[$key] (the first, if several). */
	private function field( string $html, string $key, string $tag = 'input' ): string {
		$name = preg_quote( 'name="cueflag_settings[' . $key . ']"', '#' );
		// Not the hidden "0" a checkbox is preceded by.
		$not_hidden = 'input' === $tag ? '(?![^>]*type="hidden")' : '';
		return preg_match( '#<' . $tag . '\b' . $not_hidden . '[^>]*' . $name . '[^>]*>#', $html, $m ) ? $m[0] : '';
	}

	public function test_register_needs_manage_options(): void {
		Functions\expect( 'add_options_page' )->once()->with( 'Cueflag', 'Cueflag', 'manage_options', 'cueflag', array( Admin::class, 'page' ) );
		Admin::register();
		$this->addToAssertionCount( 1 );
	}

	public function test_register_setting_sanitizes_through_settings(): void {
		Functions\expect( 'register_setting' )->once()->with( 'cueflag', Settings::OPTION, \Mockery::on(
			static fn( $args ) => array( Settings::class, 'sanitize' ) === $args['sanitize_callback'] && Settings::defaults() === $args['default'] && 'array' === $args['type']
		) );
		Admin::register_setting();
		$this->addToAssertionCount( 1 );
	}

	public function test_page_prints_nothing_without_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( '', $this->page() );
	}

	public function test_form_posts_to_options_php_with_settings_fields(): void {
		$html = $this->page();
		$this->assertStringContainsString( '<form method="post" action="options.php">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="option_page" value="cueflag">', $html );
		$this->assertStringContainsString( 'type="submit"', $html );
	}

	public function test_accent_is_a_color_input_with_a_clear_box(): void {
		$html  = $this->page( array( 'accent_color' => '#e8611a' ) );
		$color = $this->field( $html, 'accent_color' );
		$this->assertStringContainsString( 'type="color"', $color );
		$this->assertStringContainsString( 'value="#e8611a"', $color );
		$clear = $this->field( $html, 'accent_clear' );
		$this->assertStringContainsString( 'type="checkbox"', $clear );
		$this->assertStringNotContainsString( 'checked', $clear );
	}

	public function test_the_clear_script_goes_through_wp_print_inline_script_tag(): void {
		$js = null;
		Functions\when( 'wp_print_inline_script_tag' )->alias( static function ( $data ) use ( &$js ) {
			$js = $data;
		} );
		$html = $this->page();
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( 'cueflag-accent-clear', (string) $js );
		$this->assertStringNotContainsString( '<', (string) $js );
	}

	public function test_strings_use_en_us_spelling(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'Accent color', $html );
		$this->assertStringContainsString( 'default color', $html );
		$this->assertStringContainsString( 'Picking a color', $html );
		$this->assertDoesNotMatchRegularExpression( '/colour|behaviour/i', $html );
	}

	public function test_settings_link_on_the_plugins_screen(): void {
		Functions\when( 'admin_url' )->alias( static fn( $path ) => 'https://example.test/wp-admin/' . $path );
		$links = Admin::action_links( array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
		$this->assertSame( '<a href="https://example.test/wp-admin/options-general.php?page=cueflag">Settings</a>', $links[0] );
		$this->assertSame( '<a href="#">Deactivate</a>', $links['deactivate'] );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( array( 'deactivate' => 'x' ), Admin::action_links( array( 'deactivate' => 'x' ) ) );
	}

	public function test_empty_accent_ticks_clear_so_saving_keeps_it_empty(): void {
		// A colour input can't be empty (it submits #000000), so Clear carries the empty value.
		$html = $this->page();
		$this->assertStringContainsString( 'checked', $this->field( $html, 'accent_clear' ) );
		$this->assertStringContainsString( 'value="#000000"', $this->field( $html, 'accent_color' ) );
	}

	public function test_color_input_gets_lower_case_rrggbb(): void {
		$this->assertStringContainsString( 'value="#aabbcc"', $this->field( $this->page( array( 'accent_color' => '#ABC' ) ), 'accent_color' ) );
		$this->assertStringContainsString( 'value="#e8611a"', $this->field( $this->page( array( 'accent_color' => '#E8611A' ) ), 'accent_color' ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $this->page( array( 'accent_color' => '#ABC' ) ), 'accent_clear' ) );
	}

	public function test_checkboxes_reflect_the_settings(): void {
		$html = $this->page( array( 'captions_default' => false, 'mux_data_cookies' => true ) );
		foreach ( array( 'back_to_start', 'pause_others', 'mux_data', 'mux_data_cookies' ) as $key ) {
			$this->assertStringContainsString( 'checked', $this->field( $html, $key ), $key );
			$this->assertStringContainsString( 'type="checkbox"', $this->field( $html, $key ), $key );
			$this->assertStringContainsString( 'value="1"', $this->field( $html, $key ), $key );
		}
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'captions_default' ) );
		$this->assertStringContainsString( 'Allow Mux Data cookies', $html );
		$this->assertStringContainsString( 'Off by default for privacy', $html );
		$this->assertStringNotContainsString( 'checked', $this->field( $this->page(), 'mux_data_cookies' ) ); // default off
	}

	public function test_the_time_stamp_checkbox_reflects_the_setting(): void {
		// A checkbox missing from the page would save time_stamp off on every save.
		$this->assertStringContainsString( 'checked', $this->field( $this->page(), 'time_stamp' ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $this->page( array( 'time_stamp' => false ) ), 'time_stamp' ) );
		$this->assertStringContainsString( 'stamp=&quot;hide&quot;', $this->page() );
		$this->assertStringContainsString( 'Show the time in front of [cueflag_time] timestamps', $this->page() );
	}

	public function test_the_search_and_transcript_controls_show_the_saved_values(): void {
		$html = $this->page();
		foreach ( array( 'search', 'transcript_below', 'time_stamp' ) as $key ) {
			$this->assertStringContainsString( 'type="checkbox"', $this->field( $html, $key ), $key );
			$this->assertStringContainsString( 'checked', $this->field( $html, $key ), $key ); // default on
		}
		$html = $this->page( array( 'search' => false, 'transcript_below' => false, 'transcript_load' => 'eager' ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'search' ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'transcript_below' ) );
		$this->assertNotSame( '', $this->field( $html, 'transcript_load', 'select' ) );
		preg_match( '#<select id="cueflag-transcript-load".*?</select>#s', $html, $sel );
		preg_match_all( '#<option value="([^"]*)"([^>]*)>([^<]*)#', $sel[0], $m );
		$this->assertSame( array( 'open', 'visible', 'eager' ), $m[1] );
		$this->assertSame( array( '', '', " selected='selected'" ), $m[2] );
		$this->assertSame( array( 'When opened', 'When scrolled into view', 'With the page' ), $m[3] );
		$this->assertStringContainsString( 'Show a Search button on players', $html );
		$this->assertStringContainsString( 'Offer a transcript under each player', $html );
		$this->assertStringContainsString( 'Uses the video’s captions when no transcript file is set.', $html );
		$this->assertStringContainsString( '33 KB gzipped for a 9,000-word training', $html );
	}

	public function test_the_lesson_section_is_hidden_without_fluentcommunity_and_its_keys_survive_a_save(): void {
		$this->assertFalse( defined( 'FLUENT_COMMUNITY_PLUGIN_VERSION' ) );
		$saved = array( 'fc_require_end' => false, 'fc_auto_complete' => false );
		$html  = $this->page( $saved );
		$this->assertStringNotContainsString( 'FluentCommunity', $html );
		$this->assertStringNotContainsString( 'tab=lessons', $html );
		$this->assertSame( '', $this->field( $html, 'fc_require_end' ) );
		$this->assertSame( '', $this->field( $html, 'fc_auto_complete' ) );
		$clean = Settings::sanitize( $this->post_from( $html ) ); // the keys are absent from the post
		$this->assertFalse( $clean['fc_require_end'] );
		$this->assertFalse( $clean['fc_auto_complete'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_lesson_section_shows_with_fluentcommunity(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.0.0' );
		$html = $this->page( array( 'fc_auto_complete' => false ) );
		$this->assertStringContainsString( 'FluentCommunity lessons', $html );
		$this->assertStringContainsString( 'FluentCommunity lessons follow FluentCommunity’s own rules.', $html ); // the minimum role for signed videos
		$this->assertStringContainsString( 'Plays to the end: a student can skip ahead to the end. This is a convenience, not proof that they watched.', $html );
		$this->assertStringContainsString( 'Lessons with a Cueflag video can be completed only after the video plays to its end', $html );
		$this->assertStringContainsString( 'Complete the lesson automatically when its last video ends', $html );
		foreach ( array( 'fc_require_end', 'fc_auto_complete' ) as $key ) {
			$this->assertStringContainsString( '<input type="hidden" name="cueflag_settings[' . $key . ']" value="0"><label><input type="checkbox" name="cueflag_settings[' . $key . ']"', $html, $key );
		}
		$this->assertStringContainsString( 'checked', $this->field( $html, 'fc_require_end' ) ); // default on
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'fc_auto_complete' ) );
		$clean = Settings::sanitize( $this->post_from( $html ) );
		$this->assertTrue( $clean['fc_require_end'] );
		$this->assertFalse( $clean['fc_auto_complete'] );
	}

	public function test_the_progress_and_consent_controls(): void {
		$html = $this->page();
		foreach ( array( 'resume', 'sticky' ) as $key ) {
			$this->assertStringContainsString( 'checked', $this->field( $html, $key ), $key ); // default on
		}
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'mux_data_consent' ) ); // default off
		$this->assertStringContainsString( 'Mux Data waits for consent', $html );
		$this->assertStringContainsString( 'Resume where the viewer left off', $html );
		$this->assertStringContainsString( 'Sticky mini player', $html );
		$html = $this->page( array( 'resume' => false, 'sticky' => false, 'mux_data_consent' => true ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'resume' ) );
		$this->assertStringNotContainsString( 'checked', $this->field( $html, 'sticky' ) );
		$this->assertStringContainsString( 'checked', $this->field( $html, 'mux_data_consent' ) );
	}

	private const MUX_ID     = 'cueflagtestid0001';
	private const MUX_SECRET = 'fakeSecret+for/cueflag=tests0123456789';

	/** The "Mux API" row. */
	private static function mux_row( string $html ): string {
		return preg_match( '#<tr><th scope="row">Mux API</th>.*?</tr>#s', $html, $m ) ? $m[0] : '';
	}

	/** The page holds nothing of the token but the ID's last four. */
	private function assert_no_token( string $html ): void {
		$this->assertFalse( str_contains( $html, self::MUX_SECRET ), 'the page holds the secret' );
		$this->assertFalse( str_contains( $html, substr( self::MUX_SECRET, 0, 10 ) ), 'the page holds part of the secret' );
		$this->assertFalse( str_contains( $html, base64_encode( self::MUX_ID . ':' . self::MUX_SECRET ) ), 'the page holds the Basic header' );
		$this->assertFalse( str_contains( $html, self::MUX_ID ), 'the page holds the full token ID' );
		$this->assertFalse( str_contains( $html, substr( self::MUX_ID, 0, -4 ) ), 'the page holds more than the token ID\'s last four' );
		// Status text only, never a field (the page's mux_data fields are Mux Data's, not the API's).
		$this->assertSame( 0, preg_match( '/name="cueflag_settings\[(?:mux_api|mux_token|token|secret)/', $html ) );
		$this->assertStringNotContainsString( 'Test connection', $html );
	}

	public function test_the_mux_api_row_without_credentials_says_it_is_optional_and_how_to_add_it(): void {
		$html = $this->page();
		$row  = self::mux_row( $html );
		$this->assertNotSame( '', $row );
		$this->assertStringContainsString( 'Not configured (optional: the picker, signed detection, and durations for seconds-watched completion need it).', $row );
		$this->assertStringContainsString( 'Mux Video: Read is enough to play and browse; choose Read and Write to add or delete captions or upload video from WordPress.', $row );
		$this->assertStringContainsString( 'CUEFLAG_MUX_TOKEN_ID', $row );
		$this->assertStringContainsString( 'CUEFLAG_MUX_TOKEN_SECRET&#039;, &#039;…&#039;', $row );
		$this->assertStringNotContainsString( '<input', $row );
		$this->assertStringNotContainsString( '<button', $row );
		$this->assertStringNotContainsString( 'Configured (', $row );
		// On the Mux tab, before Signed playback, inside the form's first table.
		$html = $this->page( array(), 'mux' );
		$this->assertLessThan( strpos( $html, self::signing_row( $html ) ), strpos( $html, $row ) );
		$this->assertLessThan( strpos( $html, '</table>' ), strpos( $html, $row ) );
	}

	public function test_the_mux_api_row_shows_the_token_id_s_last_four_only(): void {
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( new \Cueflag\Mux\Credentials( self::MUX_ID, self::MUX_SECRET ) );
		$html = $this->page();
		$this->assert_no_token( $html );
		$row = self::mux_row( $html );
		$this->assertStringContainsString( 'Configured (token …0001, from a filter).', $row );
		$this->assertStringNotContainsString( 'Not configured', $row );
		$this->assertSame( array(), array_diff( array_keys( $this->post_from( $html ) ), array_keys( Settings::defaults() ), array( 'accent_clear' ) ) );
	}

	public function test_a_mux_credentials_filter_that_throws_says_so(): void {
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'vault said: ' . self::MUX_SECRET );
			}
		);
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'A cueflag_mux_credentials callback failed: see the PHP error log.', self::mux_row( $html ) );
		$this->assertStringNotContainsString( 'vault', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_mux_api_row_with_the_constants(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::MUX_ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::MUX_SECRET );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'Configured (token …0001).', self::mux_row( $html ) );
		$this->assertStringNotContainsString( 'from a filter', self::mux_row( $html ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_mux_api_row_names_a_missing_secret(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::MUX_ID );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'CUEFLAG_MUX_TOKEN_SECRET is missing from wp-config.php. Add the secret key Mux showed when the access token was made.', self::mux_row( $html ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_mux_api_row_names_a_missing_id(): void {
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::MUX_SECRET );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'CUEFLAG_MUX_TOKEN_ID is missing from wp-config.php. Add the access token’s ID from Mux.', self::mux_row( $html ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_mux_api_row_names_a_malformed_secret_without_its_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', self::MUX_ID );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', 'too-short' );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'The secret in CUEFLAG_MUX_TOKEN_SECRET can’t be used. Paste the secret key exactly as Mux showed it.', self::mux_row( $html ) );
		$this->assertFalse( str_contains( $html, 'too-short' ), 'the page holds the configured value' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_mux_api_row_names_a_malformed_id_without_its_value(): void {
		define( 'CUEFLAG_MUX_TOKEN_ID', 'not/an:id' );
		define( 'CUEFLAG_MUX_TOKEN_SECRET', self::MUX_SECRET );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_token( $html );
		$this->assertStringContainsString( 'The ID in CUEFLAG_MUX_TOKEN_ID can’t be used. It’s the access token’s ID from Mux.', self::mux_row( $html ) );
		$this->assertFalse( str_contains( $html, 'not/an:id' ), 'the page holds the configured ID' );
	}

	public function test_the_completion_fields_are_hidden_without_fluentcommunity_and_survive_a_save(): void {
		$saved = array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 );
		$html  = $this->page( $saved );
		$this->assertSame( '', $this->field( $html, 'fc_completion', 'select' ) );
		$this->assertSame( '', $this->field( $html, 'fc_threshold' ) );
		$clean = Settings::sanitize( $this->post_from( $html ) );
		$this->assertSame( array( 'seconds', 40 ), array( $clean['fc_completion'], $clean['fc_threshold'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_completion_fields_show_with_fluentcommunity(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.0.0' );
		$html = $this->page( array( 'fc_completion' => 'seconds', 'fc_threshold' => 40 ) );
		$this->assertNotSame( '', $this->field( $html, 'fc_completion', 'select' ) );
		preg_match( '#<select id="cueflag-fc-completion".*?</select>#s', $html, $sel );
		preg_match_all( '#<option value="([^"]*)"([^>]*)>#', $sel[0], $m );
		$this->assertSame( array( 'playhead', 'seconds' ), $m[1] );
		$this->assertSame( array( '', " selected='selected'" ), $m[2] );
		$this->assertStringContainsString( 'value="40"', $this->field( $html, 'fc_threshold' ) );
		$this->assertStringContainsString( 'type="number"', $this->field( $html, 'fc_threshold' ) );
		$this->assertStringContainsString( 'min="1"', $this->field( $html, 'fc_threshold' ) );
		$this->assertStringContainsString( 'max="100"', $this->field( $html, 'fc_threshold' ) );
		$clean = Settings::sanitize( $this->post_from( $html ) );
		$this->assertSame( array( 'seconds', 40 ), array( $clean['fc_completion'], $clean['fc_threshold'] ) );
		// Plan Q8: without Mux API access the length is the viewer's browser's, and the page says so.
		$this->assertStringContainsString( 'Without Mux API access, the video’s length comes from the viewer’s browser, so this is weaker.', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_completion_measure_warns_when_the_progress_table_is_missing(): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.0.0' );
		$warning = 'The progress table is missing, so lessons in seconds mode can’t be completed.';
		$options = array( 'cueflag_settings' => array( 'fc_completion' => 'seconds' ) );
		Functions\when( 'get_option' )->alias( static function ( $key, $default = false ) use ( &$options ) {
			return $options[ $key ] ?? $default;
		} );
		$html = $this->print_page( 'lessons' );
		$this->assertStringContainsString( $warning, $html );
		// Under the completion measure's field, in its row.
		$this->assertGreaterThan( strpos( $html, 'id="cueflag-fc-threshold"' ), strpos( $html, $warning ) );
		$this->assertLessThan( strpos( $html, '</tr>', (int) strpos( $html, 'id="cueflag-fc-threshold"' ) ), strpos( $html, $warning ) );
		$options['cueflag_db_version'] = '2';
		$this->assertStringNotContainsString( $warning, $this->print_page( 'lessons' ) );
	}

	public function test_every_checkbox_is_preceded_by_a_hidden_zero(): void {
		$html = $this->page();
		preg_match_all( '#<input type="checkbox" name="cueflag_settings\[(\w+)\]"#', $html, $m );
		$boxes = array_diff( $m[1], array( 'accent_clear' ) );
		$this->assertSame( array( 'captions_default', 'pause_others', 'resume', 'remember', 'sticky', 'back_to_start', 'search', 'transcript_below', 'time_stamp', 'video_details', 'upload_mp4', 'upload_captions', 'embed_thumbnails', 'history', 'mux_data', 'mux_data_cookies', 'mux_data_consent' ), array_values( $boxes ) );
		foreach ( $boxes as $key ) {
			$this->assertStringContainsString( '<input type="hidden" name="cueflag_settings[' . $key . ']" value="0"><label><input type="checkbox" name="cueflag_settings[' . $key . ']"', $html, $key );
		}
	}

	/**
	 * What a browser posts from the page: each hidden input first, a checked box over it, a select's
	 * selected option, a colour input's value.
	 */
	private function post_from( string $html ): array {
		$post = array();
		preg_match_all( '#<input type="hidden" name="cueflag_settings\[(\w+)\]" value="([^"]*)">#', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $h ) {
			$post[ $h[1] ] = $h[2];
		}
		preg_match_all( '#<input\b[^>]*name="cueflag_settings\[(\w+)\]"[^>]*>#', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $in ) {
			if ( str_contains( $in[0], 'type="hidden"' ) ) {
				continue;
			}
			if ( str_contains( $in[0], 'type="checkbox"' ) ) {
				if ( str_contains( $in[0], 'checked' ) ) {
					$post[ $in[1] ] = '1';
				}
			} elseif ( preg_match( '#value="([^"]*)"#', $in[0], $v ) ) {
				$post[ $in[1] ] = $v[1];
			}
		}
		preg_match_all( '#<select\b[^>]*name="cueflag_settings\[(\w+)\]"[^>]*>(.*?)</select>#s', $html, $m, PREG_SET_ORDER );
		foreach ( $m as $sel ) {
			preg_match( '#<option value="([^"]*)" selected=\'selected\'#', $sel[2], $o );
			$post[ $sel[1] ] = $o[1] ?? '';
		}
		return $post;
	}

	public function test_saving_the_full_form_with_defaults_keeps_search_and_the_transcript_on(): void {
		$post  = $this->post_from( $this->page() );
		$clean = Settings::sanitize( $post );
		$this->assertTrue( $clean['search'] );
		$this->assertTrue( $clean['transcript_below'] );
		$this->assertTrue( $clean['time_stamp'] );
		$this->assertSame( Settings::defaults(), $clean );
	}

	public function test_the_video_fields_row_lists_post_types_only_with_acf(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'With Advanced Custom Fields active', $html );
		$this->assertStringNotContainsString( '[acf_post_types]', $html ); // so saving keeps the stored ones

		\Cueflag\Integrations\Acf::$active = true;
		$type = static fn( string $name, string $label ) => (object) array( 'name' => $name, 'labels' => (object) array( 'name' => $label ) );
		Functions\expect( 'get_post_types' )->once()->with( array( 'show_ui' => true, 'show_in_rest' => true ), 'objects' )
			->andReturn( array( $type( 'talk', 'Talks <b>' ), $type( 'page', 'Pages' ), $type( 'attachment', 'Media' ), $type( 'wp_block', 'Patterns' ), $type( 'kadence_element', 'Elements' ) ) );
		Functions\when( 'is_post_type_viewable' )->alias( static fn( $t ) => 'wp_block' !== $t->name );
		Functions\when( 'post_type_supports' )->alias( static fn( $name, $what ) => 'editor' === $what && 'attachment' !== $name );
		$html = $this->page( array( 'acf_post_types' => array( 'talk', 'gone' ) ) );
		preg_match_all( '#<input type="(\w+)" name="cueflag_settings\[acf_post_types\]\[\]" value="([^"]*)"( checked)?#', $html, $m, PREG_SET_ORDER );
		$this->assertSame(
			array( array( 'hidden', '', false ), array( 'checkbox', 'talk', true ), array( 'checkbox', 'page', false ), array( 'checkbox', 'gone', true ) ),
			array_map( static fn( $i ) => array( $i[1], $i[2], isset( $i[3] ) ), $m )
		);
		$this->assertStringContainsString( 'Talks &lt;b&gt;', $html );
		$this->assertStringContainsString( '(not available now) <code>gone</code>', $html );
	}

	public function test_saving_the_full_form_round_trips_every_non_default_setting(): void {
		$saved = array(
			'accent_color'     => '#e8611a',
			'captions_default' => false,
			'back_to_start'    => false,
			'pause_others'     => false,
			'mux_data'         => false,
			'mux_data_cookies' => true,
			'time_stamp'       => false,
			'search'           => false,
			'transcript_below' => false,
			'fc_require_end'   => true, // not on the form without FluentCommunity: kept as stored
			'fc_auto_complete' => true,
			'resume'           => false,
			'sticky'           => false,
			'mux_data_consent' => true,
			'upload_mp4'       => true,
			'upload_captions'  => true,
			'remember'         => false,
			'embed_thumbnails' => false,
			'history'          => false,
			'video_details'    => false,
			'fc_completion'    => 'playhead', // likewise
			'fc_threshold'     => 70,
			'title_display'    => 'custom',
			'transcript_load'  => 'eager',
			'captions_language' => 'es',
			'upload_policy'    => 'public', // signed needs a signing key: see the next tests
			'upload_quality'   => 'plus',
			'upload_max_gb'    => 25,
			'bunny_zone'       => 'vz-1a2b3c4d-567',
			'bunny_library'    => '123456',
			'upload_service'   => 'bunny',
			'acf_post_types'   => array(), // not on the form without ACF: see the next test
			'progress_keep'    => 12,
			'signed_role'      => 'administrator',
		);
		$post = $this->post_from( $this->page( $saved ) );
		// sanitize() reads the stored option for absent keys: store the defaults, so only what was posted can explain the result.
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? Settings::defaults() : $default );
		$this->assertCount( 29, $post ); // every setting; the accent's "skin default" box is unticked, so absent
		$this->assertSame( $saved, Settings::sanitize( $post ) );
		// A saved empty accent comes back empty.
		$post = $this->post_from( $this->page( array( 'accent_color' => '' ) ) );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'accent_color' => '#e8611a' ) : $default );
		$this->assertSame( '', Settings::sanitize( $post )['accent_color'] );
	}

	/** @return array<string, array{0: string, 1: list<string>}> each tab and the settings its form holds */
	public static function tab_settings(): array {
		return array(
			'player'    => array( 'player', array( 'accent_color', 'title_display', 'captions_default', 'pause_others', 'resume', 'remember', 'sticky', 'back_to_start' ) ),
			'progress'  => array( 'progress', array( 'history', 'progress_keep' ) ),
			'search'    => array( 'search', array( 'search', 'transcript_below', 'transcript_load', 'time_stamp', 'video_details' ) ),
			'mux'       => array( 'mux', array( 'signed_role', 'upload_policy', 'upload_quality', 'upload_mp4', 'upload_captions', 'upload_max_gb', 'captions_language', 'acf_post_types' ) ),
			'sources'   => array( 'sources', array( 'embed_thumbnails', 'bunny_zone', 'bunny_library', 'upload_service' ) ),
			'lessons'   => array( 'lessons', array( 'fc_require_end', 'fc_auto_complete', 'fc_completion', 'fc_threshold' ) ),
			'analytics' => array( 'analytics', array( 'mux_data', 'mux_data_cookies', 'mux_data_consent' ) ),
		);
	}

	/** Every setting, away from its default. */
	private const CHANGED = array(
		'accent_color' => '#e8611a', 'captions_default' => false, 'back_to_start' => false, 'pause_others' => false, 'mux_data' => false, 'mux_data_cookies' => true,
		'time_stamp' => false, 'search' => false, 'transcript_below' => false, 'fc_require_end' => false, 'fc_auto_complete' => false, 'resume' => false, 'sticky' => false, 'remember' => false, 'embed_thumbnails' => false, 'history' => false, 'video_details' => false, 'progress_keep' => 6,
		'mux_data_consent' => true, 'upload_mp4' => true, 'upload_captions' => true, 'fc_completion' => 'seconds', 'fc_threshold' => 40, 'title_display' => 'custom',
		'transcript_load' => 'eager', 'captions_language' => 'es', 'upload_policy' => 'signed', 'upload_quality' => 'plus', 'upload_max_gb' => 25, 'acf_post_types' => array( 'talk' ), 'bunny_zone' => 'vz-1',
		'bunny_library' => '7', 'upload_service' => 'bunny', 'signed_role' => 'author',
	);

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'tab_settings' )]
	public function test_each_tab_saves_its_own_settings_and_leaves_every_other_as_stored( string $tab, array $keys ): void {
		define( 'FLUENT_COMMUNITY_PLUGIN_VERSION', '2.0.0' );
		\Cueflag\Integrations\Acf::$active = true;
		Functions\when( 'get_post_types' )->justReturn( array( (object) array( 'name' => 'talk', 'labels' => (object) array( 'name' => 'Talks' ) ) ) );
		Functions\when( 'is_post_type_viewable' )->justReturn( true );
		Functions\when( 'post_type_supports' )->justReturn( true );
		[ $pem ] = self::throwaway();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( self::KID, Signer::parse_key( $pem ) ) );
		$this->assertEqualsCanonicalizing( array_keys( Settings::defaults() ), array_keys( self::CHANGED ) );

		// What's posted: this tab as a site with the defaults shows it, and no box ticked for the video fields.
		$html   = $this->page( Settings::defaults(), $tab );
		$posted = $this->post_from( $html );
		if ( str_contains( $html, 'name="cueflag_settings[acf_post_types][]" value=""' ) ) {
			$posted['acf_post_types'] = array( '' );
		}
		unset( $posted['accent_clear'] );
		$this->assertEqualsCanonicalizing( $keys, array_keys( $posted ), 'the form holds these settings and no others' );

		// Saved over a site where everything was changed: this tab's go to what it posted, the rest stay.
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? self::CHANGED : $default );
		$saved = Settings::sanitize( $posted );
		foreach ( Settings::defaults() as $key => $default ) {
			$expected = in_array( $key, $keys, true ) ? ( 'accent_color' === $key ? '#000000' : $default ) : self::CHANGED[ $key ];
			$this->assertSame( $expected, $saved[ $key ], $key );
		}
	}

	public function test_every_setting_is_on_exactly_one_tab(): void {
		$keys = array_merge( ...array_column( self::tab_settings(), 1 ) );
		$this->assertEqualsCanonicalizing( array_keys( Settings::defaults() ), $keys );
	}

	public function test_the_tabs_are_links_and_the_open_one_is_marked(): void {
		$html = $this->page( array(), 'mux' );
		$this->assertSame( 1, preg_match( '#<nav class="nav-tab-wrapper wp-clearfix" aria-label="Cueflag settings">(.*?)</nav>#', $html, $m ) );
		preg_match_all( '#<a href="https://example.test/wp-admin/options-general.php\?page=cueflag([^"]*)" class="nav-tab( nav-tab-active)?"( aria-current="page")?>([^<]*)</a>#', $m[1], $links, PREG_SET_ORDER );
		$this->assertSame( array( 'Player', 'Search and transcripts', 'Mux and uploads', 'Other sources', 'Progress', 'Analytics', 'Help' ), array_column( $links, 4 ) );
		$this->assertSame( array( '', 'search', 'mux', 'sources', 'progress', 'analytics', 'help' ), array_map( static fn( $l ) => (string) preg_replace( '/^.*tab=/', '', $l[1] ), $links ) );
		$this->assertSame( array( false, false, true, false, false, false, false ), array_map( static fn( $l ) => '' !== $l[2] && '' !== $l[3], $links ) );
	}

	public function test_an_unknown_tab_is_the_first_and_is_never_printed(): void {
		$player = $this->page( array(), 'player' );
		$this->assertStringContainsString( 'id="cueflag-accent"', $player );
		foreach ( array( 'nope"><script>', 'lessons', '' ) as $tab ) { // no Lessons tab without FluentCommunity
			$this->assertSame( $player, $this->page( array(), $tab ), $tab );
		}
		$_GET['tab'] = array( 'mux' );
		ob_start();
		Admin::page();
		$this->assertSame( $player, (string) ob_get_clean() );
		unset( $_GET['tab'] );
		ob_start();
		Admin::page();
		$this->assertSame( $player, (string) ob_get_clean() );
	}

	public function test_help_has_no_form_and_only_player_prints_the_color_script(): void {
		$help = $this->page( array(), 'help' );
		$this->assertStringNotContainsString( '<form', $help );
		$this->assertStringNotContainsString( 'type="submit"', $help );
		$this->assertStringContainsString( '<th scope="row"><code>cueflag_token_ttl</code></th>', $help );
		foreach ( self::TABS as $tab ) {
			$this->assertSame( in_array( $tab, array( 'player', 'lessons' ), true ), str_contains( $this->page( array(), $tab ), 'cueflag-accent-clear").checked' ), $tab ); // Lessons shows Player here
		}
	}

	public function test_a_phase_0_form_post_cannot_turn_search_off(): void {
		$clean = Settings::sanitize( array( 'accent_color' => '#e8611a', 'captions_default' => '1', 'back_to_start' => '1', 'pause_others' => '1', 'mux_data' => '1', 'mux_data_cookies' => '0', 'title_display' => 'hide' ) );
		$this->assertTrue( $clean['search'] );
		$this->assertTrue( $clean['transcript_below'] );
		$this->assertSame( 'open', $clean['transcript_load'] );
	}

	public function test_sanitize_round_trips_the_transcript_controls(): void {
		$clean = Settings::sanitize( array( 'search' => '0', 'transcript_below' => '0', 'transcript_load' => 'visible' ) );
		$this->assertSame( array( false, false, 'visible' ), array( $clean['search'], $clean['transcript_below'], $clean['transcript_load'] ) );
		$this->assertSame( $clean, Settings::sanitize( $clean ) );
		$this->assertSame( 'open', Settings::sanitize( array( 'transcript_load' => '<script>' ) )['transcript_load'] ); // allow-listed
	}

	public function test_title_select_offers_the_three_modes(): void {
		$html = $this->page( array( 'title_display' => 'custom' ) );
		$this->assertNotSame( '', $this->field( $html, 'title_display', 'select' ) );
		preg_match( '#<select id="cueflag-title-display".*?</select>#s', $html, $sel );
		preg_match_all( '#<option value="([^"]*)"([^>]*)>#', $sel[0], $m );
		$this->assertSame( array( 'hide', 'mux', 'custom' ), $m[1] );
		$this->assertSame( array( '', '', " selected='selected'" ), $m[2] );
		$this->assertStringContainsString( 'falls back to the Mux title', $html );
	}

	public function test_notes_the_constant_and_filters(): void {
		$html = $this->page();
		foreach ( array( 'CUEFLAG_MUX_DATA_ENV_KEY', 'wp-config.php', 'cueflag_resolve_media', 'cueflag_mux_data_enabled', 'cueflag_mux_viewer_id', 'cueflag_can_view', 'cueflag_transparent_shortcodes', 'cueflag_caption_providers', 'cueflag_ref_ttl', 'cueflag_fetch_parallel', 'cueflag_ref_rotation' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_every_label_is_escaped(): void {
		// Make every translation carry markup: none of it may reach the page unescaped.
		$mark = static fn( $t ) => $t . '<b>"x"</b>';
		Functions\when( '__' )->alias( $mark );
		Functions\when( 'esc_html__' )->alias( static fn( $t ) => htmlspecialchars( $mark( $t ), ENT_QUOTES ) );
		Functions\when( 'esc_attr__' )->alias( static fn( $t ) => htmlspecialchars( $mark( $t ), ENT_QUOTES ) );
		Functions\when( 'esc_html_e' )->alias( static function ( $t ) use ( $mark ) {
			echo htmlspecialchars( $mark( $t ), ENT_QUOTES );
		} );
		$html = $this->page();
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( '&lt;b&gt;', $html );
	}

	/** The "Signed playback" row. */
	private static function signing_row( string $html ): string {
		return preg_match( '#<tr><th scope="row">Signed playback</th>.*?</tr>#s', $html, $m ) ? $m[0] : '';
	}

	/** The page holds nothing of the key: not its PEM, its base64, its body, or the full key ID. */
	private function assert_no_key( string $html, string $pem ): void {
		$body = (string) preg_replace( '/-----[^-]+-----|\s+/', '', $pem );
		$this->assertFalse( str_contains( $html, $pem ), 'the page holds the PEM' );
		$this->assertFalse( str_contains( $html, base64_encode( $pem ) ), 'the page holds the base64 key' );
		$this->assertFalse( str_contains( $html, substr( $body, 0, 48 ) ), 'the page holds part of the key' );
		$this->assertFalse( str_contains( $html, substr( base64_encode( $pem ), 0, 48 ) ), 'the page holds part of the base64 key' );
		$this->assertFalse( str_contains( $html, 'PRIVATE KEY' ), 'the page holds a PEM header' );
		$this->assertFalse( str_contains( $html, self::KID ), 'the page holds the full key ID' );
		$this->assertFalse( str_contains( $html, substr( self::KID, 0, -4 ) ), 'the page holds more than the key ID\'s last four' );
	}

	public function test_signed_playback_without_the_constants_says_how_to_add_them(): void {
		$html = $this->page();
		$row  = self::signing_row( $html );
		$this->assertNotSame( '', $row );
		$this->assertStringContainsString( 'Not set up. To play signed Mux videos, add your Mux signing key to wp-config.php (recommended):', $row );
		$this->assertStringContainsString( '<pre>', $row );
		$this->assertStringContainsString( 'CUEFLAG_MUX_SIGNING_KEY_ID', $row );
		$this->assertStringContainsString( 'CUEFLAG_MUX_SIGNING_KEY&#039;, &#039;…&#039;', $row );
		$this->assertStringNotContainsString( '<input', $row );
		$this->assertStringNotContainsString( '<textarea', $row );
		$this->assertStringNotContainsString( 'Ready', $row );
		// Inside the Mux tab's first table.
		$html = $this->page( array(), 'mux' );
		$this->assertLessThan( strpos( $html, '</table>' ), strpos( $html, $row ) );
	}

	public function test_signed_playback_from_a_plugin_shows_the_key_id_s_last_four_only(): void {
		[ $pem ] = self::throwaway();
		$signer  = new Signer( self::KID, Signer::parse_key( $pem ) );
		Filters\expectApplied( 'cueflag_signer' )->andReturn( $signer );
		$html = $this->page();
		$this->assert_no_key( $html, $pem );
		$row  = self::signing_row( $html );
		$this->assertStringContainsString( 'Ready. Signing key ID ending …QRST, from a plugin', $row );
		$this->assertStringNotContainsString( 'Not set up', $row );
		// Nothing about the key is a form field, so nothing about it is ever submitted.
		$this->assertSame( array(), array_diff( array_keys( $this->post_from( $html ) ), array_keys( Settings::defaults() ), array( 'accent_clear' ) ) );
		$this->assertFalse( str_contains( $html, '<textarea' ), 'the page has a textarea' );
	}

	public function test_a_signer_filter_that_throws_says_so_and_the_page_still_renders(): void {
		Filters\expectApplied( 'cueflag_signer' )->andReturnUsing(
			static function () {
				throw new \RuntimeException( 'vault said: secret path /kv/mux' );
			}
		);
		$log = (string) tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$html   = $this->page();
			$logged = (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
		$row = self::signing_row( $html );
		$this->assertStringContainsString( 'A cueflag_signer callback failed: see the PHP error log.', $row );
		$this->assertStringNotContainsString( 'Ready', $row );
		$this->assertStringNotContainsString( 'Not set up', $row );
		$this->assertStringNotContainsString( 'vault', $html );
		$this->assertStringContainsString( '</table>', $html ); // the rest of the page rendered
		$this->assertSame( 1, substr_count( $logged, 'Cueflag: playback tokens could not be issued (RuntimeException)' ) );
		$this->assertStringNotContainsString( 'vault', $logged );
	}

	public function test_signed_playback_row_is_escaped(): void {
		[ $pem ] = self::throwaway();
		Filters\expectApplied( 'cueflag_signer' )->andReturn( new Signer( self::KID, Signer::parse_key( $pem ) ) );
		Functions\when( '__' )->alias( static fn( $t ) => $t . '<b>' );
		Functions\when( 'esc_html__' )->alias( static fn( $t ) => htmlspecialchars( $t . '<b>', ENT_QUOTES ) );
		$html = $this->page();
		$this->assertFalse( str_contains( $html, '<b>' ), 'the page has an unescaped tag' );
		$this->assertTrue( str_contains( $html, 'Signed playback&lt;b&gt;</th>' ), 'the heading is escaped' );
		$this->assertTrue( str_contains( $html, 'from a plugin&lt;b&gt;' ), 'the source is escaped' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signed_playback_with_the_constants_is_ready(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', base64_encode( $pem ) );
		$html = $this->page();
		$this->assert_no_key( $html, $pem );
		$this->assertStringContainsString( 'Ready. Signing key ID ending …QRST, from wp-config.php', self::signing_row( $html ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signed_playback_with_an_unusable_key_says_so(): void {
		[ $pem, $public ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		define( 'CUEFLAG_MUX_SIGNING_KEY', base64_encode( $public ) );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_key( $html, $pem );
		$row  = self::signing_row( $html );
		$this->assertStringContainsString( 'The key in CUEFLAG_MUX_SIGNING_KEY can’t be used. Paste the base64 private key exactly as Mux gave it.', $row );
		$this->assertStringNotContainsString( 'Ready', $row );
		$this->assertFalse( str_contains( $html, base64_encode( $public ) ), 'the page holds the configured value' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signed_playback_with_only_the_key_says_the_key_id_is_missing(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY', base64_encode( $pem ) );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_key( $html, $pem );
		$row  = self::signing_row( $html );
		$this->assertStringContainsString( 'CUEFLAG_MUX_SIGNING_KEY_ID is missing from wp-config.php. Add the signing key’s ID from Mux, letters and digits.', $row );
		$this->assertStringNotContainsString( 'can’t be used', $row );
		$this->assertStringNotContainsString( 'Ready', $row );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signed_playback_with_only_the_key_id_says_the_key_is_missing(): void {
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', self::KID );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$row  = self::signing_row( $html );
		$this->assertStringContainsString( 'CUEFLAG_MUX_SIGNING_KEY is missing from wp-config.php. Add the base64 private key exactly as Mux gave it.', $row );
		$this->assertStringNotContainsString( 'can’t be used', $row );
		$this->assertFalse( str_contains( $html, self::KID ), 'the page holds the full key ID' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_signed_playback_with_an_unusable_key_id_says_so(): void {
		[ $pem ] = self::throwaway();
		define( 'CUEFLAG_MUX_SIGNING_KEY_ID', 'not/a-kid' );
		define( 'CUEFLAG_MUX_SIGNING_KEY', base64_encode( $pem ) );
		ini_set( 'error_log', '/dev/null' );
		$html = $this->page();
		$this->assert_no_key( $html, $pem );
		$row  = self::signing_row( $html );
		$this->assertStringContainsString( 'The key ID in CUEFLAG_MUX_SIGNING_KEY_ID can’t be used. It’s the signing key’s ID from Mux, letters and digits.', $row );
		$this->assertFalse( str_contains( $html, 'not/a-kid' ), 'the page holds the configured key ID' );
	}

	private function notice( string $screen ): string {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $screen ) );
		ob_start();
		Admin::missing_build_notice();
		return (string) ob_get_clean();
	}

	public function test_a_missing_build_is_flagged_on_the_plugins_and_settings_screens(): void {
		\Cueflag\Assets::reset( sys_get_temp_dir() . '/cueflag-no-such-build/' );
		foreach ( array( 'plugins', 'settings_page_cueflag' ) as $screen ) {
			$html = $this->notice( $screen );
			$this->assertStringContainsString( 'class="notice notice-error"', $html, $screen );
			$this->assertStringContainsString( 'Cueflag: the player’s built files are missing (assets/build). Reinstall the plugin from its release zip.', $html );
		}
		$this->assertSame( '', $this->notice( 'dashboard' ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( '', $this->notice( 'plugins' ) );
	}

	public function test_no_notice_with_the_build_in_place(): void {
		$this->assertSame( '', $this->notice( 'plugins' ) );
	}

	// ---- write access (captions upload, Task 6) ------------------------------------------------

	/** @var array<string, mixed> */
	private array $store = array();
	/** @var list<string> */
	private array $requests = array();

	protected function tearDown(): void {
		unset( $_GET['cueflag_notice'], $_GET['tab'], $_GET['settings-updated'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Admin::$stop               = null;
		parent::tearDown();
	}

	/** Transients that keep what they're given, and a Mux that answers the probe with $status. */
	private function with_mux( string $cached = '', int $status = 404 ): void {
		$this->store    = '' === $cached ? array() : array( $this->access_key() => $cached );
		$this->requests = array();
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( new \Cueflag\Mux\Credentials( self::MUX_ID, self::MUX_SECRET ) );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->store[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->store[ $k ] );
				return true;
			}
		);
		Functions\when( 'wp_remote_request' )->alias(
			function ( $url, $args = array() ) use ( $status ) {
				$this->requests[] = ( $args['method'] ?? 'GET' ) . ' ' . $url;
				return array( 'response' => array( 'code' => $status ), 'body' => '{}', 'headers' => array() );
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => is_array( $r ) ? $r['response']['code'] : '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => is_array( $r ) ? $r['body'] : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $h ) => '' );
	}

	private function access_key(): string {
		return 'cueflag_mux_' . ( new \Cueflag\Mux\Credentials( self::MUX_ID, self::MUX_SECRET ) )->environment() . '__write';
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function accesses(): array {
		return array(
			'yes'     => array( 'yes', 'Read and Write: captions can be added and videos uploaded from the block editor.' ),
			'no'      => array( 'no', 'Read only: replace the token with a Read and Write one to add captions or upload video from WordPress.' ),
			'unknown' => array( '', 'Couldn’t tell yet.' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'accesses' )]
	public function test_the_mux_api_row_says_what_the_token_may_do_from_the_cache_alone( string $cached, string $text ): void {
		$this->with_mux( $cached );
		$html = $this->page();
		$row  = self::mux_row( $html );
		$this->assertStringContainsString( 'Configured (token …0001', $row );
		$this->assertStringContainsString( $text, $row );
		foreach ( self::accesses() as $other ) {
			$this->assertSame( $other[1] === $text, str_contains( $row, $other[1] ) );
		}
		$this->assertSame( array(), $this->requests, 'showing the page never asks Mux' );
		$this->assertSame( '' === $cached ? array() : array( $this->access_key() => $cached ), $this->store, 'nor learns anything' );
		$this->assert_no_token( $html );
	}

	public function test_the_check_again_button_posts_its_own_form_outside_the_settings_form(): void {
		$this->with_mux( 'yes' );
		$html = $this->page();
		$row  = self::mux_row( $html );
		$this->assertMatchesRegularExpression( '#<button type="submit" form="cueflag-check-access" class="button">Check again</button>#', $row );
		// Its own form, after the settings form closes (forms can't nest), posting to admin-post.php with a nonce.
		$this->assertSame( 1, preg_match( '#</form>\s*<form id="cueflag-check-access" method="post" action="https://example.test/wp-admin/admin-post.php">(.*?)</form>#s', $html, $m ) );
		$this->assertStringContainsString( '<input type="hidden" name="action" value="cueflag_check_write_access">', $m[1] );
		$this->assertStringContainsString( 'name="_wpnonce" value="nonce-for-cueflag_check_write_access"', $m[1] );
		$this->assertSame( 1, substr_count( $html, 'id="cueflag-check-access"' ) );
	}

	public function test_without_credentials_there_is_no_access_line_or_button(): void {
		$html = $this->page();
		$this->assertStringNotContainsString( 'Check again', $html );
		$this->assertStringNotContainsString( 'cueflag-check-access', $html );
		$this->assertStringNotContainsString( 'Read and Write: captions', $html );
		$this->assertStringNotContainsString( 'Couldn’t tell', $html );
	}

	public function test_a_checked_notice_is_one_fixed_line(): void {
		$this->with_mux( 'no' );
		$this->assertStringNotContainsString( 'Checked with Mux', $this->page() );
		$_GET['cueflag_notice'] = 'access_checked';
		$this->assertStringContainsString( '<p id="cueflag-access-result" role="status" style="border-inline-start:4px solid #72aee6;background:#fff;padding:8px 12px">Checked with Mux. The answer is kept for 12 hours.</p>', $this->page() );
		$_GET['cueflag_notice'] = 'access_unknown';
		$this->assertStringContainsString( 'background:#fff;padding:8px 12px">Mux didn’t give a clear answer. Try again in a few minutes.</p>', $this->page() );
		$this->assertStringNotContainsString( 'Checked with Mux', $this->page() );
		$_GET['settings-updated'] = 'true'; // a save comes back to the address it was made from
		$this->assertStringNotContainsString( 'clear answer', $this->page() );
		unset( $_GET['settings-updated'] );
		$_GET['cueflag_notice'] = '<script>alert(1)</script>';
		$html                   = $this->page();
		$this->assertStringNotContainsString( 'Checked with Mux', $html );
		$this->assertStringNotContainsString( 'alert(1)', $html );
	}

	public function test_the_default_captions_language_is_a_field_that_round_trips(): void {
		$html  = $this->page( array( 'captions_language' => 'pt-BR' ) );
		$field = $this->field( $html, 'captions_language' );
		$this->assertStringContainsString( 'type="text"', $field );
		$this->assertStringContainsString( 'value="pt-BR"', $field );
		$this->assertStringContainsString( 'for="cueflag-captions-language">Default captions language</label>', $html );
		$this->assertStringContainsString( 'for example en or pt-BR', $html );
		$this->assertSame( 'pt-BR', $this->post_from( $html )['captions_language'] );
		// The site's language when nothing is saved.
		$this->assertStringContainsString( 'value="en"', $this->field( $this->page(), 'captions_language' ) );
	}

	public function test_the_minimum_role_for_signed_videos_is_a_menu_beside_signed_playback(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'for="cueflag-signed-role">Minimum role for signed videos</label>', $html );
		$this->assertStringContainsString( '<option value="editor" selected=\'selected\'>Editor</option>', $html );
		$this->assertSame( array_keys( Settings::SIGNED_ROLES ), array_keys( Admin::roles() ), 'every role has a name' );
		foreach ( Admin::roles() as $role => $name ) {
			$this->assertMatchesRegularExpression( "#<option value=\"$role\"[^>]*>$name</option>#", $html );
		}
		$this->assertLessThan( strpos( $html, 'id="cueflag-signed-role"' ), strpos( $html, '>Signed playback<' ) );
		$this->assertLessThan( strpos( $html, '<h2>Uploads and captions</h2>' ), strpos( $html, 'id="cueflag-signed-role"' ) );
		$this->assertSame( 'administrator', $this->post_from( $this->page( array( 'signed_role' => 'administrator' ) ) )['signed_role'] );
	}

	public function test_the_upload_section_has_its_five_controls(): void {
		$html = $this->page( array( 'upload_quality' => 'plus', 'upload_mp4' => true, 'upload_max_gb' => 25 ) );
		$this->assertStringContainsString( 'It needs a Read and Write token', $html );
		$this->assertLessThan( strpos( $html, '<h2>Uploads and captions</h2>' ), strpos( $html, '>Mux API<' ), 'under the Mux API row' );
		$this->assertStringContainsString( 'for="cueflag-upload-policy">Playback for uploaded videos</label>', $html );
		$this->assertStringContainsString( '<option value="public" selected=\'selected\'>Public</option>', $html );
		$this->assertStringContainsString( '<option value="plus" selected=\'selected\'>Plus</option>', $html );
		$this->assertStringContainsString( 'Ask Mux for an MP4 copy', $html );
		$this->assertStringContainsString( 'Ask Mux to generate captions', $html );
		$this->assertMatchesRegularExpression( '#name="cueflag_settings\[upload_mp4\]" value="1" checked#', $html );
		$this->assertDoesNotMatchRegularExpression( '#name="cueflag_settings\[upload_captions\]" value="1" checked#', $html );
		$max = $this->field( $html, 'upload_max_gb' );
		$this->assertStringContainsString( 'type="number"', $max );
		$this->assertStringContainsString( 'value="25"', $max );
		$this->assertStringContainsString( 'min="1" max="1000"', $max );
		$this->assertSame( '25', $this->post_from( $html )['upload_max_gb'] );
		$this->assertSame( 'plus', $this->post_from( $html )['upload_quality'] );
	}

	public function test_signed_is_disabled_without_a_signing_key_and_offered_with_one(): void {
		Signer::reset();
		Filters\expectApplied( 'cueflag_signer' )->once()->andReturn( null );
		$html = $this->page();
		$this->assertStringContainsString( '<option value="signed" disabled>Signed</option>', $html );
		$this->assertStringContainsString( 'Needs a signing key (see Signed playback).', $html );
		Signer::reset();
		[ $pem ] = self::throwaway();
		Filters\expectApplied( 'cueflag_signer' )->once()->andReturn( new Signer( self::KID, Signer::parse_key( $pem ) ) );
		$html = $this->page( array( 'upload_policy' => 'signed' ) );
		$this->assertStringContainsString( '<option value="signed" selected=\'selected\'>Signed</option>', $html );
		$this->assertStringNotContainsString( 'Needs a signing key (see Signed playback).', $html );
		$this->assertSame( 'signed', $this->post_from( $html )['upload_policy'] );
	}

	/** Runs the handler; returns the redirect it ended with, or the wp_die it stopped at. */
	private function check( string $method = 'POST', bool $can = true, bool $nonce = true ): string {
		$_SERVER['REQUEST_METHOD'] = $method;
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $can && 'manage_options' === $cap );
		Functions\when( 'check_admin_referer' )->alias(
			static function ( $action ) use ( $nonce ) {
				if ( ! $nonce || 'cueflag_check_write_access' !== $action ) {
					throw new \RuntimeException( 'died: nonce' );
				}
				return 1;
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function ( $message = '', $title = '', $args = array() ) {
				throw new \RuntimeException( 'died: ' . ( $args['response'] ?? 0 ) );
			}
		);
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $url ) => $url . '&' . $k . '=' . $v );
		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( &$redirect ) {
				$redirect = $url;
				return true;
			}
		);
		Admin::$stop = static function (): void {
			throw new \RuntimeException( 'exit' );
		};
		try {
			Admin::check_write_access();
		} catch ( \RuntimeException $e ) {
			return 'exit' === $e->getMessage() ? $redirect : $e->getMessage();
		}
		return 'returned';
	}

	public function test_check_again_forgets_asks_mux_once_and_redirects_with_the_fixed_notice(): void {
		$this->with_mux( 'yes', 403 );
		$this->assertSame( 'https://example.test/wp-admin/options-general.php?page=cueflag&tab=mux&cueflag_notice=access_checked', $this->check() );
		$this->assertCount( 1, $this->requests );
		$this->assertStringStartsWith( 'POST https://api.mux.com/video/v1/assets/', $this->requests[0] );
		$this->assertSame( 'no', $this->store[ $this->access_key() ], 'the cached yes was forgotten, then the answer learned' );
		$this->assertSame( 'no', \Cueflag\Mux\Client::known_write_access() );
		$this->with_mux( 'no', 404 );
		$this->assertStringEndsWith( 'cueflag_notice=access_checked', $this->check() );
	}

	public function test_check_again_that_cant_tell_still_redirects(): void {
		$this->with_mux( 'yes', 500 );
		$this->assertStringEndsWith( 'cueflag_notice=access_unknown', $this->check() );
		$this->assertSame( 'unknown', \Cueflag\Mux\Client::known_write_access() );
	}

	/** @return array<string, array{0: string, 1: bool, 2: bool, 3: string}> */
	public static function refusals(): array {
		return array(
			'a GET'                => array( 'GET', true, true, 'died: 405' ),
			'a HEAD'               => array( 'HEAD', true, true, 'died: 405' ),
			'without the capability' => array( 'POST', false, true, 'died: 403' ),
			'a bad nonce'          => array( 'POST', true, false, 'died: nonce' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'refusals' )]
	public function test_check_again_refuses_and_asks_nothing( string $method, bool $can, bool $nonce, string $died ): void {
		$this->with_mux( 'yes' );
		$this->assertSame( $died, $this->check( $method, $can, $nonce ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'yes', $this->store[ $this->access_key() ], 'and forgets nothing' );
	}

	public function test_the_handler_is_hooked_for_logged_in_admin_post(): void {
		$boot = file_get_contents( CUEFLAG_DIR . 'includes/Plugin.php' );
		$this->assertStringContainsString( "add_action( 'admin_post_cueflag_check_write_access', array( Admin::class, 'check_write_access' ) );", $boot );
		$this->assertStringNotContainsString( 'admin_post_nopriv_cueflag', $boot );
	}
}
