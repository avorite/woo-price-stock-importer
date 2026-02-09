# WooCommerce Price & Stock Importer

WordPress plugin for importing prices and stock quantities from XML file (price.xml) by SKU for WooCommerce (supports variations, dry-run, logging).

## Description

This plugin imports prices and stock quantities from an XML file (YML catalog format) by SKU, including support for product variations. It features:

- Batch import with progress tracking
- Dry-run mode for testing
- Scheduled daily imports via Action Scheduler
- Detailed logging
- WP-CLI support
- Multi-language support (Russian, Ukrainian)

## Installation

1. Place the `woo-price-stock-importer` folder in `wp-content/plugins`.
2. Activate the plugin in WordPress admin.
3. Go to WooCommerce -> Price Importer and specify the path to the XML file (or upload the file).

Example path for Windows OpenServer:
```
c:\OSPanel\home\alfaparfum.test\export alfaparf\price.xml
```

Log file: `wp-content/uploads/woocommerce-price-import.log`

## WP-CLI Usage

```bash
wp wpi import --file="path/to/price.xml" --dry
```

## Requirements

- WordPress 5.0+
- WooCommerce 3.0+
- PHP 7.4+

## License

GPL-3.0

## Author

Maxim Shiyan - https://github.com/avorite
