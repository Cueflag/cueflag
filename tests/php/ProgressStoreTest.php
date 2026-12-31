<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Progress\Policy;
use Cueflag\Progress\Store;

final class ProgressStoreTest extends TestCase {
	private const NOW   = 1796000000;
	private const MEDIA = 'mux:abc123';

	private FakeProgressDb $db;
	/** @var array<string, mixed> */
	private array $transients = array();
	private string $was_log = '';

	protected function setUp(): void {
		parent::setUp();
		Store::reset_cache();
		$this->db         = new FakeProgressDb();
		$GLOBALS['wpdb']  = $this->db;
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_db_version' === $name ? '2' : $default );
		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		unset( $GLOBALS['wpdb'] );
		Store::reset_cache();
		parent::tearDown();
	}

	/** A merge as Routes makes it: Policy::merge() with a report and a fixed clock. */
	private static function merging( array $report, int $now = self::NOW, ?int $mux = null ): callable {
		return static fn( array $stored ): array => Policy::merge( $stored, $report + array( 'base' => 0, 'position_ds' => null, 'duration_ds' => null, 'ranges' => array(), 'ended' => false ), $mux, $now );
	}

	/** A stored row with an old credit clock, so the allowance never trims these tests' credit. */
	private function stored( array $row = array() ): void {
		$this->db->put( 7, self::MEDIA, $row + array(
			'position_ds'   => 100,
			'duration_ds'   => 6000,
			'duration_from' => 'client',
			'ranges'        => array( array( 0, 100 ) ),
			'watched_ds'    => 100,
			'completed_at'  => null,
			'version'       => 3,
			'written_at'    => gmdate( 'Y-m-d H:i:s', self::NOW - 3600 ),
			'credit_at'     => gmdate( 'Y-m-d H:i:s', self::NOW - 3600 ),
		) );
	}

	// ---- the media key ---------------------------------------------------------------------------

	public function test_the_media_key_is_media_key_s_own_and_fits_the_column(): void {
		$this->assertSame( 'mux:abc123', Store::media_key( 'mux:abc123' ) );
		$this->assertSame( 'mux:' . str_repeat( 'a', 128 ), Store::media_key( 'mux:' . str_repeat( 'a', 128 ) ) );
		$this->assertLessThanOrEqual( 140, strlen( Store::media_key( 'mux:' . str_repeat( 'a', 128 ) ) ) );
		foreach ( array( '', 'mux:', 'mux:' . str_repeat( 'a', 129 ), 'mux:a-b', 'youtube:abc', 'MUX:abc', "mux:abc\n", 'mux:abc ' ) as $bad ) {
			$this->assertSame( '', Store::media_key( $bad ), var_export( $bad, true ) );
		}
		// FluentCommunity's required video uses the same key: Task 6 reads rows by it.
		$this->assertSame( \Cueflag\Integrations\FluentCommunity::MEDIA_KEY, Store::KEY );
		// The same video gives the same key whatever names it: a playback ID or its stream URL.
		$this->assertSame( 'mux:abc123', Store::media_key( \Cueflag\Resolver::media_key( array( 'playback_id' => 'abc123' ) ) ) );
		$this->assertSame( 'mux:abc123', Store::media_key( \Cueflag\Resolver::media_key( array( 'src' => 'https://stream.mux.com/abc123.m3u8' ) ) ) );
	}

	// ---- get -----------------------------------------------------------------------------------

	public function test_get_returns_null_without_a_row(): void {
		$this->assertNull( Store::get( 7, self::MEDIA ) );
	}

	public function test_get_maps_columns_to_policy_s_row(): void {
		$this->stored( array( 'completed_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 60 ) ) );
		$row = Store::get( 7, self::MEDIA );
		$this->assertSame(
			array(
				'position_ds'   => 100,
				'duration_ds'   => 6000,
				'duration_from' => 'client',
				'ranges'        => array( array( 0, 100 ) ),
				'watched_ds'    => 100,
				'completed_at'  => self::NOW - 60,
				'version'       => 3,
				'written_at'    => self::NOW - 3600,
				'credit_at'     => self::NOW - 3600,
			),
			$row
		);
	}

	public function test_datetimes_are_utc_and_null_or_zero_dates_are_null(): void {
		$this->stored( array( 'credit_at' => null, 'completed_at' => '0000-00-00 00:00:00', 'written_at' => '2026-12-02 00:00:00' ) );
		$row = Store::get( 7, self::MEDIA );
		$this->assertNull( $row['credit_at'] );
		$this->assertNull( $row['completed_at'] );
		$this->assertSame( gmmktime( 0, 0, 0, 12, 2, 2026 ), $row['written_at'] );
	}

	public function test_corrupt_ranges_read_as_none(): void {
		$this->stored( array( 'ranges' => 'not json' ) );
		$this->assertSame( array(), Store::get( 7, self::MEDIA )['ranges'] );
		$this->db->put( 7, self::MEDIA, array( 'ranges' => '[[5,1],["a",2],[3,9],[9,12]]' ) + $this->db->row( 7, self::MEDIA ) );
		$this->assertSame( array( array( 3, 12 ) ), Store::get( 7, self::MEDIA )['ranges'] );
	}

	public function test_a_failed_read_throws_with_no_sql_in_it(): void {
		$this->db->fail = array( '/^SELECT \*/' => "Table 'wp_cueflag_progress' doesn't exist" );
		try {
			Store::get( 7, self::MEDIA );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::FAILED, $e->getCode() );
			$this->assertStringNotContainsString( 'SELECT', $e->getMessage() );
			$this->assertStringNotContainsString( 'wp_cueflag', $e->getMessage() );
		}
		$this->assertFalse( $this->db->suppressed, 'error display is restored' );
	}

	// ---- get_many ------------------------------------------------------------------------------

	public function test_get_many_reads_the_rows_in_one_query_keyed_by_media_key(): void {
		$this->stored();
		$this->db->put( 7, 'mux:other', array( 'version' => 1, 'watched_ds' => 50, 'ranges' => array( array( 0, 50 ) ) ) );
		$this->db->put( 8, self::MEDIA, array( 'version' => 1, 'watched_ds' => 70 ) ); // another user
		$rows = Store::get_many( 7, array( 'mux:other', self::MEDIA, 'mux:none', self::MEDIA ) );
		$this->assertSame( array( 'mux:other', self::MEDIA ), array_keys( $rows ), 'only the rows there are' );
		$this->assertSame( Store::get( 7, self::MEDIA ), $rows[ self::MEDIA ], "get()'s shape" );
		$this->assertSame( 50, $rows['mux:other']['watched_ds'] );
		$selects = array_values( array_filter( $this->db->log, static fn( $q ) => str_contains( $q, ' IN (' ) ) );
		$this->assertSame( array( "SELECT * FROM wp_cueflag_progress WHERE user_id = 7 AND media_key IN ('mux:other','" . self::MEDIA . "','mux:none')" ), $selects, 'one prepared query, each key once' );
		$this->assertSame( 2, $this->db->masters, 'from the primary, like get()' );
	}

	public function test_get_many_with_no_keys_or_no_valid_key_reads_nothing(): void {
		$this->assertSame( array(), Store::get_many( 7, array() ) );
		$this->assertSame( array(), Store::get_many( 7, array( '', 'youtube:x', 5 ) ) );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_get_many_throws_like_get(): void {
		$this->db->fail = array( '/ IN \(/' => 'gone away' );
		try {
			Store::get_many( 7, array( self::MEDIA ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::FAILED, $e->getCode() );
			$this->assertStringNotContainsString( 'SELECT', $e->getMessage() );
		}
		$this->assertFalse( $this->db->suppressed, 'error display is restored' );
	}

	// ---- write -----------------------------------------------------------------------------------

	public function test_a_first_write_inserts_the_row_in_a_transaction_on_innodb(): void {
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 200 ) ), 'position_ds' => 200, 'duration_ds' => 6000 ) ) );
		$this->assertSame( 1, $row['version'] );
		$this->assertSame( 200, $row['watched_ds'] );
		$this->assertSame( 'START TRANSACTION', $this->db->writes()[0] );
		$this->assertStringEndsWith( 'FOR UPDATE', $this->db->writes()[1] );
		$this->assertStringStartsWith( 'INSERT ', $this->db->writes()[2] );
		$this->assertSame( 'COMMIT', $this->db->writes()[3] );
		$stored = $this->db->row( 7, self::MEDIA );
		$this->assertSame( '[[0,200]]', $stored['ranges'] );
		$this->assertSame( '200', $stored['watched_ds'] );
		$this->assertSame( '1', $stored['version'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $stored['written_at'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW - 10 + 7 ), $stored['credit_at'] ); // Policy's clock, as UTC
		$this->assertNull( $stored['completed_at'] );
		$this->assertSame( 'client', $stored['duration_from'] );
		$this->assertFalse( $this->db->suppressed );
	}

	public function test_the_engine_is_asked_once_and_cached(): void {
		Store::write( 7, self::MEDIA, self::merging( array( 'position_ds' => 50 ) ) );
		Store::reset_cache(); // a new request: the transient answers
		Store::write( 7, self::MEDIA, self::merging( array( 'position_ds' => 60, 'base' => 1 ) ) );
		$asked = array_filter( $this->db->log, static fn( $q ) => str_contains( $q, 'information_schema' ) );
		$this->assertCount( 1, $asked );
		$this->assertSame( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wp_cueflag_progress'", array_values( $asked )[0] );
		$this->assertSame( 'innodb', $this->transients['cueflag_progress_engine'] );
	}

	public function test_nothing_to_change_writes_nothing_and_returns_the_row(): void {
		$this->stored();
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'base' => 2, 'position_ds' => 900 ) ) ); // stale base: position ignored
		$this->assertSame( 3, $row['version'] );
		$this->assertSame( 100, $row['position_ds'] );
		$this->assertEmpty( array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'INSERT' ) || str_starts_with( $q, 'UPDATE' ) ) );
		$this->assertSame( 'ROLLBACK', end( $this->db->log ) ); // the lock is let go
	}

	public function test_a_new_row_with_nothing_to_say_inserts_nothing(): void {
		$row = Store::write( 7, self::MEDIA, self::merging( array() ) );
		$this->assertSame( Policy::blank(), $row );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_an_update_bumps_the_version_where_it_was_read(): void {
		$this->stored();
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'base' => 3, 'ranges' => array( array( 100, 300 ) ), 'position_ds' => 300 ) ) );
		$this->assertSame( 4, $row['version'] );
		$this->assertSame( array( array( 0, 300 ) ), $row['ranges'] );
		$updates = array_values( array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'UPDATE' ) ) );
		$this->assertCount( 1, $updates );
		$this->assertStringContainsString( '"version":3}', $updates[0] ); // WHERE version = the one read
		$this->assertSame( '4', $this->db->row( 7, self::MEDIA )['version'] );
		$this->assertSame( '300', $this->db->row( 7, self::MEDIA )['position_ds'] );
	}

	/** Two tabs: the other one writes between this one's read and its UPDATE, so the UPDATE matches 0 rows. */
	public function test_concurrent_writes_keep_both_credits_without_innodb(): void {
		$this->db->engine = 'MyISAM';
		$this->stored();
		$this->db->before_update = function ( FakeProgressDb $db ): void {
			$other = Store::get( 7, self::MEDIA );
			$merged = Policy::merge( $other, array( 'base' => 3, 'position_ds' => null, 'duration_ds' => null, 'ranges' => array( array( 1000, 1200 ) ), 'ended' => false ), null, self::NOW )['row'];
			$db->put( 7, self::MEDIA, $merged );
		};
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'base' => 3, 'ranges' => array( array( 100, 300 ) ) ) ) );
		$this->assertSame( array( array( 0, 300 ), array( 1000, 1200 ) ), $row['ranges'] );
		$this->assertSame( 500, $row['watched_ds'] );
		$this->assertSame( 5, $row['version'] );
		$this->assertSame( '[[0,300],[1000,1200]]', $this->db->row( 7, self::MEDIA )['ranges'] );
		$this->assertNotContains( 'START TRANSACTION', $this->db->log ); // no transactions on MyISAM
		$this->assertCount( 2, array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'UPDATE' ) ) );
	}

	public function test_the_same_credit_from_two_tabs_is_never_doubled(): void {
		$this->db->engine = 'MyISAM';
		$this->stored();
		$report                  = array( 'base' => 3, 'ranges' => array( array( 100, 300 ) ) );
		$this->db->before_update = function ( FakeProgressDb $db ) use ( $report ): void {
			$db->put( 7, self::MEDIA, Policy::merge( Store::get( 7, self::MEDIA ), $report + array( 'position_ds' => null, 'duration_ds' => null, 'ended' => false ), null, self::NOW )['row'] );
		};
		$row = Store::write( 7, self::MEDIA, self::merging( $report ) );
		$this->assertSame( 300, $row['watched_ds'] );
		$this->assertSame( 4, $row['version'] ); // the other tab's write; this one had nothing to add
	}

	public function test_two_first_writes_at_once_keep_both_credits(): void {
		foreach ( array( 'InnoDB', 'MyISAM' ) as $engine ) {
			Store::reset_cache();
			$this->transients        = array();
			$this->db->rows          = array();
			$this->db->log           = array();
			$this->db->engine        = $engine;
			$this->db->before_insert = function ( FakeProgressDb $db ): void {
				$db->put( 7, self::MEDIA, Policy::merge( Policy::blank(), array( 'base' => 0, 'position_ds' => null, 'duration_ds' => 6000, 'ranges' => array( array( 1000, 1100 ) ), 'ended' => false ), null, self::NOW )['row'] );
			};
			$row = Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ), 'duration_ds' => 6000 ) ) );
			$this->assertSame( array( array( 0, 100 ), array( 1000, 1100 ) ), $row['ranges'], $engine );
			$this->assertSame( 200, $row['watched_ds'], $engine );
			$this->assertSame( 2, $row['version'], $engine );
			$this->assertSame( '[[0,100],[1000,1100]]', $this->db->row( 7, self::MEDIA )['ranges'], $engine );
		}
	}

	public function test_the_credit_clock_is_not_spent_twice_across_a_retry(): void {
		// A fresh row allows 30 s. The other tab credits 20 s first; this tab's 20 s then gets only
		// what's left of the allowance: never 40 s.
		$this->db->engine        = 'MyISAM';
		$this->db->before_insert = function ( FakeProgressDb $db ): void {
			$db->put( 7, self::MEDIA, Policy::merge( Policy::blank(), array( 'base' => 0, 'position_ds' => null, 'duration_ds' => 6000, 'ranges' => array( array( 0, 200 ) ), 'ended' => false ), null, self::NOW )['row'] );
		};
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 1000, 1200 ) ), 'duration_ds' => 6000 ) ) );
		$this->assertSame( 290, $row['watched_ds'] ); // 20 s, then the 9 s left of the first 30 s (whole seconds of clock)
		$this->assertLessThanOrEqual( Policy::FIRST_DS, $row['watched_ds'] );
	}

	public function test_a_row_that_stays_contended_is_busy(): void {
		$this->db->engine = 'MyISAM';
		$this->stored();
		$bump = function ( FakeProgressDb $db ) use ( &$bump ): void {
			$row            = $db->row( 7, self::MEDIA );
			$row['version'] = (string) ( (int) $row['version'] + 1 );
			$db->rows[ '7|' . self::MEDIA ] = $row;
			$db->before_update             = $bump; // and again next time
		};
		$this->db->before_update = $bump;
		try {
			Store::write( 7, self::MEDIA, self::merging( array( 'base' => 3, 'ranges' => array( array( 100, 300 ) ) ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::BUSY, $e->getCode() );
		}
		$this->assertCount( 2, array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'UPDATE' ) ) ); // retried once
	}

	public function test_a_lock_wait_timeout_is_retried_then_busy(): void {
		$this->stored();
		$this->db->fail = array( '/FOR UPDATE$/' => 'Lock wait timeout exceeded; try restarting transaction' );
		try {
			Store::write( 7, self::MEDIA, self::merging( array( 'base' => 3, 'position_ds' => 50 ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::BUSY, $e->getCode() );
		}
		$this->assertCount( 2, array_filter( $this->db->log, static fn( $q ) => str_ends_with( $q, 'FOR UPDATE' ) ) );
		$this->assertSame( 2, count( array_keys( $this->db->log, 'ROLLBACK', true ) ) );
	}

	public function test_a_deadlock_on_insert_is_retried(): void {
		$tries                   = 0;
		$this->db->before_insert = function ( FakeProgressDb $db ) use ( &$tries ): void {
			++$tries;
			$db->fail          = array( '/^INSERT/' => 'Deadlock found when trying to get lock; try restarting transaction' );
			$db->before_insert = static function ( FakeProgressDb $db ): void {
				$db->fail = array(); // the other transaction has finished
			};
		};
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ) ) ) );
		$this->assertSame( 1, $tries );
		$this->assertSame( 100, $row['watched_ds'] );
		$this->assertSame( '1', $this->db->row( 7, self::MEDIA )['version'] );
	}

	public function test_mysql_s_error_number_decides_contention_before_the_message(): void {
		$this->db->engine = 'MyISAM';
		$this->db->dbh    = mysqli_init(); // a mysqli, never connected: mysqli_errno() is faked
		$errno            = 0;
		Functions\when( 'mysqli_errno' )->alias( static function ( $dbh ) use ( &$errno ) {
			return $errno;
		} );
		// 1213 (deadlock) with a message the regex wouldn't know: contended, so retried.
		$errno                   = 1213;
		$this->db->before_insert = static function ( FakeProgressDb $db ) use ( &$errno ): void {
			$db->fail          = array( '/^INSERT/' => 'Erreur inconnue' );
			$db->before_insert = static function ( FakeProgressDb $db ) use ( &$errno ): void {
				$db->fail = array();
				$errno    = 0;
			};
		};
		$row = Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ) ) ) );
		$this->assertSame( 100, $row['watched_ds'] );
		foreach ( array( 1062, 1205 ) as $contended ) {
			Store::reset_cache();
			$this->db->rows          = array();
			$errno                   = $contended;
			$this->db->fail          = array( '/^INSERT/' => 'Erreur inconnue' );
			try {
				Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ) ) ) );
				$this->fail( 'No exception.' );
			} catch ( \RuntimeException $e ) {
				$this->assertSame( Store::BUSY, $e->getCode(), (string) $contended ); // retried, still contended
			}
		}
		// Another number wins over an English message that says "Deadlock": not contended.
		Store::reset_cache();
		$errno          = 1146;
		$this->db->log  = array();
		$this->db->fail = array( '/^INSERT/' => 'Deadlock found when trying to get lock' );
		try {
			Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ) ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::FAILED, $e->getCode() );
		}
		$this->assertCount( 1, array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'INSERT' ) ) ); // not retried
	}

	public function test_without_an_error_number_the_message_decides(): void {
		$this->db->engine = 'MyISAM';
		$this->db->dbh    = mysqli_init();
		Functions\when( 'mysqli_errno' )->justReturn( 0 );
		$this->db->fail = array( '/^INSERT/' => 'Duplicate entry \'7-mux:abc123\' for key \'PRIMARY\'' );
		try {
			Store::write( 7, self::MEDIA, self::merging( array( 'ranges' => array( array( 0, 100 ) ) ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::BUSY, $e->getCode() );
		}
	}

	public function test_reads_go_to_the_primary_under_hyperdb(): void {
		Store::get( 7, self::MEDIA );
		$this->assertSame( 1, $this->db->masters );
		Store::write( 7, self::MEDIA, self::merging( array( 'position_ds' => 50 ) ) );
		$this->assertSame( 2, $this->db->masters );
	}

	public function test_any_other_database_error_fails_with_a_fixed_message(): void {
		$this->stored();
		$this->db->fail = array( '/^UPDATE/' => "Unknown column 'credit_at' in 'field list'" );
		try {
			Store::write( 7, self::MEDIA, self::merging( array( 'base' => 3, 'position_ds' => 50 ) ) );
			$this->fail( 'No exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( Store::FAILED, $e->getCode() );
			$this->assertStringNotContainsString( 'credit_at', $e->getMessage() );
		}
		$this->assertCount( 1, array_filter( $this->db->log, static fn( $q ) => str_starts_with( $q, 'UPDATE' ) ) ); // not retried
		$this->assertSame( 'ROLLBACK', end( $this->db->log ) );
		$this->assertSame( '3', $this->db->row( 7, self::MEDIA )['version'] );
		$this->assertFalse( $this->db->suppressed );
	}

	public function test_a_merge_that_throws_rolls_back(): void {
		$this->stored();
		try {
			Store::write( 7, self::MEDIA, static function (): array {
				throw new \LogicException( 'boom' );
			} );
			$this->fail( 'No exception.' );
		} catch ( \LogicException ) {
			$this->assertSame( 'ROLLBACK', end( $this->db->log ) );
		}
	}

	public function test_an_unknown_engine_uses_the_optimistic_path(): void {
		$this->db->engine = '';
		Store::write( 7, self::MEDIA, self::merging( array( 'position_ds' => 50 ) ) );
		$this->assertNotContains( 'START TRANSACTION', $this->db->log );
		$this->assertSame( '50', $this->db->row( 7, self::MEDIA )['position_ds'] );
	}

	// ---- reset -----------------------------------------------------------------------------------

	public function test_reset_clears_credit_keeps_position_and_bumps_the_version(): void {
		$this->stored( array( 'completed_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 60 ) ) );
		$this->assertTrue( Store::reset( 7, self::MEDIA ) );
		$row = Store::get( 7, self::MEDIA );
		$this->assertSame( array(), $row['ranges'] );
		$this->assertSame( 0, $row['watched_ds'] );
		$this->assertNull( $row['completed_at'] );
		$this->assertNull( $row['credit_at'] ); // like a new row: credit starts again from 30 s
		$this->assertSame( 100, $row['position_ds'] );
		$this->assertSame( 6000, $row['duration_ds'] ); // the pinned duration stays
		$this->assertSame( 4, $row['version'] );
		$this->assertSame( self::NOW - 3600, $row['written_at'] ); // when they last watched
	}

	public function test_reset_without_a_row_does_nothing(): void {
		$this->assertTrue( Store::reset( 7, self::MEDIA ) );
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_reset_reports_a_failure(): void {
		$this->stored();
		$this->db->fail = array( '/^UPDATE/' => 'gone away' );
		$this->assertFalse( Store::reset( 7, self::MEDIA ) );
	}

	// ---- users and privacy -------------------------------------------------------------------------

	public function test_deleting_a_user_deletes_their_rows_only(): void {
		$this->stored();
		$this->db->put( 8, self::MEDIA, array( 'version' => 1 ) );
		Store::deleted_user( 7 );
		$this->assertNull( $this->db->row( 7, self::MEDIA ) );
		$this->assertNotNull( $this->db->row( 8, self::MEDIA ) );
	}

	public function test_nothing_is_touched_while_the_table_is_not_ready(): void {
		Functions\when( 'get_option' )->justReturn( false );
		$this->stored();
		Store::deleted_user( 7 );
		$this->assertNotNull( $this->db->row( 7, self::MEDIA ) );
		$this->assertSame( array( 'data' => array(), 'done' => true ), Store::export( 'a@example.test' ) );
	}

	public function test_the_exporter_and_eraser_are_registered(): void {
		$exporters = Store::exporters( array( 'other' => array() ) );
		$this->assertSame( array( 'other', 'cueflag-progress' ), array_keys( $exporters ) );
		$this->assertSame( array( Store::class, 'export' ), $exporters['cueflag-progress']['callback'] );
		$this->assertIsString( $exporters['cueflag-progress']['exporter_friendly_name'] );
		$erasers = Store::erasers( array() );
		$this->assertSame( array( Store::class, 'erase' ), $erasers['cueflag-progress']['callback'] );
		$this->assertIsString( $erasers['cueflag-progress']['eraser_friendly_name'] );
		$this->assertSame( 'x', Store::exporters( 'x' ) ); // not an array: left alone
	}

	private function user_by_email(): void {
		Functions\when( 'get_user_by' )->alias( static fn( $field, $value ) => 'email' === $field && 'a@example.test' === $value ? (object) array( 'ID' => 7 ) : false );
	}

	public function test_export_pages_through_the_user_s_rows(): void {
		$this->user_by_email();
		for ( $i = 0; $i < Store::PAGE + 5; $i++ ) {
			$this->db->put( 7, sprintf( 'mux:v%03d', $i ), array( 'position_ds' => 125, 'watched_ds' => 300, 'completed_at' => 0 === $i ? '2026-12-01 10:00:00' : null, 'version' => 1 ) );
		}
		$this->db->put( 8, 'mux:other', array( 'version' => 1 ) );
		$first = Store::export( 'a@example.test', 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( Store::PAGE, $first['data'] );
		$item = $first['data'][0];
		$this->assertSame( 'cueflag-progress', $item['group_id'] );
		$this->assertSame( 'Video progress', $item['group_label'] );
		$this->assertSame( 'cueflag-progress-mux:v000', $item['item_id'] );
		$this->assertSame(
			array(
				array( 'name' => 'Video', 'value' => 'mux:v000' ),
				array( 'name' => 'Position (seconds)', 'value' => '12.5' ),
				array( 'name' => 'Watched (seconds)', 'value' => '30' ),
				array( 'name' => 'Completed', 'value' => '2026-12-01 10:00:00 UTC' ),
			),
			$item['data']
		);
		$this->assertSame( 'No', $first['data'][1]['data'][3]['value'] );
		$second = Store::export( 'a@example.test', 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 5, $second['data'] );
		$this->assertSame( array( 'data' => array(), 'done' => true ), Store::export( 'nobody@example.test' ) );
	}

	public function test_a_failed_export_is_an_error_not_an_empty_answer(): void {
		$this->user_by_email();
		$this->db->fail = array( '/^SELECT media_key/' => 'gone away' );
		$result         = Store::export( 'a@example.test' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringNotContainsString( 'SELECT', $result->get_error_message() );
	}

	public function test_erase_deletes_in_batches_until_done(): void {
		$this->user_by_email();
		for ( $i = 0; $i < Store::ERASE + 3; $i++ ) {
			$this->db->put( 7, 'mux:v' . $i, array( 'version' => 1 ) );
		}
		$this->db->put( 8, 'mux:other', array( 'version' => 1 ) );
		$first = Store::erase( 'a@example.test', 1 );
		$this->assertSame( array( 'items_removed' => true, 'items_retained' => false, 'messages' => array(), 'done' => false ), $first );
		$second = Store::erase( 'a@example.test', 2 );
		$this->assertSame( array( 'items_removed' => true, 'items_retained' => false, 'messages' => array(), 'done' => true ), $second );
		$this->assertCount( 1, $this->db->rows );
		$this->assertSame( array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ), Store::erase( 'nobody@example.test' ) );
	}

	public function test_a_failed_erase_says_so(): void {
		$this->user_by_email();
		$this->stored();
		$this->db->fail = array( '/^DELETE/' => 'gone away' );
		$result         = Store::erase( 'a@example.test' );
		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['messages'] );
	}
}
