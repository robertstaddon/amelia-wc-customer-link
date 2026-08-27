# Changelog

All notable changes to Amelia WooCommerce Customer Link are documented in this file.

## 1.4.0 — 2026-08-26

### Added

- Prefill WooCommerce Checkout Blocks / Store API billing first name, last name, email, and phone from Amelia cart customer data when those fields are empty (always on; no Settings toggle). Classic checkout continues to use Amelia’s existing `woocommerce_checkout_get_value` handling.

## 1.3.2 — 2026-08-26

### Fixed

- Native Date of birth input now overlays Amelia’s calendar on production Vue builds that do not expose `__vueParentComponent` on the field. The value is written into Amelia’s Vuex booking custom field so MailChimp / native birthday copy still works.

## 1.3.1 — 2026-08-26

### Changed

- Birthday collection on step-by-step and catalog booking widgets uses a native date input (browser year dropdown) instead of Amelia’s month calendar. Copy to native `birthday` / MailChimp is unchanged.

## 1.3.0 — 2026-08-26

### Added

- Settings option to collect date of birth on the Amelia booking widget (opt-in; default off). Creates or reuses a customer Date Picker custom field and copies the value to native `birthday` before Amelia saves, so birthday greetings and MailChimp `BIRTHDAY` (month/day) work when the customer opted into Amelia’s list. Turning the setting off does not delete the custom field.

## 1.2.1 — 2026-08-03

### Fixed

- Prevent Mailchimp for WooCommerce from demoting Amelia MailChimp subscribers to Non-subscribed / transactional when a WP user is auto-created: prime MF WC’s newsletter opt-in on `user_register` and sync `mailchimp_woocommerce_is_subscribed` after Amelia subscribe.

## 1.2.0 — 2026-08-03

### Added

- Settings option to subscribe new Amelia customers to Amelia’s configured MailChimp list on `amelia_after_customer_added` (opt-in; default off).
- Uses Amelia’s MailChimp service (`addOrUpdateSubscriber` with subscribed status), same as a checked frontend Subscribe checkbox. Requires Amelia MailChimp enabled, connected, and a list selected.

## 1.1.0 — 2026-08-03

### Added

- Settings on **Amelia → Customer Link** to optionally create a WordPress user when an Amelia customer is added with no WP user selected and no matching account exists.
- Setting to send (or skip) the WordPress new-account notification email for that auto-create path (default on until changed; auto-create itself defaults off).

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
