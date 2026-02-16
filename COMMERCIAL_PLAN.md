# Commercial Release Plan

## Versioning and Packaging
- Use semantic versions: `MAJOR.MINOR.PATCH` (start from `1.1.0` for first commercial build).
- Maintain two channels:
- `free` (WordPress.org compatible, limited features)
- `pro` (commercial ZIP, private distribution)
- Build artifact naming:
- `woo-price-stock-importer-pro-{version}.zip`
- Keep changelog entries per release with migration notes.

## Licensing Model
- License key per domain (single-site default).
- Optional tiers: 1 site / 5 sites / unlimited.
- Store license status in plugin options:
- `wpi_license_key`
- `wpi_license_status`
- `wpi_license_expires_at`
- Degrade gracefully on expired license:
- Keep imports working
- Disable updates and premium-only capabilities

## Update Delivery
- Private update endpoint (JSON metadata + package URL).
- Integrate with WordPress update transient filters for Pro package.
- Validate license key before returning download URL.
- Cache update checks to reduce remote calls.

## Pro Feature Gate (Current Scope)
- Multi-format import (`XML`, `CSV`, `XLSX`)
- Manual field mapping
- Selective field updates
- Optional creation of missing products

## Next Technical Steps
1. Add `class-wpi-license-manager.php` with key validation flow.
2. Add admin license settings section.
3. Add update checker integration for private repository/server.
4. Add capability/feature flags for Pro-only UI blocks.
