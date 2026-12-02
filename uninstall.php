<?php
/**
 * Uninstall handler.
 *
 * @package EmailRequiredDownload
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Plugin-owned custom tables must be removed directly on uninstall.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

global $wpdb;

$erdl_files_table       = esc_sql( $wpdb->prefix . 'erdl_offer_files' );
$erdl_legacy_files_table = esc_sql( $wpdb->prefix . 'erd_offer_files' );
$erdl_protected_directories = array();
$erdl_legacy_paths       = $wpdb->get_col( "SELECT protected_path FROM {$erdl_files_table} WHERE protected_path <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$erdl_legacy_paths       = array_merge( is_array( $erdl_legacy_paths ) ? $erdl_legacy_paths : array(), (array) $wpdb->get_col( "SELECT protected_path FROM {$erdl_legacy_files_table} WHERE protected_path <> ''" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( is_array( $erdl_legacy_paths ) ) {
	foreach ( $erdl_legacy_paths as $erdl_path ) {
		$erdl_real_path = realpath( $erdl_path );
		$erdl_parent    = $erdl_real_path ? dirname( $erdl_real_path ) : '';
		if ( $erdl_parent && 'erd-protected' === basename( $erdl_parent ) && is_dir( $erdl_parent ) ) {
			$erdl_protected_directories[] = $erdl_parent;
		}
	}
}

$erdl_uploads = wp_upload_dir( null, false );
if ( empty( $erdl_uploads['error'] ) && ! empty( $erdl_uploads['basedir'] ) ) {
	$erdl_protected_directories[] = trailingslashit( $erdl_uploads['basedir'] ) . 'email-required-to-download/protected';
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erdl_leads" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erdl_offer_files" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erdl_offers" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erd_leads" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erd_offer_files" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}erd_offers" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

delete_option( 'erdl_db_version' );
delete_option( 'erdl_settings' );
delete_option( 'erdl_protected_migration_failed' );
delete_option( 'erdl_migration_failed' );
delete_option( 'erd_db_version' );
delete_option( 'erd_settings' );
delete_option( 'erd_protected_migration_failed' );


foreach ( array_unique( $erdl_protected_directories ) as $erdl_directory ) {
	if ( ! is_dir( $erdl_directory ) ) {
		continue;
	}
	$erdl_visible_files = glob( trailingslashit( $erdl_directory ) . '*' );
	$erdl_hidden_files  = glob( trailingslashit( $erdl_directory ) . '.*' );
	$erdl_files         = array_merge( is_array( $erdl_visible_files ) ? $erdl_visible_files : array(), is_array( $erdl_hidden_files ) ? $erdl_hidden_files : array() );
	foreach ( $erdl_files as $erdl_file ) {
		if ( is_file( $erdl_file ) || is_link( $erdl_file ) ) {
			unlink( $erdl_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
	$erdl_remaining_entries = scandir( $erdl_directory );
	if ( is_array( $erdl_remaining_entries ) && empty( array_diff( $erdl_remaining_entries, array( '.', '..' ) ) ) ) {
		rmdir( $erdl_directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		$erdl_plugin_upload_dir = dirname( $erdl_directory );
		$erdl_plugin_entries = is_dir( $erdl_plugin_upload_dir ) ? scandir( $erdl_plugin_upload_dir ) : false;
		if ( 'email-required-to-download' === basename( $erdl_plugin_upload_dir ) && is_array( $erdl_plugin_entries ) && empty( array_diff( $erdl_plugin_entries, array( '.', '..' ) ) ) ) {
			rmdir( $erdl_plugin_upload_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}
