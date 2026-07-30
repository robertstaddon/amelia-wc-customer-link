# Changelog

All notable changes to Amelia WooCommerce Customer Link are documented in this file.

## 1.0.1 — 2026-07-30

### Fixed

- Wrap all runtime booking/checkout hooks in `Throwable` catch so linking failures cannot abort WooCommerce/Amelia checkout.
- Treat zero-row `externalId` updates as failure (no false “linked” success).
- Only inject/prefer a WooCommerce order user when their email matches the Amelia customer email.
- Cache Amelia users table existence per request to avoid repeated `SHOW TABLES` calls.

## 1.0.0 — 2026-07-30

### Added

- Initial release (Abundant Designs).
- Runtime healing of Amelia `externalId` links for existing WordPress / WooCommerce users.
- WooCommerce pre-booking `externalId` injection when the order has a user ID.
- Hooks for appointments, events, packages, customer add, and later WP/WC registration.
- Amelia admin submenu **Customer Link** with dry-run/apply Tools:
  - Link by email
  - Create missing WordPress users
- Expand Amelia WP user picker to include WooCommerce `customer` role users.
- Git Updater headers (`GitHub Plugin URI`, `Primary Branch: main`) and Abundant Designs `Update URI`.
