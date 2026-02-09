<?php
defined( 'ABSPATH' ) || exit;

/**
 * Class WPI_Importer
 * Основная логика импорта из XML по SKU.
 */
class WPI_Importer {

    const OPTION_LOCK = 'wpi_import_lock';
    const OPTION_SETTINGS = 'wpi_settings';
    const LOG_FILE = 'woocommerce-price-import.log';

    /**
     * Запустить импорт (в т.ч. вручную и из WP-Cron).
     * @param string $file_path
     * @param array $args [dry_run => bool, batch => int, offset => int]
     * @return true|WP_Error
     */
    public static function run_import( $file_path, $args = array() ) {
        if ( empty( $file_path ) ) {
            return new WP_Error( 'no_file', __( 'No file path provided', WPI_TEXT_DOMAIN ) );
        }

        if ( get_transient( self::OPTION_LOCK ) ) {
            return new WP_Error( 'locked', __( 'Import already running', WPI_TEXT_DOMAIN ) );
        }
        // set short lock
        set_transient( self::OPTION_LOCK, time(), 10 * MINUTE_IN_SECONDS );

        $defaults = array( 'dry_run' => false, 'batch' => 100, 'offset' => 0 );
        $args = wp_parse_args( $args, $defaults );

        $log = array();

        $content = self::safe_file_get_contents( $file_path );
        if ( $content === false ) {
            delete_transient( self::OPTION_LOCK );
            return new WP_Error( 'file_read', __( 'Cannot read file', WPI_TEXT_DOMAIN ) );
        }

        // Strip default XML namespace to avoid xpath issues
        $content = preg_replace( '/(<yml_catalog[^>]*)\s+xmlns\s*=\s*"[^"]*"/', '$1', $content, 1 );

        // Parse XML safely
        libxml_use_internal_errors( true );
        if ( function_exists( 'libxml_disable_entity_loader' ) ) {
            @libxml_disable_entity_loader( true );
        }

        $xml = simplexml_load_string( $content );
        if ( false === $xml ) {
            delete_transient( self::OPTION_LOCK );
            return new WP_Error( 'xml_parse', __( 'XML parsing failed', WPI_TEXT_DOMAIN ) );
        }

        $items = self::extract_items_from_xml( $xml );
        if ( empty( $items ) ) {
            self::write_log( "No items found in XML: {$file_path}\n" );
            delete_transient( self::OPTION_LOCK );
            return true;
        }

        $total = count( $items );
        self::write_log( "Found {$total} items in XML\n" );

        $chunks = array_chunk( $items, $args['batch'] );
        $processed = 0;
        $error_count = 0;
        $not_found_count = 0;
        $start_time = microtime( true );

        foreach ( $chunks as $i => $chunk ) {
            foreach ( $chunk as $it ) {
                $res = self::process_item( $it, $args['dry_run'] );
                $processed++;
                if ( is_wp_error( $res ) ) {
                    $error_count++;
                    if ( $res->get_error_code() === 'not_found' ) {
                        $not_found_count++;
                    }
                    self::write_log( "Error processing SKU {$it['sku']}: " . $res->get_error_message() . "\n" );
                } else {
                    self::write_log( "Processed SKU {$it['sku']} (dry_run=" . (int) $args['dry_run'] . ")\n" );
                }
            }
            // After each chunk, allow other requests — in real environment, could re-schedule continuation.
            // Small pause to avoid CPU spike
            @usleep( 10000 );
        }

        delete_transient( self::OPTION_LOCK );
        self::write_log( "Import finished, processed: {$processed}\n" );

        // Save import statistics
        $stats = array(
            'last_run'    => time(),
            'total_items' => $total,
            'processed'   => $processed,
            'updated'     => $processed - $error_count,
            'not_found'   => $not_found_count,
            'errors'      => $error_count,
            'duration'    => round( microtime( true ) - $start_time, 2 ),
            'dry_run'     => $args['dry_run'],
        );
        update_option( 'wpi_last_import_stats', $stats );

        return true;
    }

    /**
     * Run scheduled import via Action Scheduler
     */
    public static function run_scheduled_import() {
        $opts = get_option( self::OPTION_SETTINGS, array() );
        if ( empty( $opts['file_path'] ) ) {
            self::write_log( 'Scheduled import: no file path configured' );
            return;
        }
        $dry = ! empty( $opts['dry_run'] );
        self::run_import( $opts['file_path'], array( 'dry_run' => $dry ) );
    }

    /**
     * Safely get file contents (local path or uploaded file)
     */
    protected static function safe_file_get_contents( $path ) {
        // allow absolute local paths
        if ( file_exists( $path ) && is_readable( $path ) ) {
            return file_get_contents( $path );
        }
        // Maybe URL? try wp_remote_get
        if ( filter_var( $path, FILTER_VALIDATE_URL ) ) {
            $res = wp_remote_get( $path );
            if ( is_wp_error( $res ) ) {
                return false;
            }
            return wp_remote_retrieve_body( $res );
        }
        return false;
    }

    /**
     * Попытка гибкого извлечения записей из XML: ищем узлы, содержащие sku
     * Возвращает массив элементов: [ ['sku'=>..., 'price'=>..., 'stock'=>...] , ... ]
     */
    protected static function extract_items_from_xml( $xml ) {
        $items = array();

        // Determine candidate product nodes: prefer <offer>, <product>, <item>
        $candidates = array();
        if ( $xml->xpath('//offer') ) {
            $candidates = $xml->xpath('//offer');
        } elseif ( $xml->xpath('//product') ) {
            $candidates = $xml->xpath('//product');
        } elseif ( $xml->xpath('//item') ) {
            $candidates = $xml->xpath('//item');
        } else {
            foreach ( $xml->children() as $child ) {
                $candidates[] = $child;
            }
        }

        foreach ( $candidates as $node ) {
            $sku = null;

            // 1) Some feeds put SKU in <param name="Артикул">VALUE</param>
            if ( isset( $node->param ) ) {
                foreach ( $node->param as $param ) {
                    $attr = '';
                    if ( isset( $param['name'] ) ) {
                        $attr = (string) $param['name'];
                    }
                    $val = trim( (string) $param );
                    if ( $val === '' ) {
                        continue;
                    }
                    if ( mb_stripos( $attr, 'артик' ) !== false || mb_stripos( $attr, 'sku' ) !== false || mb_stripos( $attr, 'article' ) !== false || mb_stripos( $attr, 'арт' ) !== false ) {
                        $sku = $val;
                        break;
                    }
                }
            }

            // 2) Direct <sku> child
            if ( ! $sku ) {
                $sku = self::find_child_value_by_key( $node, 'sku' );
            }
            if ( ! $sku ) {
                $sku = self::find_in_children( $node, 'sku' );
            }

            // if still no SKU, try param-like children deeper
            if ( ! $sku ) {
                foreach ( $node->children() as $ch ) {
                    foreach ( $ch->children() as $sub ) {
                        if ( strtolower( (string) $sub->getName() ) === 'param' && isset( $sub['name'] ) ) {
                            $attr = (string) $sub['name'];
                            $val = trim( (string) $sub );
                            if ( $val !== '' && ( mb_stripos( $attr, 'артик' ) !== false || mb_stripos( $attr, 'sku' ) !== false ) ) {
                                $sku = $val;
                                break 2;
                            }
                        }
                    }
                }
            }

            if ( ! $sku ) {
                continue;
            }

            // Price: prefer <price>
            $price = null;
            if ( isset( $node->price ) ) {
                $price = trim( (string) $node->price );
            } else {
                $price = self::find_child_value_by_key( $node, 'price' );
                if ( ! $price ) {
                    $price = self::find_in_children( $node, 'price' );
                }
            }

            // Stock: prefer <stock_quantity> or <stock> or <quantity>
            $stock = null;
            if ( isset( $node->stock_quantity ) ) {
                $stock = trim( (string) $node->stock_quantity );
            } elseif ( isset( $node->stock ) ) {
                $stock = trim( (string) $node->stock );
            } else {
                $stock = self::find_child_value_by_key( $node, 'stock' );
                if ( ! $stock ) {
                    $stock = self::find_child_value_by_key( $node, 'quantity' );
                }
                if ( ! $stock ) {
                    $stock = self::find_in_children( $node, 'stock' );
                }
            }

            // Regular (old) price: <price_old>
            $price_old = null;
            if ( isset( $node->price_old ) ) {
                $price_old = trim( (string) $node->price_old );
            } else {
                $price_old = self::find_child_value_by_key( $node, 'price_old' );
            }

            // Available attribute on the <offer> node
            $available = null;
            if ( isset( $node['available'] ) ) {
                $available = strtolower( trim( (string) $node['available'] ) ) === 'true';
            }

            $items[] = array(
                'sku'       => trim( (string) $sku ),
                'price'     => $price !== null ? trim( (string) $price ) : null,
                'price_old' => $price_old !== null ? trim( (string) $price_old ) : null,
                'stock'     => $stock !== null ? trim( (string) $stock ) : null,
                'available' => $available,
            );
        }

        return $items;
    }

    protected static function find_child_value_by_key( $node, $key ) {
        foreach ( $node->children() as $ch ) {
            $name = strtolower( (string) $ch->getName() );
            if ( strpos( $name, $key ) !== false ) {
                return (string) $ch;
            }
        }
        return null;
    }

    protected static function find_in_children( $node, $key ) {
        foreach ( $node->children() as $ch ) {
            $val = self::find_child_value_by_key( $ch, $key );
            if ( $val ) {
                return $val;
            }
        }
        return null;
    }

    /**
     * Обработать один элемент (найти товар по SKU и обновить данные)
     */
    protected static function process_item( $item, $dry_run = false ) {
        $sku = isset( $item['sku'] ) ? $item['sku'] : '';
        if ( '' === $sku ) {
            return new WP_Error( 'no_sku', 'SKU missing' );
        }

        // Try to find product ID by SKU — supports variations
        if ( function_exists( 'wc_get_product_id_by_sku' ) ) {
            $product_id = wc_get_product_id_by_sku( $sku );
        } else {
            // Fallback query by postmeta
            global $wpdb;
            $product_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value = %s LIMIT 1", $sku ) );
        }

        if ( ! $product_id ) {
            return new WP_Error( 'not_found', "SKU {$sku} not found" );
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return new WP_Error( 'bad_product', 'Product object cannot be loaded' );
        }

        $is_variation = $product->is_type( 'variation' );
        $parent_id = $is_variation ? $product->get_parent_id() : 0;

        $updates = array();
        if ( isset( $item['price'] ) && $item['price'] !== '' ) {
            $updates['price'] = $item['price'];
        }
        if ( isset( $item['stock'] ) && $item['stock'] !== '' ) {
            $updates['stock'] = $item['stock'];
        }
        if ( isset( $item['price_old'] ) && $item['price_old'] !== '' ) {
            $updates['price_old'] = $item['price_old'];
        }

        if ( empty( $updates ) ) {
            return new WP_Error( 'no_updates', 'No price/stock found for SKU' );
        }

        if ( $dry_run ) {
            // log only
            return true;
        }

        // Apply updates
        if ( isset( $updates['price'] ) ) {
            try {
                $price = wc_format_decimal( $updates['price'] );
                $price_old = isset( $updates['price_old'] ) ? wc_format_decimal( $updates['price_old'] ) : null;

                if ( $price_old && $price_old > $price ) {
                    // price_old is the regular price, price is the sale price
                    $product->set_regular_price( $price_old );
                    $product->set_sale_price( $price );
                    $product->set_price( $price );
                } else {
                    // No discount or price_old <= price — set as regular price, clear sale
                    $product->set_regular_price( $price );
                    $product->set_sale_price( '' );
                    $product->set_price( $price );
                }
            } catch ( Exception $e ) {
                // ignore formatting exception
            }
        }
        if ( isset( $updates['stock'] ) ) {
            $qty = intval( $updates['stock'] );
            $product->set_manage_stock( true );
            $product->set_stock_quantity( $qty );
            $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
        } elseif ( isset( $item['available'] ) && $item['available'] !== null ) {
            // Use available attribute as stock status fallback when no stock quantity
            $product->set_stock_status( $item['available'] ? 'instock' : 'outofstock' );
        }

        $product->save();

        // If variation, clear parent transients to update visible price range
        if ( $is_variation && $parent_id ) {
            wc_delete_product_transients( $parent_id );
            // optionally: wc_update_product_lookup tables if present (not required here)
        }

        return true;
    }

    /* ---------------------------------------------------------------
     *  AJAX handlers for batch import
     * --------------------------------------------------------------- */

    /**
     * AJAX: Start import — parse XML, save items to transient
     */
    public static function handle_ajax_start() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied' );
        }

        $opts      = get_option( self::OPTION_SETTINGS, array() );
        $file_path = ! empty( $opts['file_path'] ) ? $opts['file_path'] : '';
        $dry_run   = ! empty( $opts['dry_run'] );

        if ( empty( $file_path ) ) {
            wp_send_json_error( 'No file path configured' );
        }

        $content = self::safe_file_get_contents( $file_path );
        if ( false === $content ) {
            wp_send_json_error( 'Cannot read file' );
        }

        // Strip default XML namespace
        $content = preg_replace( '/(<yml_catalog[^>]*)\s+xmlns\s*=\s*"[^"]*"/', '$1', $content, 1 );

        libxml_use_internal_errors( true );
        if ( function_exists( 'libxml_disable_entity_loader' ) ) {
            @libxml_disable_entity_loader( true );
        }

        $xml = simplexml_load_string( $content );
        if ( false === $xml ) {
            wp_send_json_error( 'XML parsing failed' );
        }

        $items = self::extract_items_from_xml( $xml );

        // Apply test limit if set
        $test_limit = ! empty( $opts['test_limit'] ) ? absint( $opts['test_limit'] ) : 0;
        if ( $test_limit > 0 ) {
            $items = array_slice( $items, 0, $test_limit );
            self::write_log( "Test mode: limited to {$test_limit} items\n" );
        }

        if ( empty( $items ) ) {
            wp_send_json_error( 'No items found in XML' );
        }

        // Save items to transient (1 hour expiry)
        set_transient( 'wpi_import_items', $items, HOUR_IN_SECONDS );

        // Save session
        $session = array(
            'total'      => count( $items ),
            'processed'  => 0,
            'updated'    => 0,
            'not_found'  => 0,
            'errors'     => 0,
            'start_time' => microtime( true ),
            'status'     => 'running',
            'dry_run'    => $dry_run,
        );
        update_option( 'wpi_import_session', $session );

        self::write_log( "AJAX import started. Total items: " . count( $items ) . ", dry_run=" . (int) $dry_run . "\n" );

        wp_send_json_success( array( 'total' => count( $items ) ) );
    }

    /**
     * AJAX: Process one batch of items
     */
    public static function handle_ajax_batch() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied' );
        }

        $offset     = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
        $batch_size = isset( $_POST['batch_size'] ) ? absint( $_POST['batch_size'] ) : 30;
        $batch_size = min( $batch_size, 50 ); // cap at 50

        $items = get_transient( 'wpi_import_items' );
        if ( ! $items ) {
            wp_send_json_error( 'Import session expired. Please start again.' );
        }

        $session = get_option( 'wpi_import_session', array() );
        if ( empty( $session ) || $session['status'] === 'paused' ) {
            wp_send_json_error( 'Import is paused or not running' );
        }

        $dry_run     = ! empty( $session['dry_run'] );
        $batch       = array_slice( $items, $offset, $batch_size );
        $log_entries = array();

        if ( empty( $batch ) ) {
            // Completed
            $session['status'] = 'completed';
            update_option( 'wpi_import_session', $session );

            // Save final stats
            $stats = array(
                'last_run'    => time(),
                'total_items' => $session['total'],
                'processed'   => $session['processed'],
                'updated'     => $session['updated'],
                'not_found'   => $session['not_found'],
                'errors'      => $session['errors'],
                'duration'    => round( microtime( true ) - $session['start_time'], 2 ),
                'dry_run'     => $dry_run,
            );
            update_option( 'wpi_last_import_stats', $stats );
            delete_transient( 'wpi_import_items' );

            self::write_log( "AJAX import completed. Processed: {$session['processed']}, Updated: {$session['updated']}, Not found: {$session['not_found']}, Errors: {$session['errors']}\n" );

            wp_send_json_success( array(
                'completed' => true,
                'processed' => $session['processed'],
                'updated'   => $session['updated'],
                'not_found' => $session['not_found'],
                'errors'    => $session['errors'],
                'total'     => $session['total'],
                'offset'    => $offset,
            ) );
        }

        foreach ( $batch as $item ) {
            $res = self::process_item( $item, $dry_run );
            $session['processed']++;

            if ( is_wp_error( $res ) ) {
                $session['errors']++;
                if ( $res->get_error_code() === 'not_found' ) {
                    $session['not_found']++;
                }
                $msg = "Error SKU {$item['sku']}: " . $res->get_error_message();
                $log_entries[] = $msg;
                self::write_log( $msg . "\n" );
            } else {
                $session['updated']++;
                $msg = "OK SKU {$item['sku']}" . ( $dry_run ? ' (dry)' : '' );
                $log_entries[] = $msg;
                self::write_log( "Processed SKU {$item['sku']} (dry_run=" . (int) $dry_run . ")\n" );
            }
        }

        update_option( 'wpi_import_session', $session );

        wp_send_json_success( array(
            'completed'   => false,
            'offset'      => $offset + $batch_size,
            'processed'   => $session['processed'],
            'updated'     => $session['updated'],
            'not_found'   => $session['not_found'],
            'errors'      => $session['errors'],
            'total'       => $session['total'],
            'log_entries' => $log_entries,
        ) );
    }

    /**
     * AJAX: Get current progress
     */
    public static function handle_ajax_progress() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        $session = get_option( 'wpi_import_session', array() );
        wp_send_json_success( $session );
    }

    /**
     * AJAX: Pause import
     */
    public static function handle_ajax_pause() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        $session = get_option( 'wpi_import_session', array() );
        $session['status'] = 'paused';
        update_option( 'wpi_import_session', $session );
        wp_send_json_success( array( 'paused' => true ) );
    }

    /**
     * AJAX: Resume import
     */
    public static function handle_ajax_resume() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        $session = get_option( 'wpi_import_session', array() );
        $session['status'] = 'running';
        update_option( 'wpi_import_session', $session );
        wp_send_json_success( array( 'offset' => $session['processed'] ) );
    }

    /**
     * Append to log file in uploads directory.
     */
    protected static function write_log( $message ) {
        $upload = wp_upload_dir();
        $file = trailingslashit( $upload['basedir'] ) . self::LOG_FILE;
        $time = date( 'Y-m-d H:i:s' );
        @file_put_contents( $file, "[{$time}] " . $message, FILE_APPEND | LOCK_EX );
    }
}
