# Changelog

All notable changes to this module are documented in this file.

## [1.5.0] - 2026-12-18

### Changed

- The module uses the Cocolis API v2. Requests are sent with cURL and models generated from the
  API v2 OpenAPI schema: the `cocolis/php` SDK, Guzzle and the `vendor` directory are no longer
  bundled. Every PHP file lints from PHP 7.1 to PHP 8.5.
- The API key is the only credential of the configuration form. Shops still configured with an
  application ID and a password get an API key created once through the API v1, then the
  application ID and the password are erased. When no key can be created (wrong password, API
  unavailable), a warning in the back office asks for an API key and the module waits before
  trying again.
- The quotation shown in the cart is linked to the ride: its id and its price are stored with the
  cart and sent back unchanged when the ride is created (the price used to be the shipping amount
  of the order, tax included). Orders without a stored quotation get a new quotation id and keep
  their shipping amount, tax excluded, as the price.
- The ride of each order is recorded (`cocolis_order` table): confirming the payment again never
  creates a second ride, and the order pages show the tracking links before the first webhook.
- The webhooks are registered when the settings are saved, as well as with the "Automatically
  configure webhooks" button. Existing webhooks are reused, and re-activated when Cocolis
  deactivated them.
- Shipping costs and ride creation keep working when the Cocolis account is not allowed to
  manage webhooks: the API key is saved and a warning is displayed in the back office.
- A stale webhook signing secret is fetched again once when a signature does not match.
- When the carrier cancels (`offer_cancelled`), a shipped order goes back to "Payment accepted",
  since the ride is published again. When the ride expires (`ride_expired`), the order becomes
  "Payment error", so that the merchant ships it another way. Neither sends an email to the customer.
- The order states are those configured in PrestaShop (`PS_OS_SHIPPING`, `PS_OS_DELIVERED`, …)
  instead of the ids 4 and 5, and a webhook received twice no longer adds the state twice.
- The tables of the module are upgraded on the first visit when the files of the module are
  newer than its database (files copied without running the upgrade from the back office).

### Fixed

- Creating a ride no longer empties the quotations of every other cart (`TRUNCATE` of the
  `cocolis_cart` table): only the quotations of the paid cart are deleted.
- A failed quotation request (API unavailable) is only remembered for one minute, instead of
  hiding the Cocolis carrier for that cart until its content changes.
- Exceptions are logged with their class and message only, never with a stack trace that could
  hold the API key.
- The Cocolis tab of the order page is translated in French on PrestaShop 1.7.7 and later.

### Upgrade

`upgrade/upgrade-1.5.0.php` adds the `id_cart`, `can_match_id`, `can_match_price` and `date_upd`
columns to the `cocolis_cart` table, creates the `cocolis_order` table, registers the
`displayAdminAfterHeader` hook, creates the API key of the shops configured with an application
ID and a password, and deletes the `vendor` directory left by the former versions.

## [1.4.0] - 2026-10-15

### Added

- When the settings are saved, the module runs a test quotation (can_match) besides the
  authentication check, and warns when the Cocolis account has no active subscription (the
  carrier would silently disappear from the checkout otherwise).
- French translations for the two new configuration page messages.

## [1.3.0] - 2026-10-13

### Added

- Connection with an API key, created in the Cocolis account (*API keys* page). The API key
  replaces the application ID and password, which still work when no API key is saved.
- The configuration page checks the credentials when they are saved, and invites the shops still
  connected with the application ID and password to create an API key.

### Fixed

- The customer form override installed up to 1.1.x (birthdate required at sign up), which breaks
  the checkout on PrestaShop 9, is removed during the upgrade. The overrides of other modules on
  the same class are kept.
- PHP notices on the configuration page after clicking "Automatically configure webhooks" in
  debug mode.

## [1.2.0] - 2026-10-12

Compatible with PrestaShop 1.7 to 9 (tested on 1.7.5, 1.7.8 and 9.1.5), with PHP 7.1 or later.

### Added

- Cocolis tracking tab on the order page of PrestaShop 1.7.7 and later
  (`displayAdminOrderTabLink` / `displayAdminOrderTabContent`).
- The weight class and a photo of each product are sent with the ride.
- Clear messages on the configuration page when the credentials are missing or rejected, or when
  the Cocolis API is unavailable.

### Fixed

- The module could not be installed on PrestaShop 9 in debug mode: hooks without any matching
  method are no longer registered, and are removed during the upgrade.
- The shipping price could be computed with the stock quantity instead of the cart quantity,
  giving a much higher price.
- The shipping price and the goods value sent to Cocolis were truncated (12.50 € was sent as
  12 €).
- A product without image made the ride creation fail on PHP 8.
- A missing shop phone number stopped the payment of the order. The error is now logged in
  Advanced parameters > Logs, like any other ride creation error.
- The customer mobile phone is used when the phone field of the address is empty.
- The configuration form no longer erases the saved password when the password field is left
  empty, and the webhook button saves the credentials before configuring the webhooks.
- The carriers created by the module are disabled when it is uninstalled.

### Removed

- The terms and conditions of the former insurance carrier.
- The former insurance carrier ("Livraison Cocolis avec assurance"), still active on the shops
  installed with 1.0.10 or 1.1.0, is deleted during the upgrade. Past orders keep their carrier.

## [1.1.1] - 2026-10-12

### Security

- Security hardening of the webhook endpoint. Upgrading is strongly recommended for all shops.
  Thanks to [@ytokan](https://github.com/ytokan) for the report.

  Webhook calls are now authenticated with the `X-Cocolis-Signature` header. The signing secret
  is fetched automatically from the Cocolis API with the credentials of the module.

### Fixed

- Order statuses were never updated by the Cocolis webhooks: the module did not read the JSON
  payload sent by Cocolis.
- The `offer_cancelled` webhook URL contained a double slash (`//index.php`).
- Use `PrestaShopLogger` instead of the deprecated `Logger` alias.
- The order tracking block (customer order detail and back office) looked up the Cocolis history
  with the order carrier ID instead of the order ID, showing no data or another order's data.
- Webhook payloads longer than 255 characters were truncated, which broke the link to the Cocolis
  ride. The `webhook_params` column is now a `TEXT` column.
- The order tracking block loaded the ride with the offer ID for offer events, and could break the
  order page when the Cocolis API was unavailable.
- The link to the ride on the customer order detail page led to a page not found.
