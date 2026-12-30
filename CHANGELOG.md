# Changelog

All notable changes to Amelia WooCommerce Customer Link are documented in this file.

## 1.8.0 — 2026-12-30

### Added
- **Auto-create Amelia customer on WordPress/WooCommerce registration** (`awcl_auto_create_amelia_on_wp_register`, on by default): whenever any non-staff WordPress customer registers (including Step 1 of Amelia WooCommerce Booking Flow), a linked `wp_amelia_users` customer row (`externalId = WP user ID`) is created immediately and the `wpamelia-customer` role is assigned, without affecting first-visit intro offer eligibility or marketing opt-in status.
- Added **WP customers with no Amelia customer** status count and **Create missing Amelia customers** dry-run/apply batch tool under **Amelia → Customer Link**.

## 1.7.4 — 2026-12-29

### Fixed

- Restricted Checkout birthday promo selector to form elements (`input` / `select`) so `[id*="awcl-birthday"]` no longer matches `<link id="awcl-birthday-css">` in `<head>` and injects the promo text outside `<body>`. Added full-width flex/grid rules so the promo text spans cleanly above the Date of birth field inside WooCommerce Block Checkout’s address-form container.

## 1.7.3 — 2026-12-29

### Fixed

- Checkout birthday promo text now uses `wp_localize_script()`, waits for deferred script/DOM load instead of bailing out early under JS defer/combine, and matches WooCommerce Block Checkout’s native `date` field selectors (`awcl_birthday`, `awcl-birthday`, and `input[type="date"]` inside the Additional Order Information block).

## 1.7.2 — 2026-12-28

### Fixed

- Staff customer switching now checks `amelia_read_others_appointments` / `amelia_read_customers` (instead of `amelia_read_appointments`, which Amelia grants to `wpamelia-customer`) and allows switching into `wpamelia-customer` accounts while strictly blocking `wpamelia-customer` users from switching into anyone.

## 1.7.1 — 2026-12-28

### Changed

- Replaced the two Month + Day select dropdowns on WooCommerce Block Checkout with a single native `date` additional checkout field (`awcl/birthday`, using WooCommerce 11.2+ `DateFieldType` with `-P120Y`..`P0D` bounds and browser calendar/year picker, matching Amelia’s native date input).
- Saves the customer’s real `YYYY-MM-DD` date directly to Amelia’s native `birthday` column when empty (and upgrades any legacy `1904-*` sentinel dates), while continuing to sync `MM/DD` dynamically to Mailchimp’s `birthday`-type merge field (`MMERGE10`).

## 1.7.0 — 2026-12-28

### Added

- Optional **WooCommerce Block Checkout birthday collection (Month + Day, no year)** under Amelia → Customer Link → Settings → Birthday collection, alongside the existing Amelia booking widget Date of birth option.
  - Registers native `awcl/birthday-month` and `awcl/birthday-day` Additional Checkout Fields on WooCommerce Block Checkout with customizable promo text and an option to hide the fields when a logged-in customer already has a birthday saved in WordPress or Amelia.
  - Stores `MM/DD` in WooCommerce order meta and WordPress user meta (`_awcl_birthday_md`), writes sentinel leap year `1904-MM-DD` to Amelia’s native `birthday` column when empty (and allows later full-DOB widget submissions to upgrade `1904-*` to a real year).
  - Syncs `MM/DD` dynamically to Mailchimp’s audience `birthday`-type merge field(s) (e.g. `MMERGE10`) for subscribed/pending contacts without sending `1904` to `date`-type merge fields, including a `mailchimp_sync_user_mergetags` filter and delayed retry for first-time checkout newsletter opt-ins.

## 1.6.2 — 2026-12-28

### Added

- Optional **Staff customer switching** setting (Amelia → Customer Link → Settings, default off). Grants `switch_to_user` (for the User Switching plugin) to Amelia staff (`amelia_read_appointments`, such as `wpamelia-manager`) strictly for customer/subscriber-only accounts, preventing switches into admins, shop managers, or other staff accounts.

## 1.6.1 — 2026-12-05

### Changed

- First-visit label default is now `First-Time!` (shown as `First-Time! · ` before the service name). Added a **First-visit label** settings field under Amelia → Customer Link → Settings.

## 1.6.0 — 2026-12-05

### Added

- Optional **First-visit markers** setting (Amelia → Customer Link → Settings, default off). When enabled, each customer’s first Amelia appointment (earliest approved/pending booking, any service) is highlighted on the WP admin Calendar and Bookings list with orange color and a configurable service-name prefix (default `First-Time! · `). Group appointments are not marked. Uses `amelia_get_appointments_filter` for `/bookings/appointments` and an output buffer on `wp_ajax_wpamelia_api` for `/calendar/events`.

## 1.5.2 — 2026-08-27

### Changed

- Confirm MailChimp skips (`no_subscribe`, `no_email`, `no_date`) are `WP_DEBUG` traces again so unchecked Subscribe and checkout’s second add-to-cart do not spam the error log. Status PATCH no longer GETs the member on failure; birthday is skipped if they are not `subscribed`/`pending`. Subscribe is read only from `bookings[0].customer.subscribeToMailchimp`. Confirm ajax debug is a short `v=` / `call=` line (no body length, content type, or custom-field JSON).

## 1.5.1 — 2026-08-27

### Fixed

- Confirm MailChimp birthday write no longer depends on the status PATCH returning a string `status` or on bundling FNAME/LNAME/PHONE (a rejected phone can skip the birthday PATCH). Status PATCH is status-only; if that response is empty or fails, one member GET decides whether they are `subscribed`/`pending`. Birthday PATCH uses the audience’s `birthday` / birth-named `date` tags (catalog cached 12 hours). Skips and empty Mailchimp birthday responses always log.

## 1.5.0 — 2026-08-27

### Changed

- Confirm MailChimp is two PATCHes when Subscribe is checked: `status: subscribed` (pending retry on compliance/DOI), then `BIRTHDAY` as `MM/DD`. No merge-fields catalog GET, no member GET, no Amelia container boot on Confirm.
- Birthday inject on Confirm is ajax-only; Place order still uses `amelia_before_booking_added_filter`. Cart backup injects removed.
- Debug traces require `WP_DEBUG`. Mailchimp failures still write `AWCL birthday:` to the error log. Non-`/payment/wc` ajax is silent.

## 1.4.9 — 2026-08-27

### Fixed

- After Mailchimp status is `subscribed`/`pending`, PATCH birthday merge fields in a second request (status+merge on one PATCH can apply status and drop `BIRTHDAY`). Uses the audience’s `birthday` (MM/DD) and birth-named `date` (Y-m-d) tags, not only Amelia’s hardcoded `BIRTHDAY`. Logs tags sent and values Mailchimp returned.

## 1.4.8 — 2026-08-27

### Changed

- If Mailchimp rejects PATCH `subscribed` with a compliance-state / cannot-be-subscribed error (typical for existing transactional or previously unsubscribed contacts), retry once as `pending` so the contact can confirm by email. Birthday is still not written if they remain transactional.

## 1.4.7 — 2026-08-27

### Fixed

- Confirm MailChimp retry uses PATCH `status: subscribed` plus merge fields (including `BIRTHDAY` as `m/d`) instead of Amelia’s PUT, which Mailchimp rejects for existing transactional / Non-subscribed contacts. Empty `BIRTHDAY` is omitted. Failed responses log Mailchimp’s title/detail. Birthday is still not written unless the member becomes `subscribed` or `pending`. Widget Subscribe must be checked.

## 1.4.6 — 2026-08-26

### Fixed

- After native Date of birth is stamped on Confirm, retries Amelia’s MailChimp subscribe PUT (widget Subscribe checked only) with a real `BIRTHDAY` (`m/d`) instead of `''`, which can abort `status: subscribed` for existing Non-subscribed contacts. Empty `BIRTHDAY` is not sent. Birthday is not written if Subscribe was unchecked or the PUT does not leave the member `subscribed`/`pending`. Checkout does not send Amelia birthday.

## 1.4.5 — 2026-08-26

### Fixed

- Native birthday fill-if-empty UPDATE no longer compares the DATE column to `''`, which MySQL strict mode rejects (`Incorrect DATE value: ''`). Empty birthdays are matched as NULL or CAST zero-dates.

## 1.4.4 — 2026-08-26

### Changed

- Confirm birthday stamp always writes `AWCL birthday:` lines to the PHP error log (does not require `WP_DEBUG`) so a failed native Date of birth copy can be traced: ajax hit, `call`, body length, `customer.customFields`, `cf_id`, skip reason, or `stamped`. Registers the Confirm ajax hook at plugin load so it cannot be skipped if Amelia detection is late.

## 1.4.3 — 2026-08-26

### Fixed

- Birthday collection stamps native Amelia `birthday` from the WooCommerce Confirm JSON (`bookings[0].customer.customFields`, fill-if-empty) on `wp_ajax(_nopriv)_wpamelia_api` before Amelia’s handler. No Amelia core patch and no JS intercept. Overlay already sent `Y-m-d`; 1.4.2’s cart filter never saw that original body. WooCommerce checkout does not show a birthday field.

## 1.4.2 — 2026-08-26

### Fixed

- Birthday collection copies the widget date onto native Amelia `birthday` when the appointment is added to the WooCommerce cart (fill-if-empty), using Amelia’s stock `amelia_before_wc_cart_filter`. No Amelia core patch is required. WooCommerce checkout does not show a birthday field. MailChimp’s first PUT on Confirm can still have an empty `BIRTHDAY` merge field (that PUT runs before the cart hook).

## 1.4.1 — 2026-08-26

### Changed

- Birthday collection copies the widget date onto native `birthday` at Amelia Confirm (fill-if-empty) so MailChimp’s WooCommerce-redirect PUT can include month/day. Abandoned checkout can still subscribe; existing empty profiles can persist birthday before Place order. Requires Amelia to run `amelia_before_booking_added_filter` on the WooCommerce payment request and to store `customer.birthday` on the cart payload.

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
