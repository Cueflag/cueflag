<?php
namespace Cueflag\Progress;

use Cueflag\VideoSource;

defined( 'ABSPATH' ) || exit;

// This class is the progress table's only reader and writer: the table is Cueflag's own, so there is no
// WordPress function for it, and a cached row would break its locking. The only thing put into a query
// without prepare() is the table's name, $wpdb->prefix and a literal; select() returns a prepared one.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * The progress table's rows (design §6 "Progress", R4, R5): read, written under a lock or a
 * version check, reset, and deleted with the user or on a privacy request. Every statement goes
 * through $wpdb->prepare() or $wpdb's own insert/update/delete.
 *
 * Rows come and go in Policy's shape: times in deciseconds, `ranges` a list of pairs, and
 * `completed_at`, `written_at` and `credit_at` as Unix seconds (or null). The table keeps those
 * three as UTC datetimes; NULL is null both ways.
 *
 * $wpdb's own error output is suppressed around every statement (with WP_DEBUG_DISPLAY it would
 * print the SQL into a REST response), and a failure throws a \RuntimeException with a fixed
 * message and code FAILED (or BUSY, when the row stayed contended): never SQL, a value or the
 * database's own message. Callers catch it: the routes answer 500 or 503, and anything that
 * decides completion from a row (Task 6) treats it as "no progress", failing closed.
 */
final class Store {
	/**
	 * The media keys progress is kept for, as Media::key() makes them: "mux:<playback ID>", at most
	 * 128 characters of ID, "file:<hash>" and "bunny:<zone>/<video ID>" (VideoSource::KEY). All fit
	 * the 140-character column. FluentCommunity's required video
	 * (Integrations\FluentCommunity::MEDIA_KEY) is the same pattern, and so is MEDIA_KEY in
	 * src/fc/lesson.ts: keep them in step.
	 */
	public const KEY = '~^(?:mux:[A-Za-z0-9]{1,128}|' . VideoSource::KEY . ')$~D';
	/** The Mux ones: only these may be looked up at Mux, by the ID after the colon. */
	public const MUX_KEY = '/^mux:[A-Za-z0-9]{1,128}$/D';

	/** \RuntimeException codes. */
	public const BUSY   = 1; // the row stayed contended through the retry
	public const FAILED = 2; // any other database failure

	/** Rows per privacy export page, and per eraser batch. */
	public const PAGE  = 100;
	public const ERASE = 500;

	/** A write's tries: the first, and one retry when another write got there first. */
	private const ATTEMPTS = 2;

	/** The table's storage engine, lowercased ('unknown' when it couldn't be read). */
	private const ENGINE = 'cueflag_progress_engine';

	/** $wpdb formats for to_db()'s columns, in its order. */
	private const FORMATS = array( '%d', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s' );

	/** Whether the table supports transactions and row locks, for this request; null: not asked yet. */
	private static ?bool $innodb = null;

	/** Whether a failure has been logged in this request. */
	private static bool $logged = false;

	/** Test hook: a new request. */
	public static function reset_cache(): void {
		self::$innodb = null;
		self::$logged = false;
	}

	/**
	 * The key progress is kept under for a media key, or '' when there is none (no video, another
	 * provider, an ID too long for the column). The same video always gets the same key: the
	 * playback ID, however the author gave it (an ID or a stream.mux.com URL; Resolver reads both).
	 * A public and a signed playback ID of one Mux asset are two keys.
	 *
	 * The route reads it from the reference's sealed media key (Resource::$media). Elsewhere, from
	 * a player's arguments or a block's attributes:
	 * Store::media_key( Resolver::media_key( Block::args( $attrs ) ) ).
	 */
	public static function media_key( string $media ): string {
		return 1 === preg_match( self::KEY, $media ) ? $media : '';
	}

	/**
	 * The row, or null when there is none.
	 *
	 * @throws \RuntimeException code FAILED
	 */
	public static function get( int $user, string $media ): ?array {
		global $wpdb;
		self::primary();
		$was = $wpdb->suppress_errors( true );
		try {
			$row = $wpdb->get_row( self::select( $user, $media, false ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				throw self::failure( 'read' );
			}
		} finally {
			$wpdb->suppress_errors( $was );
		}
		return is_array( $row ) ? self::from_db( $row ) : null;
	}

	/**
	 * Several of $user's rows in one query: FluentCommunity's course page (Task 6). Keyed by media
	 * key, in get()'s shape; a key with no row is absent. Keys that aren't progress keys are left
	 * out (none at all: no query).
	 *
	 * @param array<mixed> $keys
	 * @return array<string, array>
	 * @throws \RuntimeException code FAILED
	 */
	public static function get_many( int $user, array $keys ): array {
		$keys = array_values( array_unique( array_filter( $keys, static fn( $k ) => is_string( $k ) && '' !== self::media_key( $k ) ) ) );
		if ( array() === $keys ) {
			return array();
		}
		global $wpdb;
		self::primary();
		$table = Schema::table();
		$in    = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$was   = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND media_key IN ({$in})", $user, ...$keys ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- the table name is the prefix plus a literal; $in is only %s placeholders
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw self::failure( 'read' );
			}
		} finally {
			$wpdb->suppress_errors( $was );
		}
		$found = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && is_string( $row['media_key'] ?? null ) && in_array( $row['media_key'], $keys, true ) ) {
				$found[ $row['media_key'] ] = self::from_db( $row );
			}
		}
		return $found;
	}

	/**
	 * Read the row (Policy::blank() when there is none), pass it to $merge, and write what it
	 * returns if it changed. Returns the row as stored, or as it was when nothing changed (a new
	 * row with nothing to say inserts nothing).
	 *
	 * On InnoDB the read is SELECT … FOR UPDATE inside a transaction, so a second write waits for
	 * the first. On any other engine (or when it can't be told) the UPDATE carries
	 * `WHERE version = <the version read>`; both paths do, so a write that read an older row never
	 * lands. A write that loses (0 rows updated, a duplicate first INSERT, a deadlock or a lock wait
	 * timeout) reads the row again and merges again, once: another tab's credit is never lost,
	 * and the same credit from two tabs never counts twice, since a union of ranges is idempotent
	 * and the credit clock read is the one the other write left.
	 *
	 * $merge may run twice; it must be pure (Policy::merge() with a fixed clock is).
	 *
	 * Never call it inside another transaction: START TRANSACTION implicitly commits it.
	 *
	 * @param callable(array): array{row: array, changed: bool} $merge
	 * @throws \RuntimeException code BUSY (still contended after the retry) or FAILED
	 */
	public static function write( int $user, string $media, callable $merge ): array {
		global $wpdb;
		self::primary();
		$was = $wpdb->suppress_errors( true );
		try {
			$txn = self::transactional();
			for ( $i = 0; $i < self::ATTEMPTS; $i++ ) {
				$row = self::attempt( $user, $media, $merge, $txn );
				if ( null !== $row ) {
					return $row;
				}
			}
			throw new \RuntimeException( 'Cueflag: the progress row is busy.', self::BUSY );
		} finally {
			$wpdb->suppress_errors( $was );
		}
	}

	/**
	 * Clear the watched ranges, watched seconds, completion and the credit clock; keep the position
	 * and the duration; version + 1. written_at stays too: it says when the member last watched, and
	 * they didn't just now. With credit_at back to NULL the row is credited like a new
	 * one: 30 s at once, then the clock (Policy::budget()), so a reset row has to be watched again
	 * at no more than the fastest speed. Keeping an old clock would instead allow everything at once.
	 * For FluentCommunity's course progress reset (lesson deletion doesn't call it), never for a request's body.
	 *
	 * @return bool false when the update failed (logged); true otherwise, a missing row included
	 */
	public static function reset( int $user, string $media ): bool {
		global $wpdb;
		$table = Schema::table();
		$was   = $wpdb->suppress_errors( true );
		try {
			$done = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET ranges = '[]', watched_ds = 0, completed_at = NULL, credit_at = NULL, version = version + 1 WHERE user_id = %d AND media_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
				$user,
				$media
			) );
		} finally {
			$wpdb->suppress_errors( $was );
		}
		if ( false === $done ) {
			self::log( 'reset' );
			return false;
		}
		return true;
	}

	/**
	 * deleted_user: the user's rows go with them. Per site on multisite: only the current site's
	 * table; rows in other sites' tables remain (user IDs aren't reused, so nobody inherits them).
	 */
	public static function deleted_user( mixed $user_id ): void {
		$user = (int) $user_id;
		if ( $user <= 0 || ! Schema::ready() ) {
			return;
		}
		global $wpdb;
		$was = $wpdb->suppress_errors( true );
		try {
			$done = $wpdb->delete( Schema::table(), array( 'user_id' => $user ), array( '%d' ) );
		} finally {
			$wpdb->suppress_errors( $was );
		}
		if ( false === $done ) {
			self::log( 'deleted' );
		}
	}

	/**
	 * Deletes up to $limit rows last written before $before (Unix seconds). The rows are found without
	 * a lock, then each goes by its key and only if it is still that old: a member who starts watching
	 * again meanwhile keeps theirs.
	 *
	 * @return int how many rows were found ($limit: there may be more), 0 when the database failed
	 */
	public static function delete_untouched( int $before, int $limit ): int {
		global $wpdb;
		$table = Schema::table();
		$date  = gmdate( 'Y-m-d H:i:s', $before );
		$was   = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, media_key FROM {$table} WHERE written_at < %s LIMIT %d", $date, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				self::log( 'cleaned up' );
				return 0;
			}
			foreach ( $rows as $row ) {
				if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d AND media_key = %s AND written_at < %s", (int) $row['user_id'], $row['media_key'], $date ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- likewise
					self::log( 'cleaned up' );
					return 0;
				}
			}
			return count( $rows );
		} finally {
			$wpdb->suppress_errors( $was );
		}
	}

	/**
	 * How many rows there are, members and videos, and the space they take in bytes (null when the
	 * database doesn't say). Null when it can't be read. For the settings page.
	 *
	 * @return array{rows: int, members: int, videos: int, bytes: ?int}|null
	 */
	public static function totals(): ?array {
		global $wpdb;
		$table = Schema::table();
		$was   = $wpdb->suppress_errors( true );
		try {
			$row = $wpdb->get_row( "SELECT COUNT(*) AS total, COUNT(DISTINCT user_id) AS members, COUNT(DISTINCT media_key) AS videos FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- likewise
			if ( ! is_array( $row ) || '' !== $wpdb->last_error ) {
				return null;
			}
			$bytes = $wpdb->get_var( $wpdb->prepare( 'SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			return array(
				'rows'    => (int) $row['total'],
				'members' => (int) $row['members'],
				'videos'  => (int) $row['videos'],
				'bytes'   => is_numeric( $bytes ) ? (int) $bytes : null,
			);
		} finally {
			$wpdb->suppress_errors( $was );
		}
	}

	/**
	 * How many rows were last added to before each of these times, for the settings page to say what
	 * "Delete saved progress" would take (delete_untouched() uses the same test). Null when it can't
	 * be read.
	 *
	 * @param array<int, int> $befores a label => a Unix time
	 * @return array<int, int>|null the same labels => rows
	 */
	public static function untouched( array $befores ): ?array {
		if ( array() === $befores ) {
			return array();
		}
		global $wpdb;
		$table = Schema::table();
		$sums  = implode( ', ', array_map( static fn( int $n ): string => "SUM(written_at < %s) AS n{$n}", range( 0, count( $befores ) - 1 ) ) );
		$dates = array_map( static fn( int $t ): string => gmdate( 'Y-m-d H:i:s', $t ), array_values( $befores ) );
		$was   = $wpdb->suppress_errors( true );
		try {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$sums} FROM {$table}", ...$dates ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $sums is only fixed words, numbers and %s placeholders
			if ( ! is_array( $row ) || '' !== $wpdb->last_error || count( $row ) !== count( $befores ) ) {
				return null;
			}
		} finally {
			$wpdb->suppress_errors( $was );
		}
		return array_combine( array_keys( $befores ), array_map( 'intval', array_values( $row ) ) ); // SUM() of no rows is NULL: 0
	}

	/**
	 * One line per video, the last watched first: the members with progress, those who reached the
	 * end, and the share of the video they watched on average (0 to 1, null when no length is known).
	 *
	 * @return list<array{media: string, members: int, finished: int, watched: ?float, last: ?int}>|null null when it can't be read
	 */
	public static function by_video( int $limit, int $offset ): ?array {
		global $wpdb;
		$table = Schema::table();
		$was   = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT media_key, COUNT(*) AS members, SUM(completed_at IS NOT NULL) AS finished, AVG(LEAST(watched_ds / NULLIF(duration_ds, 0), 1)) AS watched, MAX(written_at) AS last_at FROM {$table} GROUP BY media_key ORDER BY last_at DESC, media_key LIMIT %d OFFSET %d", $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- likewise
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return null;
			}
		} finally {
			$wpdb->suppress_errors( $was );
		}
		return array_map(
			static fn( array $row ): array => array(
				'media'    => (string) $row['media_key'],
				'members'  => (int) $row['members'],
				'finished' => (int) $row['finished'],
				'watched'  => is_numeric( $row['watched'] ) ? (float) $row['watched'] : null,
				'last'     => self::unix( $row['last_at'] ),
			),
			$rows
		);
	}

	/**
	 * What one user watched, the last watched first: how many videos, how many of them finished, and up
	 * to $limit rows. For a contact's profile in FluentCRM.
	 *
	 * @return array{videos: int, finished: int, rows: list<array{media: string, position_ds: int, duration_ds: int, watched_ds: int, completed_at: ?int, written_at: ?int}>}|null null when it can't be read
	 */
	public static function of_user( int $user, int $limit ): ?array {
		global $wpdb;
		$table = Schema::table();
		$was   = $wpdb->suppress_errors( true );
		try {
			$count = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS videos, COUNT(completed_at) AS finished FROM {$table} WHERE user_id = %d", $user ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
			if ( ! is_array( $count ) || '' !== $wpdb->last_error ) {
				return null;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT media_key, position_ds, duration_ds, watched_ds, completed_at, written_at FROM {$table} WHERE user_id = %d ORDER BY written_at DESC, media_key LIMIT %d", $user, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- likewise
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return null;
			}
		} finally {
			$wpdb->suppress_errors( $was );
		}
		return array(
			'videos'   => (int) $count['videos'],
			'finished' => (int) $count['finished'],
			'rows'     => array_map(
				static fn( array $row ): array => array(
					'media'        => (string) $row['media_key'],
					'position_ds'  => (int) $row['position_ds'],
					'duration_ds'  => (int) $row['duration_ds'],
					'watched_ds'   => (int) $row['watched_ds'],
					'completed_at' => self::unix( $row['completed_at'] ),
					'written_at'   => self::unix( $row['written_at'] ),
				),
				$rows
			),
		);
	}

	/** wp_privacy_personal_data_exporters */
	public static function exporters( mixed $exporters ): mixed {
		if ( ! is_array( $exporters ) ) {
			return $exporters;
		}
		$exporters['cueflag-progress'] = array(
			'exporter_friendly_name' => __( 'Cueflag video progress', 'cueflag' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/** wp_privacy_personal_data_erasers */
	public static function erasers( mixed $erasers ): mixed {
		if ( ! is_array( $erasers ) ) {
			return $erasers;
		}
		$erasers['cueflag-progress'] = array(
			'eraser_friendly_name' => __( 'Cueflag video progress', 'cueflag' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * A page of PAGE rows for the user with this email: the video's media key, the saved position,
	 * the seconds watched and when it was completed. A database failure is a WP_Error, so the
	 * export stops rather than leaving rows out.
	 *
	 * @return array{data: list<array>, done: bool}|\WP_Error
	 */
	public static function export( mixed $email, mixed $page = 1 ): array|\WP_Error {
		$user = self::user( $email );
		if ( 0 === $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page  = max( 1, (int) $page );
		$table = Schema::table();
		global $wpdb;
		$was = $wpdb->suppress_errors( true );
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT media_key, position_ds, watched_ds, completed_at FROM {$table} WHERE user_id = %d ORDER BY media_key LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
				$user,
				self::PAGE,
				( $page - 1 ) * self::PAGE
			), ARRAY_A );
			$failed = '' !== $wpdb->last_error || ! is_array( $rows );
		} finally {
			$wpdb->suppress_errors( $was );
		}
		if ( $failed ) {
			self::log( 'exported' );
			return new \WP_Error( 'cueflag_progress_error', __( 'Cueflag video progress couldn’t be exported. Try again later.', 'cueflag' ) );
		}
		$data = array();
		foreach ( $rows as $row ) {
			$completed = self::unix( $row['completed_at'] ?? null );
			$data[]    = array(
				'group_id'    => 'cueflag-progress',
				'group_label' => __( 'Video progress', 'cueflag' ),
				'item_id'     => 'cueflag-progress-' . (string) $row['media_key'],
				'data'        => array(
					array(
						'name'  => __( 'Video', 'cueflag' ),
						'value' => \Cueflag\Privacy::video( (string) $row['media_key'] ),
					),
					array(
						'name'  => __( 'Position (seconds)', 'cueflag' ),
						'value' => self::seconds( (int) $row['position_ds'] ),
					),
					array(
						'name'  => __( 'Watched (seconds)', 'cueflag' ),
						'value' => self::seconds( (int) $row['watched_ds'] ),
					),
					array(
						'name'  => __( 'Completed', 'cueflag' ),
						'value' => null === $completed ? __( 'No', 'cueflag' ) : gmdate( 'Y-m-d H:i:s', $completed ) . ' UTC',
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * Deletes up to ERASE of the user's rows per call; WordPress calls again (page + 1) until done.
	 * Per site on multisite, like the exporter: only this site's table; rows on other sites remain
	 * (user IDs aren't reused).
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( mixed $email, mixed $page = 1 ): array {
		$user = self::user( $email );
		if ( 0 === $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$table = Schema::table();
		global $wpdb;
		$was = $wpdb->suppress_errors( true );
		try {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE user_id = %d LIMIT %d", $user, self::ERASE ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
		} finally {
			$wpdb->suppress_errors( $was );
		}
		if ( false === $deleted ) {
			self::log( 'erased' );
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'Cueflag video progress couldn’t be erased. Try again later.', 'cueflag' ) ),
				'done'           => true,
			);
		}
		return array(
			'items_removed'  => $deleted > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $deleted < self::ERASE,
		);
	}

	/**
	 * One try of write(): the row, or null when another write got there first (try again).
	 *
	 * @throws \RuntimeException code FAILED
	 */
	private static function attempt( int $user, string $media, callable $merge, bool $txn ): ?array {
		global $wpdb;
		$table = Schema::table();
		if ( $txn && false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw self::failure( 'written' );
		}
		$open = $txn;
		try {
			$found = $wpdb->get_row( self::select( $user, $media, $txn ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				return self::contended() ? null : throw self::failure( 'read' );
			}
			$stored = is_array( $found ) ? self::from_db( $found ) : null;
			$result = $merge( $stored ?? Policy::blank() );
			$row    = $result['row'];
			if ( empty( $result['changed'] ) ) {
				return $row; // nothing written: the finally lets the lock go
			}
			$done = null === $stored
				? $wpdb->insert( $table, array( 'user_id' => $user, 'media_key' => $media ) + self::to_db( $row ), array_merge( array( '%d', '%s' ), self::FORMATS ) )
				: $wpdb->update( $table, self::to_db( $row ), array( 'user_id' => $user, 'media_key' => $media, 'version' => $stored['version'] ), self::FORMATS, array( '%d', '%s', '%d' ) );
			if ( false === $done ) {
				return self::contended() ? null : throw self::failure( 'written' );
			}
			if ( 1 !== (int) $done ) {
				return null; // the version moved since the read
			}
			if ( $txn ) {
				$open = false;
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					$contended = self::contended();
					$wpdb->query( 'ROLLBACK' );
					return $contended ? null : throw self::failure( 'written' );
				}
			}
			return $row;
		} finally {
			if ( $open ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/** SELECT * for one row, FOR UPDATE inside a transaction. */
	private static function select( int $user, string $media, bool $lock ): string {
		global $wpdb;
		$table = Schema::table();
		return $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND media_key = %s", $user, $media ) . ( $lock ? ' FOR UPDATE' : '' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is the prefix plus a literal
	}

	/**
	 * Whether the table is InnoDB, so transactions and row locks work: information_schema asked once
	 * a day (a transient), remembered for the request. Unknown counts as no: the version check
	 * works everywhere.
	 */
	private static function transactional(): bool {
		if ( null === self::$innodb ) {
			$engine = get_transient( self::ENGINE );
			if ( ! is_string( $engine ) || '' === $engine ) {
				global $wpdb;
				$found  = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', Schema::table() ) );
				$engine = is_string( $found ) && '' !== $found ? strtolower( $found ) : 'unknown';
				set_transient( self::ENGINE, $engine, 'unknown' === $engine ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
			}
			self::$innodb = 'innodb' === $engine;
		}
		return self::$innodb;
	}

	/** MySQL error numbers that mean another write holds or just wrote the row. */
	private const CONTENDED = array(
		1062, // ER_DUP_ENTRY: another first write inserted the row
		1205, // ER_LOCK_WAIT_TIMEOUT
		1213, // ER_LOCK_DEADLOCK
	);

	/**
	 * Whether the last error means another write holds or just wrote the row: worth one more try.
	 * The connection's error number when it has one (any language); otherwise MySQL's English
	 * message.
	 */
	private static function contended(): bool {
		global $wpdb;
		$dbh = $wpdb->dbh ?? null; // wpdb's is protected, read through __get()
		if ( $dbh instanceof \mysqli ) {
			try {
				$errno = mysqli_errno( $dbh ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- $wpdb has the message only, which is in the server's language
			} catch ( \Throwable ) {
				$errno = 0; // a closed or unready connection: the message decides
			}
			if ( $errno > 0 ) {
				return in_array( $errno, self::CONTENDED, true );
			}
		}
		return 1 === preg_match( '/deadlock|lock wait timeout|duplicate entry/i', (string) $wpdb->last_error );
	}

	/**
	 * HyperDB and LudicrousDB may send a SELECT to a replica: a stale read, or a FOR UPDATE that
	 * locks nothing. Ask them for the primary. Core's $wpdb has no such method and one server.
	 */
	private static function primary(): void {
		global $wpdb;
		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
	}

	/** A row from the table, in Policy's shape. Ranges that don't decode, or aren't pairs of ints, read as none. */
	private static function from_db( array $row ): array {
		$ranges = is_string( $row['ranges'] ?? null ) ? json_decode( $row['ranges'], true, 3 ) : null;
		return array(
			'position_ds'   => (int) ( $row['position_ds'] ?? 0 ),
			'duration_ds'   => (int) ( $row['duration_ds'] ?? 0 ),
			'duration_from' => (string) ( $row['duration_from'] ?? '' ),
			'ranges'        => is_array( $ranges ) ? Ranges::union( $ranges ) : array(),
			'watched_ds'    => (int) ( $row['watched_ds'] ?? 0 ),
			'completed_at'  => self::unix( $row['completed_at'] ?? null ),
			'version'       => (int) ( $row['version'] ?? 0 ),
			'written_at'    => self::unix( $row['written_at'] ?? null ),
			'credit_at'     => self::unix( $row['credit_at'] ?? null ),
		);
	}

	/** Policy's row as columns, FORMATS' order. A null datetime is written as NULL by $wpdb. */
	private static function to_db( array $row ): array {
		return array(
			'position_ds'   => (int) $row['position_ds'],
			'duration_ds'   => (int) $row['duration_ds'],
			'duration_from' => (string) $row['duration_from'],
			'ranges'        => (string) json_encode( array_values( Ranges::union( (array) $row['ranges'] ) ) ),
			'watched_ds'    => (int) $row['watched_ds'],
			'completed_at'  => self::datetime( $row['completed_at'] ),
			'version'       => (int) $row['version'],
			'written_at'    => self::datetime( $row['written_at'] ) ?? gmdate( 'Y-m-d H:i:s' ), // NOT NULL
			'credit_at'     => self::datetime( $row['credit_at'] ),
		);
	}

	private static function datetime( mixed $unix ): ?string {
		return is_int( $unix ) ? gmdate( 'Y-m-d H:i:s', $unix ) : null;
	}

	/** A UTC datetime column as Unix seconds; NULL, '' and MySQL's zero date are null. */
	private static function unix( mixed $value ): ?int {
		if ( ! is_string( $value ) || '' === $value || str_starts_with( $value, '0000-00-00' ) ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return false === $date ? null : $date->getTimestamp();
	}

	/** Deciseconds as seconds, one decimal, for people: "12.5", "30". */
	private static function seconds( int $ds ): string {
		return (string) round( $ds / 10, 1 );
	}

	/** The user with this email, while the table is ready; else 0. */
	private static function user( mixed $email ): int {
		if ( ! is_string( $email ) || '' === $email || ! Schema::ready() ) {
			return 0;
		}
		$user = get_user_by( 'email', $email );
		return is_object( $user ) ? (int) $user->ID : 0;
	}

	private static function failure( string $what ): \RuntimeException {
		self::log( $what );
		return new \RuntimeException( 'Cueflag: video progress could not be ' . $what . '.', self::FAILED );
	}

	/** Once per request, and never the SQL, a value or the database's message. */
	private static function log( string $what ): void {
		if ( ! self::$logged ) {
			self::$logged = true;
			error_log( 'Cueflag: video progress could not be ' . $what . ' (database error).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
