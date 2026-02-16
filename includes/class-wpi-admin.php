<?php
defined( 'ABSPATH' ) || exit;

/**
 * Class WPI_Admin
 * Admin panel, settings, and Action Scheduler integration.
 */
class WPI_Admin {
    const OPTION_SETTINGS = 'wpi_settings';
    const AS_HOOK         = 'wpi_scheduled_import';
    const AS_GROUP        = 'wpi';

    public static function activate() {
        $defaults = array(
            'file_path'                => '',
            'schedule'                 => 'manual',
            'schedule_time'            => '04:00',
            'dry_run'                  => 1,
            'log_level'                => 'info',
            'test_limit'               => 0,
            'source_profile'           => 'rozetka',
            'field_mapping'            => WPI_Importer::get_default_field_mapping(),
            'update_fields'            => WPI_Importer::get_default_update_fields(),
            'create_missing_products'  => 0,
            'mark_missing_outofstock'  => 0,
        );
        add_option( self::OPTION_SETTINGS, $defaults );

        // Schedule if daily is set
        $opts = get_option( self::OPTION_SETTINGS, $defaults );
        if ( $opts['schedule'] === 'daily' ) {
            self::schedule_daily_import( $opts['schedule_time'] );
        }
    }

    public static function deactivate() {
        // Remove all Action Scheduler tasks for this plugin
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::AS_HOOK, array(), self::AS_GROUP );
        }
    }

    /**
     * Schedule daily import via Action Scheduler at the given Kyiv time.
     *
     * @param string $time_kyiv Time in H:i format (Europe/Kyiv timezone)
     */
    public static function schedule_daily_import( $time_kyiv = '04:00' ) {
        if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
            return;
        }

        // Clear any existing schedule
        as_unschedule_all_actions( self::AS_HOOK, array(), self::AS_GROUP );

        // Calculate next run timestamp from Kyiv time
        $tz  = new DateTimeZone( 'Europe/Kyiv' );
        $now = new DateTime( 'now', $tz );
        $run = new DateTime( 'today ' . $time_kyiv, $tz );

        if ( $run <= $now ) {
            $run->modify( '+1 day' );
        }

        $timestamp = $run->getTimestamp();

        as_schedule_recurring_action( $timestamp, DAY_IN_SECONDS, self::AS_HOOK, array(), self::AS_GROUP );
    }

    /**
     * Enqueue admin scripts and styles on the plugin page only
     */
    public static function enqueue_admin_scripts( $hook ) {
        if ( $hook !== 'woocommerce_page_wpi-importer' ) {
            return;
        }
        wp_enqueue_script( 'wpi-admin', plugins_url( 'assets/js/admin.js', WPI_PLUGIN_FILE ), array( 'jquery' ), '1.0.0', true );
        wp_localize_script( 'wpi-admin', 'wpiAdmin', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'wpi_ajax_nonce' ),
            'i18n'    => array(
                'dryRun' => __( 'Dry run', WPI_TEXT_DOMAIN ),
                'live'   => __( 'Live', WPI_TEXT_DOMAIN ),
            ),
        ) );
        wp_enqueue_style( 'wpi-admin', plugins_url( 'assets/css/admin.css', WPI_PLUGIN_FILE ), array(), '1.0.0' );
    }

    public static function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __( 'Price Importer', WPI_TEXT_DOMAIN ),
            __( 'Price Importer', WPI_TEXT_DOMAIN ),
            'manage_woocommerce',
            'wpi-importer',
            array( __CLASS__, 'render_settings_page' )
        );
    }

    public static function handle_post_actions() {
        if ( ! isset( $_POST['wpi_settings_nonce'] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( $_POST['wpi_settings_nonce'], 'wpi_save_settings' ) ) {
            return;
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        // "Clear log" form posts only nonce + button value. Do not touch settings in this case.
        if ( isset( $_POST['wpi_clear_log'] ) && ! isset( $_POST['wpi_file_path'] ) ) {
            $log_path = wp_upload_dir()['basedir'] . '/' . WPI_Importer::LOG_FILE;
            if ( file_exists( $log_path ) ) {
                @unlink( $log_path );
            }
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-success"><p>' . esc_html__( 'Log cleared.', WPI_TEXT_DOMAIN ) . '</p></div>';
            } );
            return;
        }

        $opts = get_option( self::OPTION_SETTINGS, array() );
        if ( empty( $opts['field_mapping'] ) || ! is_array( $opts['field_mapping'] ) ) {
            $opts['field_mapping'] = WPI_Importer::get_default_field_mapping();
        }
        if ( empty( $opts['update_fields'] ) || ! is_array( $opts['update_fields'] ) ) {
            $opts['update_fields'] = WPI_Importer::get_default_update_fields();
        }
        $opts['file_path']     = isset( $_POST['wpi_file_path'] ) ? sanitize_text_field( wp_unslash( $_POST['wpi_file_path'] ) ) : $opts['file_path'];
        $opts['schedule']      = isset( $_POST['wpi_schedule'] ) ? sanitize_text_field( $_POST['wpi_schedule'] ) : 'manual';
        $opts['schedule_time'] = isset( $_POST['wpi_schedule_time'] ) ? sanitize_text_field( $_POST['wpi_schedule_time'] ) : '04:00';
        $opts['dry_run']       = isset( $_POST['wpi_dry_run'] ) ? 1 : 0;
        $opts['log_level']     = isset( $_POST['wpi_log_level'] ) ? sanitize_text_field( $_POST['wpi_log_level'] ) : 'info';
        $opts['test_limit']    = isset( $_POST['wpi_test_limit'] ) ? absint( $_POST['wpi_test_limit'] ) : 0;
        $opts['source_profile'] = isset( $_POST['wpi_source_profile'] ) ? sanitize_text_field( wp_unslash( $_POST['wpi_source_profile'] ) ) : 'rozetka';
        $opts['create_missing_products'] = isset( $_POST['wpi_create_missing_products'] ) ? 1 : 0;
        $opts['mark_missing_outofstock'] = isset( $_POST['wpi_mark_missing_outofstock'] ) ? 1 : 0;

        if ( $opts['source_profile'] === 'alfaparfum_auto' ) {
            $auto_defaults = WPI_Importer::get_alfaparfum_auto_defaults();
            $opts['field_mapping'] = $auto_defaults['field_mapping'];
            $opts['update_fields'] = $auto_defaults['update_fields'];
            $opts['create_missing_products'] = $auto_defaults['create_missing_products'];
            $opts['mark_missing_outofstock'] = $auto_defaults['mark_missing_outofstock'];
        }

        $mapping = isset( $_POST['wpi_map'] ) && is_array( $_POST['wpi_map'] ) ? wp_unslash( $_POST['wpi_map'] ) : array();
        $allowed_targets = array( 'sku', 'price', 'regular_price', 'stock', 'name', 'description', 'available' );
        foreach ( $allowed_targets as $target ) {
            if ( isset( $mapping[ $target ] ) ) {
                $opts['field_mapping'][ $target ] = sanitize_text_field( $mapping[ $target ] );
            }
        }
        if ( $opts['source_profile'] === 'custom' && empty( $opts['field_mapping']['sku'] ) ) {
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-error"><p>' . esc_html__( 'Custom mapping requires SKU field. Please map SKU before import.', WPI_TEXT_DOMAIN ) . '</p></div>';
            } );
        }

        $posted_update_fields = isset( $_POST['wpi_update_fields'] ) && is_array( $_POST['wpi_update_fields'] ) ? wp_unslash( $_POST['wpi_update_fields'] ) : array();
        $allowed_update_fields = array( 'price', 'regular_price', 'stock', 'name', 'description' );
        foreach ( $allowed_update_fields as $field_key ) {
            $opts['update_fields'][ $field_key ] = isset( $posted_update_fields[ $field_key ] ) ? 1 : 0;
        }

        // Keep AlfaParfum auto profile fully preset-driven.
        if ( $opts['source_profile'] === 'alfaparfum_auto' ) {
            $auto_defaults = WPI_Importer::get_alfaparfum_auto_defaults();
            $opts['field_mapping'] = $auto_defaults['field_mapping'];
            $opts['update_fields'] = $auto_defaults['update_fields'];
            $opts['create_missing_products'] = $auto_defaults['create_missing_products'];
            $opts['mark_missing_outofstock'] = $auto_defaults['mark_missing_outofstock'];
        }

        // Handle upload
        if ( ! empty( $_FILES['wpi_upload_file']['tmp_name'] ) && is_uploaded_file( $_FILES['wpi_upload_file']['tmp_name'] ) ) {
            $uploaded = wp_handle_upload( $_FILES['wpi_upload_file'], array( 'test_form' => false ) );
            if ( ! empty( $uploaded['file'] ) ) {
                $opts['file_path'] = $uploaded['file'];
            }
        }

        update_option( self::OPTION_SETTINGS, $opts );

        // Update Action Scheduler
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::AS_HOOK, array(), self::AS_GROUP );
        }

        if ( $opts['schedule'] === 'daily' ) {
            self::schedule_daily_import( $opts['schedule_time'] );
        }

        // Clear log if requested
        if ( isset( $_POST['wpi_clear_log'] ) ) {
            $log_path = wp_upload_dir()['basedir'] . '/' . WPI_Importer::LOG_FILE;
            if ( file_exists( $log_path ) ) {
                @unlink( $log_path );
            }
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-success"><p>' . esc_html__( 'Log cleared.', WPI_TEXT_DOMAIN ) . '</p></div>';
            } );
        }
    }

    /**
     * Get the next scheduled Action Scheduler timestamp for our import.
     *
     * @return int|false Timestamp or false
     */
    public static function get_next_scheduled() {
        if ( ! function_exists( 'as_next_scheduled_action' ) ) {
            return false;
        }
        return as_next_scheduled_action( self::AS_HOOK, array(), self::AS_GROUP );
    }

    public static function render_settings_page() {
        $opts = get_option( self::OPTION_SETTINGS, array() );
        if ( empty( $opts['field_mapping'] ) || ! is_array( $opts['field_mapping'] ) ) {
            $opts['field_mapping'] = WPI_Importer::get_default_field_mapping();
        }
        if ( empty( $opts['update_fields'] ) || ! is_array( $opts['update_fields'] ) ) {
            $opts['update_fields'] = WPI_Importer::get_default_update_fields();
        }
        $source_profile = isset( $opts['source_profile'] ) ? $opts['source_profile'] : 'rozetka';
        $schedule_time = isset( $opts['schedule_time'] ) ? $opts['schedule_time'] : '04:00';
        $source_fields = array();
        $detected_format = '';
        $analysis_error = '';
        $analysis_path = ! empty( $opts['file_path'] ) ? $opts['file_path'] : '';
        if ( ! empty( $analysis_path ) ) {
            $analysis = WPI_Importer::inspect_source_file( $analysis_path );
            if ( is_wp_error( $analysis ) ) {
                $analysis_error = $analysis->get_error_message();
            } else {
                $source_fields   = isset( $analysis['fields'] ) ? $analysis['fields'] : array();
                $detected_format = isset( $analysis['format'] ) ? $analysis['format'] : '';
            }
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'WooCommerce Price & Stock Importer', WPI_TEXT_DOMAIN ); ?></h1>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'wpi_save_settings', 'wpi_settings_nonce' ); ?>
                <table class="form-table">
                    <tr id="wpi-file-path-row">
                        <th scope="row"><label for="wpi_file_path"><?php esc_html_e( 'Path to source file', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td><input name="wpi_file_path" type="text" id="wpi_file_path" value="<?php echo esc_attr( isset( $opts['file_path'] ) ? $opts['file_path'] : '' ); ?>" class="regular-text" />
                        <p class="description"><?php esc_html_e( 'Full server path or URL to source file (XML/CSV/XLSX/XLS). Examples:', WPI_TEXT_DOMAIN ); ?> <code>/var/www/price.xml</code> <?php esc_html_e( 'or', WPI_TEXT_DOMAIN ); ?> <code>/var/www/price.csv</code> <?php esc_html_e( 'or', WPI_TEXT_DOMAIN ); ?> <code>https://example.com/price.csv</code></p></td>
                    </tr>
                    <tr id="wpi-upload-row">
                        <th scope="row"><label for="wpi_upload_file"><?php esc_html_e( 'Or upload file', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td><input type="file" name="wpi_upload_file" id="wpi_upload_file" accept=".xml,.csv,.xlsx,.xls" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wpi_source_profile"><?php esc_html_e( 'Source profile', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td>
                            <select name="wpi_source_profile" id="wpi_source_profile">
                                <option value="alfaparfum_auto" <?php selected( $source_profile, 'alfaparfum_auto' ); ?>><?php esc_html_e( 'AlfaParfum Auto (price-roznica.csv preset)', WPI_TEXT_DOMAIN ); ?></option>
                                <option value="rozetka" <?php selected( $source_profile, 'rozetka' ); ?>><?php esc_html_e( 'Rozetka XML (default mapping)', WPI_TEXT_DOMAIN ); ?></option>
                                <option value="custom" <?php selected( $source_profile, 'custom' ); ?>><?php esc_html_e( 'Custom file (manual mapping)', WPI_TEXT_DOMAIN ); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e( 'Choose custom mode to map your own file columns to WooCommerce fields.', WPI_TEXT_DOMAIN ); ?></p>
                            <?php if ( $source_profile === 'alfaparfum_auto' ) : ?>
                                <p class="description"><?php esc_html_e( 'Preset mapping and update options are applied automatically for AlfaParfum mode. You can use any uploaded/source file.', WPI_TEXT_DOMAIN ); ?></p>
                            <?php endif; ?>
                            <?php if ( $detected_format ) : ?>
                                <p class="description"><?php echo esc_html( sprintf( __( 'Detected file format: %s', WPI_TEXT_DOMAIN ), strtoupper( $detected_format ) ) ); ?></p>
                            <?php endif; ?>
                            <?php if ( $analysis_error ) : ?>
                                <p class="description" style="color:#d63638;"><?php echo esc_html( $analysis_error ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr id="wpi-mapping-row" style="<?php echo ( $source_profile === 'custom' ) ? '' : 'display:none;'; ?>">
                        <th scope="row"><?php esc_html_e( 'Field mapping', WPI_TEXT_DOMAIN ); ?></th>
                        <td>
                            <?php
                            $mapping_labels = array(
                                'sku'           => __( 'SKU (required)', WPI_TEXT_DOMAIN ),
                                'price'         => __( 'Price', WPI_TEXT_DOMAIN ),
                                'regular_price' => __( 'Regular price', WPI_TEXT_DOMAIN ),
                                'stock'         => __( 'Stock quantity', WPI_TEXT_DOMAIN ),
                                'name'          => __( 'Product name', WPI_TEXT_DOMAIN ),
                                'description'   => __( 'Description', WPI_TEXT_DOMAIN ),
                                'available'     => __( 'Availability', WPI_TEXT_DOMAIN ),
                            );
                            foreach ( $mapping_labels as $target_key => $target_label ) :
                                $current_val = isset( $opts['field_mapping'][ $target_key ] ) ? $opts['field_mapping'][ $target_key ] : '';
                                ?>
                                <p>
                                    <label for="wpi_map_<?php echo esc_attr( $target_key ); ?>" style="display:inline-block; min-width:170px;"><?php echo esc_html( $target_label ); ?></label>
                                    <select id="wpi_map_<?php echo esc_attr( $target_key ); ?>" name="wpi_map[<?php echo esc_attr( $target_key ); ?>]">
                                        <option value=""><?php esc_html_e( 'Not mapped', WPI_TEXT_DOMAIN ); ?></option>
                                        <?php foreach ( $source_fields as $field_name ) : ?>
                                            <option value="<?php echo esc_attr( $field_name ); ?>" <?php selected( $current_val, $field_name ); ?>>
                                                <?php echo esc_html( $field_name ); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </p>
                            <?php endforeach; ?>
                            <?php if ( empty( $source_fields ) ) : ?>
                                <p class="description"><?php esc_html_e( 'Save a valid file path first to load source fields for mapping.', WPI_TEXT_DOMAIN ); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Schedule', WPI_TEXT_DOMAIN ); ?></th>
                        <td>
                            <select name="wpi_schedule" id="wpi_schedule">
                                <option value="manual" <?php selected( isset( $opts['schedule'] ) ? $opts['schedule'] : '', 'manual' ); ?>><?php esc_html_e( 'Manual', WPI_TEXT_DOMAIN ); ?></option>
                                <option value="daily" <?php selected( isset( $opts['schedule'] ) ? $opts['schedule'] : '', 'daily' ); ?>><?php esc_html_e( 'Daily (Action Scheduler)', WPI_TEXT_DOMAIN ); ?></option>
                            </select>
                            <?php if ( ! function_exists( 'as_schedule_recurring_action' ) ) : ?>
                                <p class="description" style="color: #d63638;">
                                    <?php esc_html_e( 'Action Scheduler is not available. Make sure WooCommerce is active.', WPI_TEXT_DOMAIN ); ?>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr id="wpi-schedule-time-row" style="<?php echo ( isset( $opts['schedule'] ) && $opts['schedule'] === 'daily' ) ? '' : 'display:none;'; ?>">
                        <th scope="row"><label for="wpi_schedule_time"><?php esc_html_e( 'Run time (Kyiv)', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td>
                            <select name="wpi_schedule_time" id="wpi_schedule_time">
                                <?php
                                for ( $h = 0; $h < 24; $h++ ) {
                                    foreach ( array( '00', '30' ) as $m ) {
                                        $val = sprintf( '%02d:%s', $h, $m );
                                        printf(
                                            '<option value="%s" %s>%s</option>',
                                            esc_attr( $val ),
                                            selected( $schedule_time, $val, false ),
                                            esc_html( $val )
                                        );
                                    }
                                }
                                ?>
                            </select>
                            <p class="description"><?php esc_html_e( 'Daily import time in Europe/Kyiv timezone.', WPI_TEXT_DOMAIN ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Dry run', WPI_TEXT_DOMAIN ); ?></th>
                        <td><label><input type="checkbox" name="wpi_dry_run" value="1" <?php checked( isset( $opts['dry_run'] ) ? $opts['dry_run'] : 1, 1 ); ?> /> <?php esc_html_e( 'Do not save changes, only log', WPI_TEXT_DOMAIN ); ?></label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wpi_test_limit"><?php esc_html_e( 'Test limit', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td><input name="wpi_test_limit" type="number" id="wpi_test_limit" value="<?php echo esc_attr( isset( $opts['test_limit'] ) ? $opts['test_limit'] : 0 ); ?>" class="small-text" min="0" step="1" />
                        <p class="description"><?php esc_html_e( 'Limit import to first N items (0 = no limit, process all). Use for safe testing.', WPI_TEXT_DOMAIN ); ?></p></td>
                    </tr>
                    <tr id="wpi-update-fields-row" style="<?php echo ( $source_profile === 'alfaparfum_auto' ) ? 'display:none;' : ''; ?>">
                        <th scope="row"><?php esc_html_e( 'Update fields', WPI_TEXT_DOMAIN ); ?></th>
                        <td>
                            <label><input type="checkbox" name="wpi_update_fields[price]" value="1" <?php checked( ! empty( $opts['update_fields']['price'] ) ); ?> /> <?php esc_html_e( 'Price', WPI_TEXT_DOMAIN ); ?></label><br>
                            <label><input type="checkbox" name="wpi_update_fields[regular_price]" value="1" <?php checked( ! empty( $opts['update_fields']['regular_price'] ) ); ?> /> <?php esc_html_e( 'Regular price', WPI_TEXT_DOMAIN ); ?></label><br>
                            <label><input type="checkbox" name="wpi_update_fields[stock]" value="1" <?php checked( ! empty( $opts['update_fields']['stock'] ) ); ?> /> <?php esc_html_e( 'Stock', WPI_TEXT_DOMAIN ); ?></label><br>
                            <label><input type="checkbox" name="wpi_update_fields[name]" value="1" <?php checked( ! empty( $opts['update_fields']['name'] ) ); ?> /> <?php esc_html_e( 'Name', WPI_TEXT_DOMAIN ); ?></label><br>
                            <label><input type="checkbox" name="wpi_update_fields[description]" value="1" <?php checked( ! empty( $opts['update_fields']['description'] ) ); ?> /> <?php esc_html_e( 'Description', WPI_TEXT_DOMAIN ); ?></label>
                        </td>
                    </tr>
                    <tr id="wpi-missing-products-row" style="<?php echo ( $source_profile === 'alfaparfum_auto' ) ? 'display:none;' : ''; ?>">
                        <th scope="row"><?php esc_html_e( 'Missing products', WPI_TEXT_DOMAIN ); ?></th>
                        <td>
                            <label><input type="checkbox" name="wpi_create_missing_products" value="1" <?php checked( ! empty( $opts['create_missing_products'] ) ); ?> /> <?php esc_html_e( 'Create simple product if SKU does not exist', WPI_TEXT_DOMAIN ); ?></label>
                            <br>
                            <label><input type="checkbox" name="wpi_mark_missing_outofstock" value="1" <?php checked( ! empty( $opts['mark_missing_outofstock'] ) ); ?> /> <?php esc_html_e( 'Mark products as out of stock if SKU is missing in source file', WPI_TEXT_DOMAIN ); ?></label>
                            <p class="description"><?php esc_html_e( 'If disabled, products missing in source file are skipped.', WPI_TEXT_DOMAIN ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Log level', WPI_TEXT_DOMAIN ); ?></th>
                        <td>
                            <select name="wpi_log_level">
                                <option value="info" <?php selected( isset( $opts['log_level'] ) ? $opts['log_level'] : '', 'info' ); ?>><?php esc_html_e( 'Info', WPI_TEXT_DOMAIN ); ?></option>
                                <option value="debug" <?php selected( isset( $opts['log_level'] ) ? $opts['log_level'] : '', 'debug' ); ?>><?php esc_html_e( 'Debug', WPI_TEXT_DOMAIN ); ?></option>
                            </select>
                        </td>
                    </tr>
                </table>
                <p class="submit">
                    <input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Save settings', WPI_TEXT_DOMAIN ); ?>" />
                </p>
            </form>

            <script>
                (function(){
                    var sel = document.getElementById('wpi_schedule');
                    var row = document.getElementById('wpi-schedule-time-row');
                    if (sel && row) {
                        sel.addEventListener('change', function(){
                            row.style.display = (this.value === 'daily') ? '' : 'none';
                        });
                    }
                    var sourceSel = document.getElementById('wpi_source_profile');
                    var mapRow = document.getElementById('wpi-mapping-row');
                    var fileRow = document.getElementById('wpi-file-path-row');
                    var uploadRow = document.getElementById('wpi-upload-row');
                    var updateFieldsRow = document.getElementById('wpi-update-fields-row');
                    var missingProductsRow = document.getElementById('wpi-missing-products-row');
                    if (sourceSel && mapRow) {
                        sourceSel.addEventListener('change', function(){
                            var isCustom = this.value === 'custom';
                            var isAuto = this.value === 'alfaparfum_auto';
                            mapRow.style.display = isCustom ? '' : 'none';
                            if (fileRow) fileRow.style.display = '';
                            if (uploadRow) uploadRow.style.display = '';
                            if (updateFieldsRow) updateFieldsRow.style.display = isAuto ? 'none' : '';
                            if (missingProductsRow) missingProductsRow.style.display = isAuto ? 'none' : '';
                        });
                    }
                })();
            </script>

            <hr>
            <h2><?php esc_html_e( 'Manual Import', WPI_TEXT_DOMAIN ); ?></h2>
            <p>
                <button type="button" id="wpi-start-import" class="button button-primary"><?php esc_html_e( 'Run import now', WPI_TEXT_DOMAIN ); ?></button>
                <button type="button" id="wpi-pause-import" class="button" style="display:none;"><?php esc_html_e( 'Pause', WPI_TEXT_DOMAIN ); ?></button>
                <button type="button" id="wpi-resume-import" class="button" style="display:none;"><?php esc_html_e( 'Resume', WPI_TEXT_DOMAIN ); ?></button>
            </p>

            <div id="wpi-progress-wrap" style="display:none;">
                <h3><?php esc_html_e( 'Import Progress', WPI_TEXT_DOMAIN ); ?></h3>
                <div class="wpi-progress-bar-wrap">
                    <div class="wpi-progress-bar" style="width:0%">
                        <span class="wpi-progress-text">0%</span>
                    </div>
                </div>
                <div class="wpi-stats">
                    <span><?php esc_html_e( 'Processed', WPI_TEXT_DOMAIN ); ?>: <strong id="wpi-stat-processed">0</strong> / <strong id="wpi-stat-total">0</strong></span> |
                    <span><?php esc_html_e( 'Updated', WPI_TEXT_DOMAIN ); ?>: <strong id="wpi-stat-updated">0</strong></span> |
                    <span><?php esc_html_e( 'Not found', WPI_TEXT_DOMAIN ); ?>: <strong id="wpi-stat-notfound">0</strong></span> |
                    <span><?php esc_html_e( 'Errors', WPI_TEXT_DOMAIN ); ?>: <strong id="wpi-stat-errors">0</strong></span>
                </div>
                <div id="wpi-log-output" style="max-height:300px; overflow-y:auto; background:#1d2327; color:#c3c4c7; padding:12px; font-family:monospace; font-size:12px; line-height:1.6; border-radius:4px; margin-top:10px;"></div>
            </div>

            <?php
            $stats          = get_option( 'wpi_last_import_stats', array() );
            $next_scheduled = self::get_next_scheduled();

            // Convert next scheduled timestamp to Kyiv time for display
            $next_display = false;
            if ( $next_scheduled ) {
                $tz_kyiv      = new DateTimeZone( 'Europe/Kyiv' );
                $next_dt      = new DateTime( '@' . $next_scheduled );
                $next_dt->setTimezone( $tz_kyiv );
                $next_display = $next_dt->format( 'Y-m-d H:i:s' ) . ' (Kyiv)';
            }
            ?>
            <hr>
            <h2><?php esc_html_e( 'Import Statistics', WPI_TEXT_DOMAIN ); ?></h2>
            <table class="widefat striped" style="max-width: 600px;">
                <tbody>
                    <tr>
                        <td><strong><?php esc_html_e( 'Last import', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-run"><?php echo ! empty( $stats['last_run'] ) ? esc_html( date( 'Y-m-d H:i:s', $stats['last_run'] ) ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Total items in source file', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-total"><?php echo isset( $stats['total_items'] ) ? intval( $stats['total_items'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Updated', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-updated"><?php echo isset( $stats['updated'] ) ? intval( $stats['updated'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Skipped (not found)', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-not-found"><?php echo isset( $stats['not_found'] ) ? intval( $stats['not_found'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Errors', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-errors"><?php echo isset( $stats['errors'] ) ? intval( $stats['errors'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Duration', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-duration"><?php echo ! empty( $stats['duration'] ) ? esc_html( $stats['duration'] ) . 's' : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Mode', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td id="wpi-last-mode"><?php echo ! empty( $stats['dry_run'] ) ? esc_html__( 'Dry run', WPI_TEXT_DOMAIN ) : esc_html__( 'Live', WPI_TEXT_DOMAIN ); ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Next scheduled run', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo $next_display ? esc_html( $next_display ) : esc_html__( 'Not scheduled', WPI_TEXT_DOMAIN ); ?></td>
                    </tr>
                </tbody>
            </table>

            <hr>
            <h2><?php esc_html_e( 'Import Log', WPI_TEXT_DOMAIN ); ?></h2>
            <?php
            $log_path     = wp_upload_dir()['basedir'] . '/' . WPI_Importer::LOG_FILE;
            $log_path_rel = str_replace( ABSPATH, '/', $log_path );
            $log_url      = wp_upload_dir()['baseurl'] . '/' . WPI_Importer::LOG_FILE;
            ?>
            <p>
                <?php esc_html_e( 'Log file', WPI_TEXT_DOMAIN ); ?>: <code><?php echo esc_html( $log_path_rel ); ?></code>
                |
                <a href="<?php echo esc_url( $log_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open log', WPI_TEXT_DOMAIN ); ?></a>
            </p>
            <?php if ( file_exists( $log_path ) ) : ?>
                <p>
                    <form method="post" style="display: inline;">
                        <?php wp_nonce_field( 'wpi_save_settings', 'wpi_settings_nonce' ); ?>
                        <input type="submit" name="wpi_clear_log" class="button" value="<?php esc_attr_e( 'Clear log', WPI_TEXT_DOMAIN ); ?>" />
                    </form>
                </p>
            <?php else : ?>
                <p><?php esc_html_e( 'No log file yet. Run an import to generate logs.', WPI_TEXT_DOMAIN ); ?></p>
            <?php endif; ?>

        </div>
        <?php
    }
}
