<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Fields;
use Cueflag\Integrations\Acf;
use Cueflag\Integrations\AcfVideoField;
use PHPUnit\Framework\Attributes\DataProvider;

/** Cueflag's ACF field group on the chosen post types, and the "Cueflag video" field. */
final class AcfTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( array() );
	}

	public function test_no_group_without_a_chosen_post_type(): void {
		Functions\expect( 'acf_add_local_field_group' )->never();
		Acf::$active = true;
		Acf::field_group();
		$this->addToAssertionCount( 1 );
	}

	public function test_the_group_is_on_the_chosen_types_and_its_fields_are_the_block_s(): void {
		Functions\when( 'get_option' )->justReturn( array( 'acf_post_types' => array( 'talk', 'page' ) ) );
		Acf::$active = true;
		$group       = null;
		Functions\when( 'acf_add_local_field_group' )->alias( static function ( $g ) use ( &$group ) {
			$group = $g;
		} );
		Acf::field_group();
		$this->assertSame( array( 'talk', 'page' ), array_map( static fn( $or ) => $or[0]['value'], $group['location'] ) );
		$this->assertSame( array( 1, 1 ), array_map( 'count', $group['location'] ), 'one rule each: either type, not both' );
		$fields = array_column( $group['fields'], null, 'name' );
		$this->assertEqualsCanonicalizing( array_values( Acf::BLOCK_FIELDS ), array_keys( $fields ) );
		$this->assertSame( AcfVideoField::TYPE, $fields['cueflag_video']['type'] );
		foreach ( $fields as $name => $field ) {
			$this->assertSame( "field_$name", $field['key'] );
			Functions\when( 'is_protected_meta' )->justReturn( false );
			$this->assertTrue( Fields::readable( $name, $field ), $name );
		}
	}

	public function test_the_field_type_is_registered(): void {
		$made = null;
		Functions\when( 'acf_register_field_type' )->alias( static function ( $type ) use ( &$made ) {
			$made = $type;
		} );
		Acf::field_type();
		$this->assertInstanceOf( AcfVideoField::class, $made );
		$this->assertSame( array( 'cueflag_video', false ), array( $made->name, $made->supports['bindings'] ) );
	}

	/** @return array<string, array{0: mixed, 1: string, 2: string}> typed, stored, what get_field() gives */
	public static function values(): array {
		return array(
			'an ID'               => array( ' abc123 ', 'abc123', 'abc123' ),
			'a signed one'        => array( 'abc123 signed', 'abc123 signed', 'abc123' ),
			'a stream URL'        => array( 'https://stream.mux.com/abc123.m3u8?token=x', 'abc123', 'abc123' ),
			'a signed stream URL' => array( 'https://stream.mux.com/abc123.m3u8 signed', 'abc123 signed', 'abc123' ),
			'empty'               => array( '', '', '' ),
			'null'                => array( null, '', '' ),
			'another site'        => array( 'https://example.test/abc123', '', '' ),
			'a file'              => array( ' https://media.example.com/talk.mp4?v=2 ', 'https://media.example.com/talk.mp4?v=2', 'https://media.example.com/talk.mp4?v=2' ),
			'a file is never signed' => array( 'https://media.example.com/talk.mp4 signed', 'https://media.example.com/talk.mp4', 'https://media.example.com/talk.mp4' ),
			'a Bunny stream'      => array( 'https://vz-1.b-cdn.net/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe/playlist.m3u8', 'https://vz-1.b-cdn.net/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe/playlist.m3u8', 'https://vz-1.b-cdn.net/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe/playlist.m3u8' ),
			'YouTube'             => array( 'https://www.youtube.com/watch?v=abc', '', '' ),
			'markup'              => array( '"><script>', '', '' ),
			'just the word: an ID' => array( 'signed', 'signed', 'signed' ),
			'two words'           => array( 'two words', '', '' ),
			'an array'            => array( array( 'abc123' ), '', '' ),
			'too long'            => array( str_repeat( 'a', 129 ), '', '' ),
		);
	}

	#[DataProvider( 'values' )]
	public function test_what_is_stored_and_what_other_code_gets( mixed $typed, string $stored, string $given ): void {
		$field = new AcfVideoField();
		$this->assertSame( $stored, $field->update_value( $typed, 10, array() ) );
		$this->assertSame( $given, $field->format_value( $stored, 10, array() ) );
	}

	public function test_validation(): void {
		$field = new AcfVideoField();
		$this->assertTrue( $field->validate_value( true, 'abc123 signed' ) );
		$this->assertTrue( $field->validate_value( true, '' ) );
		$this->assertIsString( $field->validate_value( true, 'My video' ) );
		$this->assertFalse( $field->validate_value( false, '' ) ); // required and empty: ACF's message
	}

	public function test_the_input_is_escaped(): void {
		ob_start();
		( new AcfVideoField() )->render_field( array( 'id' => 'acf-x', 'name' => 'acf[x]', 'value' => '"><script>' ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="acf[x]" value="&quot;&gt;&lt;script&gt;"', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	public function test_the_script_loads_only_in_the_block_editor(): void {
		$screen = new class() {
			public bool $block = false;
			public function is_block_editor(): bool {
				return $this->block;
			}
		};
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'generate_block_asset_handle' )->justReturn( 'editor-handle' );
		$loaded = array();
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src, $deps ) use ( &$loaded ) {
			$loaded[] = array( $src, in_array( 'editor-handle', $deps, true ) );
		} );
		Functions\expect( 'wp_set_script_translations' )->once()->with( 'cueflag-video-field', 'cueflag' );
		$field = new AcfVideoField();
		$field->input_admin_enqueue_scripts();
		$this->assertSame( array(), $loaded );
		$screen->block = true;
		$field->input_admin_enqueue_scripts();
		$this->assertSame( array( array( CUEFLAG_URL . 'blocks/player/video-field.js', true ) ), $loaded );
		$this->assertFileExists( CUEFLAG_DIR . 'blocks/player/video-field.js' );
	}
}
