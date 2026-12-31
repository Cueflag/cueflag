<?php
namespace Cueflag\Progress;

defined( 'ABSPATH' ) || exit;

/**
 * The per-member, per-video progress table (design §6 "Progress"). Time is kept in deciseconds
 * (`_ds`) as integers: no float drift, and 12 h fits. `ranges` is JSON `[[start_ds,end_ds],…]`,
 * `duration_from` is `mux`, `client` or '', `written_at` is server UTC (when the row last changed), and
 * `credit_at` is the credit clock (Policy::budget(); NULL until the row is first credited).
 */
final class Schema {
	public const VERSION = 2; // 2: credit_at
	public const OPTION  = 'cueflag_db_version';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cueflag_progress';
	}

	/** A short backoff after a failed install, so a site that can't create the table doesn't run dbDelta on every request. */
	public const FAILED = 'cueflag_db_install_failed';

	/**
	 * plugins_loaded: install or upgrade when the stored version is older, unless an install failed
	 * within the last hour. Until the version is stored, ready() is false and progress is off.
	 */
	public static function maybe_install(): void {
		if ( ! self::ready() && false === get_transient( self::FAILED ) ) {
			self::install();
		}
	}

	/** Runs dbDelta and stores the version only once the table exists; otherwise backs off for an hour. */
	public static function install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		if ( false === get_option( self::OPTION, false ) ) {
			\Cueflag\Settings::first_install();
		}
		dbDelta( self::sql() );
		$table = self::table();
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- is Cueflag's own table there
			set_transient( self::FAILED, 1, HOUR_IN_SECONDS );
			return;
		}
		update_option( self::OPTION, self::VERSION, true );
		delete_transient( self::FAILED );
	}

	/** dbDelta is whitespace-sensitive: two spaces after PRIMARY KEY, each column on its own line. */
	public static function sql(): string {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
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
) {$charset};";
	}

	/** Whether the stored version is current. When not, progress is off. */
	public static function ready(): bool {
		return (int) get_option( self::OPTION, 0 ) >= self::VERSION;
	}
}
