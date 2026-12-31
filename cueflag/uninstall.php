<?php
/* Deleting Cueflag from the Plugins screen removes its settings, any keys saved there, its reference rotation counter and every user's FluentCommunity lesson records and flags, their watch history choices, the progress table, and what it cached from the Mux API. Posts keep their blocks and shortcodes. */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cueflag_settings' );
delete_option( 'cueflag_keys' ); // Keys: any saved from the settings page
if ( is_multisite() ) { // no site keeps a key, though the rest below clears the current site only
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $cueflag_site ) {
		delete_blog_option( $cueflag_site, 'cueflag_keys' );
	}
}
delete_option( 'cueflag_ref_rotation' );
delete_option( 'cueflag_db_version' );
delete_transient( 'cueflag_progress_engine' ); // Progress\Store's cached storage engine

// FluentCommunity lessons, for every user: "watched" records (cueflag_fc_ended_<lesson ID>) and
// "un-completed, by hand from now on" flags (cueflag_fc_manual_<lesson ID>).
global $wpdb;
foreach ( array( 'cueflag_fc_ended_', 'cueflag_fc_manual_' ) as $cueflag_prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $cueflag_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one bulk delete per prefix on uninstall
}

delete_metadata( 'user', 0, 'cueflag_history', '', true ); // Progress\History: each person's own choice

// The progress table (Phase 2).
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'cueflag_progress' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- the table name is the prefix plus a literal

// Mux\Client's cache (Phase 2): every cueflag_mux_* transient, its value row and its expiry row,
// and every pending background lookup (one event per playback ID, so the whole hook). With a
// persistent object cache, transients live there instead and expire on their own (12 hours at
// most for a lookup, 7 days for its last good copy). On multisite this clears the current site's
// options table only, as the deletes above do. Also Mux\Tracks' edit locks (cueflag_mux_lock_*
// options rows, left only by a request that crashed while holding one), and their pending checks, and the caption cache (cueflag_cc_*) with its generation markers (cueflag_cg_*):
// the lists (cueflag_mux_<env>__checks_*, transients like the rest) and every scheduled check. And the
// caption cache (cueflag_cc_*), its generation markers (cueflag_cg_*) and the document cache (cueflag_doc_*).
// The cueflag_mux_ prefix also takes the rows that aren't per environment: Mux\Uploads' records of the
// uploads it started (cueflag_mux__upload_<upload ID>) and the per-user limits of the picker, caption
// and upload routes (cueflag_mux__user_<kind>_<user ID>, the upload ones cueflag_mux__user_upload_*).
foreach ( array( '_transient_cueflag_mux_', '_transient_timeout_cueflag_mux_', 'cueflag_mux_lock_', '_transient_cueflag_bunny_', '_transient_timeout_cueflag_bunny_', '_transient_cueflag_embed_', '_transient_timeout_cueflag_embed_', '_transient_cueflag_cg_', '_transient_timeout_cueflag_cg_', '_transient_cueflag_cc_', '_transient_timeout_cueflag_cc_', '_transient_cueflag_doc_', '_transient_timeout_cueflag_doc_' ) as $cueflag_prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $cueflag_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one bulk delete per prefix on uninstall
}
wp_unschedule_hook( 'cueflag_mux_lookup' );
wp_unschedule_hook( 'cueflag_mux_track_check' );
wp_unschedule_hook( 'cueflag_embed_lookup' );
wp_unschedule_hook( 'cueflag_bunny_lookup' ); // Bunny\Client and Bunny\Uploads: the same, under cueflag_bunny_*
wp_unschedule_hook( 'cueflag_bunny_captions' );
wp_unschedule_hook( 'cueflag_bunny_tidy' );
wp_unschedule_hook( 'cueflag_progress_cleanup' ); // Progress\Cleanup's daily event
