<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Progress\Schema;

final class ProgressSchemaTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'add_option' )->justReturn( true );
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public bool $table_exists = true;
			public function esc_like( string $t ): string {
				return addcslashes( $t, '_%\\' );
			}
			public function prepare( string $q, ...$a ): string {
				return vsprintf( str_replace( '%s', "'%s'", $q ), $a );
			}
			public function get_var( string $q ): ?string {
				return $this->table_exists ? 'wp_cueflag_progress' : null;
			}
			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_a_first_install_starts_with_mux_data_off_and_an_upgrade_changes_nothing(): void {
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		$added = array();
		Functions\when( 'add_option' )->alias( static function ( $name, $value ) use ( &$added ) {
			$added[] = array( $name, $value );
			return true;
		} );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_db_version' === $name ? '1' : $default );
		Schema::install(); // a site that has had Cueflag: an older table
		$this->assertSame( array(), $added );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => $default );
		Schema::install();
		$this->assertSame( array( array( 'cueflag_settings', array( 'mux_data' => false ) ) ), $added );
		// What that leaves the site with: everything else is the default.
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'cueflag_settings' === $name ? array( 'mux_data' => false ) : $default );
		$this->assertSame( array( 'mux_data' => false ) + \Cueflag\Settings::defaults(), array( 'mux_data' => false ) + \Cueflag\Settings::get() );
		$this->assertFalse( \Cueflag\Settings::get()['mux_data'] );
	}

	public function test_the_table_is_prefixed(): void {
		$this->assertSame( 'wp_cueflag_progress', Schema::table() );
		$GLOBALS['wpdb']->prefix = 'x7_';
		$this->assertSame( 'x7_cueflag_progress', Schema::table() );
	}

	public function test_the_sql_holds_the_columns_and_keys_exactly(): void {
		$expected = <<<'SQL'
CREATE TABLE wp_cueflag_progress (
  user_id bigint(20) unsigned NOT NULL,
  media_key varchar(140) NOT NULL,
  position_ds int(10) unsigned NOT NULL DEFAULT 0,
  duration_ds int(10) unsigned NOT NULL DEFAULT 0,
  duration_from varchar(8) NOT NULL DEFAULT '',
  ranges text NOT NULL,
  watched_ds int(10) unsigned NOT NULL DEFAULT 0,
  completed_at datetime DEFAULT NULL,
  version bigint(20) unsigned NOT NULL DEFAULT 0,
  written_at datetime NOT NULL,
  credit_at datetime DEFAULT NULL,
  PRIMARY KEY  (user_id,media_key),
  KEY media_key (media_key)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;
SQL;
		$this->assertSame( $expected, Schema::sql() );
		$this->assertStringContainsString( "\n  PRIMARY KEY  (", Schema::sql() ); // dbDelta wants two spaces
	}

	public function test_install_runs_dbdelta_and_records_the_version(): void {
		Functions\when( 'get_option' )->justReturn( '1' );
		$ran = array();
		Functions\when( 'dbDelta' )->alias( static function ( $sql ) use ( &$ran ) {
			$ran[] = $sql;
			return array();
		} );
		Functions\expect( 'update_option' )->once()->with( 'cueflag_db_version', 2, true );
		Functions\expect( 'delete_transient' )->once()->with( 'cueflag_db_install_failed' );
		Schema::install();
		$this->assertSame( array( Schema::sql() ), $ran );
	}

	public function test_maybe_install_installs_once_then_skips_when_current(): void {
		$stored = false;
		Functions\when( 'get_option' )->alias( static function () use ( &$stored ) {
			return $stored;
		} );
		$runs = 0;
		Functions\when( 'dbDelta' )->alias( static function () use ( &$runs ) {
			++$runs;
			return array();
		} );
		Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$stored ) {
			$stored = $value;
			return true;
		} );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Schema::maybe_install();
		Schema::maybe_install();
		$this->assertSame( 1, $runs );
		$stored = 0; // older
		Schema::maybe_install();
		$this->assertSame( 2, $runs );
	}

	public function test_ready_is_false_until_the_stored_version_is_current(): void {
		foreach ( array( false, '', 0, '0' ) as $stored ) {
			Functions\when( 'get_option' )->justReturn( $stored );
			$this->assertFalse( Schema::ready(), var_export( $stored, true ) );
		}
		Functions\when( 'get_option' )->justReturn( '2' ); // options come back as strings
		$this->assertTrue( Schema::ready() );
		Functions\when( 'get_option' )->justReturn( 3 );
		$this->assertTrue( Schema::ready() );
	}

	public function test_a_version_1_table_is_upgraded(): void {
		// Version 2 adds credit_at; dbDelta adds the column to an existing v1 table.
		$this->assertSame( 2, Schema::VERSION );
		Functions\when( 'get_option' )->justReturn( '1' );
		$this->assertFalse( Schema::ready() );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\expect( 'dbDelta' )->once()->with( Schema::sql() )->andReturn( array() );
		Functions\expect( 'update_option' )->once()->with( 'cueflag_db_version', 2, true );
		Schema::maybe_install();
	}

	public function test_a_failed_install_leaves_progress_off(): void {
		$stored = false;
		Functions\when( 'get_option' )->alias( static function () use ( &$stored ) {
			return $stored;
		} );
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\when( 'update_option' )->alias( static function () {
			return false; // the write failed
		} );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Schema::maybe_install();
		$this->assertFalse( Schema::ready() );
	}

	public function test_dbdelta_that_leaves_no_table_does_not_mark_the_schema_installed(): void {
		$GLOBALS['wpdb']->table_exists = false;
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'dbDelta' )->justReturn( array() );
		Functions\expect( 'update_option' )->never();
		$set = array();
		Functions\when( 'set_transient' )->alias( static function ( $k, $v, $ttl ) use ( &$set ) {
			$set[] = array( $k, $ttl );
			return true;
		} );
		Schema::install();
		$this->assertSame( array( array( 'cueflag_db_install_failed', HOUR_IN_SECONDS ) ), $set );
		$this->assertFalse( Schema::ready() );
	}

	public function test_maybe_install_backs_off_for_an_hour_after_a_failure(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'get_transient' )->alias( static fn( $k ) => 'cueflag_db_install_failed' === $k ? 1 : false );
		Functions\expect( 'dbDelta' )->never();
		Schema::maybe_install();
		$this->addToAssertionCount( 1 );
	}

	public function test_maybe_install_retries_once_the_backoff_is_gone(): void {
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\expect( 'dbDelta' )->once()->andReturn( array() );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Schema::maybe_install();
		$this->addToAssertionCount( 1 );
	}
}
