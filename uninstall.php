<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

// Remove options and transients
delete_option( 'wpi_settings' );
delete_option( 'wpi_last_import_stats' );
delete_option( 'wpi_import_session' );
delete_transient( 'wpi_import_lock' );

// Unschedule Action Scheduler tasks
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( 'wpi_scheduled_import', array(), 'wpi' );
}

// Optionally remove log file
$upload = wp_upload_dir();
$file = trailingslashit( $upload['basedir'] ) . 'woocommerce-price-import.log';
if ( file_exists( $file ) ) {
    @unlink( $file );
}
