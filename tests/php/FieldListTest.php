<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\FieldList;

final class FieldListTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'is_protected_meta' )->alias( static fn( $key ) => '_' === $key[0] );
		Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post', 'lesson' => 'lesson' ) );
		Functions\when( 'get_registered_meta_keys' )->justReturn( array() );
		Functions\when( 'acf_get_field_groups' )->justReturn( array() );
		Functions\when( 'acf_get_fields' )->justReturn( array() );
	}

	/** @return list<array<string, string>> */
	private function fields(): array {
		return FieldList::answer()->get_data()['fields'];
	}

	public function test_acf_fields_on_posts_that_a_player_may_read(): void {
		$on = static fn( string $param ) => array( array( array( 'param' => $param, 'operator' => '==', 'value' => 'x' ) ) );
		Functions\when( 'acf_get_field_groups' )->justReturn( array(
			array( 'title' => 'Session &amp; video', 'location' => $on( 'post_type' ), 'id' => 1 ),
			array( 'title' => 'Site options', 'location' => $on( 'options_page' ), 'id' => 2 ),
		) );
		Functions\when( 'acf_get_fields' )->alias( static fn( $group ) => 2 === $group['id'] ? array( array( 'name' => 'api_key', 'label' => 'API key', 'type' => 'text' ) ) : array(
			array( 'name' => 'playback_id', 'label' => 'Mux ID', 'type' => 'text', 'value' => 'never sent' ),
			array( 'name' => 'plain', 'label' => '', 'type' => 'text', 'allow_in_bindings' => 1 ),
			array( 'name' => 'secret', 'label' => 'Secret', 'type' => 'password' ),
			array( 'name' => 'closed', 'label' => 'Closed', 'type' => 'text', 'allow_in_bindings' => 0 ),
			array( 'name' => '_hidden', 'label' => 'Hidden', 'type' => 'text' ),
			array( 'name' => '', 'label' => 'Tab', 'type' => 'tab' ),
		) );
		$this->assertSame( array(
			array( 'name' => 'playback_id', 'label' => 'Mux ID', 'type' => 'text', 'group' => 'Session & video' ),
			array( 'name' => 'plain', 'label' => 'plain', 'type' => 'text', 'group' => 'Session & video' ),
		), $this->fields() );
	}

	public function test_registered_meta_shown_in_rest(): void {
		Functions\when( 'get_registered_meta_keys' )->alias( static fn( $object, $type ) => 'lesson' !== $type ? array() : array(
			'video'   => array( 'show_in_rest' => true, 'type' => 'string', 'label' => 'The video' ),
			'private' => array( 'show_in_rest' => false ),
			'_hidden' => array( 'show_in_rest' => true ),
		) );
		$this->assertSame( array( array( 'name' => 'video', 'label' => 'The video', 'type' => '', 'group' => '' ) ), $this->fields() );
	}

	public function test_only_for_people_who_write_posts(): void {
		$ask = static function ( array $query = array() ) {
			$request = new \WP_REST_Request( 'GET', '/cueflag/v1/fields' );
			$request->set_query_params( $query );
			return FieldList::permit( $request );
		};
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->assertSame( 401, $ask()->get_error_data()['status'] );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( 403, $ask()->get_error_data()['status'] );
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'edit_posts' === $cap );
		$this->assertTrue( $ask() );
		$this->assertSame( 400, $ask( array( '_jsonp' => 'x' ) )->get_error_data()['status'] );
	}
}
