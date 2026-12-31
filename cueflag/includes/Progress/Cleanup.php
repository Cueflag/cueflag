<?php
namespace Cueflag\Progress;

use Cueflag\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Cueflag → Progress, "Delete saved progress": once a day, the rows nobody has added to
 * for the chosen number of months go, a few hundred at a time. Off unless the site turns it on. A
 * lesson FluentCommunity has recorded as complete stays complete: that record is its own.
 */
final class Cleanup {
	public const HOOK = 'cueflag_progress_cleanup';
	/** Rows per batch, and the seconds one run may take: what is left waits for the next run. */
	public const BATCH   = 500;
	public const SECONDS = 15;
	/** Seconds until the next run when one ran out of time. */
	public const AGAIN = 300;

	/** admin_init (so also right after the settings are saved): the daily event is there when the setting is on, and only then. */
	public static function sync(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::months() > 0 ) {
			if ( ! $next ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
			}
		} elseif ( $next ) {
			wp_unschedule_hook( self::HOOK );
		}
	}

	/** The daily event. The setting is read again: it may have been turned off since. */
	public static function run(): void {
		$months = self::months();
		if ( $months <= 0 || ! Schema::ready() ) {
			return;
		}
		$before = self::before( $months );
		$until  = microtime( true ) + self::SECONDS;
		do {
			$found = Store::delete_untouched( $before, self::BATCH );
		} while ( self::BATCH === $found && microtime( true ) < $until );
		if ( self::BATCH === $found ) {
			wp_schedule_single_event( time() + self::AGAIN, self::HOOK );
		}
	}

	/** The time a row must have been added to since, to stay. */
	private static function before( int $months ): int {
		return time() - $months * 30 * DAY_IN_SECONDS;
	}

	/**
	 * How many rows each choice would delete now, months => rows; null when it can't be read.
	 *
	 * @return array<int, int>|null
	 */
	public static function would_delete(): ?array {
		$befores = array();
		foreach ( Settings::PROGRESS_KEEPS as $months ) {
			if ( $months > 0 ) {
				$befores[ $months ] = self::before( $months );
			}
		}
		return Store::untouched( $befores );
	}

	private static function months(): int {
		return (int) Settings::get()['progress_keep'];
	}
}
