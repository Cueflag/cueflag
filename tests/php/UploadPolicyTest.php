<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\UploadPolicy;
use FluentCommunity\App\Models\User;
use FluentCommunity\App\Services\Helper;
use FluentCommunity\Modules\Course\Model\Course;
use FluentCommunity\Modules\Course\Model\CourseLesson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Who may upload a video to Mux, from the post editor or FluentCommunity's lesson editor (upload
 * plan Task 2: the owner's answers Q1 and Q2). WordPress's answers are stubs; FC's are the fakes in
 * stubs/fluent-community.php, loaded only by the tests that need FC (fc()), so one test can run
 * with FC missing.
 */
final class UploadPolicyTest extends TestCase {
	/** Roles as capabilities: what current_user_can() answers ("cap" or "cap:post"). */
	private array $caps = array();

	private const EDITOR      = array( 'edit_posts', 'upload_files', 'edit_post:10', 'edit_others_posts' );
	private const AUTHOR      = array( 'edit_posts', 'upload_files', 'edit_post:10' );
	private const CONTRIBUTOR = array( 'edit_posts', 'edit_post:10', 'edit_others_posts' );

	protected function setUp(): void {
		parent::setUp();
		$this->caps = array();
		Functions\when( 'current_user_can' )->alias( fn( $cap, ...$args ) => in_array( $args ? $cap . ':' . $args[0] : $cap, $this->caps, true ) );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
	}

	protected function tearDown(): void {
		if ( class_exists( Helper::class, false ) ) {
			Helper::reset();
			Course::reset();
			CourseLesson::reset();
		}
		parent::tearDown();
	}

	/**
	 * FC's fakes, with lesson 21 in course 7 (made by user 9) and the current user 5 holding FC
	 * permissions $permissions.
	 */
	private function fc( array $permissions = array( 'read' => true, 'course_creator' => true, 'course_admin' => true ) ): void {
		require_once __DIR__ . '/stubs/fluent-community.php';
		$course                 = new Course( 7, created_by: 9 );
		Course::$rows[7]        = $course;
		CourseLesson::$rows[21] = new CourseLesson( 21, 7, '', course: $course );
		Helper::$user           = new User( 5, $permissions );
	}

	// In a post (Q1)

	public function test_an_editor_may_upload_in_a_post_they_can_edit(): void {
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->twice()->with( true, 5, \Mockery::anyOf( 10, 0 ), 0 );
		$this->assertTrue( UploadPolicy::can_upload( array( 'post' => 10 ) ) );
		$this->assertTrue( UploadPolicy::may_upload_at_all() );
	}

	public function test_an_author_is_refused_by_default(): void {
		$this->caps = self::AUTHOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->twice()->with( false, 5, \Mockery::anyOf( 10, 0 ), 0 );
		$this->assertFalse( UploadPolicy::can_upload( array( 'post' => 10 ) ) );
		$this->assertFalse( UploadPolicy::may_upload_at_all() );
	}

	public function test_the_filter_may_allow_an_author(): void {
		$this->caps = self::AUTHOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->andReturn( true );
		$this->assertTrue( UploadPolicy::can_upload( array( 'post' => 10 ) ) );
		$this->assertTrue( UploadPolicy::may_upload_at_all() );
	}

	public function test_only_a_literal_true_from_the_filter_allows(): void {
		$this->caps = self::EDITOR;
		foreach ( array( 1, '1', 'yes', array( true ), null ) as $answer ) {
			Filters\expectApplied( 'cueflag_can_upload_mux_video' )->andReturn( $answer );
			$this->assertFalse( UploadPolicy::can_upload( array( 'post' => 10 ) ), var_export( $answer, true ) );
			$this->assertFalse( UploadPolicy::may_upload_at_all(), var_export( $answer, true ) );
		}
	}

	public function test_the_filter_can_t_allow_someone_without_upload_files(): void {
		$this->caps = self::CONTRIBUTOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'post' => 10 ) ) );
		$this->assertFalse( UploadPolicy::may_upload_at_all() );
	}

	public function test_a_post_they_can_t_edit_is_refused_before_the_filter(): void {
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'post' => 11 ) ) );
	}

	public function test_post_0_or_a_negative_post_is_refused_even_where_edit_post_allows_it(): void {
		$this->caps = array_merge( self::EDITOR, array( 'edit_post:0', 'edit_post:-10' ) );
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'post' => 0 ) ) );
		$this->assertFalse( UploadPolicy::can_upload( array( 'post' => -10 ) ) );
	}

	// In a lesson (Q2)

	public function test_a_course_admin_with_upload_files_may_upload_in_a_lesson(): void {
		$this->fc();
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->once()->with( true, 5, 0, 21 );
		$this->assertTrue( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	public function test_a_course_creator_may_upload_in_their_own_course_only(): void {
		$this->fc( array( 'read' => true, 'course_creator' => true ) );
		$this->caps = self::EDITOR;
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ), 'someone else\'s course' );
		Course::$rows[7]->created_by = 5;
		$this->assertTrue( UploadPolicy::can_upload( array( 'lesson' => 21 ) ), 'their own course' );
	}

	public function test_a_site_admin_may_upload_in_any_lesson(): void {
		$this->fc( array( 'read' => true, 'course_creator' => true ) );
		Helper::$super = true;
		$this->caps    = self::EDITOR;
		$this->assertTrue( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	public function test_an_inactive_fc_profile_is_refused(): void {
		$this->fc();
		Helper::$profile = (object) array( 'user_id' => 5, 'status' => 'blocked' );
		$this->caps      = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	public function test_a_lesson_needs_upload_files(): void {
		$this->fc();
		$this->caps = self::CONTRIBUTOR; // an FC course admin, but no upload_files
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	public function test_a_lesson_needs_the_filter_too(): void {
		$this->fc();
		$this->caps = self::AUTHOR; // an FC course admin with upload_files, but the filter's default says no
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->once()->with( false, 5, 0, 21 );
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	public function test_a_lesson_fc_refuses_is_refused_whatever_the_filter_says(): void {
		$this->fc( array( 'read' => true ) );
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 22 ) ), 'no such lesson' );
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 0 ) ) );
	}

	public function test_a_lesson_is_refused_when_fc_throws(): void {
		$this->fc();
		CourseLesson::$throws = new \RuntimeException( 'database gone' );
		$this->caps           = self::EDITOR;
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_lesson_is_refused_with_fc_inactive(): void {
		$this->assertFalse( class_exists( CourseLesson::class ), 'FC\'s classes are missing in this process' );
		$this->caps = self::EDITOR;
		// Only the post below reaches the filter.
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->once()->with( true, 5, 10, 0 );
		$this->assertFalse( UploadPolicy::can_upload( array( 'lesson' => 21 ) ) );
		// A post still works without FC.
		$this->assertTrue( UploadPolicy::can_upload( array( 'post' => 10 ) ) );
	}

	// The shape of $where

	public static function bad_where(): array {
		return array(
			'nothing'           => array( array() ),
			'post and lesson'   => array( array( 'post' => 10, 'lesson' => 21 ) ),
			'post and more'     => array( array( 'post' => 10, 'site' => 1 ) ),
			'another key'       => array( array( 'page' => 10 ) ),
			'a list'            => array( array( 10 ) ),
			'post as a string'  => array( array( 'post' => '10' ) ),
			'post as a float'   => array( array( 'post' => 10.0 ) ),
			'lesson as a string' => array( array( 'lesson' => '21' ) ),
			'lesson as null'    => array( array( 'lesson' => null ) ),
		);
	}

	#[DataProvider( 'bad_where' )]
	public function test_anything_but_one_post_or_one_lesson_is_refused( array $where ): void {
		$this->fc();
		$this->caps = self::EDITOR;
		Filters\expectApplied( 'cueflag_can_upload_mux_video' )->never();
		$this->assertFalse( UploadPolicy::can_upload( $where ) );
	}
}
