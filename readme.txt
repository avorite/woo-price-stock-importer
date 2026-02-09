=== WooCommerce Price & Stock Importer ===
Contributors: avorite
Tags: woocommerce, import, price, stock, sku
Requires at least: 5.0
Tested up to: 6.4
Stable tag: 1.0.0
Plugin URI: https://github.com/avorite/woo-price-stock-importer

Плагин импортирует цены и остатки из XML файла (price.xml) по SKU (включая вариации).

Установка:
- Разместите папку `woo-price-stock-importer` в `wp-content/plugins`.
- Активируйте плагин в админке WordPress.
- В админке перейдите в WooCommerce -> Price Importer и укажите путь к файлу (или загрузите файл).

Примеры путей:
- Windows: C:\path\to\price.xml
- Linux/Mac: /var/www/price.xml
- URL: https://example.com/price.xml

Лог файл: `wp-content/uploads/woocommerce-price-import.log`

WP-CLI:
wp wpi import --file="/path/to/price.xml" --dry
