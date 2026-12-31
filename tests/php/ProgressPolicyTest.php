<?php
namespace Cueflag\Tests;

use Cueflag\Progress\Policy;
use Cueflag\Progress\Ranges;
use Cueflag\Render;

/**
 * What a write may credit and save. The server's clock is the only clock: a row's allowance is a
 * bucket that fills at the fastest speed (3 s a second) from its own credit clock, credit_at,
 * so no number of writes credits more than the time since the first, × 3, plus 30 s.
 */
final class ProgressPolicyTest extends TestCase {
	private const NOW = 1_800_000_000;

	private static function row( array $over = array() ): array {
		return array_merge( Policy::blank(), $over );
	}

	private static function report( array $over = array() ): array {
		return array_merge(
			array(
				'base'        => 0,
				'position_ds' => null,
				'duration_ds' => null,
				'ranges'      => array(),
				'ended'       => false,
			),
			$over
		);
	}

	/** A row last written, and last credited, $ago seconds before NOW. */
	private static function stored( int $ago, array $over = array() ): array {
		return self::row( array_merge( array( 'version' => 3, 'written_at' => self::NOW - $ago, 'credit_at' => self::NOW - $ago ), $over ) );
	}

	/** Merge $report into $row with the base it would have, at $now. */
	private static function write( array $row, array $report, int $now ): array {
		return Policy::merge( $row, array( 'base' => $row['version'] ) + $report + self::report(), null, $now )['row'];
	}

	public function test_max_rate_is_the_fastest_speed_in_the_menu(): void {
		$rates = array_map( 'floatval', explode( ' ', Render::RATES ) );
		$this->assertSame( (float) Policy::MAX_RATE, max( $rates ) );
		$this->assertSame( 3, Policy::MAX_RATE );
		$this->assertSame( 300, Policy::FIRST_DS );
		$this->assertFalse( defined( Policy::class . '::SLACK_DS' ), 'no per-write slack: unspent allowance carries over instead' );
	}

	public function test_blank_is_a_new_row(): void {
		$this->assertSame(
			array(
				'position_ds'   => 0,
				'duration_ds'   => 0,
				'duration_from' => '',
				'ranges'        => array(),
				'watched_ds'    => 0,
				'completed_at'  => null,
				'version'       => 0,
				'written_at'    => null,
				'credit_at'     => null,
			),
			Policy::blank()
		);
	}

	// budget(): the credit clock in seconds, the allowance in deciseconds.

	public function test_a_new_row_may_credit_30_seconds(): void {
		$this->assertSame( 300, Policy::budget( null, self::NOW ) );
	}

	public function test_a_minute_on_the_credit_clock_allows_180_seconds(): void {
		$this->assertSame( 1800, Policy::budget( self::NOW - 60, self::NOW ) );
	}

	public function test_a_spent_allowance_is_zero(): void {
		$this->assertSame( 0, Policy::budget( self::NOW, self::NOW ) );
	}

	public function test_a_credit_clock_in_the_future_allows_nothing(): void {
		$this->assertSame( 0, Policy::budget( self::NOW + 3600, self::NOW ) );
	}

	// merge(): ranges.

	public function test_a_first_write_is_held_to_30_seconds(): void {
		$out = Policy::merge( Policy::blank(), self::report( array( 'position_ds' => 1200, 'duration_ds' => 6000, 'ranges' => array( array( 0, 1200 ) ) ) ), null, self::NOW );
		$this->assertTrue( $out['changed'] );
		$this->assertSame(
			array(
				'position_ds'   => 1200,
				'duration_ds'   => 6000,
				'duration_from' => 'client',
				'ranges'        => array( array( 0, 300 ) ),
				'watched_ds'    => 300,
				'completed_at'  => null,
				'version'       => 1,
				'written_at'    => self::NOW,
				'credit_at'     => self::NOW, // 10 s before NOW, plus the 10 s it spent
			),
			$out['row']
		);
	}

	public function test_credit_over_the_budget_is_trimmed_in_time_order(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 300 ) ), 'watched_ds' => 300 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 0, 3000 ) ) ) ), null, self::NOW );
		$this->assertSame( array( array( 0, 2100 ) ), $out['row']['ranges'] ); // 300 + 1800
		$this->assertSame( 2100, $out['row']['watched_ds'] );
		$this->assertSame( 4, $out['row']['version'] );
		$this->assertSame( self::NOW, $out['row']['written_at'] );
		$this->assertSame( self::NOW, $out['row']['credit_at'] );
	}

	public function test_the_trimmed_rest_is_not_kept_for_later(): void {
		$report = self::report( array( 'duration_ds' => 6000, 'ranges' => array( array( 0, 1200 ) ) ) );
		$first  = Policy::merge( Policy::blank(), $report, null, self::NOW )['row'];
		$this->assertSame( array( array( 0, 300 ) ), $first['ranges'] );
		// The same report again at once gains nothing: the allowance is spent.
		$again = Policy::merge( $first, array( 'base' => 1 ) + $report, null, self::NOW );
		$this->assertFalse( $again['changed'] );
		$this->assertSame( $first, $again['row'] );
	}

	public function test_a_hundred_writes_in_one_second_credit_at_most_30_seconds(): void {
		$row = Policy::blank();
		for ( $i = 0; $i < 100; $i++ ) {
			$row = self::write( $row, array( 'duration_ds' => 6000, 'ranges' => array( array( $i * 60, $i * 60 + 60 ) ) ), self::NOW );
		}
		$this->assertLessThanOrEqual( Policy::FIRST_DS, $row['watched_ds'] );
		$this->assertSame( 300, $row['watched_ds'] );
	}

	public function test_no_number_of_writes_credits_more_than_the_clock_allows(): void {
		// A write every second for 100 s, each claiming the whole 10-minute video.
		$row   = Policy::blank();
		$first = self::NOW;
		for ( $t = $first; $t <= $first + 100; $t++ ) {
			$row = self::write( $row, array( 'duration_ds' => 6000, 'ranges' => array( array( 0, 6000 ) ) ), $t );
			$this->assertLessThanOrEqual( ( $t - $first ) * 10 * Policy::MAX_RATE + Policy::FIRST_DS, $row['watched_ds'] );
		}
		$this->assertSame( 3300, $row['watched_ds'] ); // 100 s × 3 + 30 s
		$this->assertNull( $row['completed_at'] );
	}

	public function test_one_ds_ranges_a_ds_apart_never_join_into_more_credit(): void {
		$comb = array_map( static fn( $i ) => array( 2 * $i, 2 * $i + 1 ), range( 0, 199 ) );
		$row  = self::write( Policy::blank(), array( 'duration_ds' => 6000, 'ranges' => $comb ), self::NOW );
		$this->assertLessThanOrEqual( Policy::FIRST_DS, $row['watched_ds'] );
		$this->assertSame( 100, $row['watched_ds'] ); // 200 kept apart, then bound to 100
	}

	public function test_after_a_minute_idle_the_allowance_is_180_seconds(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 60000, 'duration_from' => 'client' ) );
		$row    = self::write( $stored, array( 'ranges' => array( array( 0, 60000 ) ) ), self::NOW );
		$this->assertSame( 1800, $row['watched_ds'] );
		$this->assertSame( self::NOW, $row['credit_at'] );
	}

	public function test_a_partly_spent_allowance_carries_over(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 60000, 'duration_from' => 'client' ) );
		$row    = self::write( $stored, array( 'ranges' => array( array( 0, 900 ) ) ), self::NOW );
		$this->assertSame( 900, $row['watched_ds'] );
		$this->assertSame( self::NOW - 30, $row['credit_at'] );
		$row = self::write( $row, array( 'ranges' => array( array( 0, 60000 ) ) ), self::NOW );
		$this->assertSame( 1800, $row['watched_ds'] );
		$this->assertSame( self::NOW, $row['credit_at'] );
	}

	public function test_the_credit_clock_moves_by_whole_seconds_rounded_up(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 60000, 'duration_from' => 'client' ) );
		$row    = self::write( $stored, array( 'ranges' => array( array( 0, 1 ) ) ), self::NOW );
		$this->assertSame( self::NOW - 59, $row['credit_at'] );
		$row = self::write( $stored, array( 'ranges' => array( array( 0, 31 ) ) ), self::NOW );
		$this->assertSame( self::NOW - 58, $row['credit_at'] );
	}

	public function test_a_position_only_write_does_not_move_the_credit_clock(): void {
		$stored = self::stored( 60, array( 'position_ds' => 100, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 2000 ) ), null, self::NOW );
		$this->assertTrue( $out['changed'] );
		$this->assertSame( self::NOW, $out['row']['written_at'] );
		$this->assertSame( self::NOW - 60, $out['row']['credit_at'] );
	}

	public function test_a_row_never_credited_keeps_no_credit_clock(): void {
		$row = self::write( Policy::blank(), array( 'position_ds' => 100 ), self::NOW );
		$this->assertSame( 100, $row['position_ds'] );
		$this->assertNull( $row['credit_at'] );
		// So its first credit, however much later, starts from the 30 s a new row gets.
		$row = self::write( $row, array( 'ranges' => array( array( 0, 6000 ) ) ), self::NOW + 3600 );
		$this->assertSame( 300, $row['watched_ds'] );
		$this->assertSame( self::NOW + 3600, $row['credit_at'] );
	}

	public function test_a_credit_clock_in_the_future_credits_nothing(): void {
		$stored = self::stored( 60, array( 'credit_at' => self::NOW + 100, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 0, 600 ) ) ) ), null, self::NOW );
		$this->assertFalse( $out['changed'] );
		$this->assertSame( self::NOW + 100, $out['row']['credit_at'] );
	}

	public function test_the_cap_is_on_what_a_write_adds_not_on_the_total(): void {
		$stored = self::stored( 10, array( 'duration_ds' => 60000, 'duration_from' => 'client', 'ranges' => array( array( 0, 30000 ) ), 'watched_ds' => 30000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 0, 30100 ) ) ) ), null, self::NOW );
		$this->assertSame( 30100, $out['row']['watched_ds'] );
	}

	public function test_a_stale_base_keeps_the_server_position_but_still_credits(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 1000 ) ), 'watched_ds' => 1000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 2, 'position_ds' => 2000, 'ranges' => array( array( 1000, 1100 ) ) ) ), null, self::NOW );
		$this->assertSame( 1000, $out['row']['position_ds'] );
		$this->assertSame( array( array( 0, 1100 ) ), $out['row']['ranges'] );
		$this->assertSame( 4, $out['row']['version'] );
	}

	public function test_a_current_base_moves_the_position(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 2000 ) ), null, self::NOW );
		$this->assertSame( 2000, $out['row']['position_ds'] );
		$this->assertTrue( $out['changed'] );
	}

	public function test_a_position_outside_the_duration_is_ignored(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		foreach ( array( 6001, -1, null ) as $position ) {
			$out = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => $position ) ), null, self::NOW );
			$this->assertSame( 1000, $out['row']['position_ds'], var_export( $position, true ) );
			$this->assertFalse( $out['changed'] );
		}
	}

	public function test_without_a_duration_a_position_is_held_to_12_hours(): void {
		$out = Policy::merge( Policy::blank(), self::report( array( 'position_ds' => 432001 ) ), null, self::NOW );
		$this->assertSame( 0, $out['row']['position_ds'] );
		$out = Policy::merge( Policy::blank(), self::report( array( 'position_ds' => 432000 ) ), null, self::NOW );
		$this->assertSame( 432000, $out['row']['position_ds'] );
	}

	public function test_without_a_duration_ranges_are_clipped_at_12_hours(): void {
		$out = Policy::merge( Policy::blank(), self::report( array( 'ranges' => array( array( 431990, 432100 ) ) ) ), null, self::NOW );
		$this->assertSame( array( array( 431990, 432000 ) ), $out['row']['ranges'] );
	}

	public function test_ranges_are_clipped_to_the_duration(): void {
		$out = Policy::merge( Policy::blank(), self::report( array( 'duration_ds' => 100, 'ranges' => array( array( 0, 110 ) ) ) ), null, self::NOW );
		$this->assertSame( array( array( 0, 100 ) ), $out['row']['ranges'] );
	}

	public function test_ranges_are_bounded_shortest_first(): void {
		$ranges = array_map( static fn( $i ) => array( $i * 100, $i * 100 + 50 ), range( 0, 99 ) );
		$stored = self::stored( 3600, array( 'duration_ds' => 432000, 'duration_from' => 'client', 'ranges' => $ranges, 'watched_ds' => 5000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 20000, 20010 ) ) ) ), null, self::NOW );
		$this->assertCount( Ranges::MAX_RANGES, $out['row']['ranges'] );
		$this->assertSame( $ranges, $out['row']['ranges'] );
		$this->assertSame( 5000, $out['row']['watched_ds'] );
	}

	public function test_nothing_new_changes_nothing(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 1000 ) ), 'watched_ds' => 1000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 1000, 'duration_ds' => 6000, 'ranges' => array( array( 0, 500 ) ) ) ), null, self::NOW );
		$this->assertFalse( $out['changed'] );
		$this->assertSame( $stored, $out['row'] );
	}

	public function test_a_row_of_strings_from_the_database_compares_as_numbers(): void {
		$stored = array(
			'position_ds'   => '1000',
			'duration_ds'   => '6000',
			'duration_from' => 'client',
			'ranges'        => array( array( 0, 1000 ) ),
			'watched_ds'    => '1000',
			'completed_at'  => null,
			'version'       => '3',
			'written_at'    => (string) ( self::NOW - 60 ),
			'credit_at'     => (string) ( self::NOW - 60 ),
		);
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3 ) ), null, self::NOW );
		$this->assertFalse( $out['changed'] );
		$this->assertSame( 3, $out['row']['version'] );
		$out = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 2000 ) ), null, self::NOW );
		$this->assertSame( array( 2000, 4 ), array( $out['row']['position_ds'], $out['row']['version'] ) );
	}

	public function test_watching_it_all_again_moves_written_at_once_a_day(): void {
		$done = array( 'position_ds' => 0, 'duration_ds' => 1000, 'duration_from' => 'client', 'ranges' => array( array( 0, 1000 ) ), 'watched_ds' => 1000, 'completed_at' => 1 );
		$end  = array( 'base' => 3, 'ranges' => array( array( 0, 1000 ) ), 'ended' => true ) + self::report();
		$out  = Policy::merge( self::stored( Policy::TOUCH, $done ), $end, null, self::NOW );
		$this->assertTrue( $out['changed'] );
		$this->assertSame( array( self::NOW, 4, 1, self::NOW - Policy::TOUCH ), array( $out['row']['written_at'], $out['row']['version'], $out['row']['completed_at'], $out['row']['credit_at'] ) );
		$this->assertFalse( Policy::merge( self::stored( Policy::TOUCH - 1, $done ), $end, null, self::NOW )['changed'] );
	}

	public function test_an_empty_report_on_a_new_row_changes_nothing(): void {
		$out = Policy::merge( Policy::blank(), self::report(), null, self::NOW );
		$this->assertFalse( $out['changed'] );
		$this->assertSame( Policy::blank(), $out['row'] );
	}

	// merge(): the duration.

	public function test_a_plausible_client_duration_is_pinned(): void {
		foreach ( array( 10, 6000, 432000 ) as $duration ) {
			$row = Policy::merge( Policy::blank(), self::report( array( 'duration_ds' => $duration ) ), null, self::NOW )['row'];
			$this->assertSame( array( $duration, 'client' ), array( $row['duration_ds'], $row['duration_from'] ) );
		}
	}

	public function test_an_implausible_client_duration_is_not_kept(): void {
		foreach ( array( 9, 0, -10, 432001, null ) as $duration ) {
			$row = Policy::merge( Policy::blank(), self::report( array( 'duration_ds' => $duration ) ), null, self::NOW )['row'];
			$this->assertSame( array( 0, '' ), array( $row['duration_ds'], $row['duration_from'] ), var_export( $duration, true ) );
		}
	}

	public function test_a_later_report_may_raise_a_client_duration_by_at_most_a_second(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$merge  = static fn( int $d ) => Policy::merge( $stored, self::report( array( 'base' => 3, 'duration_ds' => $d ) ), null, self::NOW )['row']['duration_ds'];
		$this->assertSame( 6010, $merge( 6010 ) );
		$this->assertSame( 6005, $merge( 6005 ) );
		$this->assertSame( 6000, $merge( 6011 ) );
		$this->assertSame( 6000, $merge( 12000 ) );
	}

	public function test_a_later_report_never_lowers_a_client_duration(): void {
		// Lowering it a second at a time would walk it down to whatever was watched.
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		foreach ( array( 5999, 5990, 3000 ) as $duration ) {
			$out = Policy::merge( $stored, self::report( array( 'base' => 3, 'duration_ds' => $duration ) ), null, self::NOW );
			$this->assertSame( 6000, $out['row']['duration_ds'] );
			$this->assertFalse( $out['changed'] );
		}
	}

	public function test_mux_duration_wins_over_a_client_one(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$row    = Policy::merge( $stored, self::report( array( 'base' => 3, 'duration_ds' => 6000 ) ), 6123, self::NOW )['row'];
		$this->assertSame( array( 6123, 'mux' ), array( $row['duration_ds'], $row['duration_from'] ) );
		$row = Policy::merge( Policy::blank(), self::report( array( 'duration_ds' => 6000 ) ), 6123, self::NOW )['row'];
		$this->assertSame( array( 6123, 'mux' ), array( $row['duration_ds'], $row['duration_from'] ) );
	}

	public function test_a_client_cannot_move_a_mux_duration(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'mux' ) );
		foreach ( array( 6005, 5995, 10 ) as $duration ) {
			$out = Policy::merge( $stored, self::report( array( 'base' => 3, 'duration_ds' => $duration ) ), null, self::NOW );
			$this->assertSame( array( 6000, 'mux' ), array( $out['row']['duration_ds'], $out['row']['duration_from'] ) );
			$this->assertFalse( $out['changed'] );
		}
	}

	public function test_a_shorter_mux_duration_clips_stored_ranges_and_position(): void {
		$stored = self::stored( 60, array( 'position_ds' => 5000, 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 1000 ), array( 4000, 6000 ) ), 'watched_ds' => 3000 ) );
		$row    = Policy::merge( $stored, self::report( array( 'base' => 3 ) ), 4500, self::NOW )['row'];
		$this->assertSame( array( array( 0, 1000 ), array( 4000, 4500 ) ), $row['ranges'] );
		$this->assertSame( 1500, $row['watched_ds'] );
		$this->assertSame( 0, $row['position_ds'], 'past the end: nothing to resume' );
	}

	public function test_a_mux_duration_of_zero_is_no_duration(): void {
		$row = Policy::merge( Policy::blank(), self::report( array( 'duration_ds' => 6000 ) ), 0, self::NOW )['row'];
		$this->assertSame( array( 6000, 'client' ), array( $row['duration_ds'], $row['duration_from'] ) );
	}

	// merge(): the saved position and completed_at.

	public function test_a_position_near_the_end_saves_zero(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$this->assertSame( 0, Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 5700 ) ), null, self::NOW )['row']['position_ds'] );
		$this->assertSame( 5699, Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 5699 ) ), null, self::NOW )['row']['position_ds'] );
	}

	public function test_ended_saves_zero_only_with_a_current_base(): void {
		$stored = self::stored( 60, array( 'position_ds' => 1000, 'duration_ds' => 6000, 'duration_from' => 'client' ) );
		$this->assertSame( 0, Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 3000, 'ended' => true ) ), null, self::NOW )['row']['position_ds'] );
		$this->assertSame( 1000, Policy::merge( $stored, self::report( array( 'base' => 2, 'ended' => true ) ), null, self::NOW )['row']['position_ds'] );
	}

	public function test_a_report_of_only_the_last_10_seconds_does_not_reach_70_percent(): void {
		$out = Policy::merge( Policy::blank(), self::report( array( 'position_ds' => 6000, 'duration_ds' => 6000, 'ranges' => array( array( 5900, 6000 ) ), 'ended' => true ) ), null, self::NOW );
		$row = $out['row'];
		$this->assertSame( 100, $row['watched_ds'] );
		$this->assertNull( $row['completed_at'] );
		$this->assertSame( 0, $row['position_ds'] );
		$this->assertFalse( Policy::reached( $row['watched_ds'], $row['duration_ds'], 70 ) );
	}

	public function test_completed_at_is_set_at_95_percent(): void {
		$stored = self::stored( 3600, array( 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 5000 ) ), 'watched_ds' => 5000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 5000, 5699 ) ) ) ), null, self::NOW );
		$this->assertNull( $out['row']['completed_at'] );
		$out = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 5000, 5700 ) ) ) ), null, self::NOW );
		$this->assertSame( self::NOW, $out['row']['completed_at'] );
	}

	public function test_completed_at_needs_a_duration(): void {
		$stored = self::stored( 3600, array( 'ranges' => array( array( 0, 5000 ) ), 'watched_ds' => 5000 ) );
		$out    = Policy::merge( $stored, self::report( array( 'base' => 3, 'ranges' => array( array( 0, 9000 ) ) ) ), null, self::NOW );
		$this->assertSame( 9000, $out['row']['watched_ds'] );
		$this->assertNull( $out['row']['completed_at'] );
	}

	public function test_completed_at_is_never_cleared_or_moved(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 6000 ) ), 'watched_ds' => 6000, 'completed_at' => 123 ) );
		$row    = Policy::merge( $stored, self::report( array( 'base' => 3, 'position_ds' => 10 ) ), 4000, self::NOW )['row'];
		$this->assertSame( 123, $row['completed_at'] );
		// Even if a shorter Mux duration and the bound drop the watched share below 95 %.
		$stored['ranges'] = array( array( 0, 1000 ) );
		$row              = Policy::merge( $stored, self::report( array( 'base' => 3 ) ), 6000, self::NOW )['row'];
		$this->assertSame( 123, $row['completed_at'] );
	}

	public function test_a_mux_duration_can_complete_a_row_with_no_new_ranges(): void {
		$stored = self::stored( 60, array( 'duration_ds' => 6000, 'duration_from' => 'client', 'ranges' => array( array( 0, 5000 ) ), 'watched_ds' => 5000 ) );
		$row    = Policy::merge( $stored, self::report( array( 'base' => 3 ) ), 5200, self::NOW )['row'];
		$this->assertSame( self::NOW, $row['completed_at'] );
	}

	// reached() and resume_position() beyond the shared fixture.

	public function test_reached_ignores_a_negative_duration(): void {
		$this->assertFalse( Policy::reached( 100, -10, 50 ) );
	}

	public function test_resume_position_never_saves_below_zero(): void {
		$this->assertSame( 0, Policy::resume_position( -5, 6000 ) );
		$this->assertSame( 0, Policy::resume_position( -5, 0 ) );
	}
}
