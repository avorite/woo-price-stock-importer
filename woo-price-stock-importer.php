<?php
/**
 * Plugin Name: WooCommerce Price & Stock Importer
 * Plugin URI:  https://github.com/avorite/woo-price-stock-importer
 * Description: Импорт цен и остатков из price.xml по SKU для WooCommerce (поддержка вариаций, dry-run, логирование).
 * Version:     1.0.0
 * Author:      Maxim Shiyan
 * Author URI:  https://github.com/avorite
 * Text Domain: woo-price-stock-importer
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPI_Importer' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpi-importer.php';
}
if ( ! class_exists( 'WPI_Admin' ) ) {
    require_once plugin_dir_path( __FILE__ ) . 'includes/class-wpi-admin.php';
}

define( 'WPI_PLUGIN_FILE', __FILE__ );
define( 'WPI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPI_TEXT_DOMAIN', 'woo-price-stock-importer' );

function wpi_load_textdomain() {
    load_plugin_textdomain( WPI_TEXT_DOMAIN, false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'wpi_load_textdomain' );

register_activation_hook( __FILE__, array( 'WPI_Admin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPI_Admin', 'deactivate' ) );

add_action( 'admin_menu', array( 'WPI_Admin', 'add_admin_menu' ) );
add_action( 'admin_init', array( 'WPI_Admin', 'handle_post_actions' ) );
add_action( 'admin_enqueue_scripts', array( 'WPI_Admin', 'enqueue_admin_scripts' ) );

// AJAX handlers for batch import
add_action( 'wp_ajax_wpi_start_import', array( 'WPI_Importer', 'handle_ajax_start' ) );
add_action( 'wp_ajax_wpi_process_batch', array( 'WPI_Importer', 'handle_ajax_batch' ) );
add_action( 'wp_ajax_wpi_get_progress', array( 'WPI_Importer', 'handle_ajax_progress' ) );
add_action( 'wp_ajax_wpi_pause_import', array( 'WPI_Importer', 'handle_ajax_pause' ) );
add_action( 'wp_ajax_wpi_resume_import', array( 'WPI_Importer', 'handle_ajax_resume' ) );

// Action Scheduler hook for daily import
add_action( 'wpi_scheduled_import', array( 'WPI_Importer', 'run_scheduled_import' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'wpi import', function( $args, $assoc_args ) {
        $file = isset( $assoc_args['file'] ) ? $assoc_args['file'] : get_option( 'wpi_file_path' );
        $dry  = ! empty( $assoc_args['dry'] );
        $res  = WPI_Importer::run_import( $file, array( 'dry_run' => $dry ) );
        if ( is_wp_error( $res ) ) {
            WP_CLI::error( $res->get_error_message() );
        }
        WP_CLI::success( 'Import complete.' );
    } );
}
