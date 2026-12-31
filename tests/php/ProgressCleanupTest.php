<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\Admin;
use Cueflag\Progress\Cleanup;
use Cueflag\Progress\Store;

final class ProgressCleanupTest extends TestCase {
	private FakeProgressDb $db;
	/** @var array<string, mixed> */
	private array $settings = array();
	private string $version = '2';
	/** @var list<array> what was scheduled or taken off the schedule */
	private array $cron      = array();
	private int|false $next  = false;
	private string $was_log  = '';

	protected function setUp(): void {
		parent::setUp();
		$this->stub_player_context();
		Store::reset_cache();
		$this->db        = new FakeProgressDb();
		$GLOBALS['wpdb'] = $this->db;
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => $a === $b ? ' checked' : '' );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => match ( $name ) {
			'cueflag_settings'   => $this->settings,
			'cueflag_db_version' => $this->version,
			default              => $default,
		} );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'settings_fields' )->justReturn( null );
		Functions\when( 'submit_button' )->justReturn( null );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'selected' )->alias( static fn( $a, $b = true ) => (string) $a === (string) $b ? ' selected' : '' );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '&' . $k . '=' . $v );
		Functions\when( 'size_format' )->justReturn( '16 KB' );
		Functions\when( 'wp_date' )->alias( static fn( $f, $t ) => gmdate( 'Y-m-d', $t ) );
		Functions\when( 'wp_next_scheduled' )->alias( fn() => $this->next );
		Functions\when( 'wp_schedule_event' )->alias( function ( $at, $every, $hook ) {
			$this->cron[] = array( $every, $hook );
			return true;
		} );
		Functions\when( 'wp_schedule_single_event' )->alias( function ( $at, $hook ) {
			$this->cron[] = array( 'once', $hook );
			return true;
		} );
		Functions\when( 'wp_unschedule_hook' )->alias( function ( $hook ) {
			$this->cron[] = array( 'off', $hook );
			return 1;
		} );
		$this->was_log = (string) ini_set( 'error_log', '/dev/null' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->was_log );
		unset( $GLOBALS['wpdb'], $_GET['tab'], $_GET['videos'] );
		Store::reset_cache();
		parent::tearDown();
	}

	private function row( int $user, string $media, int $days, array $more = array() ): void {
		$this->db->put( $user, $media, $more + array(
			'position_ds' => 100, 'duration_ds' => 1000, 'duration_from' => 'client', 'ranges' => array( array( 0, 500 ) ), 'watched_ds' => 500,
			'completed_at' => null, 'version' => 1, 'written_at' => time() - $days * DAY_IN_SECONDS, 'credit_at' => null,
		) );
	}

	public function test_the_daily_event_follows_the_setting(): void {
		Cleanup::sync();
		$this->assertSame( array(), $this->cron ); // off, and nothing scheduled
		$this->settings = array( 'progress_keep' => 6 );
		Cleanup::sync();
		$this->assertSame( array( array( 'daily', 'cueflag_progress_cleanup' ) ), $this->cron );
		$this->next = time();
		Cleanup::sync();
		$this->assertCount( 1, $this->cron ); // once
		$this->settings = array( 'progress_keep' => 0 );
		Cleanup::sync();
		$this->assertSame( array( 'off', 'cueflag_progress_cleanup' ), $this->cron[1] );
	}

	public function test_only_what_nobody_has_watched_for_that_long_goes(): void {
		$this->settings = array( 'progress_keep' => 6 );
		$this->row( 1, 'mux:old', 181 );
		$this->row( 1, 'mux:recent', 179 );
		$this->row( 2, 'mux:old', 400, array( 'completed_at' => time() - 400 * DAY_IN_SECONDS ) );
		$this->row( 3, 'mux:old', 1 );
		Cleanup::run();
		$this->assertSame( array( '1|mux:recent', '3|mux:old' ), array_keys( $this->db->rows ) );
		$this->assertSame( array(), $this->cron );
	}

	public function test_off_or_unready_deletes_and_asks_nothing(): void {
		$this->row( 1, 'mux:old', 4000 );
		Cleanup::run();
		$this->settings = array( 'progress_keep' => 6 );
		$this->version  = '1';
		Cleanup::run();
		$this->assertCount( 1, $this->db->rows );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_more_than_a_batch_takes_several(): void {
		$this->settings = array( 'progress_keep' => 6 );
		for ( $i = 1; $i <= Cleanup::BATCH + 3; $i++ ) {
			$this->row( $i, 'mux:old', 200 );
		}
		Cleanup::run();
		$this->assertSame( array(), $this->db->rows );
	}

	public function test_a_viewer_who_returns_meanwhile_keeps_theirs(): void {
		$this->row( 1, 'mux:old', 200 );
		$this->row( 2, 'mux:old', 200 );
		$this->db->before_delete = fn( FakeProgressDb $db ) => $this->row( 1, 'mux:old', 0 );
		$this->assertSame( 2, Store::delete_untouched( time() - 180 * DAY_IN_SECONDS, 10 ) );
		$this->assertSame( array( '1|mux:old' ), array_keys( $this->db->rows ) );
	}

	public function test_a_database_failure_stops_the_run(): void {
		$this->settings = array( 'progress_keep' => 6 );
		$this->row( 1, 'mux:old', 200 );
		$this->db->fail = array( '/^DELETE/' => 'gone away' );
		Cleanup::run();
		$this->assertCount( 1, $this->db->rows );
		$this->db->fail = array( '/^SELECT/' => 'gone away' );
		Cleanup::run();
		$this->assertCount( 1, $this->db->rows );
		$this->assertSame( array(), $this->cron );
		$this->assertFalse( $this->db->suppressed );
	}

	private function tab(): string {
		$_GET['tab'] = 'progress';
		ob_start();
		Admin::page();
		return (string) ob_get_clean();
	}

	public function test_the_tab_counts_and_lists_what_was_watched(): void {
		$this->row( 1, 'mux:aaa', 3, array( 'watched_ds' => 1000, 'completed_at' => time() ) );
		$this->row( 2, 'mux:aaa', 9 );
		$this->row( 2, 'file:0123456789abcdef0123456789abcdef', 20, array( 'duration_ds' => 0 ) );
		$html = $this->tab();
		$this->assertStringContainsString( 'Saved positions: 3. Viewers: 2. Videos: 2. Size in the database: about', $html );
		$this->assertMatchesRegularExpression( '#<option value="0"[^>]*selected[^>]*>Never</option>#', $html );
		preg_match_all( '#<tr><td>(.*?)</td><td>(.*?)</td><td>(.*?)</td><td>(.*?)</td>#', $html, $rows, PREG_SET_ORDER );
		$this->assertCount( 2, $rows );
		$this->assertStringContainsString( 'aaa', $rows[0][1] );
		$this->assertSame( array( '2', '1', '75%' ), array_slice( $rows[0], 2 ) );
		$this->assertStringContainsString( 'A video file or stream link', $rows[1][1] );
		$this->assertStringNotContainsString( '0123456789abcdef', $rows[1][1] );
		$this->assertSame( array( '1', '0', '–' ), array_slice( $rows[1], 2 ) );
		$this->assertStringNotContainsString( 'Older', $html );
	}

	public function test_each_choice_says_how_much_it_would_delete_now(): void {
		foreach ( array( 1, 179, 181, 400, 800, 1200 ) as $i => $days ) {
			$this->row( $i + 1, 'mux:aaa', $days );
		}
		$this->assertSame( array( 6 => 4, 12 => 3, 24 => 2, 36 => 1 ), Cleanup::would_delete() );
		$html = $this->tab();
		$this->assertStringContainsString( '>Never</option>', $html );
		$this->assertStringContainsString( '>After 6 months without watching (4 now)</option>', $html );
		$this->assertStringContainsString( '>After 36 months without watching (1 now)</option>', $html );
		$this->assertCount( 6, $this->db->rows ); // looking deletes nothing
		$this->settings = array( 'progress_keep' => 6 );
		Cleanup::run();
		$this->assertCount( 2, $this->db->rows ); // what it said
	}

	public function test_the_choices_stand_without_numbers_when_they_cant_be_counted(): void {
		$this->assertStringContainsString( '(0 now)', $this->tab() ); // an empty table
		$this->row( 1, 'mux:aaa', 200 );
		$this->db->fail = array( '/^SELECT SUM/' => 'gone away' );
		$html           = $this->tab();
		$this->assertStringContainsString( '>After 6 months without watching</option>', $html );
		$this->assertStringNotContainsString( 'gone away', $html );
		$this->assertFalse( $this->db->suppressed );
	}

	public function test_the_list_comes_in_pages(): void {
		for ( $i = 1; $i <= 26; $i++ ) {
			$this->row( 1, sprintf( 'mux:v%02d', $i ), $i );
		}
		$html = $this->tab();
		$this->assertStringContainsString( 'videos=2', $html );
		$this->assertStringContainsString( 'v25', $html );
		$this->assertStringNotContainsString( 'v26', $html );
		$_GET['videos'] = '2';
		$html           = $this->tab();
		$this->assertStringContainsString( 'v26', $html );
		$this->assertStringContainsString( 'Newer', $html );
		$this->assertStringNotContainsString( 'Older', $html );
		$_GET['videos'] = array( 'x' ); // not a number: the first page
		$this->assertStringContainsString( 'v01', $this->tab() );
	}

	public function test_an_empty_or_unreadable_table_says_so(): void {
		$this->assertStringContainsString( 'Nothing yet.', $this->tab() );
		$this->db->fail = array( '/wp_cueflag_progress/' => 'gone away' );
		$html           = $this->tab();
		$this->assertSame( 2, substr_count( $html, 'The progress table can’t be read.' ) );
		$this->assertStringNotContainsString( 'gone away', $html );
	}
}
