=== WooCommerce Price & Stock Importer ===
Contributors: avorite
Tags: woocommerce, import, price, stock, sku
Requires at least: 5.0
Tested up to: 6.4
Stable tag: 1.0.0
Plugin URI: https://github.com/avorite/woo-price-stock-importer

Плагин импортирует цены и остатки из XML/CSV/XLSX файла по SKU (включая вариации), поддерживает профили источников, сопоставление полей и выбор полей обновления.

Установка:
- Разместите папку `woo-price-stock-importer` в `wp-content/plugins`.
- Активируйте плагин в админке WordPress.
- В админке перейдите в WooCommerce -> Price Importer и укажите путь к файлу (или загрузите файл).

Примеры путей:
- Windows: C:\path\to\price.xml или C:\path\to\price.csv
- Linux/Mac: /var/www/price.xml или /var/www/price.csv
- URL: https://example.com/price.xml или https://example.com/price.csv

Лог файл: `wp-content/uploads/woocommerce-price-import.log`

WP-CLI:
wp wpi import --file="/path/to/price.csv" --dry

Основные возможности:
- Профили источника: AlfaParfum Auto, Rozetka XML, Custom file
- Ручное сопоставление полей (SKU, цены, остатки и т.д.)
- Выбор полей для обновления (цена, обычная цена, остаток, название, описание)
- Политики отсутствующих SKU (создание товара / отметить "нет в наличии")

Правила обработки цен и остатков:
- Если две цены разные, применяется обычная + акционная цена
- Если цены равны (или одна пустая), ставится одна обычная цена без скидки
- Если поле остатка пустое, товар помечается как "нет в наличии"
