# Changelog

All notable changes to the WooCommerce Price & Stock Importer plugin are documented here.

Format: `[date] [author] — description`

---

## 2026-02-16 — AlfaParfum Preset Stabilization, UI and UX Improvements

### Added
- New source profile order with `AlfaParfum Auto` shown first
- Live update of "Import Statistics" table right after import completion (without page refresh)
- "Open log" link in admin log section (opens in new tab)
- Auto-detection fallback for SKU column names (`Артикул`, `SKU`, `Article`, etc.) when headers vary
- Validation error for disabled update scope: import now reports when all update fields are off

### Changed
- `AlfaParfum Auto` now uses preset mapping/options with user-selected uploaded/source file (no forced fixed path)
- CSV number normalization improved (`245,00`, `1 245,00`, `65,000`) for correct price/stock updates
- Mapping selection logic now respects file format/profile combinations correctly (`rozetka` XML mapping only for XML)
- Manual import now clears previous log file automatically before new run

### Fixed
- "Clear log" action no longer resets importer settings
- Removed duplicate bottom log preview block to avoid two log outputs on the same page
- Fixed scenarios where parsed items had SKU but empty mapped price/stock due to profile mapping mismatch

---

## 2026-02-10 — Multi-Format Import Mapping and Product Creation

### Added
- `TASKS.md` with staged roadmap and granular checklist for commercial version work
- New source profile setting: `Rozetka XML` or `Custom file (manual mapping)`
- File format auto-detection for import sources
- Support for parsing `XML`, `CSV`, and `XLSX` sources
- Field mapping UI in admin settings (`source field -> SKU/price/stock/name/description/...`)
- Update scope controls: choose which fields to update (`price`, `regular_price`, `stock`, `name`, `description`)
- Option to create a new simple product when SKU is missing in WooCommerce
- Validation for required custom mapping (`SKU` must be selected)

### Changed
- Import pipeline now uses unified row extraction + mapping layer before product processing
- Batch AJAX session now stores active import settings (mapping/update scope/create-missing)
- Scheduled import now applies the same update scope and creation behavior as manual import

### Fixed
- Clear error message for unsupported `XLS` binary files (prompting CSV/XLSX usage)
- Prevented silent custom import runs without SKU mapping

---

## 2026-02-07 — AJAX Batch Processing & Test Mode

### Added
- **AJAX batch processing** — import now runs in small batches (20 items per request) via JavaScript AJAX calls instead of single PHP request. Prevents timeouts on shared hosting
- **Progress bar** in admin UI with real-time statistics (processed, updated, not found, errors)
- **Pause/Resume** controls for manual import
- **Auto-retry** on AJAX failure (3 second delay, then retry)
- **Test limit** setting — limit import to first N items for safe testing (0 = no limit)
- **Full internationalization** — Russian (ru_RU) and Ukrainian (uk_UK) translations
- `assets/js/admin.js` — client-side batch orchestration
- `assets/css/admin.css` — progress bar and button styles
- `languages/` directory with `.pot`, `.po` and `.mo` files for all translations
- 5 new AJAX endpoints: `wpi_start_import`, `wpi_process_batch`, `wpi_get_progress`, `wpi_pause_import`, `wpi_resume_import`

### Changed
- "Run import now" button moved outside form, now triggers AJAX flow instead of form POST
- Import session stored in `wpi_import_session` option, items cached in transient (1 hour)
- Synchronous `run_import()` preserved for WP-Cron background execution

### Fixed
- `xmlns` namespace in XML file caused xpath to return empty results — now stripped before parsing
- `wp_magic_quotes` causing backslash doubling in file path — added `wp_unslash()` before `sanitize_text_field()`

---

## 2026-02-07 — Plugin Fixes & Feature Implementation

### Fixed
- Removed duplicate code from all 3 PHP plugin files (woocommerce-price-importer.php, class-wpi-admin.php, class-wpi-importer.php)
- WP-Cron now schedules at 04:00 AM server time (was random time based on activation moment)

### Added
- `price_old` from XML now mapped to `_regular_price` in WooCommerce
- Smart pricing: if `price_old > price`, sets regular/sale price; otherwise sets regular price only
- `available` XML attribute used as stock status fallback when no `stock_quantity` present
- Import statistics panel in admin: last run, items processed, updated, errors, duration, mode, next scheduled run
- Log viewer in admin with color-coded output (red for errors, green for completion), shows last 100 lines
- Clear log button in admin
- Error counting and "not found" tracking during import
- Duration measurement for imports

### Changed
- `class-wpi-importer.php`: `extract_items_from_xml()` now extracts `price_old` and `available` fields
- `class-wpi-importer.php`: `process_item()` has new pricing logic with regular/sale price support
- `class-wpi-importer.php`: `run_import()` now saves statistics to `wpi_last_import_stats` option
- `class-wpi-admin.php`: `render_settings_page()` expanded with statistics and log viewer sections
- `class-wpi-admin.php`: `handle_post_actions()` now handles log clearing

---

## 2026-02-07 — Project Initialization & Audit

### Added
- `PROJECT.md` — project description, technologies, versions
- `CHANGELOG.md` — this file, change tracking
- `CONTEXT.md` — large context cache (XML structure, DB schema, plugin code snapshots)

### Discovered (Bugs / Issues)
- **BUG:** All 3 PHP plugin files contain duplicated code (entire content appears twice)
  - `woocommerce-price-importer.php` — lines 1-48 duplicated at lines 49-96
  - `includes/class-wpi-admin.php` — lines 1-137 duplicated at lines 138-275
  - `includes/class-wpi-importer.php` — lines 1-331 duplicated at lines 332-612 (second copy has DIFFERENT, broken `extract_items_from_xml` that doesn't handle `<offer>` nodes)
- **BUG:** Second copy of importer doesn't parse `<offer>` tags or `<param name="Артикул">` SKU extraction — won't work with the actual XML feed
- **MISSING:** Cron schedule is generic "daily", not specifically at 04:00 AM
- **MISSING:** `price_old` from XML not mapped to `_regular_price`
- **MISSING:** `available` attribute from XML not used
- **MISSING:** No admin log viewer in plugin UI
- **MISSING:** No import history/statistics

---

## Upcoming Tasks

- [ ] Fix duplicate code in all plugin files (keep first version that handles `<offer>`)
- [ ] Set WP-Cron to run at 04:00 AM specifically
- [ ] Map `price_old` → `_regular_price`, `price` → `_sale_price` (or `_price`)
- [ ] Use `available` attribute as stock status fallback
- [ ] Add log viewer to admin page
- [ ] Add import statistics (last run time, items updated, errors)
- [ ] Test with actual `price.xml` data against live WooCommerce products
- [ ] Handle edge cases: missing SKU in WooCommerce, new products in XML
