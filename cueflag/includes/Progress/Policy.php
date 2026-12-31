<?php
namespace Cueflag\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * What one write may credit and save (design §6 "Progress", R5). Pure: no WordPress, no clock of
 * its own; Store and Routes (Task 4) pass the server's time.
 *
 * A row, as merge() takes and returns it (Schema's columns; times in ds, timestamps in Unix
 * seconds): position_ds int, duration_ds int (0: unknown), duration_from 'mux'|'client'|'',
 * ranges list<[int,int]>, watched_ds int, completed_at ?int, version int, written_at ?int (null:
 * never written; else when it last changed), credit_at ?int (the credit clock; null: never
 * credited). A report: base int (the version the client last saw), position_ds ?int,
 * duration_ds ?int, ranges list<[int,int]> (from Ranges::parse()), ended bool.
 */
final class Policy {
	public const MAX_RATE = 3;   // fastest speed in the speed menu (Render::RATES' last)
	public const FIRST_DS = 300; // 30 s: the allowance a row starts with

	/** The allowance fills at MAX_RATE seconds of video a second: this many ds. */
	private const DS_PER_SECOND = 10 * self::MAX_RATE;

	/** A client's duration is believed between 1 s and 12 h; 12 h is also the limit while none is known. */
	public const MIN_DURATION_DS = 10;
	public const MAX_DURATION_DS = 432000;

	/** How far one later report may raise a pinned client duration (per write; it never falls). */
	public const DRIFT_DS = 10;

	/** Seconds after which a report that changes nothing still moves written_at. */
	public const TOUCH = 86400;

	/** completed_at records "watched ≥ this share of the duration"; the saved position resets here too. */
	public const COMPLETE_PERCENT = 95;

	/** The row merge() starts from when there is none. */
	public static function blank(): array {
		return array(
			'position_ds'   => 0,
			'duration_ds'   => 0,
			'duration_from' => '',
			'ranges'        => array(),
			'watched_ds'    => 0,
			'completed_at'  => null,
			'version'       => 0,
			'written_at'    => null,
			'credit_at'     => null,
		);
	}

	/**
	 * The allowance, in ds: a bucket with its own clock C (credit_at, Unix seconds, the server's).
	 * budget = max( 0, (now − C) × 10 × MAX_RATE ); a row never credited counts as
	 * C = now − ceil( FIRST_DS / (10 × MAX_RATE) ), 10 s ago, so FIRST_DS. A C in the future (clock
	 * skew) allows nothing. Crediting c ds moves C on by ceil( c / (10 × MAX_RATE) ) s, never past
	 * now (merge()); nothing else moves it. Unspent allowance carries over, so however many writes
	 * there are, the total credited is at most (now − first credit) × MAX_RATE s + FIRST_DS.
	 */
	public static function budget( ?int $credit_at, int $now ): int {
		return max( 0, $now - ( $credit_at ?? self::first_clock( $now ) ) ) * self::DS_PER_SECOND;
	}

	/**
	 * Merge a client's report into the stored row. The new ranges are
	 * bound( clip( union( stored, take( added, budget ) ), limit ) ), the limit being the duration or,
	 * while none is known, 12 h; and if that grew watched by more than the budget, what was taken is
	 * trimmed until it doesn't. The cap is on what writes add, not the total watched. credit_at moves
	 * only when watched grew (see budget()): a position-only write leaves it.
	 *
	 * Duration: Mux's when known (> 0); else a stored one (a Mux one can't be moved, a client one
	 * only raised by ≤ DRIFT_DS); else the report's when plausible (1 s–12 h), pinned as 'client'.
	 * Ranges and the position are clipped to it.
	 *
	 * Position: the report's only when $base === stored version and it's within [0, duration]
	 * (0 after `ended`); otherwise the stored one. Saved through resume_position().
	 *
	 * completed_at: set to $now the first time watched ≥ COMPLETE_PERCENT of a known duration; never
	 * cleared here (Store::reset() is the only way back). Unverified when duration_from is 'client':
	 * the client chose the duration. watched_ds = length( ranges ).
	 *
	 * @return array{row: array, changed: bool} The row gets version + 1 and written_at = $now only
	 *         when anything changed; otherwise it's the stored row (with blank()'s keys and types).
	 */
	public static function merge( array $stored, array $report, ?int $mux_duration_ds, int $now ): array {
		$stored = self::row( $stored );

		[ $duration, $from ] = self::duration( $stored, $report['duration_ds'] ?? null, $mux_duration_ds );
		$limit               = $duration > 0 ? $duration : self::MAX_DURATION_DS;

		$have   = Ranges::clip( Ranges::union( $stored['ranges'] ), $limit );
		$added  = Ranges::added( $have, Ranges::clip( (array) ( $report['ranges'] ?? array() ), $limit ) );
		$budget = self::budget( $stored['credit_at'], $now );
		$taken  = Ranges::take( $added, $budget );
		$ranges = Ranges::bound( Ranges::clip( Ranges::union( $have, $taken ), $limit ) );
		$grown  = Ranges::length( $ranges ) - Ranges::length( $have );
		while ( $grown > $budget && $taken ) { // Belt and braces: union and bound never grow it more.
			$taken  = Ranges::take( $taken, Ranges::length( $taken ) - ( $grown - $budget ) );
			$ranges = Ranges::bound( Ranges::clip( Ranges::union( $have, $taken ), $limit ) );
			$grown  = Ranges::length( $ranges ) - Ranges::length( $have );
		}
		$credit_at = $stored['credit_at'];
		if ( $grown > 0 ) {
			$credit_at = min( $now, ( $credit_at ?? self::first_clock( $now ) ) + intdiv( $grown + self::DS_PER_SECOND - 1, self::DS_PER_SECOND ) );
		}

		$position = (int) $stored['position_ds'];
		$base     = $report['base'] ?? null;
		if ( is_int( $base ) && $base === (int) $stored['version'] ) {
			$reported = $report['position_ds'] ?? null;
			if ( ! empty( $report['ended'] ) ) {
				$position = 0;
			} elseif ( is_int( $reported ) && $reported >= 0 && $reported <= $limit ) {
				$position = $reported;
			}
		}
		$position = self::resume_position( min( $position, $limit ), $duration );

		$watched   = Ranges::length( $ranges );
		$completed = $stored['completed_at'];
		if ( null === $completed && self::reached( $watched, $duration, self::COMPLETE_PERCENT ) ) {
			$completed = $now;
		}

		$row     = array(
			'position_ds'   => $position,
			'duration_ds'   => $duration,
			'duration_from' => $from,
			'ranges'        => $ranges,
			'watched_ds'    => $watched,
			'completed_at'  => $completed,
			'credit_at'     => $credit_at,
		);
		$changed = false;
		foreach ( $row as $key => $value ) {
			if ( $value !== $stored[ $key ] ) {
				$changed = true;
				break;
			}
		}
		// Watched again from start to end, nothing above changes: still written once a day, so written_at says
		// when the video was last watched (Cleanup deletes by it).
		if ( ! $changed && is_int( $stored['written_at'] ) && $now - $stored['written_at'] >= self::TOUCH ) {
			$changed = true;
		}
		if ( ! $changed ) {
			return array(
				'row'     => $stored,
				'changed' => false,
			);
		}
		$row['version']    = $stored['version'] + 1;
		$row['written_at'] = $now;
		return array(
			'row'     => array_merge( self::blank(), $row ),
			'changed' => true,
		);
	}

	/** The credit clock of a row never credited: FIRST_DS's worth of seconds ago. */
	private static function first_clock( int $now ): int {
		return $now - intdiv( self::FIRST_DS + self::DS_PER_SECOND - 1, self::DS_PER_SECOND );
	}

	/** watched ≥ ceil( threshold% × duration ), the threshold held to 1–100. False without a duration. `ended` plays no part. */
	public static function reached( int $watched_ds, int $duration_ds, int $threshold ): bool {
		if ( $duration_ds <= 0 ) {
			return false;
		}
		$threshold = max( 1, min( 100, $threshold ) );
		return $watched_ds * 100 >= $threshold * $duration_ds;
	}

	/** Saved position: 0 at ≥ 95 % of the duration (and the client sends 0 after ended). Never below 0. */
	public static function resume_position( int $position_ds, int $duration_ds ): int {
		if ( $position_ds <= 0 ) {
			return 0;
		}
		if ( $duration_ds > 0 && $position_ds * 100 >= self::COMPLETE_PERCENT * $duration_ds ) {
			return 0;
		}
		return $position_ds;
	}

	/** A stored row with blank()'s keys and types ($wpdb hands back strings). */
	private static function row( array $stored ): array {
		$row = array_merge( self::blank(), array_intersect_key( $stored, self::blank() ) );
		foreach ( array( 'position_ds', 'duration_ds', 'watched_ds', 'version' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		foreach ( array( 'completed_at', 'written_at', 'credit_at' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? null : (int) $row[ $key ];
		}
		$row['duration_from'] = (string) $row['duration_from'];
		$row['ranges']        = is_array( $row['ranges'] ) ? $row['ranges'] : array();
		return $row;
	}

	/**
	 * The duration and where it came from: Mux's when known; else a stored Mux one; else a stored
	 * client one, which a report may raise by ≤ DRIFT_DS (never lower: a second at a time it would
	 * walk down to whatever was watched); else the report's when plausible.
	 *
	 * @return array{0:int,1:string}
	 */
	private static function duration( array $stored, mixed $reported, ?int $mux ): array {
		if ( null !== $mux && $mux > 0 ) {
			return array( $mux, 'mux' );
		}
		$have = (int) $stored['duration_ds'];
		if ( $have > 0 && 'mux' === $stored['duration_from'] ) {
			return array( $have, 'mux' );
		}
		$plausible = is_int( $reported ) && $reported >= self::MIN_DURATION_DS && $reported <= self::MAX_DURATION_DS;
		if ( $have > 0 && 'client' === $stored['duration_from'] ) {
			$raised = $plausible && $reported > $have && $reported - $have <= self::DRIFT_DS;
			return array( $raised ? $reported : $have, 'client' );
		}
		return $plausible ? array( $reported, 'client' ) : array( 0, '' );
	}
}
