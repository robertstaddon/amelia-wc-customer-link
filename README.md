# Amelia WooCommerce Customer Link

WordPress plugin by [Abundant Designs](https://www.abundantdesigns.com) that complements [Amelia Booking](https://wpamelia.com/) when bookings go through WooCommerce.

Amelia can auto-create WordPress users for **new** Amelia customers. Returning customers, shoppers who already have a WooCommerce `customer` account, and other edge cases often leave Amelia’s `externalId` empty. This plugin heals those links at booking time and provides admin Tools for backlog repair.

Repository: [github.com/robertstaddon/amelia-wc-customer-link](https://github.com/robertstaddon/amelia-wc-customer-link)

## Requirements

- WordPress **5.8+**
- PHP **7.4+**
- **Amelia Booking** (required)
- **WooCommerce** (recommended; used for order user IDs and Tools context)

## Installation

1. Copy the `amelia-wc-customer-link` folder into `wp-content/plugins/`.
2. Activate **Amelia WooCommerce Customer Link**.
3. Ensure **Amelia Booking** is active (WooCommerce recommended).

## What it does at runtime

Without replacing Amelia’s “automatically create Amelia Customer user” behavior, this plugin:

1. On WooCommerce Amelia checkouts, injects the order’s WordPress user ID into the booking payload **before** Amelia saves (when safe).
2. After bookings (appointments, events, packages, WC, and admin customer add), links the Amelia customer to an existing WP user by preferred order user ID or email.
3. Adds the `wpamelia-customer` role when linking (keeps WooCommerce `customer`).
4. When a WP/WC account is created later with the same email as an unlinked Amelia customer, links them.
5. Expands Amelia’s WordPress user picker so WooCommerce `customer` users appear for manual linking.

Safety skips:

- WordPress user `#1` (primary admin)
- Users with `administrator`, `wpamelia-manager`, or `wpamelia-provider`
- WP user IDs already used as another Amelia customer’s `externalId`

Runtime hooks **do not** create new WordPress users (Amelia remains responsible for that). Use Tools to create missing accounts for backlog cleanup.

## Admin Tools

Open **Amelia → Customer Link**.

### Status

Shows Amelia/WooCommerce state and counts of unlinked customers that match (or lack) a WP account.

### Link by email

Dry-run or apply: set `externalId` and add `wpamelia-customer` for Amelia customers whose email matches a WordPress user.

### Create missing WordPress users

Dry-run or apply: create WP accounts for Amelia customers with no email match, assign roles, set `externalId`. Optional checkbox to send WordPress new-user notification emails (off by default).

## Hooks used

| Hook | Purpose |
|------|---------|
| `amelia_before_booking_added_filter` | Inject WC order user as `externalId` before save |
| `amelia_after_booking_added` | Heal after WC / frontend booking |
| `amelia_after_appointment_booking_saved` | Heal appointment bookings |
| `amelia_after_event_booking_saved` | Heal event bookings |
| `amelia_after_package_booked_frontend` | Heal package bookings |
| `amelia_after_customer_added` | Heal admin/API customer create |
| `user_register` / `woocommerce_created_customer` | Link when WP account appears later |
| `amelia_get_wp_users_filter` | Include WooCommerce customers in Amelia’s picker |

Filter: `awcl_menu_capability` (default `amelia_read_settings`) controls Tools access.

## Updates

Plugin headers support both:

- **Abundant Designs update server** via `Update URI`:  
  `https://manage.abundantdesigns.com/wp-json/update-server/amelia-wc-customer-link/`
- **[Git Updater](https://git-updater.com/)** via `GitHub Plugin URI` and `Primary Branch: main`

Tag GitHub releases so the `Version` header matches the release.

## License

GPL-2.0-or-later
