<?php
/**
 * Uninstall: only removes data when "Delete all data when the plugin is deleted" is on.
 *
 * @package CrizForms
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$crizforms_settings = get_option( 'crizforms_settings', array() );
if ( empty( $crizforms_settings['advanced']['uninstall_delete'] ) ) {
	return;
}

global $wpdb;

// Switched from Contact Form 7: put its shortcodes and blocks back first (Switch back, without turning
// Contact Form 7 on), so the pages don't show [crizforms] as text once Criz Forms is gone. If that can't
// finish (another request is swapping, or it stops part-way), or it leaves places showing the Criz form
// (they changed since the switch), the switch setting and its records stay, so installing Criz Forms
// again lists those places and can still switch back.
require_once __DIR__ . '/includes/class-switcher.php';
$crizforms_keep_log = false;
if ( get_option( 'crizforms_cf7_rewrites' ) || get_option( 'crizforms_cf7_kept' ) ) {
	$crizforms_keep_log = \CrizForms\Switcher::uninstall_switch_back();
}
// The swap lock goes only if it's stale: a live one belongs to another request.
\CrizForms\Switcher::drop_stale_lock();

// crizforms_sync_log belongs to Criz Forms Pro (its CRM log); it goes too, since it describes these entries.
foreach ( array( 'crizforms_entries', 'crizforms_notes', 'crizforms_mail_log', 'crizforms_sync_log' ) as $crizforms_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $crizforms_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
}

$crizforms_forms = get_posts(
	array(
		'post_type'      => 'crizforms_form',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
);
foreach ( $crizforms_forms as $crizforms_id ) {
	wp_delete_post( $crizforms_id, true );
}

foreach ( array( 'crizforms_settings', 'crizforms_db_version', 'crizforms_spam_alarm', 'crizforms_imports', 'crizforms_health', 'crizforms_cf7_map', 'crizforms_cf7_migrate', 'crizforms_cf7_migrated', 'crizforms_cf7_skipped', 'crizforms_cf7_left_ok' ) as $crizforms_option ) {
	delete_option( $crizforms_option );
}
if ( ! $crizforms_keep_log ) {
	foreach ( array( 'crizforms_cf7_takeover', 'crizforms_cf7_rewrites', 'crizforms_cf7_kept' ) as $crizforms_option ) {
		delete_option( $crizforms_option );
	}
	// One undo record per swapped place.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'crizforms_cf7_rw_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
// Phone tap counts: one option per month, listed in the index.
$crizforms_months = get_option( 'crizforms_taps_index', array() );
foreach ( is_array( $crizforms_months ) ? $crizforms_months : array() as $crizforms_month ) {
	if ( preg_match( '/^\d{6}$/', (string) $crizforms_month ) ) {
		delete_option( 'crizforms_taps_' . $crizforms_month );
	}
}
delete_option( 'crizforms_taps_index' );
delete_metadata( 'user', 0, 'crizforms_density', '', true );
delete_metadata( 'user', 0, 'crizforms_cf7_invite_dismissed', '', true );

// Every role, in case a site owner gave the capabilities to other roles.
foreach ( wp_roles()->role_objects as $crizforms_role ) {
	foreach ( array( 'crizforms_manage', 'crizforms_view_entries', 'crizforms_edit_entries' ) as $crizforms_cap ) {
		$crizforms_role->remove_cap( $crizforms_cap );
	}
}

$crizforms_up  = wp_upload_dir( null, false );
$crizforms_dir = untrailingslashit( $crizforms_up['basedir'] ) . '/crizforms-private';
if ( is_dir( $crizforms_dir ) ) {
	$crizforms_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $crizforms_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $crizforms_items as $crizforms_item ) {
		$crizforms_item->isDir() ? rmdir( $crizforms_item->getPathname() ) : unlink( $crizforms_item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	rmdir( $crizforms_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
