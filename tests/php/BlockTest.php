<?php
namespace Cueflag\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Render;
use PHPUnit\Framework\Attributes\DataProvider;

final class BlockTest extends TestCase {
	private const DIR = CUEFLAG_DIR . 'blocks/player/';

	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
	}

	public function test_every_attribute_maps_to_its_render_arg(): void {
		$args = Block::args( array(
			'playbackId'     => 'SiHX00Vwg02X',
			'poster'         => 'https://x.test/p.jpg',
			'title'          => 'Bulletproof Backups',
			'titleDisplay'   => 'custom',
			'chapters'       => "0:00 Introduction\n3:41 What to &lt;Backup&gt;",
			'captions'       => 'off',
			'backToStart'    => 'on',
			'pauseOthers'    => '',
			'muxData'        => 'off',
			'muxDataCookies' => 'off',
			'muxDataConsent' => 'on',
			'playerId'       => 'replay-650',
			'transcript'      => 'captions',
			'captionsFile'    => 'https://x.test/c.vtt',
			'transcriptBelow' => 'off',
			'transcriptLoad'  => 'eager',
			'search'          => 'on',
			'completion'      => 'off',
			'resume'          => 'off',
			'sticky'          => 'on',
			'completionMode'  => 'seconds',
			'completionThreshold' => '80',
			'signed'          => 'on',
			'mode'            => 'live',
			'autoplay'        => 'on',
			'loop'            => 'on',
			'fields'          => array( 'playbackId' => 'video', 'captionsFile' => 'vtt', 'poster' => 'post:featured_image', 'mode' => 'x', 'playback_id' => 'x', 'title' => array( 'x' ), 'chapters' => '_x' ),
		) );
		$this->assertSame( array(
			'playback_id'      => 'SiHX00Vwg02X',
			'poster'           => 'https://x.test/p.jpg',
			'title'            => 'Bulletproof Backups',
			'title_display'    => 'custom',
			'chapters'         => array(
				array( 'time' => '0:00', 'title' => 'Introduction' ),
				array( 'time' => '3:41', 'title' => 'What to &lt;Backup&gt;' ), // raw: Render decodes it, once
			),
			'captions_default' => 'off',
			'back_to_start'    => 'on',
			'pause_others'     => '',
			'mux_data'         => 'off',
			'mux_data_cookies' => 'off',
			'mux_data_consent' => 'on',
			'id'               => 'replay-650', // the wrapper's id: a stable anchor
			'transcript'       => 'captions',
			'captions'         => 'https://x.test/c.vtt', // captionsFile; the block's `captions` stays the on-at-start flag
			'transcript_below' => 'off',
			'transcript_load'  => 'eager',
			'search'           => 'on',
			'completion'       => 'off', // read by the FluentCommunity integration; Render ignores it
			'resume'           => 'off',
			'sticky'           => 'on',
			'completion_mode'  => 'seconds',  // read by the FluentCommunity integration (Task 6)
			'completion_threshold' => '80',
			'signed'           => 'on',
			'mode'             => 'live',
			'autoplay'         => 'on',
			'loop'             => 'on',
			'fields'           => array( 'playback_id' => 'video', 'captions' => 'vtt', 'poster' => 'post:featured_image' ),
		), $args );
	}

	public function test_the_transcript_attributes_default_to_empty_strings(): void {
		$args = Block::args( array() );
		foreach ( array( 'transcript', 'captions', 'transcript_below', 'transcript_load', 'search', 'completion', 'mux_data_consent', 'resume', 'sticky', 'completion_mode', 'completion_threshold', 'signed', 'mode' ) as $key ) {
			$this->assertSame( '', $args[ $key ], $key );
		}
		$args = Block::args( array( 'transcript' => array( 'x' ), 'captionsFile' => 7, 'search' => null, 'transcriptLoad' => '' ) );
		$this->assertSame( array( '', '7', '', '' ), array( $args['transcript'], $args['captions'], $args['search'], $args['transcript_load'] ) ); // an int is a scalar: "7" is a media ID
	}

	public function test_the_completion_control_is_in_the_lesson_completion_panel(): void {
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		$this->assertStringContainsString( "__( 'Counts toward lesson completion', 'cueflag' )", $js );
		$this->assertStringContainsString( "__( 'In a FluentCommunity lesson: it can be completed only once this video has been watched.', 'cueflag' )", $js );
		$this->assertGreaterThan( strpos( $js, "title: __( 'Lesson completion', 'cueflag' )" ), strpos( $js, "'Counts toward lesson completion'" ) );
	}

	public function test_the_phase_2_attributes_are_strings_and_fall_back_to_empty(): void {
		$args = Block::args( array( 'resume' => array( 'x' ), 'sticky' => null, 'completionMode' => 5, 'completionThreshold' => 70 ) );
		$this->assertSame( array( '', '', '5', '70' ), array( $args['resume'], $args['sticky'], $args['completion_mode'], $args['completion_threshold'] ) ); // Settings and the integration validate
	}

	public function test_the_phase_2_controls_are_in_editor_js(): void {
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		foreach ( array( "__( 'Resume where the viewer left off', 'cueflag' )", "__( 'Sticky mini player', 'cueflag' )", "__( 'Completion measure', 'cueflag' )", "__( 'Completion threshold (%)', 'cueflag' )" ) as $label ) {
			$this->assertStringContainsString( $label, $js );
		}
		$this->assertStringContainsString( 'Plays to the end: a viewer can skip ahead. Seconds watched: skipping ahead doesn’t count.', $js );
		foreach ( array( 'resume', 'sticky', 'completionMode', 'completionThreshold' ) as $attr ) {
			$this->assertStringContainsString( 'set( { ' . $attr . ': ', $js, $attr );
		}
	}

	public function test_a_block_can_make_a_player_wait_for_consent_but_not_stop_it(): void {
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => false ) );
		$this->assertTrue( \Cueflag\Settings::effective( Block::args( array( 'muxDataConsent' => 'on' ) ) )['mux_data_consent'] );
		$this->assertFalse( \Cueflag\Settings::effective( Block::args( array( 'muxDataConsent' => '' ) ) )['mux_data_consent'] );
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_consent' => true ) );
		$this->assertTrue( \Cueflag\Settings::effective( Block::args( array( 'muxDataConsent' => 'off' ) ) )['mux_data_consent'] );
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		$this->assertStringContainsString( "__( 'Mux Data waits for consent', 'cueflag' )", $js );
		$this->assertStringContainsString( 'set( { muxDataConsent: ', $js );
		$this->assertStringContainsString( "value: 'on'", $js );
	}

	public function test_a_hand_typed_boolean_signed_is_read_like_the_server_does(): void {
		$this->assertSame( 'on', Block::args( array( 'signed' => true ) )['signed'] );
		$this->assertSame( '', Block::args( array( 'signed' => false ) )['signed'] );
		$this->assertSame( 'on', Block::args( array( 'signed' => 'on' ) )['signed'] );
		$this->assertSame( 'sure', Block::args( array( 'signed' => 'sure' ) )['signed'] ); // the Resolver fails closed
	}

	public function test_the_playback_panel_in_editor_js(): void {
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		$this->assertStringContainsString( "title: __( 'Playback', 'cueflag' )", $js );
		$this->assertStringContainsString( "__( 'Stream type', 'cueflag' )", $js );
		$this->assertStringContainsString( "__( 'Signed playback', 'cueflag' )", $js );
		$this->assertStringContainsString( "value: 'live'", $js );
		$this->assertStringContainsString( "signed: v ? 'on' : ''", $js );
	}

	public function test_the_captions_flag_and_the_captions_file_stay_apart(): void {
		$args = Block::args( array( 'captions' => 'on' ) );
		$this->assertSame( 'on', $args['captions_default'] );
		$this->assertSame( '', $args['captions'] );
		$args = Block::args( array( 'captionsFile' => '12' ) );
		$this->assertSame( '', $args['captions_default'] );
		$this->assertSame( '12', $args['captions'] );
	}

	public function test_a_block_cannot_bind_a_post_or_claim_a_gate(): void {
		$args = Block::args( array( 'post_id' => '5', 'postId' => '5', 'gated' => 'true', 'scope' => 'fc_lesson:4', 'playbackId' => 'abc' ) );
		$this->assertArrayNotHasKey( 'post_id', $args );
		$this->assertArrayNotHasKey( 'gated', $args );
		$this->assertArrayNotHasKey( 'scope', $args ); // nor bind a reference to a scope
	}

	public function test_an_unknown_transcript_load_reaches_render_and_is_the_sites(): void {
		// Block::args() passes the word on; Settings::effective() (what Render uses) refuses it.
		Functions\when( 'get_option' )->justReturn( array( 'transcript_load' => 'visible' ) );
		$args = Block::args( array( 'transcriptLoad' => 'lazy' ) );
		$this->assertSame( 'visible', \Cueflag\Settings::effective( $args )['transcript_load'] );
		$args = Block::args( array( 'transcriptLoad' => 'eager' ) );
		$this->assertSame( 'eager', \Cueflag\Settings::effective( $args )['transcript_load'] );
	}

	public function test_missing_or_non_string_attributes_become_empty(): void {
		$args = Block::args( array( 'playbackId' => array( 'x' ), 'chapters' => 7, 'captions' => null ) );
		$this->assertSame( '', $args['playback_id'] );
		$this->assertSame( array(), $args['chapters'] ); // "7" has no title
		$this->assertSame( '', $args['captions_default'] );
		$this->assertSame( '', $args['title_display'] );
		$this->assertSame( '', $args['mux_data_cookies'] );
		$this->assertSame( array(), $args['fields'] );
		$this->assertSame( array(), Block::args( array( 'fields' => 'video' ) )['fields'] );
	}

	public function test_every_argument_a_field_fills_has_its_attribute(): void {
		$this->assertEqualsCanonicalizing( \Cueflag\Fields::ARGUMENTS, array_values( Block::FIELD_ATTRIBUTES ) );
		$this->assertSame( array(), array_diff( array_keys( Block::FIELD_ATTRIBUTES ), Block::ATTRIBUTES ) );
	}

	public function test_a_stream_url_passes_through_as_the_playback_id(): void {
		// The Resolver reads a URL in playback_id, so an ID that happens to start "http" isn't misread.
		$this->assertSame( 'https://stream.mux.com/abc.m3u8', Block::args( array( 'playbackId' => 'https://stream.mux.com/abc.m3u8' ) )['playback_id'] );
		$this->assertSame( 'httpAbc123', Block::args( array( 'playbackId' => 'httpAbc123' ) )['playback_id'] );
	}

	public function test_block_json_declares_every_attribute_args_reads(): void {
		$meta = json_decode( (string) file_get_contents( self::DIR . 'block.json' ), true );
		$this->assertSame( 'cueflag/player', $meta['name'] );
		$this->assertSame( 'cueflag', $meta['textdomain'] );
		// helpers.js first: editor.js reads window.cueflagBlockHelpers as it loads.
		$this->assertSame( array( 'file:./helpers.js', 'file:./editor.js' ), $meta['editorScript'] );
		$this->assertSame( 'file:./render.php', $meta['render'] );
		$this->assertSame( Block::ATTRIBUTES, array_keys( $meta['attributes'] ) );
		foreach ( $meta['attributes'] as $name => $spec ) {
			// signed also takes a hand-typed true, which WordPress would otherwise reset to ''.
			$type = 'signed' === $name ? array( 'string', 'boolean' ) : 'string';
			$this->assertSame( 'fields' === $name ? array( 'type' => 'object', 'default' => array() ) : array( 'type' => $type, 'default' => '' ), $spec, $name );
		}
	}

	public function test_editor_asset_lists_the_wp_globals_editor_js_uses(): void {
		$asset = require self::DIR . 'editor.asset.php';
		$js    = (string) file_get_contents( self::DIR . 'editor.js' );
		preg_match_all( '/\bwp\.(\w+)/', $js, $m );
		$expected = array_map( static fn( $g ) => 'wp-' . strtolower( (string) preg_replace( '/([a-z])([A-Z])/', '$1-$2', $g ) ), array_unique( $m[1] ) );
		$expected[] = Block::HELPERS_HANDLE; // helpers.js, which WordPress names after the block and its index
		sort( $expected );
		$deps = $asset['dependencies'];
		sort( $deps );
		$this->assertSame( $expected, $deps );
		$this->assertSame( CUEFLAG_VERSION, $asset['version'] );
	}

	public function test_helpers_asset_needs_nothing(): void {
		$asset = require self::DIR . 'helpers.asset.php';
		$this->assertSame( array(), $asset['dependencies'] );
		$this->assertSame( CUEFLAG_VERSION, $asset['version'] );
		$this->assertStringNotContainsString( 'wp.', (string) file_get_contents( self::DIR . 'helpers.js' ) );
	}

	public function test_editor_js_sets_every_attribute(): void {
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		foreach ( Block::ATTRIBUTES as $name ) {
			// A toggle turns a boolean into 'on' or ''.
			$needle = in_array( $name, array( 'signed', 'autoplay', 'loop' ), true ) ? "set( { $name: v ? 'on' : '' } )" : 'set( { ' . $name . ': v } )';
			$this->assertStringContainsString( $needle, $js, $name );
		}
	}

	public function test_the_transcript_panel_in_editor_js(): void {
		$js = (string) file_get_contents( self::DIR . 'editor.js' );
		$this->assertStringContainsString( "__( 'Choose transcript file', 'cueflag' )", $js ); // named for its field
		$this->assertStringContainsString( 'value: current', $js ); // the modal preselects a numeric ID
		$this->assertStringContainsString( "'application/json', 'text/vtt'", $js );
		$this->assertStringContainsString( "__( 'Search button', 'cueflag' )", $js );
		$this->assertStringContainsString( 'namesTranscript( a.transcript )', $js ); // " · transcript" only for a usable value
		$this->assertStringContainsString( '/^(captions|mux)$/i.test( v ) || /^[1-9][0-9]{0,17}$/.test( v ) || /^https?:', $js );
	}

	public function test_render_php_wraps_the_player_in_the_block_wrapper(): void {
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( 'class="wp-block-cueflag-player alignwide"' );
		Functions\when( 'get_post' )->justReturn( null ); // outside the_content, Block::render() reads the post's raw content

		$attributes = array( 'playbackId' => 'SiHX00Vwg02X', 'chapters' => "0:00 Intro\n3:41 Q&amp;A", 'titleDisplay' => 'mux' );
		ob_start();
		require self::DIR . 'render.php';
		$html = (string) ob_get_clean();

		$this->assertStringStartsWith( '<div class="wp-block-cueflag-player alignwide"><div class="cueflag"', $html );
		$this->assertStringEndsWith( '</noscript></div><cueflag-transcript', substr( $html, 0, strpos( $html, '<cueflag-transcript' ) + 19 ) );
		$this->assertStringEndsWith( '</cueflag-transcript></div>', $html ); // the transcript under the player stays inside the block
		$this->assertStringContainsString( '<media-title class="media-title"', $html );
		preg_match( '#<script type="application/json">(.*?)</script>#', $html, $m );
		$this->assertSame( array( 'Intro', 'Q&A' ), array_column( json_decode( $m[1], true )['chapters'], 'text' ) );
	}

	public static function cookie_cases(): array {
		return array(
			'site off, block on: still off' => array( false, 'on', true ),
			'site off, block default'       => array( false, '', true ),
			'site on, block off'            => array( true, 'off', true ),
			'site on, block default'        => array( true, '', false ),
		);
	}

	#[DataProvider( 'cookie_cases' )]
	public function test_block_cookie_override_can_only_tighten( bool $site, string $block, bool $disabled ): void {
		Render::reset();
		Functions\when( 'get_option' )->justReturn( array( 'mux_data_cookies' => $site ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_enqueue_script_module' )->justReturn( null );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );

		$html = Render::player( Block::args( array( 'playbackId' => 'SiHX00Vwg02X', 'muxDataCookies' => $block ) ) );
		$this->assertMatchesRegularExpression( '#<mux-data [^>]*>#', $html );
		preg_match( '#<mux-data [^>]*>#', $html, $m );
		$this->assertSame( $disabled, str_contains( $m[0], ' disable-cookies' ) );
	}

	public function test_render_php_prints_nothing_when_render_does(): void {
		Functions\when( 'get_block_wrapper_attributes' )->justReturn( 'class="wp-block-cueflag-player"' );
		Functions\when( 'get_post' )->justReturn( null );
		$html = null;
		Actions\expectDone( 'wp_head' )->once()->whenHappen( static function () use ( &$html ) {
			$attributes = array( 'playbackId' => 'SiHX00Vwg02X' ); // inside wp_head Render prints nothing
			ob_start();
			require self::DIR . 'render.php';
			$html = ob_get_clean();
		} );
		do_action( 'wp_head' );
		$this->assertSame( '', $html );
	}

	public function test_register_hands_the_editor_the_site_settings_a_block_can_leave_to_it(): void {
		// editor.js names them in "Site default (…)", and shows the Title field only when the effective
		// mode is custom. Nothing about uploads, post types or the accent.
		Functions\when( 'get_option' )->justReturn( array( 'title_display' => 'custom', 'search' => false, 'fc_threshold' => 40, 'upload_max_gb' => 25 ) );
		Functions\expect( 'register_block_type' )->once()->with( CUEFLAG_DIR . 'blocks/player' );
		Functions\expect( 'register_block_type' )->once()->with( CUEFLAG_DIR . 'blocks/playlist', array( 'skip_inner_blocks' => true ) );
		Functions\expect( 'register_block_type' )->once()->with( CUEFLAG_DIR . 'blocks/history' );
		// The handle WordPress gave editor.js, block.json's second editorScript (index 1), asked of
		// WordPress rather than spelled out: its naming scheme is WordPress's to change.
		Functions\expect( 'generate_block_asset_handle' )->once()->with( 'cueflag/player', 'editorScript', 1 )->andReturn( 'handle-from-wp' );
		Functions\expect( 'wp_add_inline_script' )->once()
			->with( 'handle-from-wp', \Mockery::on( static function ( $js ) {
				if ( 1 !== preg_match( '/^window\.cueflagEditor = (\{.*\});$/', $js, $m ) ) {
					return false;
				}
				$data = json_decode( $m[1], true );
				ksort( $data['site'] );
				return array( 'site' => array(
					'back_to_start' => true, 'bunny_zone' => '', 'captions_default' => true, 'fc_completion' => 'playhead', 'fc_require_end' => true, 'fc_threshold' => 40,
					'mux_data' => true, 'mux_data_consent' => false, 'mux_data_cookies' => false, 'pause_others' => true, 'resume' => true, 'search' => false,
					'sticky' => true, 'title_display' => 'custom', 'transcript_below' => true, 'transcript_load' => 'open',
				) ) === $data;
			} ), 'before' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Block::register();
		$this->addToAssertionCount( 3 );
	}

	/** @return array<string, array{0: bool, 1: list<string>, 2: string, 3?: string}> configured, capabilities, the JSON, and what Client has cached for write access */
	public static function editor_users(): array {
		$mux = static function ( string $head, string $tail, bool $upload = false ): string {
			$more = ',"upload":' . ( $upload ? 'true' : 'false' )
				. ',"uploadDefaults":{"policy":"public","quality":"basic","mp4":false,"captions":false,"captionsLanguage":"en","maxBytes":10737418240}'
				. ',"signing":false,"uploadLanguages":' . '%LANGS%';
			if ( $upload ) {
				$more .= ',"uploadModule":' . '"' . str_replace( '/', '\\/', CUEFLAG_URL . 'assets/build/cueflag-upload.js?ver=%VER%' ) . '"'
					. ',"restRoot":"https:\/\/site.test\/wp-json\/","restNonce":"nonce123"';
			}
			return '{"mux":{' . $head . $tail . ',"captionsLanguage":"en","userLocale":"en-US"' . $more . '}}';
		};
		return array(
			'editor, API set up'    => array( true, array( 'edit_posts', 'edit_others_posts' ), $mux( '"configured":true,"browse":true,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":false' ) ),
			'author, API set up'    => array( true, array( 'edit_posts' ), $mux( '"configured":true,"browse":false,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":false' ) ),
			'editor, no API'        => array( false, array( 'edit_posts', 'edit_others_posts' ), $mux( '"configured":false,"browse":true,"lookup":true', ',"tracks":false,"editTracks":false,"readOnly":false' ) ),
			'contributor, no API'   => array( false, array( 'edit_posts' ), $mux( '"configured":false,"browse":false,"lookup":true', ',"tracks":false,"editTracks":false,"readOnly":false' ) ),
			'no edit_posts'         => array( true, array( 'read' ), $mux( '"configured":true,"browse":false,"lookup":false', ',"tracks":true,"editTracks":false,"readOnly":false' ) ),
			'editor, write: yes'    => array( true, array( 'edit_posts', 'edit_others_posts', 'upload_files' ), $mux( '"configured":true,"browse":true,"lookup":true', ',"tracks":true,"editTracks":true,"readOnly":false', true ), 'yes' ),
			'editor, write: no'     => array( true, array( 'edit_posts', 'edit_others_posts', 'upload_files' ), $mux( '"configured":true,"browse":true,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":true' ), 'no' ),
			'editor, write: unknown' => array( true, array( 'edit_posts', 'edit_others_posts', 'upload_files' ), $mux( '"configured":true,"browse":true,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":false', true ), 'unknown' ),
			'author, write: yes'    => array( true, array( 'edit_posts', 'upload_files' ), $mux( '"configured":true,"browse":false,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":false' ), 'yes' ),
			'editor without uploads, write: yes' => array( true, array( 'edit_posts', 'edit_others_posts' ), $mux( '"configured":true,"browse":true,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":false' ), 'yes' ),
			'author, write: no'     => array( true, array( 'edit_posts', 'upload_files' ), $mux( '"configured":true,"browse":false,"lookup":true', ',"tracks":true,"editTracks":false,"readOnly":true' ), 'no' ),
			'no API, a stale yes'   => array( false, array( 'edit_posts', 'edit_others_posts', 'upload_files' ), $mux( '"configured":false,"browse":true,"lookup":true', ',"tracks":false,"editTracks":false,"readOnly":false' ), 'yes' ),
		);
	}

	/**
	 * The Mux picker's data (plan Task 9): whether the API is set up, whether this user may
	 * browse the library (Mux\PickerRoutes::can_browse()) and look up a typed ID (edit_posts), and
	 * the Captions panel's: tracks (the API is set up), editTracks (the token can write, from the
	 * cache alone, and Mux\TrackPolicy::may_edit_at_all()), readOnly (the token can't write) and the
	 * default captions language. Added when the editor's assets are
	 * enqueued, for the user loading the editor, never at init for every request; nothing about
	 * the token (no hint, no environment).
	 */
	#[DataProvider( 'editor_users' )]
	public function test_editor_data_says_whether_mux_is_set_up_and_this_user_may_browse( bool $configured, array $caps, string $json, string $access = '' ): void {
		\Cueflag\Mux\Credentials::reset();
		$credentials = $configured ? new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) : null;
		\Brain\Monkey\Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( $credentials );
		// What the token's write probe last learned (the cache only: nothing here may ask Mux).
		$env = ( new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) )->environment();
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_mux_' . $env . '__write' === $k && '' !== $access ? $access : false );
		Functions\expect( 'wp_remote_request' )->never();
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'handle-from-wp' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'rest_url' )->justReturn( 'https://site.test/wp-json/' );
		Functions\when( 'wp_create_nonce' )->alias( static fn( $action ) => 'wp_rest' === $action ? 'nonce123' : 'wrong' );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
		$calls = array();
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return true;
			}
		);
		Block::editor_data();
		// The provider runs before the test: loading Client there would load it before Patchwork can redefine json_encode for MuxClientTest.
		$json = str_replace( array( '%VER%', '%LANGS%' ), array( \Cueflag\Assets::version(), '["' . implode( '","', \Cueflag\Mux\Client::UPLOAD_CAPTION_LANGUAGES ) . '"]' ), $json );
		$this->assertSame(
			array( array( 'handle-from-wp', 'window.cueflagEditor = Object.assign( window.cueflagEditor || {}, ' . $json . ' );', 'before' ) ),
			$calls
		);
		$this->assertStringNotContainsString( 'n01', $calls[0][1] ); // the token hint
	}

	/** do_action( 'enqueue_block_editor_assets' ) calls its callbacks with '' (no arguments): that must not be a TypeError, or the editor 500s. */
	public function test_editor_data_accepts_the_empty_argument_a_bare_action_passes(): void {
		\Cueflag\Mux\Credentials::reset();
		\Brain\Monkey\Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( null );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'handle-from-wp' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		$js = '';
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code ) use ( &$js ) {
				$js = $code;
				return true;
			}
		);
		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		Functions\when( 'get_user_locale' )->justReturn( 'en_US' );
		Block::editor_data( '' );
		$this->assertStringContainsString( '"mux":', $js );
		$this->assertStringNotContainsString( 'fcLesson', $js ); // '' is not a lesson
	}

	public function test_editor_data_hands_over_the_default_captions_language(): void {
		\Cueflag\Mux\Credentials::reset();
		\Brain\Monkey\Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( null );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'handle-from-wp' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		$js = '';
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code ) use ( &$js ) {
				$js = $code;
				return true;
			}
		);
		Functions\when( 'get_locale' )->justReturn( 'pt_BR' );
		Functions\when( 'get_user_locale' )->justReturn( 'de_DE_formal' );
		Block::editor_data();
		$this->assertStringContainsString( '"captionsLanguage":"pt"', $js );
		$this->assertStringContainsString( '"userLocale":"de-DE-formal"', $js );
		Functions\when( 'get_option' )->justReturn( array( 'captions_language' => 'es-MX' ) );
		Block::editor_data();
		$this->assertStringContainsString( '"captionsLanguage":"es-MX"', $js );
	}

	/** Runs editor_data() for a user with $caps and Mux set up; the decoded window.cueflagEditor.mux and the whole payload. */
	private function editor_payload( array $caps, array $saved = array(), ?int $lesson = null, string $access = 'yes' ): array {
		\Cueflag\Mux\Credentials::reset();
		\Cueflag\Mux\Signer::reset();
		\Brain\Monkey\Filters\expectApplied( 'cueflag_mux_credentials' )->andReturn( new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) );
		$env = ( new \Cueflag\Mux\Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' ) )->environment();
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_mux_' . $env . '__write' === $k ? $access : false );
		Functions\when( 'get_option' )->justReturn( $saved );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $caps, true ) );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'handle-from-wp' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $f = 0 ) => json_encode( $v, $f ) );
		Functions\when( 'rest_url' )->justReturn( 'https://site.test/wp-json/' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce123' );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
		$js = '';
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $code ) use ( &$js ) {
				$js = $code;
				return true;
			}
		);
		Block::editor_data( $lesson );
		$this->assertSame( 1, preg_match( '/^window\.cueflagEditor = Object\.assign\( window\.cueflagEditor \|\| \{\}, (.*) \);$/', $js, $m ) );
		$data = json_decode( $m[1], true );
		return array( $data['mux'], $data );
	}

	public function test_the_post_s_cueflag_fields_are_offered_only_where_a_post_type_has_them(): void {
		$saved = array( 'acf_post_types' => array( 'talk' ) );
		$this->assertArrayNotHasKey( 'postFields', $this->editor_payload( self::UPLOADER, $saved )[1] ); // no ACF
		\Cueflag\Integrations\Acf::$active = true;
		$this->assertArrayNotHasKey( 'postFields', $this->editor_payload( self::UPLOADER )[1] );
		$fields = $this->editor_payload( self::UPLOADER, $saved )[1]['postFields'];
		$this->assertSame( array(), array_diff_key( $fields, Block::FIELD_ATTRIBUTES ) );
		$this->assertSame( 'cueflag_video', $fields['playbackId'] );
	}

	private const UPLOADER = array( 'edit_posts', 'edit_others_posts', 'upload_files' );

	public function test_the_upload_defaults_come_from_the_settings(): void {
		[ $mux ] = $this->editor_payload( self::UPLOADER, array( 'upload_quality' => 'plus', 'upload_mp4' => true, 'upload_captions' => true, 'upload_max_gb' => 25, 'captions_language' => 'es-MX', 'upload_policy' => 'signed' ) );
		$this->assertTrue( $mux['upload'] );
		$this->assertSame( '', $mux['uploadDefaults']['policy'], 'signed needs a signing key: the dialog asks' );
		$this->assertFalse( $mux['signing'] );
		$this->assertSame( array( 'plus', true, true, 'es', 25 * 1024 ** 3 ), array( $mux['uploadDefaults']['quality'], $mux['uploadDefaults']['mp4'], $mux['uploadDefaults']['captions'], $mux['uploadDefaults']['captionsLanguage'], $mux['uploadDefaults']['maxBytes'] ) );
		$this->assertSame( \Cueflag\Mux\Uploads::max_bytes(), $mux['uploadDefaults']['maxBytes'] );
		$this->assertSame( \Cueflag\Mux\Client::UPLOAD_CAPTION_LANGUAGES, $mux['uploadLanguages'] );
		// A language Mux doesn't list is "auto"; so is the setting's own odd value.
		[ $mux ] = $this->editor_payload( self::UPLOADER, array( 'captions_language' => 'ja' ) );
		$this->assertSame( 'auto', $mux['uploadDefaults']['captionsLanguage'] );
	}

	public function test_signed_is_the_default_only_with_a_signing_key(): void {
		[ $pem ] = self::throwaway_key();
		\Brain\Monkey\Filters\expectApplied( 'cueflag_signer' )->andReturn( new \Cueflag\Mux\Signer( 'Kid0test', \Cueflag\Mux\Signer::parse_key( $pem ) ) );
		[ $mux ] = $this->editor_payload( self::UPLOADER, array( 'upload_policy' => 'signed' ) );
		$this->assertTrue( $mux['signing'] );
		$this->assertSame( 'signed', $mux['uploadDefaults']['policy'] );
	}

	private static function throwaway_key(): array {
		$key = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
		openssl_pkey_export( $key, $pem );
		return array( $pem );
	}

	public function test_a_read_only_token_or_a_user_who_may_not_upload_gets_no_upload_and_no_rest_details(): void {
		foreach ( array(
			'read-only token'  => array( self::UPLOADER, 'no' ),
			'no upload_files'  => array( array( 'edit_posts', 'edit_others_posts' ), 'yes' ),
			'not edit_others'  => array( array( 'edit_posts', 'upload_files' ), 'yes' ),
		) as $why => [ $caps, $access ] ) {
			[ $mux ] = $this->editor_payload( $caps, array(), null, $access );
			$this->assertFalse( $mux['upload'], $why );
			foreach ( array( 'uploadModule', 'restRoot', 'restNonce' ) as $key ) {
				$this->assertArrayNotHasKey( $key, $mux, "$why: $key" );
			}
		}
	}

	public function test_the_filter_may_allow_or_refuse_the_upload_button(): void {
		\Brain\Monkey\Filters\expectApplied( 'cueflag_can_upload_mux_video' )->andReturn( true );
		[ $mux ] = $this->editor_payload( array( 'edit_posts', 'upload_files' ) );
		$this->assertTrue( $mux['upload'] );
		$this->assertSame( 'nonce123', $mux['restNonce'] );
		$this->assertSame( 'https://site.test/wp-json/', $mux['restRoot'] );
	}

	public function test_a_lesson_editor_asks_the_lesson_policy_and_names_the_lesson(): void {
		// Without FluentCommunity a lesson is refused, whatever the user's capabilities.
		[ $mux, $data ] = $this->editor_payload( self::UPLOADER, array(), 21 );
		$this->assertFalse( $mux['upload'] );
		$this->assertSame( 21, $data['fcLesson'] );
		// No lesson named: nothing to upload to.
		[ $mux, $data ] = $this->editor_payload( self::UPLOADER, array(), 0 );
		$this->assertFalse( $mux['upload'] );
		$this->assertSame( 0, $data['fcLesson'] );
		// Core's editor names none.
		[ , $data ] = $this->editor_payload( self::UPLOADER );
		$this->assertArrayNotHasKey( 'fcLesson', $data );
	}
}
