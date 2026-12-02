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

$files_table   = esc_sql( $wpdb->prefix . 'erdl_offer_files' );
$legacy_files_table = esc_sql( $wpdb->prefix . 'erd_offer_files' );
$protected_directories = array();
$legacy_paths  = $wpdb->get_col( "SELECT protected_path FROM {$files_table} WHERE protected_path <> ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$legacy_paths  = array_merge( is_array( $legacy_paths ) ? $legacy_paths : array(), (array) $wpdb->get_col( "SELECT protected_path FROM {$legacy_files_table} WHERE protected_path <> ''" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
if ( is_array( $legacy_paths ) ) {
	foreach ( $legacy_paths as $path ) {
		$real_path = realpath( $path );
		$parent    = $real_path ? dirname( $real_path ) : '';
		if ( $parent && 'erd-protected' === basename( $parent ) && is_dir( $parent ) ) {
			$protected_directories[] = $parent;
		}
	}
}

$uploads = wp_upload_dir( null, false );
if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
	$protected_directories[] = trailingslashit( $uploads['basedir'] ) . 'email-required-to-download/protected';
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

foreach ( array_unique( $protected_directories ) as $directory ) {
	if ( ! is_dir( $directory ) ) {
		continue;
	}
	$visible_files = glob( trailingslashit( $directory ) . '*' );
	$hidden_files  = glob( trailingslashit( $directory ) . '.*' );
	$files         = array_merge( is_array( $visible_files ) ? $visible_files : array(), is_array( $hidden_files ) ? $hidden_files : array() );
	foreach ( $files as $file ) {
		if ( is_file( $file ) || is_link( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
	$remaining_entries = scandir( $directory );
	if ( is_array( $remaining_entries ) && empty( array_diff( $remaining_entries, array( '.', '..' ) ) ) ) {
		rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		$plugin_upload_dir = dirname( $directory );
		$plugin_entries = is_dir( $plugin_upload_dir ) ? scandir( $plugin_upload_dir ) : false;
		if ( 'email-required-to-download' === basename( $plugin_upload_dir ) && is_array( $plugin_entries ) && empty( array_diff( $plugin_entries, array( '.', '..' ) ) ) ) {
			rmdir( $plugin_upload_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}
