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
            'file_path'     => '',
            'schedule'      => 'manual',
            'schedule_time' => '04:00',
            'dry_run'       => 1,
            'log_level'     => 'info',
            'test_limit'    => 0,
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

        $opts = get_option( self::OPTION_SETTINGS, array() );
        $opts['file_path']     = isset( $_POST['wpi_file_path'] ) ? sanitize_text_field( wp_unslash( $_POST['wpi_file_path'] ) ) : $opts['file_path'];
        $opts['schedule']      = isset( $_POST['wpi_schedule'] ) ? sanitize_text_field( $_POST['wpi_schedule'] ) : 'manual';
        $opts['schedule_time'] = isset( $_POST['wpi_schedule_time'] ) ? sanitize_text_field( $_POST['wpi_schedule_time'] ) : '04:00';
        $opts['dry_run']       = isset( $_POST['wpi_dry_run'] ) ? 1 : 0;
        $opts['log_level']     = isset( $_POST['wpi_log_level'] ) ? sanitize_text_field( $_POST['wpi_log_level'] ) : 'info';
        $opts['test_limit']    = isset( $_POST['wpi_test_limit'] ) ? absint( $_POST['wpi_test_limit'] ) : 0;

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
        $schedule_time = isset( $opts['schedule_time'] ) ? $opts['schedule_time'] : '04:00';
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'WooCommerce Price & Stock Importer', WPI_TEXT_DOMAIN ); ?></h1>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field( 'wpi_save_settings', 'wpi_settings_nonce' ); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="wpi_file_path"><?php esc_html_e( 'Path to price.xml', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td><input name="wpi_file_path" type="text" id="wpi_file_path" value="<?php echo esc_attr( isset( $opts['file_path'] ) ? $opts['file_path'] : '' ); ?>" class="regular-text" />
                        <p class="description"><?php esc_html_e( 'Full server path or URL to price.xml. Examples:', WPI_TEXT_DOMAIN ); ?> <code>/var/www/price.xml</code> <?php esc_html_e( 'or', WPI_TEXT_DOMAIN ); ?> <code>https://example.com/price.xml</code></p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="wpi_upload_file"><?php esc_html_e( 'Or upload file', WPI_TEXT_DOMAIN ); ?></label></th>
                        <td><input type="file" name="wpi_upload_file" id="wpi_upload_file" /></td>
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
                        <td><?php echo ! empty( $stats['last_run'] ) ? esc_html( date( 'Y-m-d H:i:s', $stats['last_run'] ) ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Total items in XML', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo isset( $stats['total_items'] ) ? intval( $stats['total_items'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Updated', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo isset( $stats['updated'] ) ? intval( $stats['updated'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Skipped (not found)', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo isset( $stats['not_found'] ) ? intval( $stats['not_found'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Errors', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo isset( $stats['errors'] ) ? intval( $stats['errors'] ) : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Duration', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo ! empty( $stats['duration'] ) ? esc_html( $stats['duration'] ) . 's' : '—'; ?></td>
                    </tr>
                    <tr>
                        <td><strong><?php esc_html_e( 'Mode', WPI_TEXT_DOMAIN ); ?></strong></td>
                        <td><?php echo ! empty( $stats['dry_run'] ) ? esc_html__( 'Dry run', WPI_TEXT_DOMAIN ) : esc_html__( 'Live', WPI_TEXT_DOMAIN ); ?></td>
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
            ?>
            <p><?php esc_html_e( 'Log file', WPI_TEXT_DOMAIN ); ?>: <code><?php echo esc_html( $log_path_rel ); ?></code></p>
            <?php if ( file_exists( $log_path ) ) : ?>
                <p>
                    <form method="post" style="display: inline;">
                        <?php wp_nonce_field( 'wpi_save_settings', 'wpi_settings_nonce' ); ?>
                        <input type="submit" name="wpi_clear_log" class="button" value="<?php esc_attr_e( 'Clear log', WPI_TEXT_DOMAIN ); ?>" />
                    </form>
                </p>
                <div style="max-height: 400px; overflow-y: auto; background: #1d2327; color: #c3c4c7; padding: 12px; font-family: monospace; font-size: 12px; line-height: 1.6; border-radius: 4px;">
                    <?php
                    // Read last 100 lines
                    $lines = file( $log_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
                    if ( $lines ) {
                        $lines = array_slice( $lines, -100 );
                        foreach ( $lines as $line ) {
                            $line = esc_html( $line );
                            // Highlight errors in red
                            if ( strpos( $line, 'Error' ) !== false ) {
                                echo '<div style="color: #e74c3c;">' . $line . '</div>';
                            } elseif ( strpos( $line, 'finished' ) !== false || strpos( $line, 'complete' ) !== false ) {
                                echo '<div style="color: #2ecc71;">' . $line . '</div>';
                            } else {
                                echo '<div>' . $line . '</div>';
                            }
                        }
                    } else {
                        echo '<div>' . esc_html__( 'Log is empty', WPI_TEXT_DOMAIN ) . '</div>';
                    }
                    ?>
                </div>
            <?php else : ?>
                <p><?php esc_html_e( 'No log file yet. Run an import to generate logs.', WPI_TEXT_DOMAIN ); ?></p>
            <?php endif; ?>

        </div>
        <?php
    }
}
