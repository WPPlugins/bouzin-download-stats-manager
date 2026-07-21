<?php
/**
 * Uninstall routine for Bouzin Download Stats Manager.
 *
 * @package FolderDownloadStatsBouzin
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Delete this plugin's data for the current site when cleanup is enabled.
 *
 * @return void
 */
function fdsb_uninstall_site_data() {
	global $wpdb;

	if ( '1' !== (string) get_option( 'fdsb_clean_uninstall', '0' ) ) {
		return;
	}

	delete_option( 'fdsb_folder' );
	delete_option( 'fdsb_extensions' );
	delete_option( 'fdsb_clean_uninstall' );
	delete_option( 'fdsb_instant_search' );
	delete_option( 'fdsb_filter_bots' );
	delete_option( 'fdsb_bot_filter_mode' );
	delete_option( 'fdsb_collect_country' );
	delete_option( 'fdsb_collect_device' );
	delete_option( 'fdsb_per_page' );
	delete_option( 'fdsb_storage_mode' );
	delete_option( 'fdsb_db_migration' );
	delete_option( 'fdsb_db_schema_version' );
	delete_option( 'fdsb_db_dual_write_failed' );
	delete_option( 'fdsb_db_migration_lock' );
	delete_option( 'fdsb_version' );

	$tables = array(
		$wpdb->prefix . 'fdsb_download_events',
		$wpdb->prefix . 'fdsb_files',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- The administrator explicitly requested removal of plugin-owned tables during uninstallation.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	$upload = wp_upload_dir( null, false );
	if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
		return;
	}

	$directories = array(
		trailingslashit( $upload['basedir'] ) . 'bouzin-download-stats-manager',
		trailingslashit( $upload['basedir'] ) . 'journal-telechargements-bouzin',
	);
	$files       = array(
		'journal.csv',
		'journal.csv.tmp',
		'journal.csv.bak',
		'index.html',
		'.htaccess',
		'web.config',
	);

	foreach ( $directories as $directory ) {
		foreach ( $files as $filename ) {
			$file = trailingslashit( $directory ) . $filename;
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}

		if ( is_dir( $directory ) ) {
			// The directory is plugin-owned and should now be empty.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			rmdir( $directory );
		}
	}
}

if ( is_multisite() ) {
	$fdsb_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $fdsb_site_ids as $fdsb_site_id ) {
		switch_to_blog( (int) $fdsb_site_id );
		fdsb_uninstall_site_data();
		restore_current_blog();
	}
} else {
	fdsb_uninstall_site_data();
}
