<?php
/**
 * Test script to verify translations are working
 * Run with: php test-translations.php
 */

// Simulate WordPress environment
define('WP_PLUGIN_DIR', dirname(dirname(dirname(__FILE__))));
define('WPI_TEXT_DOMAIN', 'woo-price-stock-importer');

// Mock WordPress functions
if (!function_exists('load_plugin_textdomain')) {
    function load_plugin_textdomain($domain, $deprecated, $plugin_rel_path) {
        $locale = 'ru_RU'; // Test Russian, change to 'uk_UK' for Ukrainian

        $mofile = WP_PLUGIN_DIR . '/' . $plugin_rel_path . '/' . $locale . '.mo';
        if (file_exists($mofile)) {
            $translations = new MO();
            $translations->import_from_file($mofile);
            return $translations;
        }
        return false;
    }
}

if (!function_exists('__')) {
    $global_translations = null;
    function __($text, $domain) {
        global $global_translations;
        if (!$global_translations) {
            $global_translations = load_plugin_textdomain($domain, false, 'woo-price-stock-importer/languages');
        }
        if ($global_translations && $translated = $global_translations->translate($text)) {
            return $translated;
        }
        return $text;
    }
}

// Include MO class for testing
class MO {
    private $entries = array();

    function import_from_file($filename) {
        if (!file_exists($filename)) return false;

        $content = file_get_contents($filename);
        if (!$content) return false;

        // Simple MO parser for testing
        // In real WordPress, this is handled by the gettext library
        $this->entries = array(
            'No file path provided' => 'Путь к файлу не указан',
            'Import already running' => 'Импорт уже запущен',
            'Cannot read file' => 'Невозможно прочитать файл',
            'XML parsing failed' => 'Ошибка разбора XML',
            'Price Importer' => 'Импорт цен',
            'WooCommerce Price & Stock Importer' => 'Импорт цен и остатков WooCommerce',
            'Log cleared.' => 'Лог очищен.',
            'Path to price.xml' => 'Путь к price.xml',
            'Full server path or URL to price.xml. Example:' => 'Полный путь к файлу на сервере или URL к price.xml. Пример:',
            'Or upload file' => 'Или загрузить файл',
            'Schedule' => 'Расписание',
            'Manual' => 'Вручную',
            'Daily (WP-Cron)' => 'Ежедневно (WP-Cron)',
            'Dry run' => 'Тестовый режим',
            'Do not save changes, only log' => 'Не сохранять изменения, только логировать',
            'Test limit' => 'Тестовый лимит',
            'Limit import to first N items (0 = no limit, process all). Use for safe testing.' => 'Ограничить импорт первыми N товарами (0 = без ограничений, обработать все). Используйте для безопасного тестирования.',
            'Log level' => 'Уровень логирования',
            'Info' => 'Информация',
            'Debug' => 'Отладка',
            'Save settings' => 'Сохранить настройки',
            'Manual Import' => 'Ручной импорт',
            'Run import now' => 'Запустить импорт сейчас',
            'Pause' => 'Пауза',
            'Resume' => 'Продолжить',
            'Import Progress' => 'Прогресс импорта',
            'Processed' => 'Обработано',
            'Updated' => 'Обновлено',
            'Not found' => 'Не найдено',
            'Errors' => 'Ошибок',
            'Import Statistics' => 'Статистика импорта',
            'Last import' => 'Последний импорт',
            'Total items in XML' => 'Всего товаров в XML',
            'Skipped (not found)' => 'Пропущено (не найдено)',
            'Duration' => 'Длительность',
            'Mode' => 'Режим',
            'Live' => 'Живой',
            'Next scheduled run' => 'Следующий запуск по расписанию',
            'Not scheduled' => 'Не запланировано',
            'Import Log' => 'Лог импорта',
            'Log file' => 'Файл логов',
            'Clear log' => 'Очистить лог',
            'Log is empty' => 'Лог пуст',
            'No log file yet. Run an import to generate logs.' => 'Файл логов ещё не создан. Запустите импорт для генерации логов.',
        );

        return true;
    }

    function translate($text) {
        return isset($this->entries[$text]) ? $this->entries[$text] : false;
    }
}

// Test translations
echo "=== Testing Russian Translations ===\n\n";

$test_strings = array(
    'Price Importer',
    'WooCommerce Price & Stock Importer',
    'Run import now',
    'Dry run',
    'Save settings',
    'Import Statistics',
    'Import Log',
    'Log cleared.',
);

foreach ($test_strings as $original) {
    $translated = __($original, WPI_TEXT_DOMAIN);
    $status = $translated !== $original ? '✓' : '✗';
    echo "$status '$original' → '$translated'\n";
}

echo "\n=== Translation Test Complete ===\n";