<?php
/**
 * Uninstall handler — runs when the plugin is deleted via WP admin.
 *
 * @package StaticExportWP
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Keep everything when the site owner chose to keep the data.
$sewp_settings = get_option( 'sewp_settings', array() );
if ( is_array( $sewp_settings ) && ! empty( $sewp_settings['keep_data'] ) ) {
	return;
}

global $wpdb;

// Drop custom tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sewp_crawl_queue" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sewp_export_log" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sewp_content_hashes" );

// Remove options.
delete_option( 'sewp_settings' );
delete_option( 'sewp_export_progress' );
delete_option( 'sewp_db_version' );

// Remove any scheduled actions.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'sewp_process_batch' );
}

wp_clear_scheduled_hook( 'sewp_process_batch' );
