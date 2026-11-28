<?php
/**
 * Clean up everything Pinpi created when the plugin is deleted.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'pinpi_settings' );
delete_option( 'pinpi_capi_last' );
delete_option( 'pinpi_feed_state' );
delete_option( 'pinpi_review' );

wp_clear_scheduled_hook( 'pinpi_feed_daily' );
wp_clear_scheduled_hook( 'pinpi_feed_batch' );

// The catalog feed files, through the WordPress Filesystem API.
global $wp_filesystem;
if ( ! $wp_filesystem ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
}
$pinpi_upload = wp_upload_dir();
$pinpi_dir    = trailingslashit( $pinpi_upload['basedir'] ) . 'pinpi';
if ( $wp_filesystem && $wp_filesystem->is_dir( $pinpi_dir ) ) {
	$wp_filesystem->delete( $pinpi_dir, true );
}
