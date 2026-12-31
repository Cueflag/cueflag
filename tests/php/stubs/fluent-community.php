<?php
/**
 * Minimal fakes of the FluentCommunity 2.16.0 (and 2.17.0) classes the integration calls, in FC's own
 * namespaces, with FC's signatures and only the methods Cueflag uses. Loaded by
 * FluentCommunityTest, UploadPolicyTest and UploadRoutesTest only. Each fake's behaviour is set
 * through public statics; reset() clears them between tests.
 */

namespace FluentCommunity\App\Services {
	class Helper {
		/** What getCurrentUser() returns: a user object, or false for a visitor (FC's own value). */
		public static mixed $user = false;

		/** What getCurrentProfile() returns: an XProfile-like object (status, user_id), or null when there's none. */
		public static mixed $profile = null;
		/** The "not set" value of $fresh_profile (null is a real answer: no profile). */
		public const NOT_SET = '__not_set__';
		/** What getCurrentProfile( false ) returns, when set (null included): FC's fresh read, past its unkeyed cache. */
		public static mixed $fresh_profile = self::NOT_SET;
		/** @var list<bool> getCurrentProfile()'s $cached arguments */
		public static array $profile_calls = array();
		/** What isSuperAdmin() answers (FC: the filtered `manage_options`). */
		public static bool $super = false;

		public static function getCurrentUser( $cached = true ) {
			return self::$user;
		}

		/** FC caches the profile in a static that isn't keyed by user, so a cached one may be another user's. */
		public static function getCurrentProfile( $cached = true ) {
			self::$profile_calls[] = (bool) $cached;
			if ( ! $cached && self::NOT_SET !== self::$fresh_profile ) {
				return self::$fresh_profile;
			}
			return self::$profile;
		}

		public static function isSuperAdmin( $userId = null ) {
			return self::$super;
		}

		public static function reset(): void {
			self::$user          = false;
			self::$profile       = null;
			self::$fresh_profile = self::NOT_SET;
			self::$profile_calls = array();
			self::$super         = false;
		}
	}
}

namespace FluentCommunity\App\Models {
	/** FC's User model, reduced to its ID and community permissions (getRolePermissions()). */
	class User {
		/** What hasCourseCreatorAccess() throws, if anything. */
		public ?\Throwable $throws = null;

		public function __construct(
			public int $ID = 0,
			public array $permissions = array( 'read' => true ),
		) {}

		public function getPermissions( $cached = true ) {
			return $this->permissions;
		}

		public function hasCourseCreatorAccess() {
			if ( null !== $this->throws ) {
				throw $this->throws;
			}
			return filter_var( $this->permissions['course_creator'] ?? false, FILTER_VALIDATE_BOOLEAN ); // as FC's Arr::isTrue()
		}
	}
}

namespace FluentCommunity\Modules\Course\Model {
	class Course {
		/** @var array<int, Course> what find() returns */
		public static array $rows = array();
		/** @var list<int> IDs of users who are course admins for every course */
		public static array $admins = array();

		public function __construct(
			public int $id = 0,
			public string $status = 'published',
			public string $type = 'course',
			public int $created_by = 0,
		) {}

		public static function find( $id ) {
			return self::$rows[ (int) $id ] ?? null;
		}

		/**
		 * FC: course_admin permission, or course_creator on a course they created. The fake: listed
		 * in $admins, or (for a fake User) FC's own rule over its permissions.
		 */
		public function isCourseAdmin( $user = null ) {
			if ( ! is_object( $user ) ) {
				return false;
			}
			if ( in_array( (int) $user->ID, self::$admins, true ) ) {
				return true;
			}
			if ( ! $user instanceof \FluentCommunity\App\Models\User ) {
				return false;
			}
			$permissions = $user->getPermissions();
			if ( ! empty( $permissions['course_admin'] ) ) {
				return true;
			}
			return ! empty( $permissions['course_creator'] ) && $this->created_by === $user->ID;
		}

		public static function reset(): void {
			self::$rows   = array();
			self::$admins = array();
		}
	}

	class CourseLesson {
		/** @var array<int, CourseLesson> what find() returns */
		public static array $rows = array();
		/** @var list<array{0: string, 1: mixed}> the where() calls, for the one-query check */
		public static array $wheres = array();
		/** What find() throws, if anything (a failing query, say). */
		public static ?\Throwable $throws = null;

		public function __construct(
			public int $id = 0,
			public int $space_id = 0,
			public ?string $message = '',
			public string $type = 'course_lesson',
			public string $status = 'published',
			public ?Course $course = null, // FC: a belongsTo relation, read as a property
		) {}

		public static function find( $id ) {
			if ( null !== self::$throws ) {
				throw self::$throws;
			}
			return self::$rows[ (int) $id ] ?? null;
		}

		/** FC's query builder, reduced to where( column, value )->pluck( column[, key] ) over $rows. */
		public static function where( $column, $value ) {
			self::$wheres[] = array( $column, $value );
			$rows = array_filter( self::$rows, static fn( $r ) => $r->{$column} === $value );
			return new class( $rows ) {
				public function __construct( private array $rows ) {}

				public function pluck( $column, $key = null ) {
					$values = array();
					foreach ( $this->rows as $r ) {
						if ( null === $key ) {
							$values[] = $r->{$column};
						} else {
							$values[ $r->{$key} ] = $r->{$column};
						}
					}
					return new \ArrayIterator( $values );
				}
			};
		}

		public static function reset(): void {
			self::$rows   = array();
			self::$wheres = array();
			self::$throws = null;
		}
	}
}

namespace FluentCommunity\Modules\Course\Services {
	class CourseHelper {
		/** @var list<int> course IDs the current user is enrolled in */
		public static array $enrolled = array();
		/** @var list<int> lesson IDs canAccessLesson() refuses */
		public static array $locked = array();
		/** @var list<array> canAccessLesson()'s arguments, to check what was passed */
		public static array $access_calls = array();

		public static function isEnrolled( $courseId, $userId = null ) {
			return (bool) self::getCourseEnrollment( $courseId, $userId );
		}

		public static function getCourseEnrollment( $courseId, $userId = null ) {
			return in_array( (int) $courseId, self::$enrolled, true ) ? (object) array( 'space_id' => (int) $courseId, 'status' => 'active' ) : null;
		}

		public static function canAccessLesson( $lesson, $course, $user, $enrollment ) {
			self::$access_calls[] = array( $lesson, $course, $user, $enrollment );
			return ! in_array( (int) $lesson->id, self::$locked, true );
		}

		/** @var list<array> getLessonAccess()'s arguments */
		public static array $lesson_access_calls = array();
		/** What getLessonAccess() throws, if anything (a failing query, say). */
		public static ?\Throwable $throws = null;
		/** What getLessonAccess() returns instead of FC's rule, if set: for what Cueflag checks itself. */
		public static ?array $answer = null;

		/**
		 * FC's rule, reduced to what decides it: a course admin sees every lesson; anyone else needs
		 * a published course and lesson, then an enrollment whose section isn't drip-locked (lesson
		 * IDs in $locked). Like FC (resolveLessonAccess()), the answer goes through
		 * fluent_community/course/lesson_access_info before it's returned.
		 */
		public static function getLessonAccess( $lesson, $course, $user, $enrollment ) {
			self::$lesson_access_calls[] = array( $lesson, $course, $user, $enrollment );
			if ( null !== self::$throws ) {
				throw self::$throws;
			}
			if ( null !== self::$answer ) {
				return self::$answer;
			}
			$admin = $course->isCourseAdmin( $user );
			if ( ! $admin && ( 'published' !== $course->status || 'published' !== $lesson->status ) ) {
				return array( 'can_view' => false, 'lock_type' => '', 'unlock_date' => '', 'has_section_access' => false, 'is_admin' => false );
			}
			$section = (bool) $enrollment && ! in_array( (int) $lesson->id, self::$locked, true );
			$access  = apply_filters(
				'fluent_community/course/lesson_access_info',
				array( 'can_view' => $section || $admin, 'lock_type' => '' ),
				$lesson,
				$course,
				$user,
				array( 'enrollment' => $enrollment, 'is_admin' => $admin, 'has_section_access' => $section )
			);
			$access['unlock_date']        = '';
			$access['has_section_access'] = $section;
			$access['is_admin']           = $admin;
			return $access;
		}

		/** @var list<int> lesson IDs the current user has completed in FC */
		public static array $completed = array();

		public static function getCompletedLessonIds( $courseId, $userId = null ) {
			return self::$completed;
		}

		public static function reset(): void {
			self::$enrolled     = array();
			self::$locked       = array();
			self::$access_calls        = array();
			self::$completed           = array();
			self::$lesson_access_calls = array();
			self::$throws              = null;
			self::$answer              = null;
		}
	}

	/** FC's FluentPlayer video gate, reduced to what Cueflag asks. */
	class LessonVideoGateService {
		public static bool $gated   = false;
		public static bool $blocked = false;
		public static bool $auto    = true;

		public static function isGatedLesson( $lesson ) {
			return self::$gated;
		}

		public static function isCompletionBlockedFor( $lesson, $user ) {
			return self::$gated && self::$blocked;
		}

		public static function isAutoCompleteEnabled( $lesson ) {
			return self::$gated && self::$auto;
		}

		public static function reset(): void {
			self::$gated   = false;
			self::$blocked = false;
			self::$auto    = true;
		}
	}
}
