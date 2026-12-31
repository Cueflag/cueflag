<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Block;
use Cueflag\Fields;
use Cueflag\Render;
use PHPUnit\Framework\Attributes\DataProvider;

/** A player's values from the current post's fields. Post 10 is by user 3, post 20 by user 4. */
final class FieldsTest extends TestCase {
	/** @var array<int, array<string, mixed>> post meta */
	private array $meta = array();
	/** @var array<string, array<string, mixed>> ACF fields, by name */
	private array $acf = array();
	/** @var array<int, array<string, mixed>> what get_post() answers */
	private array $posts = array();
	private int $viewer = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
		Render::reset();
		$this->posts = array(
			10 => array( 'post_author' => '3', 'post_title' => 'Rock &amp; <em>Roll</em>', 'post_status' => 'publish', 'locked' => false ),
			20 => array( 'post_author' => '4', 'post_title' => 'Another', 'post_status' => 'publish', 'locked' => false ),
		);
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->viewer );
		Functions\when( 'get_post' )->alias( fn( $id = 0 ) => isset( $this->posts[ $id ] ) ? (object) ( array( 'ID' => $id ) + $this->posts[ $id ] ) : null );
		Functions\when( 'get_post_field' )->alias( fn( $f, $id ) => $this->posts[ $id ][ $f ] ?? '' );
		Functions\when( 'post_password_required' )->alias( static fn( $p ) => $p->locked );
		Functions\when( 'is_post_publicly_viewable' )->alias( static fn( $p ) => 'publish' === $p->post_status );
		Functions\when( 'user_can' )->alias( fn( $user, $cap, $id ) => 1 === $user || (int) ( $this->posts[ $id ]['post_author'] ?? 0 ) === $user ); // 1 is an administrator
		Functions\when( 'is_protected_meta' )->alias( static fn( $key ) => '_' === $key[0] || 'guarded' === $key );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => 66 === $id ? 'private' : 'inherit' );
		Functions\when( 'wp_attachment_is' )->alias( static fn( $type, $id ) => 'video' === $type && in_array( $id, array( 88, 66 ), true ) );
		Functions\when( 'wp_get_attachment_url' )->alias( static fn( $id ) => "https://site.test/$id.mp4" );
		Functions\when( 'wp_get_attachment_image_url' )->alias( static fn( $id, $size ) => 404 === $id ? false : "https://site.test/$id-$size.jpg" );
		Functions\when( 'get_post_thumbnail_id' )->alias( static fn( $id ) => 10 === $id ? 77 : false );
		Functions\when( 'get_the_author_meta' )->alias( static fn( $f, $id ) => "Author $id" );
		Functions\when( 'get_the_date' )->alias( static fn( $f, $id ) => "Day $id" );
		Functions\when( 'current_user_can' )->justReturn( false );
		// ACF knowing none of the fields. Once any test stubs its functions they exist for the whole
		// run, so "no ACF" can't be told apart here from this; both read the post meta.
		Functions\when( 'get_field_object' )->justReturn( false );
		Functions\when( 'acf_get_field' )->justReturn( false );
		Functions\when( 'acf_is_field_key' )->alias( static fn( $id ) => str_starts_with( $id, 'field_' ) );
		$this->content( null ); // in an element
	}

	/** ACF, holding $this->acf: raw is the stored value, formatted what get_field() gives by default. */
	private function with_acf(): void {
		Functions\when( 'get_field_object' )->alias( fn( $name ) => empty( $this->acf[ $name ]['unlinked'] ) ? ( $this->acf[ $name ] ?? false ) : false );
		Functions\when( 'acf_get_field' )->alias( fn( $name ) => $this->acf[ $name ] ?? false );
		Functions\when( 'get_field' )->alias( fn( $name, $id, $format ) => $this->acf[ $name ][ $format ? 'formatted' : 'raw' ] );
	}

	/** One argument filled from one field holding $value. */
	private function one( string $argument, mixed $value, array $args = array() ): mixed {
		$this->meta[10]['f'] = $value;
		return Fields::fill( $args + array( 'fields' => array( $argument => 'f' ) ), 10 )[ $argument ] ?? '';
	}

	public function test_no_fields_changes_nothing(): void {
		$args = array( 'playback_id' => 'abc', 'title' => 'T' );
		$this->assertSame( $args, Fields::fill( $args, 10 ) );
	}

	public function test_a_field_wins_and_the_typed_value_stands_when_it_is_empty(): void {
		$this->assertSame( 'fromField', $this->one( 'playback_id', ' fromField ', array( 'playback_id' => 'typed' ) ) );
		$this->assertSame( 'typed', $this->one( 'playback_id', '', array( 'playback_id' => 'typed' ) ) );
		$this->assertSame( 'typed', $this->one( 'title', '', array( 'title' => 'typed' ) ) );
	}

	/** @return array<string, array{0: string, 1: mixed, 2: mixed}> argument, stored value, what the player gets */
	public static function shapes(): array {
		$lines = "0:00 Introduction\n3:41 Middle";
		$rows  = array( array( 'time' => '0:00', 'title' => 'Introduction' ), array( 'time' => '3:41', 'title' => 'Middle' ) );
		return array(
			'a stream URL as the video'     => array( 'playback_id', 'https://stream.mux.com/abc.m3u8', 'https://stream.mux.com/abc.m3u8' ),
			'a link field as the video'     => array( 'playback_id', array( 'url' => 'https://stream.mux.com/abc.m3u8', 'title' => 'x' ), 'https://stream.mux.com/abc.m3u8' ),
			'other arrays as the video'     => array( 'playback_id', array( 'abc' ), '' ),
			'a file by ID'                  => array( 'transcript', '123', '123' ),
			'a file by integer'             => array( 'transcript', 123, '123' ),
			'a video file by ID'            => array( 'playback_id', '88', 'https://site.test/88.mp4' ),
			'a video file array'            => array( 'playback_id', array( 'ID' => 88, 'url' => 'https://site.test/88.mp4' ), 'https://site.test/88.mp4' ),
			'a private video file'          => array( 'playback_id', '66', '' ),
			'a number that is not a video'  => array( 'playback_id', '55', '55' ),
			'a video link'                  => array( 'playback_id', 'https://media.example.com/a.mp4', 'https://media.example.com/a.mp4' ),
			'a file array'                  => array( 'transcript', array( 'ID' => 123, 'url' => 'https://site.test/a.json' ), '123' ),
			'a file array with no ID'       => array( 'transcript', array( 'url' => 'https://site.test/a.json' ), 'https://site.test/a.json' ),
			'a file URL'                    => array( 'captions', 'https://site.test/a.vtt', 'https://site.test/a.vtt' ),
			'an image by ID'                => array( 'poster', '55', 'https://site.test/55-full.jpg' ),
			'an image array'                => array( 'poster', array( 'id' => 55, 'url' => 'https://site.test/other.jpg' ), 'https://site.test/55-full.jpg' ),
			'text as an image'              => array( 'poster', 'sk-live-secret', '' ),
			'a script as an image'          => array( 'poster', 'javascript:alert(1)', '' ),
			'an image on this site'         => array( 'poster', '/wp-content/uploads/p.jpg', '/wp-content/uploads/p.jpg' ),
			'an image URL'                  => array( 'poster', 'https://cdn.test/p.jpg', 'https://cdn.test/p.jpg' ),
			'a private image'               => array( 'poster', '66', '' ),
			'a deleted image'               => array( 'poster', '404', '' ),
			'a title'                       => array( 'title', 'Q&amp;A: I <3 <b>writing</b>', 'Q&A: I <3 writing' ),
			'a title that is an array'      => array( 'title', array( 'x' ), '' ),
			'chapter lines'                 => array( 'chapters', $lines, $rows ),
			'chapter lines from Windows'    => array( 'chapters', str_replace( "\n", "\r\n", $lines ), $rows ),
			'text that is not chapters'     => array( 'chapters', 'Coming soon', '' ),
			'chapter rows'                  => array( 'chapters', $rows, $rows ),
			'chapter rows, other columns'   => array( 'chapters', array( array( 'start' => '0:00', 'name' => 'Introduction' ), array( 'timestamp' => '3:41', 'label' => 'Middle' ) ), $rows ),
			'rows with nothing usable'      => array( 'chapters', array( array( 'time' => '', 'title' => '' ), 'x' ), '' ),
			'signed'                        => array( 'signed', '1', 'on' ),
			'signed, true'                  => array( 'signed', true, 'on' ),
			'not signed'                    => array( 'signed', '0', '' ),
			'not signed, false'             => array( 'signed', false, '' ),
			'autoplay'                      => array( 'autoplay', '1', 'on' ),
			'no autoplay'                   => array( 'autoplay', '0', '' ),
			'autoplay, a word that is not yes' => array( 'autoplay', 'maybe', '' ), // unlike signed: off is the safe side
			'loop'                          => array( 'loop', ' yes ', 'on' ),
		);
	}

	#[DataProvider( 'shapes' )]
	public function test_shapes( string $argument, mixed $stored, mixed $expected ): void {
		$this->assertSame( $expected, $this->one( $argument, $stored ) );
	}

	public function test_a_field_never_unsigns(): void {
		$this->assertSame( 'on', $this->one( 'signed', '0', array( 'signed' => 'on' ) ) );
	}

	public function test_post_data(): void {
		$fill = static fn( string $argument, string $source, int $post = 10 ) => Fields::fill( array( 'fields' => array( $argument => $source ) ), $post )[ $argument ] ?? '';
		$this->assertSame( 'Rock & Roll', $fill( 'title', 'post:title' ) );
		$this->assertSame( 'Author 3', $fill( 'title', 'post:author' ) );
		$this->assertSame( 'Day 10', $fill( 'title', 'post:date' ) );
		$this->assertSame( 'https://site.test/77-full.jpg', $fill( 'poster', 'post:featured_image' ) );
		$this->assertSame( '', $fill( 'poster', 'post:featured_image', 20 ) ); // it has none
	}

	public function test_clean_drops_what_is_not_a_source_for_that_argument(): void {
		$this->assertSame( array( 'title' => 'post:title', 'transcript' => 'transcript_json' ), Fields::clean( array(
			'title'       => 'post:title',
			'transcript'  => ' transcript_json ',
			'poster'      => 'post:title',      // not the poster's
			'chapters'    => 'post:content',    // nothing's
			'captions'    => '_hidden',
			'signed'      => array( 'x' ),
			'playback_id' => 'a field',
			'post_id'     => 'x',               // not an argument a field may fill
			'gated'       => 'x',
		) ) );
		$this->assertSame( array(), Fields::clean( 'playback_id' ) );
		$this->assertSame( array(), Fields::clean( array( 'title' => str_repeat( 'a', 192 ), 'poster' => "a\n" . 'b' ) ) );
	}

	// The default video.

	public function test_the_default_video_brings_none_of_the_post_s_own(): void {
		$this->meta[10] = array( 'file' => '123', 'lines' => '0:00 A', 'yes' => '1', 'heading' => 'Soon', 'pic' => '55' );
		$args           = array(
			'playback_id' => 'comingSoon',
			'transcript'  => '9',
			'fields'      => array( 'playback_id' => 'video', 'transcript' => 'file', 'captions' => 'file', 'chapters' => 'lines', 'signed' => 'yes', 'title' => 'heading', 'poster' => 'pic' ),
		);
		$filled = Fields::fill( $args, 10 );
		$this->assertSame( 'comingSoon', $filled['playback_id'] );
		$this->assertSame( '9', $filled['transcript'] ); // the default's own, typed beside it
		$this->assertArrayNotHasKey( 'captions', $filled );
		$this->assertArrayNotHasKey( 'chapters', $filled );
		$this->assertArrayNotHasKey( 'signed', $filled );
		$this->assertSame( array( 'Soon', 'https://site.test/55-full.jpg' ), array( $filled['title'], $filled['poster'] ) );

		$this->meta[10]['video'] = 'theVideo';
		$filled                  = Fields::fill( $args, 10 );
		$this->assertSame( array( 'theVideo', '123', '123', 'on' ), array( $filled['playback_id'], $filled['transcript'], $filled['captions'], $filled['signed'] ) );
		$this->assertCount( 1, $filled['chapters'] );
	}

	/** The player's own autoplay and loop are for its default video; a post's video has them only when the post says so. */
	public function test_autoplay_and_loop_never_carry_between_the_default_and_a_post_s_video(): void {
		$args = array( 'playback_id' => 'comingSoon', 'autoplay' => 'on', 'loop' => 'on', 'fields' => array( 'playback_id' => 'video', 'autoplay' => 'plays', 'loop' => 'loops' ) );
		$has  = static fn( array $a ): array => array( $a['playback_id'], $a['autoplay'] ?? '', $a['loop'] ?? '' );
		$this->meta[10] = array( 'plays' => '0', 'loops' => '0' );
		$this->assertSame( array( 'comingSoon', 'on', 'on' ), $has( Fields::fill( $args, 10 ) ), 'the default keeps its own' );
		$this->meta[10] = array( 'video' => 'theVideo', 'plays' => '0', 'loops' => '' );
		$this->assertSame( array( 'theVideo', '', '' ), $has( Fields::fill( $args, 10 ) ), 'not carried to the post' );
		$this->assertSame( array( 'theVideo', '', '' ), $has( Fields::fill( array( 'fields' => array( 'playback_id' => 'video' ) ) + $args, 10 ) ), 'nor with no field for it' );
		$this->meta[10] = array( 'video' => 'theVideo', 'plays' => '1' );
		$this->assertSame( array( 'theVideo', 'on', '' ), $has( Fields::fill( $args, 10 ) ), 'the post asked' );
		$this->meta[10] = array( 'plays' => '1', 'loops' => '1' );
		$this->assertSame( array( 'comingSoon', '', '' ), $has( Fields::fill( array( 'autoplay' => '', 'loop' => '' ) + $args, 10 ) ), 'a post with no video starts nothing' );
	}

	// ACF.

	public function test_acf_files_are_read_raw_and_repeaters_formatted(): void {
		$this->with_acf();
		$this->acf = array(
			'cue_file' => array( 'name' => 'cue_file', 'type' => 'file', 'raw' => '123', 'formatted' => array( 'url' => 'https://site.test/a.json' ) ),
			'points'   => array( 'name' => 'points', 'type' => 'repeater', 'raw' => array( array( 'field_1' => '0:00', 'field_2' => 'A' ) ), 'formatted' => array( array( 'time' => '0:00', 'title' => 'A' ) ) ),
		);
		$filled = Fields::fill( array( 'fields' => array( 'transcript' => 'cue_file', 'chapters' => 'points' ) ), 10 );
		$this->assertSame( '123', $filled['transcript'] );
		$this->assertSame( array( array( 'time' => '0:00', 'title' => 'A' ) ), $filled['chapters'] );
	}

	public function test_acf_password_and_kept_out_fields_are_refused(): void {
		$this->with_acf();
		$this->acf = array(
			'secret' => array( 'name' => 'secret', 'type' => 'password', 'raw' => 's3cret', 'formatted' => 's3cret' ),
			'closed' => array( 'name' => 'closed', 'type' => 'text', 'allow_in_bindings' => 0, 'raw' => 's3cret', 'formatted' => 's3cret' ),
			'stray'  => array( 'name' => 'stray', 'type' => 'password', 'unlinked' => true ), // saved from code: ACF has no link to it on this post
			'open'   => array( 'name' => 'open', 'type' => 'text', 'allow_in_bindings' => 1, 'raw' => 'fine', 'formatted' => 'fine' ),
		);
		$this->meta[10] = array( 'stray' => 's3cret' );
		foreach ( array( 'secret', 'closed', 'stray' ) as $name ) {
			$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => array( 'title' => $name ) ), 10 ), $name );
		}
		$this->assertSame( 'fine', Fields::fill( array( 'fields' => array( 'title' => 'open' ) ), 10 )['title'] );
	}

	public function test_a_cueflag_video_field_needs_no_bindings_switch(): void {
		$this->with_acf();
		$this->acf = array( 'clip' => array( 'name' => 'clip', 'type' => 'cueflag_video', 'allow_in_bindings' => 0, 'raw' => 'abc signed', 'formatted' => 'abc' ) );
		$filled    = Fields::fill( array( 'fields' => array( 'playback_id' => 'clip' ) ), 10 );
		$this->assertSame( array( 'abc', 'on' ), array( $filled['playback_id'], $filled['signed'] ) );
	}

	/** "<ID> signed" signs the player, from ACF or as plain post meta; nothing in it can unsign one. */
	public function test_a_signed_video_value(): void {
		$this->meta[10] = array( 'v' => 'abc signed', 'plain' => 'abc', 'no' => 'off' );
		$fill = static fn( array $fields, array $args = array() ) => array_intersect_key( Fields::fill( $args + array( 'fields' => $fields ), 10 ), array( 'playback_id' => 1, 'signed' => 1 ) );
		$this->assertSame( array( 'playback_id' => 'abc', 'signed' => 'on' ), $fill( array( 'playback_id' => 'v' ) ) );
		$this->assertSame( array( 'playback_id' => 'abc', 'signed' => 'on' ), $fill( array( 'playback_id' => 'v', 'signed' => 'no' ) ) );
		$this->assertSame( array( 'playback_id' => 'abc' ), $fill( array( 'playback_id' => 'plain' ) ) );
		$this->assertSame( array( 'signed' => 'on', 'playback_id' => 'abc' ), $fill( array( 'playback_id' => 'plain' ), array( 'signed' => 'on' ) ) );
	}

	public function test_an_empty_cueflag_title_or_poster_is_the_post_s_own(): void {
		$fields = array( 'title' => 'cueflag_title', 'poster' => 'cueflag_poster' );
		$filled = Fields::fill( array( 'title' => 'typed', 'poster' => 'typed', 'fields' => $fields ), 10 );
		$own    = Fields::fill( array( 'fields' => array( 'title' => 'post:title', 'poster' => 'post:featured_image' ) ), 10 );
		$this->assertNotSame( '', $own['title'] );
		$this->assertSame( array( $own['title'], $own['poster'] ), array( $filled['title'], $filled['poster'] ) );
		$this->meta[10] = array( 'cueflag_title' => 'Its own', 'cueflag_poster' => '88' );
		$filled         = Fields::fill( array( 'fields' => $fields ), 10 );
		$this->assertSame( array( 'Its own', 'https://site.test/88-full.jpg' ), array( $filled['title'], $filled['poster'] ) );
		// No featured image either: the typed one. And only for the argument that post data can fill.
		$this->assertSame( 'typed', Fields::fill( array( 'poster' => 'typed', 'fields' => $fields ), 20 )['poster'] );
		$this->assertArrayNotHasKey( 'chapters', Fields::fill( array( 'fields' => array( 'chapters' => 'cueflag_title' ) ), 20 ) );
		// A post this viewer can't see gives neither.
		$this->posts[20]['post_status'] = 'draft';
		$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => $fields ), 20 ) );
	}

	/** ACF finds a field by its key or its post ID too, which would go round every rule about names. */
	public function test_acf_keys_and_ids_are_refused(): void {
		$this->with_acf();
		$this->acf      = array(
			'field_abc' => array( 'name' => '_hidden', 'type' => 'text', 'raw' => 's3cret', 'formatted' => 's3cret' ),
			'123'       => array( 'name' => '_hidden', 'type' => 'text', 'unlinked' => true ),
		);
		$this->meta[10] = array( 'field_abc' => 's3cret', '123' => 's3cret', 'field_none' => 's3cret' );
		foreach ( array( 'field_abc', '123', 'field_none' ) as $name ) {
			$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => array( 'title' => $name ) ), 10 ), $name );
		}
	}

	// Who may read what.

	public function test_protected_keys_are_refused_even_when_the_filter_allows(): void {
		$this->meta[10] = array( 'guarded' => 'x' );
		Filters\expectApplied( 'cueflag_field_allowed' )->never();
		$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => array( 'title' => 'guarded' ) ), 10 ) );
	}

	public function test_the_filter_refuses_and_only_true_allows(): void {
		$this->meta[10] = array( 'f' => 'x' );
		foreach ( array( false, null, 1 ) as $answer ) {
			Filters\expectApplied( 'cueflag_field_allowed' )->once()->with( true, 'f', 10, 'title' )->andReturn( $answer );
			$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => array( 'title' => 'f' ) ), 10 ) );
		}
	}

	public function test_another_field_plugin_answers_through_the_filter(): void {
		Filters\expectApplied( 'cueflag_field_value' )->once()->with( '', 'f', 10, 'title' )->andReturn( 'From elsewhere' );
		$this->assertSame( 'From elsewhere', Fields::fill( array( 'fields' => array( 'title' => 'f' ) ), 10 )['title'] );
	}

	public function test_a_post_this_viewer_cannot_see_gives_nothing(): void {
		$this->meta[10] = array( 'f' => 'x' );
		$args           = array( 'fields' => array( 'title' => 'f', 'playback_id' => 'f', 'poster' => 'post:featured_image' ) );
		$this->posts[10]['locked'] = true;
		$this->assertSame( $args, Fields::fill( $args, 10 ) );
		$this->posts[10] = array( 'post_status' => 'draft', 'locked' => false ) + $this->posts[10];
		$this->assertSame( $args, Fields::fill( $args, 10 ) );
		$this->viewer = 3; // its author, previewing
		$this->assertSame( 'x', Fields::fill( $args, 10 )['title'] );
		$this->assertSame( $args, Fields::fill( $args, 0 ) );  // no post: a FluentCommunity lesson, a 404
		$this->assertSame( $args, Fields::fill( $args, 99 ) ); // no such post
	}

	/** Content of $post is running (null: a Kadence element's). */
	private function content( ?int $post ): void {
		$hook = null === $post ? 'ktp_the_content' : 'the_content';
		Block::reset();
		Block::add_pass( 'ktp_the_content' );
		$GLOBALS['wp_current_filter'] = array( 'wp', $hook );
		Functions\when( 'current_filter' )->justReturn( $hook );
		Functions\when( 'get_the_ID' )->justReturn( $post ?? 10 );
		Block::open_pass( '' );
	}

	/** A stream key kept as plain post meta: an author's query block over other posts mustn't print it. */
	public function test_content_reads_only_posts_its_author_may_edit(): void {
		$this->meta = array( 10 => array( 'mux_stream_key' => 'KEY10' ), 20 => array( 'mux_stream_key' => 'KEY20' ) );
		$title      = static fn( int $post ) => Fields::fill( array( 'fields' => array( 'title' => 'mux_stream_key' ) ), $post )['title'] ?? '';
		$this->content( 10 );
		$this->assertSame( 'KEY10', $title( 10 ) ); // its own
		$this->assertSame( '', $title( 20 ) );      // user 4's
		$this->viewer = 1;
		$this->assertSame( '', $title( 20 ) );      // whoever is looking: it's the author who chose the field
		$this->posts[10]['post_author'] = '1';
		$this->assertSame( 'KEY20', $title( 20 ) ); // an administrator's page
		$this->posts[10]['post_author'] = '0';
		$this->assertSame( '', $title( 20 ) );
		$this->content( 0 );
		$this->assertSame( '', $title( 20 ) );      // content of no known post
		$this->content( null );
		$this->assertSame( 'KEY20', $title( 20 ) ); // a template
	}

	/** FluentCommunity's lock screens, say: a space admin's blocks through a plugin's own do_blocks(). */
	public function test_content_of_unknown_origin_reads_nothing(): void {
		Functions\when( 'wp_is_block_theme' )->justReturn( false );
		$this->meta = array( 10 => array( 'f' => 'x' ) );
		$args       = array( 'fields' => array( 'title' => 'f' ) );
		foreach ( array( array(), array( 'template_redirect' ), array( 'the_content' ) ) as $running ) {
			Block::reset();
			$GLOBALS['wp_current_filter'] = $running;
			Functions\when( 'current_filter' )->justReturn( $running ? end( $running ) : false );
			$this->assertSame( $args, Fields::fill( $args, 10 ), implode( $running ) );
			$this->assertSame( 'x', Fields::fill( $args + array( 'fields_trusted' => true ), 10 )['title'] ); // a theme's PHP
			$this->assertSame( $args + array( 'fields_trusted' => 'yes' ), Fields::fill( $args + array( 'fields_trusted' => 'yes' ), 10 ) );
		}
	}

	public function test_the_block_renderer_reads_nothing(): void {
		$this->meta = array( 10 => array( 'f' => 'https://site.test/secret' ) );
		$request    = new \WP_REST_Request( 'GET', '/wp/v2/block-renderer/core/block' );
		\Cueflag\Rest::enter( null, array(), $request );
		$args = array( 'fields' => array( 'poster' => 'f' ), 'fields_trusted' => true );
		$this->assertSame( $args, Fields::fill( $args, 10 ) );
	}

	public function test_post_data_follows_the_same_rule(): void {
		$this->content( 10 );
		$this->assertArrayNotHasKey( 'title', Fields::fill( array( 'fields' => array( 'title' => 'post:title' ) ), 20 ) );
	}
}
