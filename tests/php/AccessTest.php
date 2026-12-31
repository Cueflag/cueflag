<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Access;
use Cueflag\Ref;
use Cueflag\Resource;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class AccessTest extends TestCase {
	private int $user = 0;
	/** @var array<int, object> */
	private array $posts = array();
	/** @var list<array{0: int, 1: string, 2: int}> every user_can() call */
	private array $asked = array();
	/** User 3's role, the author of every post here but 13. */
	private string $role = 'editor';
	/** cueflag_settings as stored. */
	private array $settings = array();

	protected function setUp(): void {
		parent::setUp();
		Access::reset();
		$this->user  = 0;
		$this->asked = array();
		$this->role  = 'editor';
		$this->settings = array();
		$this->posts = array(
			10 => (object) array( 'ID' => 10, 'post_status' => 'publish', 'modified' => 1796000000, 'password' => false, 'post_author' => 3 ),
			11 => (object) array( 'ID' => 11, 'post_status' => 'draft', 'modified' => 1796000000, 'password' => false, 'post_author' => 3 ),
			12 => (object) array( 'ID' => 12, 'post_status' => 'publish', 'modified' => 1796000000, 'password' => true, 'post_author' => 3 ),
			13 => (object) array( 'ID' => 13, 'post_status' => 'publish', 'modified' => 1796000000, 'password' => false, 'post_author' => 0 ),
		);
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_option' )->alias( fn( $name ) => \Cueflag\Settings::OPTION === $name ? $this->settings : 1 );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ $id ] ?? null );
		Functions\when( 'get_post_field' )->alias( fn( $field, $id ) => isset( $this->posts[ $id ] ) ? $this->posts[ $id ]->$field : '' );
		Functions\when( 'get_post_modified_time' )->alias( fn( $f, $gmt, $id ) => isset( $this->posts[ $id ] ) ? $this->posts[ $id ]->modified : false );
		Functions\when( 'post_password_required' )->alias( static fn( $p ) => $p->password );
		Functions\when( 'is_post_publicly_viewable' )->alias( static fn( $p ) => 'publish' === $p->post_status );
		Functions\when( 'user_can' )->alias( function ( $uid, $cap, $id = null ) {
			if ( null === $id ) { // a role's capability
				return 3 === $uid && self::role_has( $this->role, $cap );
			}
			$this->asked[] = array( $uid, $cap, $id );
			return 1 === $uid; // user 1 can read everything
		} );
	}

	/** A reference minted as user $as; the current user is put back afterwards. */
	private function mint( int $post, bool $gated = false, int $as = 0, string $transcript = '' ): string {
		[ $was, $this->user ] = array( $this->user, $as );
		$ref                  = Access::mint( new Resource( $post, 'mux:abc', $transcript, '', $gated ) );
		$this->user           = $was;
		$this->assertIsString( $ref );
		return $ref;
	}

	/** Seals claims directly: what a reference minted by an older or broken version could carry. */
	private function seal( array $claims ): string {
		return Ref::seal( $claims + array( 'p' => 10, 'm' => 'mux:abc', 't' => '', 'c' => '', 'u' => 0, 'x' => 0, 'r' => 1796000000, 'g' => 0 ) );
	}

	private function code( mixed $r ): string {
		return $r instanceof \WP_Error ? $r->get_error_code() . ':' . $r->get_error_data()['status'] : 'ok';
	}

	public function test_visitor_on_a_published_post(): void {
		$this->assertSame( 'ok', $this->code( Access::check( $this->mint( 10 ), 'cues' ) ) );
		$claims = Ref::open( $this->mint( 10 ) );
		$this->assertSame( array( 0, 0, 1796000000, 0 ), array( $claims['x'], $claims['u'], $claims['r'], $claims['g'] ) ); // no expiry: cached public pages keep working
	}

	public function test_check_returns_the_resource_from_the_claims(): void {
		$r = Access::check( $this->mint( 10, true, 0, 'u:https://media.example.com/t.json' ), 'transcript' );
		$this->assertInstanceOf( Resource::class, $r );
		$this->assertSame( array( 10, 'mux:abc', 'u:https://media.example.com/t.json', '', true, false, '', false ), array( $r->post_id, $r->media, $r->transcript, $r->captions, $r->gated, $r->signed, $r->scope, $r->live ) );
		$this->assertSame( 3, $r->owner() ); // Sources' $owner: the post's author
	}

	public function test_check_reads_scope_signed_and_live_from_the_claims(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( true ); // scoped: needs its integration's yes
		$r = Access::check( $this->seal( array( 'k' => 'fc_lesson:4', 's' => 1, 'l' => 1, 'x' => time() + 60 ) ), 'cues' );
		$this->assertInstanceOf( Resource::class, $r );
		$this->assertSame( array( 'fc_lesson:4', true, true ), array( $r->scope, $r->signed, $r->live ) );
	}

	public function test_a_signed_reference_is_allowed_with_no_integration(): void {
		// Owner, 2026-12-16: a signed ID is signed wherever the post is visible.
		foreach ( Access::PURPOSES as $purpose ) {
			$r = Access::check( $this->seal( array( 's' => 1, 'x' => time() + 60 ) ), $purpose );
			$this->assertInstanceOf( Resource::class, $r, $purpose );
			$this->assertTrue( $r->signed, $purpose );
		}
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->seal( array( 's' => 1, 'p' => 11, 'x' => time() + 60 ) ), 'playback' ) ) ); // still a draft
	}

	public function test_a_signed_reference_is_refused_when_a_callback_says_no(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()
			->with( true, \Mockery::on( static fn( $r ) => $r instanceof Resource && $r->signed ), 0, 'playback' )
			->andReturn( false );
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->seal( array( 's' => 1, 'x' => time() + 60 ) ), 'playback' ) ) );
	}

	// ---- A visitor's signed reference expires in 12 hours (owner, 2026-12-16) -------------------

	public function test_a_visitor_s_signed_reference_expires_in_12_hours(): void {
		foreach ( array( 10, 0 ) as $post ) { // on a post (it had no expiry) and outside one (it had 7 days)
			$claims = Ref::open( Access::mint( new Resource( $post, 'mux:abc', '', '', false, true ) ) );
			$this->assertSame( array( 0, 1 ), array( $claims['u'], $claims['s'] ), "post $post" );
			$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, $claims['x'], 5, "post $post" );
		}
		// A gated one keeps its 3 hours, a member's its 12.
		$this->assertEqualsWithDelta( time() + Access::GATED_TTL, Ref::open( Access::mint( new Resource( 10, 'mux:abc', '', '', true, true ) ) )['x'], 5 );
		$this->user = 5;
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, Ref::open( Access::mint( new Resource( 10, 'mux:abc', '', '', false, true ) ) )['x'], 5 );
	}

	public function test_a_visitor_s_signed_reference_works_until_it_expires(): void {
		$ref = Access::mint( new Resource( 10, 'mux:abc', '', '', false, true ) );
		$x   = Ref::open( $ref )['x'];
		$this->assertSame( 'ok', $this->code( Access::check( $ref, 'playback', $x - 1 ) ) );
		$this->assertSame( 'cueflag_expired:410', $this->code( Access::check( $ref, 'playback', $x ) ) );
	}

	public function test_the_ttl_filter_can_shorten_a_signed_reference_but_not_lengthen_it(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->once()->andReturn( 3650 * DAY_IN_SECONDS );
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, Ref::open( Access::mint( new Resource( 10, 'mux:abc', '', '', false, true ) ) )['x'], 5 );
		Filters\expectApplied( 'cueflag_ref_ttl' )->once()->andReturn( 0 );
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, Ref::open( Access::mint( new Resource( 0, 'mux:abc', '', '', false, true ) ) )['x'], 5 );
		Filters\expectApplied( 'cueflag_ref_ttl' )->once()->andReturn( 600 );
		$this->assertEqualsWithDelta( time() + 600, Ref::open( Access::mint( new Resource( 10, 'mux:abc', '', '', false, true ) ) )['x'], 5 );
	}

	public function test_an_old_signed_reference_that_never_expires_is_refused_once(): void {
		// Sealed between U-4's first commit and this one: s = 1, x = 0. The 410 makes the client
		// offer a reload, which mints one that expires.
		Filters\expectApplied( 'cueflag_can_view' )->never(); // refused before any policy runs
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $this->seal( array( 's' => 1 ) ), $purpose ) ), $purpose );
		}
	}

	public function test_an_old_postless_signed_reference_of_7_days_is_refused_once(): void {
		$long = $this->seal( array( 'p' => 0, 'r' => 0, 's' => 1, 'x' => time() + Access::LOOSE_TTL ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $long, 'playback' ) ) );
		$this->assertSame( 'ok', $this->code( Access::check( $long, 'playback', time() + Access::LOOSE_TTL - Access::MEMBER_TTL ) ) ); // 12 h left: as a new one
		$this->assertSame( 'ok', $this->code( Access::check( $this->seal( array( 'p' => 0, 'r' => 0, 's' => 1, 'x' => time() + Access::MEMBER_TTL ) ), 'playback' ) ) );
	}

	public function test_a_signed_reference_from_a_server_whose_clock_runs_ahead_still_opens(): void {
		// Minted on a web server up to 5 minutes ahead of this one: still one mint() made.
		$this->assertSame( 5 * MINUTE_IN_SECONDS, Access::SKEW );
		$ahead = $this->seal( array( 'p' => 0, 'r' => 0, 's' => 1, 'x' => time() + Access::MEMBER_TTL + 4 * MINUTE_IN_SECONDS ) );
		$this->assertSame( 'ok', $this->code( Access::check( $ahead, 'playback' ) ) );
		$beyond = $this->seal( array( 'p' => 0, 'r' => 0, 's' => 1, 'x' => time() + Access::MEMBER_TTL + 6 * MINUTE_IN_SECONDS ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $beyond, 'playback' ) ) );
	}

	public function test_a_schema_1_reference_on_a_post_still_checks(): void {
		// What 0.2.0–0.3.0 sealed: nine claims, `v` = 1. Cached public pages carry these.
		$json = (string) json_encode( array( 'v' => 1, 'p' => 10, 'm' => 'mux:abc', 't' => '', 'c' => '', 'u' => 0, 'x' => 0, 'r' => 1796000000, 'g' => 0 ), JSON_UNESCAPED_SLASHES );
		$ref  = ( new \ReflectionMethod( Ref::class, 'box' ) )->invoke( null, $json );
		$r    = Access::check( $ref, 'cues' );
		$this->assertInstanceOf( Resource::class, $r );
		$this->assertSame( array( 10, 'mux:abc', false, '', false ), array( $r->post_id, $r->media, $r->signed, $r->scope, $r->live ) );
	}

	/** A schema 1 reference (0.2.0–0.3.0), boxed as those versions did: nine claims, `v` = 1. */
	private function seal_v1( array $claims ): string {
		$claims += array( 'v' => 1, 'p' => 10, 'm' => 'mux:abc', 't' => '', 'c' => '', 'u' => 0, 'x' => 0, 'r' => 1796000000, 'g' => 0 );
		return ( new \ReflectionMethod( Ref::class, 'box' ) )->invoke( null, (string) json_encode( $claims, JSON_UNESCAPED_SLASHES ) );
	}

	public function test_playback_is_a_purpose(): void {
		$this->assertSame( array( 'render', 'transcript', 'cues', 'playback', 'progress' ), Access::PURPOSES );
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'playback' ) );
		$this->assertSame( 'ok', $this->code( Access::check( $this->mint( 10 ), 'playback' ) ) );
	}

	public function test_progress_is_a_purpose_the_filter_sees(): void {
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'progress' ) );
		$this->assertSame( 'ok', $this->code( Access::check( $this->mint( 10 ), 'progress' ) ) );
		// A lesson's (scoped) resource starts at false: only its integration's true opens it.
		Filters\expectApplied( 'cueflag_can_view' )->once()
			->with( false, \Mockery::type( Resource::class ), 5, 'progress' )
			->andReturn( true );
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), 5, 'progress' ) );
	}

	public function test_the_filter_sees_the_playback_purpose(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()
			->with( true, \Mockery::type( Resource::class ), 0, 'playback' )
			->andReturn( false );
		$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), 0, 'playback' ) );
	}

	public function test_with_no_integration_signed_media_is_allowed_for_every_purpose_and_every_viewer(): void {
		// Owner, 2026-12-16: "if it's a signed playback id, it should sign it". WordPress's own
		// checks still apply (see test_signed_media_still_needs_wordpress_s_yes).
		$signed = new Resource( 10, 'mux:abc', '', '', false, true );
		foreach ( array( 0, 1, 5 ) as $uid ) { // a visitor, user 1 (reads everything), and a member
			foreach ( Access::PURPOSES as $purpose ) {
				$this->assertTrue( Access::can_view( $signed, $uid, $purpose ), "$uid $purpose" );
			}
		}
	}

	public function test_signed_media_still_needs_wordpress_s_yes(): void {
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertFalse( Access::can_view( new Resource( 11, 'mux:abc', '', '', false, true ), 0, $purpose ), "draft $purpose" );
			$this->assertFalse( Access::can_view( new Resource( 12, 'mux:abc', '', '', false, true ), 0, $purpose ), "password $purpose" );
			$this->assertFalse( Access::can_view( new Resource( 99, 'mux:abc', '', '', false, true ), 0, $purpose ), "missing $purpose" );
		}
		$this->assertTrue( Access::can_view( new Resource( 11, 'mux:abc', '', '', false, true ), 1, 'playback' ) ); // a draft its reader may read
	}

	// The minimum role for signed videos (security audit F-1; owner, 2026-12-24): the post's author must have it.

	/** @return array<string, array{0: ?string, 1: list<string>}> the setting (null: never saved), and the authors' roles it lets through */
	public static function minimum_roles(): array {
		return array(
			'never saved'   => array( null, array( 'administrator', 'editor' ) ),
			'administrator' => array( 'administrator', array( 'administrator' ) ),
			'editor'        => array( 'editor', array( 'administrator', 'editor' ) ),
			'author'        => array( 'author', array( 'administrator', 'editor', 'author' ) ),
			'contributor'   => array( 'contributor', array( 'administrator', 'editor', 'author', 'contributor' ) ),
			'garbage'       => array( 'anyone', array( 'administrator', 'editor' ) ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'minimum_roles' )]
	public function test_signed_media_plays_only_in_posts_by_authors_with_the_minimum_role( ?string $minimum, array $allowed ): void {
		$this->settings = null === $minimum ? array() : array( 'signed_role' => $minimum );
		foreach ( array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' ) as $role ) {
			$this->role = $role;
			foreach ( Access::PURPOSES as $purpose ) {
				foreach ( array( 0, 1, 3 ) as $viewer ) { // a visitor, an administrator and the author: who watches doesn't matter
					$this->assertSame( in_array( $role, $allowed, true ), Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), $viewer, $purpose ), "$role $purpose $viewer" );
				}
			}
			$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'render' ), "unsigned, $role" );
		}
	}

	public function test_a_low_author_can_t_preview_a_signed_video_in_a_draft(): void {
		$this->role = 'contributor';
		Functions\when( 'user_can' )->alias( fn( $uid, $cap, $id = null ) => null === $id ? self::role_has( $this->role, $cap ) : 3 === $uid ); // may read their own draft
		$this->assertTrue( Access::can_view( new Resource( 11, 'mux:abc', '', '' ), 3, 'render' ) );
		$this->assertFalse( Access::can_view( new Resource( 11, 'mux:abc', '', '', false, true ), 3, 'playback' ) );
	}

	public function test_a_callback_can_t_undo_the_minimum_role_and_isn_t_asked(): void {
		$this->role = 'author';
		Filters\expectApplied( 'cueflag_can_view' )->never();
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), 5, $purpose ), $purpose );
		}
	}

	public function test_a_post_with_no_author_or_one_who_is_gone_has_no_role(): void {
		$this->settings = array( 'signed_role' => 'contributor' );
		$this->assertFalse( Access::can_view( new Resource( 13, 'mux:abc', '', '', false, true ), 0, 'playback' ) );
		$this->posts[10]->post_author = 77; // deleted: user_can() is false
		$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), 0, 'playback' ) );
	}

	public function test_the_minimum_role_leaves_scoped_and_postless_media_alone(): void {
		$this->role = 'subscriber';
		$this->assertTrue( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, true ), 0, 'playback' ) );
		$lesson = new Resource( 10, 'mux:abc', '', '', false, true, 'fc_lesson:4' );
		Filters\expectApplied( 'cueflag_can_view' )->once()->with( false, $lesson, 5, 'playback' )->andReturn( true );
		$this->assertTrue( Access::can_view( $lesson, 5, 'playback' ) ); // its integration's to decide
	}

	public function test_a_reference_already_handed_out_stops_when_the_role_or_the_setting_changes(): void {
		$ref = $this->seal( array( 's' => 1, 'x' => time() + 60 ) );
		$this->assertSame( 'ok', $this->code( Access::check( $ref, 'playback' ) ) );
		$this->settings = array( 'signed_role' => 'administrator' );
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $ref, 'playback' ) ) );
		$this->settings = array();
		$this->role     = 'author';
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $ref, 'playback' ) ) );
	}

	public function test_a_signed_resource_outside_any_post_starts_at_true(): void {
		// No post to check: the filter alone decides, from true as for unsigned media.
		$this->assertTrue( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, true ), 0, 'playback' ) );
		Filters\expectApplied( 'cueflag_can_view' )->once()->with( true, \Mockery::type( Resource::class ), 0, 'render' )->andReturn( false );
		$this->assertFalse( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, true ), 0, 'render' ) );
	}

	public function test_a_signed_scoped_resource_still_needs_its_integration_s_true(): void {
		$both = new Resource( 10, 'mux:abc', '', '', false, true, 'fc_lesson:4' );
		foreach ( Access::PURPOSES as $purpose ) {
			$this->assertFalse( Access::can_view( $both, 5, $purpose ), $purpose );
		}
		Filters\expectApplied( 'cueflag_can_view' )->once()->with( false, $both, 5, 'playback' )->andReturn( true );
		$this->assertTrue( Access::can_view( $both, 5, 'playback' ) );
	}

	public function test_with_no_integration_a_scoped_resource_is_refused(): void {
		foreach ( array( 0, 1 ) as $uid ) {
			foreach ( Access::PURPOSES as $purpose ) {
				$this->assertFalse( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), $uid, $purpose ), "$uid $purpose" );
				$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), $uid, $purpose ), "$uid $purpose on a post" );
			}
		}
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'render' ) ); // unsigned, unscoped, published: unchanged
	}

	public function test_a_scoped_resource_starts_the_filter_at_false(): void {
		$scoped = new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' );
		Filters\expectApplied( 'cueflag_can_view' )->once()->with( false, $scoped, 0, 'cues' )->andReturn( true );
		$this->assertTrue( Access::can_view( $scoped, 0, 'cues' ) );
	}

	public function test_a_scoped_resource_needs_a_literal_true(): void {
		$scoped = new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' );
		foreach ( array( 1, 'yes', new \WP_Error( 'nope' ), null, array( true ) ) as $answer ) {
			Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( $answer );
			$this->assertFalse( Access::can_view( $scoped, 0, 'cues' ), get_debug_type( $answer ) );
		}
	}

	public function test_an_integration_that_minds_its_own_scope_leaves_another_s_refused(): void {
		// What the docblock asks for: answer for your own prefix, pass $allowed through otherwise.
		$fc = static fn( $allowed, Resource $r ) => str_starts_with( $r->scope, 'fc_lesson:' ) ? true : $allowed;
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( $fc );
		$this->assertTrue( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), 5, 'cues' ) );
		$this->assertFalse( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, false, 'acme_session:3' ), 5, 'cues' ) );
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 5, 'cues' ) ); // passed through: true
	}

	public function test_a_filter_that_answers_true_for_any_member_unlocks_every_scope(): void {
		// Pinned, not wanted: core can't tell whose true it is, so a scope is only as safe as the
		// least careful cueflag_can_view callback. "Any logged-in member may watch" written as a
		// bare true (instead of passing $allowed through) opens fc_lesson:* to every member.
		// Access::can_view()'s filter docblock says so; this test keeps it honest.
		Filters\expectApplied( 'cueflag_can_view' )->andReturnUsing( static fn( $allowed, $r, $uid ) => $uid > 0 ? true : $allowed );
		$this->assertTrue( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), 5, 'cues' ) );
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), 5, 'playback' ) );
		$this->assertFalse( Access::can_view( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ), 0, 'cues' ) ); // its $allowed for visitors
	}

	public function test_mint_seals_scope_signed_and_live(): void {
		$claims = Ref::open( Access::mint( new Resource( 0, 'mux:abc', '', '', false, true, 'fc_lesson:4', true ) ) );
		$this->assertSame( array( 2, 'fc_lesson:4', 1, 1 ), array( $claims['v'], $claims['k'], $claims['s'], $claims['l'] ) );
		$claims = Ref::open( $this->mint( 10 ) );
		$this->assertSame( array( 2, '', 0, 0 ), array( $claims['v'], $claims['k'], $claims['s'], $claims['l'] ) );
	}

	public function test_a_schema_1_reference_outside_any_post_is_retired(): void {
		// 0.3.0's FluentCommunity lesson references: postless and bound to no lesson. The client
		// offers a reload, which mints a lesson-bound schema 2 one.
		$ref = $this->seal_v1( array( 'p' => 0, 'r' => 0, 'x' => time() + 3600 ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $ref, 'cues' ) ) );
		$this->user = 5;
		$ref        = $this->seal_v1( array( 'p' => 0, 'r' => 0, 'u' => 5, 'x' => time() + 3600 ) );
		Filters\expectApplied( 'cueflag_can_view' )->never(); // refused before any policy runs
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $ref, 'transcript' ) ) );
	}

	public function test_a_schema_2_reference_outside_any_post_still_checks(): void {
		// A template, an archive: unscoped and postless, as before.
		$this->assertSame( 'ok', $this->code( Access::check( Access::mint( new Resource( 0, 'mux:abc', '', '' ) ), 'cues' ) ) );
	}

	public function test_a_schema_1_reference_on_a_post_whose_version_matches_is_unsigned_and_unscoped(): void {
		$this->user = 6;
		$r          = Access::check( $this->seal_v1( array( 'u' => 5, 'x' => time() + 3600 ) ), 'cues' );
		$this->assertSame( 'cueflag_wrong_user:403', $this->code( $r ) ); // still bound to its member
		$this->user = 5;
		$r          = Access::check( $this->seal_v1( array( 'u' => 5, 'x' => time() + 3600 ) ), 'playback' );
		$this->assertInstanceOf( Resource::class, $r );
		$this->assertSame( array( 10, false, '', false ), array( $r->post_id, $r->signed, $r->scope, $r->live ) );
		$this->assertSame( 'cueflag_stale:410', $this->code( Access::check( $this->seal_v1( array( 'u' => 5, 'x' => time() + 3600, 'r' => 1795999999 ) ), 'cues' ) ) );
	}

	public function test_a_lesson_scoped_reference_reaches_the_filter_with_its_scope(): void {
		$this->user = 5;
		$ref        = Access::mint( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ) );
		Filters\expectApplied( 'cueflag_can_view' )->once()
			->with( false, \Mockery::on( static fn( $r ) => $r instanceof Resource && 'fc_lesson:4' === $r->scope && 0 === $r->post_id ), 5, 'transcript' )
			->andReturn( true );
		$r = Access::check( $ref, 'transcript' );
		$this->assertInstanceOf( Resource::class, $r );
		$this->assertSame( 'fc_lesson:4', $r->scope );
	}

	public function test_a_lesson_scoped_reference_is_refused_with_no_integration(): void {
		$this->user = 5;
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( Access::mint( new Resource( 0, 'mux:abc', '', '', false, false, 'fc_lesson:4' ) ), 'cues' ) ) );
	}

	public function test_owner_is_null_without_a_post_or_an_author(): void {
		$this->assertNull( ( new Resource( 0, 'mux:abc', '', '' ) )->owner() );
		$this->assertNull( ( new Resource( 13, 'mux:abc', '', '' ) )->owner() ); // never read_post for user 0
		$this->assertNull( ( new Resource( 99, 'mux:abc', '', '' ) )->owner() );
	}

	public function test_unpublished_and_password_protected(): void {
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->mint( 11 ), 'cues' ) ) );
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->mint( 12 ), 'transcript' ) ) );
		$this->user = 1; // an editor previewing a draft
		$this->assertSame( 'ok', $this->code( Access::check( $this->mint( 11, false, 1 ), 'cues' ) ) );
	}

	public function test_never_read_post_for_a_visitor(): void {
		Access::check( $this->mint( 11 ), 'cues' );
		Access::can_view( new Resource( 11, 'mux:abc', '', '' ), 0, 'render' );
		$this->assertSame( array(), $this->asked );
	}

	public function test_deleted_or_trashed_post(): void {
		$ref = $this->mint( 10 );
		unset( $this->posts[10] );
		$this->assertSame( 'cueflag_stale:410', $this->code( Access::check( $ref, 'cues' ) ) );
		$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'render' ) );
		$this->posts[11]->post_status = 'trash';
		$this->assertFalse( Access::can_view( new Resource( 11, 'mux:abc', '', '' ), 0, 'render' ) );
	}

	public function test_member_reference_is_bound_to_the_member(): void {
		$ref = $this->mint( 10, false, 5 );
		$this->assertSame( 'cueflag_login:401', $this->code( Access::check( $ref, 'cues' ) ) ); // logged out, or no nonce
		$this->user = 6;
		$this->assertSame( 'cueflag_wrong_user:403', $this->code( Access::check( $ref, 'cues' ) ) );
		$this->user = 5;
		$this->assertSame( 'ok', $this->code( Access::check( $ref, 'cues' ) ) );
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, Ref::open( $ref )['x'], 5 );
	}

	public function test_visitor_reference_is_bound_to_visitors(): void {
		$ref        = $this->mint( 10 );
		$this->user = 5; // u must equal the viewer exactly
		$this->assertSame( 'cueflag_wrong_user:403', $this->code( Access::check( $ref, 'cues' ) ) );
	}

	public function test_gated_visitor_reference_is_short_lived(): void {
		$claims = Ref::open( $this->mint( 10, true ) );
		$this->assertSame( array( 0, 1 ), array( $claims['u'], $claims['g'] ) );
		$this->assertEqualsWithDelta( time() + Access::GATED_TTL, $claims['x'], 5 );
		$this->assertSame( 3 * HOUR_IN_SECONDS, Access::GATED_TTL );
		$this->assertSame( 12 * HOUR_IN_SECONDS, Access::MEMBER_TTL );
	}

	public function test_a_gated_member_reference_lasts_as_a_member_s(): void {
		$claims = Ref::open( $this->mint( 10, true, 5 ) );
		$this->assertSame( array( 5, 1 ), array( $claims['u'], $claims['g'] ) );
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, $claims['x'], 5 );
	}

	public function test_a_visitor_reference_outside_a_post_expires(): void {
		$claims = Ref::open( Access::mint( new Resource( 0, 'mux:abc', '', '' ) ) );
		$this->assertSame( 0, $claims['r'] );
		$this->assertEqualsWithDelta( time() + Access::LOOSE_TTL, $claims['x'], 5 );
	}

	public function test_expired_at_the_second_and_stale(): void {
		$ref = $this->mint( 10, true );
		$x   = Ref::open( $ref )['x'];
		$this->assertSame( 'ok', $this->code( Access::check( $ref, 'cues', $x - 1 ) ) );
		$this->assertSame( 'cueflag_expired:410', $this->code( Access::check( $ref, 'cues', $x ) ) ); // x <= now
		$ref = $this->mint( 10 );
		$this->posts[10]->modified++; // the post was edited
		$this->assertSame( 'cueflag_stale:410', $this->code( Access::check( $ref, 'cues' ) ) );
	}

	public function test_an_edit_retires_a_member_reference_too(): void {
		$ref = $this->mint( 10, false, 5 );
		$this->posts[10]->modified++;
		$this->user = 5;
		$this->assertSame( 'cueflag_stale:410', $this->code( Access::check( $ref, 'cues' ) ) );
	}

	public function test_forged_and_altered(): void {
		$ref    = $this->mint( 10 );
		$ref[5] = 'A' === $ref[5] ? 'B' : 'A';
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $ref, 'cues' ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( '', 'cues' ) ) );
	}

	public function test_another_site_s_reference(): void {
		$ref = $this->mint( 10 );
		Functions\when( 'get_current_blog_id' )->justReturn( 2 );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $ref, 'cues' ) ) );
	}

	public function test_claims_that_should_expire_but_do_not_are_refused(): void {
		$this->user = 5;
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $this->seal( array( 'u' => 5 ) ), 'cues' ) ) );
		$this->user = 0;
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $this->seal( array( 'g' => 1 ) ), 'cues' ) ) );
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $this->seal( array( 'p' => 0, 'r' => 0 ) ), 'cues' ) ) ); // nothing would ever retire it
		$this->assertSame( 'cueflag_bad_ref:410', $this->code( Access::check( $this->seal( array( 'p' => 0, 'r' => 5, 'x' => time() + 60 ) ), 'cues' ) ) ); // a version with no post
		$this->assertSame( 'ok', $this->code( Access::check( $this->seal( array() ), 'cues' ) ) );
	}

	public function test_unknown_purpose_is_refused(): void {
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->mint( 10 ), 'download' ) ) );
		$this->assertFalse( Access::can_view( new Resource( 10, 'mux:abc', '', '' ), 0, 'download' ) );
	}

	public function test_filter_decides_last_and_sees_the_context(): void {
		Filters\expectApplied( 'cueflag_can_view' )->once()
			->with( true, \Mockery::on( static fn( $r ) => $r instanceof Resource && 10 === $r->post_id && $r->gated ), 0, 'transcript' )
			->andReturn( false );
		$this->assertSame( 'cueflag_denied:403', $this->code( Access::check( $this->mint( 10, true ), 'transcript' ) ) );
	}

	public function test_core_does_not_refuse_a_gated_visitor(): void {
		$this->assertSame( 'ok', $this->code( Access::check( $this->mint( 10, true ), 'transcript' ) ) ); // a ?key= bypass link (owner, Q5)
	}

	public function test_the_filter_can_refuse_but_not_open_what_wordpress_refuses(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( true );
		$this->assertFalse( Access::can_view( new Resource( 11, 'mux:abc', '', '' ), 0, 'cues' ) ); // a draft
		$this->assertFalse( Access::can_view( new Resource( 12, 'mux:abc', '', '' ), 0, 'cues' ) ); // password-protected
	}

	public function test_only_a_literal_true_from_the_filter_allows(): void {
		$r = new Resource( 10, 'mux:abc', '', '' );
		foreach ( array( new \WP_Error( 'nope' ), 1, 'yes', null, array( true ) ) as $answer ) {
			Filters\expectApplied( 'cueflag_can_view' )->once()->andReturn( $answer );
			$this->assertFalse( Access::can_view( $r, 0, 'cues' ), get_debug_type( $answer ) );
		}
	}

	public function test_signed_resources_start_at_true_and_still_need_a_literal_true(): void {
		$signed = new Resource( 10, 'mux:abc', '', '', false, true );
		$this->assertTrue( Access::can_view( $signed, 0, 'render' ) );
		Filters\expectApplied( 'cueflag_can_view' )->with( true, $signed, 0, 'render' )->andReturn( 1 ); // truthy is not an affirmative allow
		$this->assertFalse( Access::can_view( $signed, 0, 'render' ) );
	}

	public function test_signed_resources_need_a_literal_true_and_wordpress_s_yes(): void {
		Filters\expectApplied( 'cueflag_can_view' )->andReturn( true );
		$this->assertTrue( Access::can_view( new Resource( 10, 'mux:abc', '', '', false, true ), 0, 'cues' ) );
		$this->assertFalse( Access::can_view( new Resource( 11, 'mux:abc', '', '', false, true ), 0, 'cues' ) ); // still a draft
	}

	public function test_ttl_filter_can_only_shorten(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->andReturn( 3650 * DAY_IN_SECONDS );
		$this->assertEqualsWithDelta( time() + Access::GATED_TTL, Ref::open( $this->mint( 10, true ) )['x'], 5 );
		$this->assertEqualsWithDelta( time() + 3650 * DAY_IN_SECONDS, Ref::open( $this->mint( 10 ) )['x'], 5 ); // from none, anything is shorter
	}

	public function test_ttl_filter_zero_never_makes_a_bound_reference_immortal(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->andReturn( 0 );
		$this->assertEqualsWithDelta( time() + Access::MEMBER_TTL, Ref::open( $this->mint( 10, false, 5 ) )['x'], 5 );
		$this->assertEqualsWithDelta( time() + Access::GATED_TTL, Ref::open( $this->mint( 10, true ) )['x'], 5 );
		$this->assertEqualsWithDelta( time() + Access::LOOSE_TTL, Ref::open( Access::mint( new Resource( 0, 'mux:abc', '', '' ) ) )['x'], 5 );
	}

	public function test_ttl_filter_shortens(): void {
		Filters\expectApplied( 'cueflag_ref_ttl' )->andReturn( 60 );
		$this->assertEqualsWithDelta( time() + 60, Ref::open( $this->mint( 10, false, 5 ) )['x'], 5 );
	}

	public function test_mint_fails_soft_and_logs_once(): void {
		$log = tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$long = new Resource( 10, 'mux:abc', 'u:https://media.example.com/' . str_repeat( 'a', 1600 ), '' );
			$this->assertNull( Access::mint( $long ) );
			$this->assertNull( Access::mint( new Resource( 10, 'mux:abc', "u:\xff", '' ) ) ); // not UTF-8
			$text = (string) file_get_contents( $log );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
		$this->assertSame( 1, substr_count( $text, 'could not be minted' ) );
		$this->assertStringNotContainsString( 'media.example.com', $text );
	}

	public function test_mint_without_sodium_or_a_salt_returns_null(): void {
		Functions\when( 'wp_salt' )->justReturn( '' );
		$log = tempnam( sys_get_temp_dir(), 'cueflag' );
		$was = ini_set( 'error_log', $log );
		try {
			$this->assertNull( Access::mint( new Resource( 10, 'mux:abc', '', '' ) ) );
		} finally {
			ini_set( 'error_log', (string) $was );
			unlink( $log );
		}
	}

	public function test_mint_catches_any_exception(): void {
		Functions\when( 'wp_salt' )->alias( static function () {
			throw new \Exception( 'from below' ); // e.g. Random\RandomException, SodiumException
		} );
		$was = ini_set( 'error_log', '/dev/null' );
		try {
			$this->assertNull( Access::mint( new Resource( 10, 'mux:abc', '', '' ) ) );
		} finally {
			ini_set( 'error_log', (string) $was );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_guard_leaves_a_public_render_cacheable(): void {
		Access::guard( new Resource( 10, 'mux:abc', '', '' ), 0 );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_guard_on_a_gated_render_that_mints_nothing(): void {
		Access::guard( new Resource( 10, 'mux:abc', '', '', true ), 0 );
		$this->assertTrue( DONOTCACHEPAGE );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_guard_on_a_member_s_render_that_mints_nothing(): void {
		Access::guard( new Resource( 10, 'mux:abc', '', '' ), 5 );
		$this->assertTrue( DONOTCACHEPAGE );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_gated_or_member_renders_are_not_page_cached(): void {
		$this->mint( 10 );
		$this->assertFalse( defined( 'DONOTCACHEPAGE' ) );
		$this->mint( 10, true );
		$this->assertTrue( DONOTCACHEPAGE );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_member_renders_are_not_page_cached(): void {
		$this->mint( 10, false, 5 );
		$this->assertTrue( DONOTCACHEPAGE );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_gated_render_is_not_page_cached_even_when_minting_fails(): void {
		Functions\when( 'wp_salt' )->justReturn( '' );
		ini_set( 'error_log', '/dev/null' );
		$this->assertNull( Access::mint( new Resource( 10, 'mux:abc', '', '', true ) ) );
		$this->assertTrue( DONOTCACHEPAGE );
	}
}
