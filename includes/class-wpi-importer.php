<?php
defined( 'ABSPATH' ) || exit;

/**
 * Class WPI_Importer
 * Основная логика импорта прайсов/остатков по SKU.
 */
class WPI_Importer {

    const OPTION_LOCK = 'wpi_import_lock';
    const OPTION_SETTINGS = 'wpi_settings';
    const LOG_FILE = 'woocommerce-price-import.log';

    public static function get_default_field_mapping() {
        return array(
            'sku'           => 'param:Артикул',
            'price'         => 'price',
            'regular_price' => 'price_old',
            'stock'         => 'stock_quantity',
            'name'          => 'name',
            'description'   => 'description',
            'available'     => '@available',
        );
    }

    public static function get_default_update_fields() {
        return array(
            'price'         => 1,
            'regular_price' => 1,
            'stock'         => 1,
            'name'          => 0,
            'description'   => 0,
        );
    }

    public static function resolve_alfaparfum_auto_file_path() {
        $upload_dir = wp_upload_dir();
        $candidates = array(
            trailingslashit( WPI_PLUGIN_DIR ) . 'price-roznica.csv',
            trailingslashit( ABSPATH ) . 'price-roznica.csv',
            trailingslashit( $upload_dir['basedir'] ) . 'price-roznica.csv',
        );

        foreach ( $candidates as $path ) {
            if ( file_exists( $path ) ) {
                return $path;
            }
        }

        return $candidates[0];
    }

    public static function get_alfaparfum_auto_defaults() {
        return array(
            'field_mapping' => array(
                'sku'           => 'Артикул',
                'price'         => 'Цена без скидки, грн',
                'regular_price' => 'Цена со скидкой, грн',
                'stock'         => 'Остаток, шт',
                'name'          => '',
                'description'   => '',
                'available'     => '',
            ),
            'update_fields' => array(
                'price'         => 1,
                'regular_price' => 1,
                'stock'         => 1,
                'name'          => 0,
                'description'   => 0,
            ),
            'create_missing_products' => 0,
            'mark_missing_outofstock' => 1,
        );
    }

    protected static function get_import_settings( $override = array() ) {
        $opts = get_option( self::OPTION_SETTINGS, array() );
        $default_mapping = self::get_default_field_mapping();
        $settings = array(
            'source_profile'         => isset( $opts['source_profile'] ) ? $opts['source_profile'] : 'rozetka',
            'field_mapping'          => isset( $opts['field_mapping'] ) && is_array( $opts['field_mapping'] ) ? array_merge( $default_mapping, $opts['field_mapping'] ) : $default_mapping,
            'update_fields'          => isset( $opts['update_fields'] ) && is_array( $opts['update_fields'] ) ? $opts['update_fields'] : self::get_default_update_fields(),
            'create_missing_products'=> ! empty( $opts['create_missing_products'] ),
            'mark_missing_outofstock'=> ! empty( $opts['mark_missing_outofstock'] ),
        );

        if ( isset( $override['source_profile'] ) ) {
            $settings['source_profile'] = $override['source_profile'];
        }
        if ( isset( $override['field_mapping'] ) && is_array( $override['field_mapping'] ) ) {
            $settings['field_mapping'] = array_merge( $default_mapping, $override['field_mapping'] );
        }
        if ( isset( $override['update_fields'] ) && is_array( $override['update_fields'] ) ) {
            $settings['update_fields'] = array_merge( self::get_default_update_fields(), $override['update_fields'] );
        }
        if ( isset( $override['create_missing_products'] ) ) {
            $settings['create_missing_products'] = ! empty( $override['create_missing_products'] );
        }
        if ( isset( $override['mark_missing_outofstock'] ) ) {
            $settings['mark_missing_outofstock'] = ! empty( $override['mark_missing_outofstock'] );
        }

        if ( $settings['source_profile'] === 'alfaparfum_auto' ) {
            $auto = self::get_alfaparfum_auto_defaults();
            $settings['field_mapping'] = $auto['field_mapping'];
            $settings['update_fields'] = $auto['update_fields'];
            $settings['create_missing_products'] = $auto['create_missing_products'];
            $settings['mark_missing_outofstock'] = $auto['mark_missing_outofstock'];
        }

        return $settings;
    }

    protected static function resolve_effective_file_path( $file_path, $import_settings ) {
        return $file_path;
    }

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

        $defaults = array( 'dry_run' => false, 'batch' => 100, 'offset' => 0, 'settings' => array() );
        $args = wp_parse_args( $args, $defaults );
        $import_settings = self::get_import_settings( $args['settings'] );

        $log = array();

        $file_path = self::resolve_effective_file_path( $file_path, $import_settings );

        $content = self::safe_file_get_contents( $file_path );
        if ( $content === false ) {
            delete_transient( self::OPTION_LOCK );
            return new WP_Error( 'file_read', __( 'Cannot read file', WPI_TEXT_DOMAIN ) );
        }

        $items = self::extract_items_from_content( $content, $file_path, $import_settings );
        if ( is_wp_error( $items ) ) {
            delete_transient( self::OPTION_LOCK );
            return $items;
        }
        if ( empty( $items ) ) {
            self::write_log( "No items found in source file: {$file_path}\n" );
            delete_transient( self::OPTION_LOCK );
            return true;
        }

        $total = count( $items );
        self::write_log( "Found {$total} items in source file\n" );

        $chunks = array_chunk( $items, $args['batch'] );
        $processed = 0;
        $error_count = 0;
        $not_found_count = 0;
        $start_time = microtime( true );

        foreach ( $chunks as $i => $chunk ) {
            foreach ( $chunk as $it ) {
                $res = self::process_item( $it, $args['dry_run'], $import_settings );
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

        self::apply_missing_products_policy( wp_list_pluck( $items, 'sku' ), $import_settings, ! empty( $args['dry_run'] ) );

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
        $import_settings = self::get_import_settings();
        $file_path = ! empty( $opts['file_path'] ) ? $opts['file_path'] : '';
        $file_path = self::resolve_effective_file_path( $file_path, $import_settings );

        if ( empty( $file_path ) ) {
            self::write_log( 'Scheduled import: no file path configured' );
            return;
        }
        $dry = ! empty( $opts['dry_run'] );
        self::run_import( $file_path, array( 'dry_run' => $dry ) );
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

    public static function inspect_source_file( $file_path ) {
        $content = self::safe_file_get_contents( $file_path );
        if ( false === $content ) {
            return new WP_Error( 'file_read', __( 'Cannot read file', WPI_TEXT_DOMAIN ) );
        }

        $format = self::detect_format( $file_path, $content );
        $rows = self::extract_rows_from_content( $content, $format );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }

        $fields = array();
        foreach ( array_slice( $rows, 0, 30 ) as $row ) {
            if ( is_array( $row ) ) {
                $fields = array_merge( $fields, array_keys( $row ) );
            }
        }
        $fields = array_values( array_unique( array_filter( $fields ) ) );
        sort( $fields );

        return array(
            'format' => $format,
            'count'  => count( $rows ),
            'fields' => $fields,
        );
    }

    protected static function detect_format( $file_path, $content = '' ) {
        $ext = strtolower( pathinfo( parse_url( $file_path, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
        if ( in_array( $ext, array( 'xml', 'csv', 'xlsx', 'xls' ), true ) ) {
            return $ext;
        }

        $trimmed = ltrim( $content );
        if ( strpos( $trimmed, '<?xml' ) === 0 || strpos( $trimmed, '<yml_catalog' ) !== false ) {
            return 'xml';
        }
        if (
            ( strpos( $trimmed, ',' ) !== false || strpos( $trimmed, ';' ) !== false || strpos( $trimmed, "\t" ) !== false ) &&
            strpos( $trimmed, "\n" ) !== false
        ) {
            return 'csv';
        }

        return 'xml';
    }

    protected static function extract_items_from_content( $content, $file_path, $settings ) {
        $format = self::detect_format( $file_path, $content );
        $rows = self::extract_rows_from_content( $content, $format );
        if ( is_wp_error( $rows ) ) {
            return $rows;
        }

        if ( empty( $rows ) ) {
            return array();
        }

        $source_profile = isset( $settings['source_profile'] ) ? $settings['source_profile'] : 'rozetka';
        if ( $source_profile === 'rozetka' && $format === 'xml' ) {
            $mapping = self::get_default_field_mapping();
        } else {
            $mapping = isset( $settings['field_mapping'] ) ? $settings['field_mapping'] : array();
        }

        $validation = self::validate_required_mapping( $mapping );
        if ( is_wp_error( $validation ) ) {
            return $validation;
        }

        return self::map_rows_to_items( $rows, $mapping );
    }

    protected static function validate_required_mapping( $mapping ) {
        if ( ! is_array( $mapping ) || empty( $mapping['sku'] ) ) {
            return new WP_Error( 'mapping_sku_required', __( 'Field mapping requires SKU source field.', WPI_TEXT_DOMAIN ) );
        }
        return true;
    }

    protected static function extract_rows_from_content( $content, $format ) {
        if ( $format === 'xml' ) {
            return self::extract_rows_from_xml_content( $content );
        }
        if ( $format === 'csv' ) {
            return self::extract_rows_from_csv_content( $content );
        }
        if ( $format === 'xlsx' ) {
            return self::extract_rows_from_xlsx_content( $content );
        }
        if ( $format === 'xls' ) {
            return new WP_Error( 'xls_unsupported', __( 'XLS binary format is not supported yet. Please use CSV or XLSX.', WPI_TEXT_DOMAIN ) );
        }

        return new WP_Error( 'format_unsupported', __( 'Unsupported file format', WPI_TEXT_DOMAIN ) );
    }

    protected static function extract_rows_from_xml_content( $content ) {
        $content = preg_replace( '/(<yml_catalog[^>]*)\s+xmlns\s*=\s*"[^"]*"/', '$1', $content, 1 );
        libxml_use_internal_errors( true );
        if ( function_exists( 'libxml_disable_entity_loader' ) ) {
            @libxml_disable_entity_loader( true );
        }

        $xml = simplexml_load_string( $content );
        if ( false === $xml ) {
            return new WP_Error( 'xml_parse', __( 'XML parsing failed', WPI_TEXT_DOMAIN ) );
        }

        return self::extract_rows_from_xml( $xml );
    }

    protected static function extract_rows_from_csv_content( $content ) {
        $content = self::normalize_csv_encoding( $content );
        $lines = preg_split( "/\r\n|\n|\r/", trim( $content ) );
        if ( empty( $lines ) ) {
            return array();
        }

        $delimiter = ',';
        if ( isset( $lines[0] ) ) {
            $comma_count = substr_count( $lines[0], ',' );
            $semicolon_count = substr_count( $lines[0], ';' );
            $tab_count = substr_count( $lines[0], "\t" );
            if ( $semicolon_count > $comma_count && $semicolon_count >= $tab_count ) {
                $delimiter = ';';
            } elseif ( $tab_count > $comma_count && $tab_count > $semicolon_count ) {
                $delimiter = "\t";
            }
        }

        $headers = str_getcsv( array_shift( $lines ), $delimiter );
        $headers = array_map( 'trim', $headers );
        if ( ! empty( $headers[0] ) ) {
            $headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $headers[0] );
        }
        $rows = array();
        foreach ( $lines as $line ) {
            if ( trim( $line ) === '' ) {
                continue;
            }
            $values = str_getcsv( $line, $delimiter );
            $row = array();
            foreach ( $headers as $idx => $header ) {
                if ( $header === '' ) {
                    continue;
                }
                $row[ $header ] = isset( $values[ $idx ] ) ? trim( $values[ $idx ] ) : '';
            }
            if ( ! empty( $row ) ) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Convert legacy CSV encodings (common in local ERP exports) to UTF-8.
     *
     * @param string $content
     * @return string
     */
    protected static function normalize_csv_encoding( $content ) {
        if ( $content === '' ) {
            return $content;
        }

        if ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( $content, 'UTF-8' ) ) {
            return $content;
        }

        if ( function_exists( 'mb_detect_encoding' ) ) {
            $detected = mb_detect_encoding( $content, array( 'UTF-8', 'Windows-1251', 'CP1251' ), true );
            if ( $detected && strtoupper( $detected ) !== 'UTF-8' && function_exists( 'mb_convert_encoding' ) ) {
                $converted = @mb_convert_encoding( $content, 'UTF-8', $detected );
                if ( is_string( $converted ) && $converted !== '' ) {
                    return $converted;
                }
            }
        }

        if ( function_exists( 'iconv' ) ) {
            foreach ( array( 'Windows-1251', 'CP1251' ) as $enc ) {
                $converted = @iconv( $enc, 'UTF-8//IGNORE', $content );
                if ( is_string( $converted ) && $converted !== '' ) {
                    return $converted;
                }
            }
        }

        return $content;
    }

    protected static function extract_rows_from_xlsx_content( $content ) {
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'xlsx_zip_missing', __( 'ZipArchive is required to read XLSX files.', WPI_TEXT_DOMAIN ) );
        }

        $tmp_file = wp_tempnam( 'wpi_xlsx_' );
        if ( ! $tmp_file ) {
            return new WP_Error( 'xlsx_tmp', __( 'Cannot create temporary file for XLSX parsing.', WPI_TEXT_DOMAIN ) );
        }
        file_put_contents( $tmp_file, $content );

        $zip = new ZipArchive();
        if ( true !== $zip->open( $tmp_file ) ) {
            @unlink( $tmp_file );
            return new WP_Error( 'xlsx_open', __( 'Failed to open XLSX file.', WPI_TEXT_DOMAIN ) );
        }

        $shared_strings = array();
        $shared_xml = $zip->getFromName( 'xl/sharedStrings.xml' );
        if ( $shared_xml ) {
            $sxml = simplexml_load_string( $shared_xml );
            if ( $sxml && isset( $sxml->si ) ) {
                foreach ( $sxml->si as $si ) {
                    $shared_strings[] = trim( (string) $si->t );
                }
            }
        }

        $sheet_xml = $zip->getFromName( 'xl/worksheets/sheet1.xml' );
        $zip->close();
        @unlink( $tmp_file );
        if ( ! $sheet_xml ) {
            return new WP_Error( 'xlsx_sheet', __( 'XLSX worksheet is missing.', WPI_TEXT_DOMAIN ) );
        }

        $sheet = simplexml_load_string( $sheet_xml );
        if ( ! $sheet || ! isset( $sheet->sheetData ) ) {
            return new WP_Error( 'xlsx_parse', __( 'Cannot parse XLSX worksheet.', WPI_TEXT_DOMAIN ) );
        }

        $rows = array();
        $headers = array();
        foreach ( $sheet->sheetData->row as $row_idx => $row_node ) {
            $cells = array();
            foreach ( $row_node->c as $cell ) {
                $ref = (string) $cell['r'];
                $col = preg_replace( '/\d+/', '', $ref );
                $value = '';
                if ( isset( $cell->v ) ) {
                    $raw = (string) $cell->v;
                    if ( isset( $cell['t'] ) && (string) $cell['t'] === 's' ) {
                        $value = isset( $shared_strings[ (int) $raw ] ) ? $shared_strings[ (int) $raw ] : '';
                    } else {
                        $value = $raw;
                    }
                }
                $cells[ $col ] = trim( $value );
            }

            if ( (int) $row_idx === 0 ) {
                foreach ( $cells as $col => $val ) {
                    if ( $val !== '' ) {
                        $headers[ $col ] = $val;
                    }
                }
                continue;
            }

            $mapped = array();
            foreach ( $headers as $col => $header ) {
                $mapped[ $header ] = isset( $cells[ $col ] ) ? $cells[ $col ] : '';
            }
            if ( ! empty( array_filter( $mapped, static function( $v ) { return $v !== ''; } ) ) ) {
                $rows[] = $mapped;
            }
        }

        return $rows;
    }

    protected static function extract_rows_from_xml( $xml ) {
        $rows = array();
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
            $row = array();

            foreach ( $node->attributes() as $attr_name => $attr_val ) {
                $row[ '@' . $attr_name ] = trim( (string) $attr_val );
            }

            foreach ( $node->children() as $child ) {
                $child_name = (string) $child->getName();
                if ( $child_name === 'param' ) {
                    $param_name = isset( $child['name'] ) ? trim( (string) $child['name'] ) : '';
                    if ( $param_name !== '' ) {
                        $row[ 'param:' . $param_name ] = trim( (string) $child );
                    }
                    continue;
                }
                $row[ $child_name ] = trim( (string) $child );
            }

            if ( ! empty( $row ) ) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    protected static function map_rows_to_items( $rows, $mapping ) {
        $items = array();
        $mapping = is_array( $mapping ) ? $mapping : array();
        $sku_source_key = isset( $mapping['sku'] ) ? (string) $mapping['sku'] : '';
        $sku_source_key = self::resolve_source_key_for_rows( $rows, $sku_source_key, array( 'артикул', 'sku', 'article', 'арт' ) );
        $non_empty_sku_count = 0;

        foreach ( $rows as $row ) {
            $sku = self::mapped_value_from_source( $row, $sku_source_key );
            if ( $sku === '' ) {
                continue;
            }
            $non_empty_sku_count++;

            $item = array(
                'sku'         => $sku,
                'price'       => self::mapped_value( $row, $mapping, 'price' ),
                'price_old'   => self::mapped_value( $row, $mapping, 'regular_price' ),
                'stock'       => self::mapped_value( $row, $mapping, 'stock' ),
                'name'        => self::mapped_value( $row, $mapping, 'name' ),
                'description' => self::mapped_value( $row, $mapping, 'description' ),
                'available'   => self::mapped_bool_value( $row, $mapping, 'available' ),
            );
            $items[] = $item;
        }

        // Rows exist, but none has non-empty value in selected SKU column.
        if ( ! empty( $rows ) && $non_empty_sku_count === 0 ) {
            return new WP_Error( 'sku_values_empty', __( 'No rows with non-empty SKU found. Check SKU mapping and save settings.', WPI_TEXT_DOMAIN ) );
        }

        return $items;
    }

    protected static function mapped_value( $row, $mapping, $target_key ) {
        if ( empty( $mapping[ $target_key ] ) ) {
            return null;
        }
        $source_key = (string) $mapping[ $target_key ];
        $value = self::mapped_value_from_source( $row, $source_key );
        return $value === '' ? null : $value;
    }

    protected static function mapped_bool_value( $row, $mapping, $target_key ) {
        $value = self::mapped_value( $row, $mapping, $target_key );
        if ( $value === null || $value === '' ) {
            return null;
        }
        $value = strtolower( $value );
        return in_array( $value, array( '1', 'true', 'yes', 'instock', 'in_stock' ), true );
    }

    protected static function mapped_value_from_source( $row, $source_key ) {
        if ( ! is_array( $row ) || $source_key === '' ) {
            return '';
        }

        if ( isset( $row[ $source_key ] ) ) {
            return trim( (string) $row[ $source_key ] );
        }

        // Fallback: normalized key match for headers with extra spaces/BOM/NBSP/case differences.
        $needle = self::normalize_field_key( $source_key );
        if ( $needle === '' ) {
            return '';
        }

        foreach ( $row as $key => $value ) {
            if ( self::normalize_field_key( (string) $key ) === $needle ) {
                return trim( (string) $value );
            }
        }

        return '';
    }

    protected static function normalize_field_key( $value ) {
        $value = str_replace( array( "\xEF\xBB\xBF", "\xC2\xA0", "\xA0" ), ' ', (string) $value );
        $value = trim( $value );
        $value = preg_replace( '/\s+/u', ' ', $value );
        if ( function_exists( 'mb_strtolower' ) ) {
            $value = mb_strtolower( $value, 'UTF-8' );
        } else {
            $value = strtolower( $value );
        }
        return $value;
    }

    protected static function resolve_source_key_for_rows( $rows, $preferred_key, $fallback_tokens = array() ) {
        if ( empty( $rows ) || ! is_array( $rows ) ) {
            return (string) $preferred_key;
        }

        // If preferred key exists in any row key set, keep it.
        if ( $preferred_key !== '' ) {
            $needle = self::normalize_field_key( $preferred_key );
            foreach ( array_slice( $rows, 0, 20 ) as $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                foreach ( array_keys( $row ) as $k ) {
                    if ( self::normalize_field_key( (string) $k ) === $needle ) {
                        return (string) $k;
                    }
                }
            }
        }

        // Fallback: find first key containing known SKU token.
        foreach ( array_slice( $rows, 0, 20 ) as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            foreach ( array_keys( $row ) as $k ) {
                $nk = self::normalize_field_key( (string) $k );
                foreach ( $fallback_tokens as $token ) {
                    if ( $token === '' ) {
                        continue;
                    }
                    $pos = function_exists( 'mb_stripos' ) ? mb_stripos( $nk, $token ) : stripos( $nk, $token );
                    if ( $pos !== false ) {
                        return (string) $k;
                    }
                }
            }
        }

        return (string) $preferred_key;
    }

    /**
     * Legacy XML helper kept for compatibility.
     * Возвращает массив элементов: [ ['sku'=>..., 'price'=>..., 'stock'=>...] , ... ]
     */
    protected static function extract_items_from_xml( $xml ) {
        $rows = self::extract_rows_from_xml( $xml );
        return self::map_rows_to_items( $rows, self::get_default_field_mapping() );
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
    protected static function process_item( $item, $dry_run = false, $settings = array() ) {
        $sku = isset( $item['sku'] ) ? $item['sku'] : '';
        if ( '' === $sku ) {
            return new WP_Error( 'no_sku', 'SKU missing' );
        }

        $settings = self::get_import_settings( $settings );
        $update_fields = isset( $settings['update_fields'] ) ? $settings['update_fields'] : self::get_default_update_fields();
        if ( empty( array_filter( $update_fields ) ) ) {
            return new WP_Error( 'updates_disabled', __( 'All update fields are disabled. Enable at least one field in settings.', WPI_TEXT_DOMAIN ) );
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
            if ( ! empty( $settings['create_missing_products'] ) ) {
                if ( $dry_run ) {
                    return true;
                }
                $created_id = self::create_missing_product( $item );
                if ( is_wp_error( $created_id ) ) {
                    return $created_id;
                }
                $product_id = $created_id;
            } else {
                return new WP_Error( 'not_found', "SKU {$sku} not found" );
            }
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return new WP_Error( 'bad_product', 'Product object cannot be loaded' );
        }

        $is_variation = $product->is_type( 'variation' );
        $parent_id = $is_variation ? $product->get_parent_id() : 0;
        $stock_mapping_exists = ! empty( $settings['field_mapping']['stock'] );

        $updates = array();
        if ( ! empty( $update_fields['price'] ) && isset( $item['price'] ) && $item['price'] !== '' ) {
            $updates['price'] = $item['price'];
        }
        if ( ! empty( $update_fields['stock'] ) && $stock_mapping_exists && array_key_exists( 'stock', $item ) ) {
            $updates['stock'] = $item['stock'];
        }
        if ( ! empty( $update_fields['regular_price'] ) && isset( $item['price_old'] ) && $item['price_old'] !== '' ) {
            $updates['price_old'] = $item['price_old'];
        }
        if ( ! empty( $update_fields['name'] ) && isset( $item['name'] ) && $item['name'] !== '' ) {
            $updates['name'] = $item['name'];
        }
        if ( ! empty( $update_fields['description'] ) && isset( $item['description'] ) && $item['description'] !== '' ) {
            $updates['description'] = $item['description'];
        }

        if ( empty( $updates ) ) {
            return new WP_Error( 'no_updates', 'No price/stock found for SKU' );
        }

        if ( $dry_run ) {
            // log only
            return true;
        }

        // Apply updates
        $price_is_enabled = ! empty( $update_fields['price'] );
        $regular_is_enabled = ! empty( $update_fields['regular_price'] );
        $price_value = $price_is_enabled && isset( $item['price'] ) ? trim( (string) $item['price'] ) : '';
        $regular_value = $regular_is_enabled && isset( $item['price_old'] ) ? trim( (string) $item['price_old'] ) : '';
        $has_price = $price_value !== '';
        $has_regular = $regular_value !== '';

        if ( $has_price || $has_regular ) {
            try {
                $p1 = $has_price ? self::normalize_decimal_value( $price_value ) : '';
                $p2 = $has_regular ? self::normalize_decimal_value( $regular_value ) : '';

                if ( $has_price && $has_regular && (float) $p1 !== (float) $p2 ) {
                    // Two different prices => one discounted, one regular.
                    $sale_price = min( (float) $p1, (float) $p2 );
                    $regular_price = max( (float) $p1, (float) $p2 );
                    $product->set_regular_price( wc_format_decimal( $regular_price ) );
                    $product->set_sale_price( wc_format_decimal( $sale_price ) );
                    $product->set_price( wc_format_decimal( $sale_price ) );
                } else {
                    // Equal prices or one field missing => single regular price, no sale.
                    $base_price = $has_price ? $p1 : $p2;
                    $product->set_regular_price( $base_price );
                    $product->set_sale_price( '' );
                    $product->set_price( $base_price );
                }
            } catch ( Exception $e ) {
                // ignore formatting exception
            }
        }
        if ( ! empty( $update_fields['stock'] ) && $stock_mapping_exists ) {
            $stock_raw = isset( $item['stock'] ) ? trim( (string) $item['stock'] ) : '';
            if ( $stock_raw === '' ) {
                // Empty stock field means no stock.
                $product->set_manage_stock( true );
                $product->set_stock_quantity( 0 );
                $product->set_stock_status( 'outofstock' );
            } else {
                $qty = (int) floor( (float) self::normalize_decimal_value( $stock_raw ) );
                $product->set_manage_stock( true );
                $product->set_stock_quantity( $qty );
                $product->set_stock_status( $qty > 0 ? 'instock' : 'outofstock' );
            }
        } elseif ( isset( $item['available'] ) && $item['available'] !== null ) {
            // Use available attribute as stock status fallback when no stock quantity
            $product->set_stock_status( $item['available'] ? 'instock' : 'outofstock' );
        }

        if ( isset( $updates['name'] ) ) {
            $product->set_name( wp_strip_all_tags( $updates['name'] ) );
        }
        if ( isset( $updates['description'] ) ) {
            $product->set_description( wp_kses_post( $updates['description'] ) );
        }

        $product->save();

        // If variation, clear parent transients to update visible price range
        if ( $is_variation && $parent_id ) {
            wc_delete_product_transients( $parent_id );
            // optionally: wc_update_product_lookup tables if present (not required here)
        }

        return true;
    }

    protected static function create_missing_product( $item ) {
        if ( ! function_exists( 'wc_get_product_object' ) ) {
            return new WP_Error( 'wc_unavailable', __( 'WooCommerce product API is unavailable.', WPI_TEXT_DOMAIN ) );
        }

        $product = wc_get_product_object( 'simple' );
        if ( ! $product ) {
            return new WP_Error( 'create_failed', __( 'Failed to initialize product object.', WPI_TEXT_DOMAIN ) );
        }

        $sku = isset( $item['sku'] ) ? trim( (string) $item['sku'] ) : '';
        if ( $sku === '' ) {
            return new WP_Error( 'create_no_sku', __( 'Cannot create product without SKU.', WPI_TEXT_DOMAIN ) );
        }

        $name = ! empty( $item['name'] ) ? wp_strip_all_tags( $item['name'] ) : sprintf( __( 'Imported product %s', WPI_TEXT_DOMAIN ), $sku );
        $product->set_name( $name );
        $product->set_sku( $sku );
        $product->set_status( 'draft' );

        if ( ! empty( $item['description'] ) ) {
            $product->set_description( wp_kses_post( $item['description'] ) );
        }

        $new_id = $product->save();
        if ( ! $new_id ) {
            return new WP_Error( 'create_save_failed', __( 'Failed to create product.', WPI_TEXT_DOMAIN ) );
        }

        return $new_id;
    }

    protected static function apply_missing_products_policy( $imported_skus, $settings, $dry_run = false ) {
        if ( empty( $settings['mark_missing_outofstock'] ) ) {
            return;
        }

        $imported_skus = array_values( array_unique( array_filter( array_map( 'strval', (array) $imported_skus ) ) ) );
        if ( empty( $imported_skus ) ) {
            return;
        }

        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT post_id, meta_value AS sku FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value <> ''",
            ARRAY_A
        );
        if ( empty( $rows ) ) {
            return;
        }

        $imported_lookup = array_fill_keys( $imported_skus, true );
        $missing_ids = array();
        foreach ( $rows as $row ) {
            $sku = isset( $row['sku'] ) ? (string) $row['sku'] : '';
            if ( $sku === '' || isset( $imported_lookup[ $sku ] ) ) {
                continue;
            }
            $missing_ids[] = (int) $row['post_id'];
        }

        if ( empty( $missing_ids ) ) {
            self::write_log( "Missing SKU policy: no products to mark outofstock\n" );
            return;
        }

        if ( $dry_run ) {
            self::write_log( 'Missing SKU policy (dry-run): would mark outofstock for ' . count( $missing_ids ) . " products\n" );
            return;
        }

        $updated = 0;
        foreach ( array_unique( $missing_ids ) as $product_id ) {
            $product = wc_get_product( $product_id );
            if ( ! $product ) {
                continue;
            }
            $product->set_manage_stock( true );
            $product->set_stock_quantity( 0 );
            $product->set_stock_status( 'outofstock' );
            $product->save();
            $updated++;
        }

        self::write_log( 'Missing SKU policy: marked outofstock for ' . $updated . " products\n" );
    }

    /* ---------------------------------------------------------------
     *  AJAX handlers for batch import
     * --------------------------------------------------------------- */

    /**
     * AJAX: Start import — parse source file, save items to transient
     */
    public static function handle_ajax_start() {
        check_ajax_referer( 'wpi_ajax_nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Permission denied' );
        }

        // Start each manual run with a clean log file.
        self::clear_log_file();

        $opts      = get_option( self::OPTION_SETTINGS, array() );
        $file_path = ! empty( $opts['file_path'] ) ? $opts['file_path'] : '';
        $dry_run   = ! empty( $opts['dry_run'] );
        $import_settings = self::get_import_settings();
        $file_path = self::resolve_effective_file_path( $file_path, $import_settings );

        if ( empty( $file_path ) ) {
            wp_send_json_error( 'No file path configured' );
        }

        $content = self::safe_file_get_contents( $file_path );
        if ( false === $content ) {
            wp_send_json_error( 'Cannot read file' );
        }

        $items = self::extract_items_from_content( $content, $file_path, $import_settings );
        if ( is_wp_error( $items ) ) {
            wp_send_json_error( $items->get_error_message() );
        }

        // Apply test limit if set
        $test_limit = ! empty( $opts['test_limit'] ) ? absint( $opts['test_limit'] ) : 0;
        if ( $test_limit > 0 ) {
            $items = array_slice( $items, 0, $test_limit );
            self::write_log( "Test mode: limited to {$test_limit} items\n" );
        }

        if ( empty( $items ) ) {
            wp_send_json_error( 'No items found in source file' );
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
            'settings'   => $import_settings,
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
        $import_settings = isset( $session['settings'] ) && is_array( $session['settings'] ) ? $session['settings'] : self::get_import_settings();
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

            self::apply_missing_products_policy( wp_list_pluck( $items, 'sku' ), $import_settings, $dry_run );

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
                'stats'     => $stats,
            ) );
        }

        foreach ( $batch as $item ) {
            $res = self::process_item( $item, $dry_run, $import_settings );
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

    protected static function clear_log_file() {
        $upload = wp_upload_dir();
        $file = trailingslashit( $upload['basedir'] ) . self::LOG_FILE;
        if ( file_exists( $file ) ) {
            @unlink( $file );
        }
    }

    protected static function normalize_decimal_value( $raw ) {
        $value = trim( (string) $raw );
        if ( $value === '' ) {
            return '';
        }

        $value = str_replace( array( "\xC2\xA0", ' ' ), '', $value );
        $has_comma = strpos( $value, ',' ) !== false;
        $has_dot = strpos( $value, '.' ) !== false;

        if ( $has_comma && ! $has_dot ) {
            $value = str_replace( ',', '.', $value );
        } elseif ( $has_comma && $has_dot ) {
            $last_comma = strrpos( $value, ',' );
            $last_dot = strrpos( $value, '.' );
            if ( $last_comma !== false && $last_dot !== false ) {
                if ( $last_comma > $last_dot ) {
                    // 1.234,56 => 1234.56
                    $value = str_replace( '.', '', $value );
                    $value = str_replace( ',', '.', $value );
                } else {
                    // 1,234.56 => 1234.56
                    $value = str_replace( ',', '', $value );
                }
            }
        }

        return wc_format_decimal( $value );
    }
}
