# Module validation procedure

Run this procedure before each release, on the oldest and on the newest supported PrestaShop
versions (currently 1.7.5 and 9.x). It takes about one hour per version with the Cocolis sandbox,
plus section 8 which needs two people (or two browser profiles).

Write the results in the release pull request: PrestaShop and PHP versions, order and ride IDs,
and any step that failed or was skipped.

## 1. Prerequisites

- Docker and [ngrok](https://ngrok.com/). The module has no Composer dependency: there is nothing
  to build.
- A Cocolis **sandbox API key** (Cocolis account, *API keys* page). API keys are specific to each
  environment. A former sandbox application ID / password pair is also needed to test the
  automatic creation of the API key (section 11).
- A second sandbox account, able to make an offer on a ride, to play the carrier (section 8).
- Every PHP file must lint on the oldest and on the newest supported PHP versions:

  ```sh
  for v in 7.1 8.5; do docker run --rm -v "$PWD":/module:ro php:$v-cli sh -c \
    'find /module -name "*.php" -not -path "/module/.history/*" -exec php -l {} \; | grep -v "^No syntax errors"'; done
  ```

Never paste the API key, the application ID or the password in the release pull request, nor
the content of the `COCOLIS_API_KEY`, `COCOLIS_APPID` and `COCOLIS_PASSWORD` configuration values.

## 2. Test shops

### PrestaShop 1.7

`docker-compose up` starts PrestaShop 1.7.5 (PHP 7.2) with the repository mounted as
`modules/cocolis`:

- Front office: http://localhost:8085
- Back office: http://localhost:8085/adminPS (`demo@prestashop.com` / `prestashop_demo`)
- Emails: MailHog on http://localhost:8025

Other versions are available, commented out, in `docker-compose.yml`.

### PrestaShop 9

Use a separate compose file with MySQL 8 and the `prestashop/prestashop:9.x` image (for example
port 8091, `PS_FOLDER_ADMIN=admin-dev`, `PS_LANGUAGE=fr`, `PS_COUNTRY=FR`).

Install PrestaShop **before** mounting the module in `modules/cocolis`: the automatic installer
fails when it finds the module folder.

### Expose the shop

The Cocolis webhooks must reach the shop:

1. Run `ngrok http <port>`.
2. Set the ngrok domain as the shop domain (*Shop parameters > Traffic & SEO*, or the `shop_url`
   table and `PS_SHOP_DOMAIN` / `PS_SHOP_DOMAIN_SSL`), and enable SSL on all pages.
3. ngrok forwards HTTP to the container: make Apache trust the forwarded protocol, otherwise the
   back office refuses the login ("SSL is enabled"):

   ```sh
   docker exec <container> sh -c 'echo "SetEnvIf X-Forwarded-Proto \"^https\$\" HTTPS=on" > /etc/apache2/conf-enabled/forwarded-https.conf && apache2ctl graceful'
   ```

## 3. Installation

| # | Check | Expected |
|---|-------|----------|
| 3.1 | Install the module from *Modules > Module manager*. | Installed without error. |
| 3.2 | Same on PrestaShop 9 with the debug mode enabled. | Installed without error. |
| 3.3 | *Shipping > Carriers*. | A "Livraison Cocolis" carrier, linked to the module. |
| 3.4 | *Design > Positions*, filter on the module. | Only the hooks listed in `Cocolis::$hooks`. |

## 4. Configuration

| # | Check | Expected |
|---|-------|----------|
| 4.1 | Open the configuration page. | The API key is the only credential field: no application ID, no password. |
| 4.2 | Click "Automatically configure webhooks" with an empty API key. | "Please fill in your API key…" message. |
| 4.3 | Save a wrong API key (or a production key in sandbox mode). | "Cocolis rejected your API key…" message. |
| 4.4 | Create an API key in the sandbox account (*API keys* page), fill it in with sandbox mode, the pickup address and the default dimensions, and save. | Saved, no error message. The `COCOLIS_WEBHOOK_SECRET` configuration value is filled in. |
| 4.5 | `GET /api/v2/webhooks` with the API key (or the webhooks page of the sandbox account). | One active webhook for each of `ride_published`, `ride_expired`, `offer_accepted`, `offer_cancelled` and `offer_completed`, pointing to `https://<ngrok domain>/index.php?fc=module&module=cocolis&controller=webhooks&event=...`. |
| 4.6 | Save again with the API key field left empty. | The saved key is kept. No webhook is duplicated at Cocolis. |
| 4.7 | Click "Automatically configure webhooks". | "Webhooks already updated !" message. |
| 4.8 | Change the shop domain (another ngrok domain) and click the button again. | "Webhooks updated ! A change of domain…" message. The same webhooks (same ids) now point to the new domain. |
| 4.9 | Save the API key of an account without subscription. | "…your Cocolis account has no active subscription…" message. |
| 4.10 | Save the API key of an account that is not allowed to manage webhooks (the API answers `403` on `/api/v2/webhooks`). | The key is saved. A warning explains that the tracking updates will not arrive, on the configuration page and at the top of the other back office pages. Sections 5 and 6 pass with this key. |
| 4.11 | Set the shop phone number (*Shop parameters > Contact > Stores*) and make the phone field required in the addresses (*Customers > Addresses*). | Both checks are green on the configuration page. |

## 5. Checkout

Log in as a customer with a delivery address in France.

| # | Check | Expected |
|---|-------|----------|
| 5.1 | Cart with one product, delivery to Paris. | "Livraison Cocolis" is offered with the price of `POST /api/v2/rides/can_match` (`data.estimated_price.standard`, in cents) for the volume and the value of the cart. The cents of the product prices are kept in `external_price` (19.99 € is sent as 1999). |
| 5.2 | `cocolis_cart` table. | One row for the cart: `id_cart`, `can_match_id` (for example `20261217-145809-f26fe7b0`) and `can_match_price` (the price in cents). Reloading the page does not request a new quotation. |
| 5.3 | Same product with a quantity of 2 or 3. | Consistent price (the volume uses the cart quantity, never the stock), and a new `can_match_id` in the row. |
| 5.4 | Address the sandbox cannot deliver (for example postal code 15000, or an overseas address). | "Livraison Cocolis" is not offered. An overseas address writes a Cocolis error in *Advanced parameters > Logs*. |
| 5.5 | Make the API unreachable (for example `127.0.0.1 sandbox-api.cocolis.fr` in `/etc/hosts` of the container), with a new cart. | "Livraison Cocolis" is not offered, the checkout works with the other carriers and is not slowed down by more than a few seconds (8 s timeout, and the failure is remembered for one minute). The error in the logs has no stack trace and no API key. |
| 5.6 | Two customers with different carts at the same time. | Each cart has its own row and its own price. |

## 6. Payment and ride creation

| # | Check | Expected |
|---|-------|----------|
| 6.1 | Place an order with "Livraison Cocolis" and a payment method that confirms the payment (for example *Check*, then set the order to "Payment accepted"). | The order is paid. |
| 6.2 | In the sandbox, open the ride created for the order (`GET /api/v2/rides/<id>`). | The `external_id` is the order ID. Pickup and delivery addresses, phones, email and goods value are correct (no truncated cents), the objects have a weight class and a photo, and there are at most 5 photos. |
| 6.3 | Price of the ride. | The `can_match_price` of the cart row seen in 5.2, unchanged, including when the carrier has a tax rule (the customer then pays more than the Cocolis price). |
| 6.4 | `cocolis_order` and `cocolis_cart` tables. | `cocolis_order` has a row for the order, with the ride id, the `can_match_id` of the cart and the price. The rows of that cart are deleted from `cocolis_cart`; the rows of the other carts are still there. |
| 6.5 | Webhook `ride_published`. | Received by the shop (ngrok inspector: HTTP 200). The order history contains it. |
| 6.6 | Set the order to another status, then to "Payment accepted" again. | No second ride (`cocolis_order` still has one row for the order, and the sandbox one ride for this `external_id`). |
| 6.7 | Order without a stored quotation: delete the rows of the cart in `cocolis_cart` before confirming the payment (or create the order in the back office). | The ride is created: the module requests a new quotation only to get an id, and the price is the shipping amount of the order, tax excluded. |
| 6.8 | Refused quotation: replace `can_match_id` with a made-up value in the row of the cart before confirming the payment. | The ride is created after one retry with a new quotation id, with the `can_match_price` of the row as the price. |
| 6.9 | Remove the shop phone number, or make the API unreachable (see 5.5), then pay another order. | The payment still succeeds. The error is in *Advanced parameters > Logs*, without stack trace nor API key, and no ride is created. |

## 7. Order tracking

| # | Check | Expected |
|---|-------|----------|
| 7.1 | Back office, order page. | A "Cocolis Status" tab (PrestaShop 1.7.7 and later: next to the shipping tab) with the status, the link to the public ride page and the seller tracking link (`https://sandbox.cocolis.fr/tracking/sender/...`). The links are there as soon as the ride is created, before any webhook. |
| 7.2 | Front office, *My account > Order history*, order detail. | Cocolis block with the link to the ride and the buyer tracking link (`https://sandbox.cocolis.fr/tracking/recipient/...`). |
| 7.3 | Links. | The ride page and both tracking pages open in the sandbox. |
| 7.4 | Make the API unreachable (see 5.5) and open the order pages. | The pages are displayed, without the links. |

## 8. Full delivery flow on sandbox.cocolis.fr (two roles)

This is the real end-to-end test: one person plays the shop (sections above), the other the
**carrier**, logged in on https://sandbox.cocolis.fr with the second sandbox account. Each event
must reach the shop through ngrok, signed, and update the order.

| # | Step | Webhook | Expected on the PrestaShop order |
|---|------|---------|----------------------------------|
| 8.1 | The ride is published (automatic, after 6.1). | `ride_published` | Cocolis tab: "Search for a carrier", link to the ride. Status unchanged. |
| 8.2 | Carrier: make an offer on the ride. | none handled | The order stays "Payment accepted". |
| 8.3 | Seller: confirm the pickup slot (seller tracking link). Buyer: confirm the delivery slot (buyer tracking link). | `offer_accepted` | The order becomes "Shipped". Cocolis tab: "In delivering". |
| 8.4 | Carrier: confirm the delivery, then the buyer confirms it. | `offer_completed` | The order becomes "Delivered". Cocolis tab: "Delivered". |
| 8.5 | Order history (Cocolis tab, `cocolis_order_history` table). | | `ride_published`, `offer_accepted`, `offer_completed`, in that order. |
| 8.6 | Customer emails (MailHog on 1.7, or the Herd mail server). | | The status emails are sent. |
| 8.7 | Variant, on another order: the carrier cancels after 8.3. | `offer_cancelled` | The order goes back from "Shipped" to "Payment accepted", without customer email. Cocolis tab: "The delivery is canceled with the carrier…". The ride is published again (`ride_published`). |
| 8.8 | Variant, on another order: the ride expires without any carrier. | `ride_expired` | The order becomes "Payment error", without customer email. Cocolis tab: "Searching for an expired carrier." Force it on the sandbox with `Cocolis::Rides::Orchestrator::ExpireRide`. |

Notes:

- `offer_completed` may arrive a few minutes after the delivery is confirmed in the sandbox
  (asynchronous job at Cocolis).
- Check in the ngrok inspector that each
  `POST /index.php?fc=module&module=cocolis&controller=webhooks&event=...` carries an
  `X-Cocolis-Signature` header and was answered with HTTP 200.
- An application has a single set of webhook URLs: run this section on one shop at a time, and
  save the settings of the shop under test first so that the webhooks point to it.

## 9. Webhook endpoint

Send requests with curl to
`https://<domain>/index.php?fc=module&module=cocolis&controller=webhooks`.

| # | Check | Expected |
|---|-------|----------|
| 9.1 | Without `X-Cocolis-Signature` header. | HTTP 401. Order unchanged. |
| 9.2 | With a wrong signature, or a timestamp older than 5 minutes. | HTTP 401. |
| 9.3 | Correctly signed payload with the `external_id` of an order shipped with another carrier, or of an unknown order. | HTTP 404. |
| 9.4 | Correctly signed `offer_accepted` payload for a Cocolis order. | HTTP 200, `{"success":true}`, the order becomes "Shipped". |
| 9.5 | Rotate the secret at Cocolis (`POST /api/v2/application/webhook_signing_secret/rotate`), then trigger a real webhook (or sign a payload with the new secret). | HTTP 200: the module fetches the secret again once when the signature does not match (at most once every 5 minutes), and `COCOLIS_WEBHOOK_SECRET` holds the new secret. |

A valid signature is `t=<timestamp>,v1=<hex HMAC-SHA256 of "<timestamp>.<raw body>">`, with the
secret stored in the `COCOLIS_WEBHOOK_SECRET` configuration value:

```sh
SECRET=<COCOLIS_WEBHOOK_SECRET>
URL='https://<domain>/index.php?fc=module&module=cocolis&controller=webhooks&event=offer_accepted'
BODY='{"event":"offer_accepted","external_id":"<order id>"}'
T=$(date +%s)
SIG=$(printf '%s.%s' "$T" "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $NF}')
curl -i -X POST "$URL" -H 'Content-Type: application/json' -H "X-Cocolis-Signature: t=$T,v1=$SIG" -d "$BODY"
```

## 10. Uninstallation

| # | Check | Expected |
|---|-------|----------|
| 10.1 | Uninstall the module. | No error. The Cocolis carriers are deleted from the carrier list, and the past orders still show their carrier. |
| 10.2 | Install it again and configure it. | Sections 3 and 4 pass again. |

## 11. Upgrade

Install the previous release zip (1.3.0), place and pay an order with it, leave a cart with
"Livraison Cocolis" selected, then install the new zip over it.

| # | Check | Expected |
|---|-------|----------|
| 11.1 | Upload the new zip in *Modules > Module manager*. | The module upgrades without error and the new version is displayed. |
| 11.2 | Database. | `cocolis_cart` has the `id_cart`, `can_match_id`, `can_match_price` and `date_upd` columns and no row of the former version; the `cocolis_order` table exists. The `vendor` directory of the module is deleted. |
| 11.3 | *Design > Positions*, filter on the module. | The hooks listed in `Cocolis::$hooks`, including `displayAdminAfterHeader`. |
| 11.4 | Order paid before the upgrade. | Its Cocolis tracking is still displayed (the ride id comes from its webhooks), its webhooks still update it, and confirming its payment again does not create a second ride once a webhook was received for it. |
| 11.5 | Cart left before the upgrade. | "Livraison Cocolis" is offered again, with a new quotation. |
| 11.6 | Webhooks at Cocolis (`GET /api/v2/webhooks`) after saving the settings. | The webhooks registered by the former version are reused: no duplicate. |
| 11.7 | A new order. | Sections 6 and 8 pass. |

### Shop configured with an application ID and a password (no API key)

Install 1.3.0 and configure it with the application ID and the password only, then upload the
new zip.

| # | Check | Expected |
|---|-------|----------|
| 11.8 | Configuration values after the upgrade. | `COCOLIS_API_KEY` is filled in; `COCOLIS_APPID` and `COCOLIS_PASSWORD` no longer exist. The key was created on the selected environment (sandbox or production). |
| 11.9 | *API keys* page of the Cocolis account. | Exactly one new key, including when several pages of the shop were loaded during the upgrade. |
| 11.10 | Sections 5 to 8. | Pass with the created key. |
| 11.11 | Same upgrade with a wrong password (change `COCOLIS_PASSWORD` in the `configuration` table before uploading the zip). | The upgrade succeeds. No key is created, the application ID and the password are kept, "Livraison Cocolis" is not offered, and the front office is not slowed down (the next attempt only happens after a delay, see the `COCOLIS_API_KEY_MIGRATION` configuration value). A warning asks for an API key on the configuration page and at the top of the other back office pages. |
| 11.12 | Paste a valid API key in the configuration page and save. | The warning disappears, `COCOLIS_APPID` and `COCOLIS_PASSWORD` are erased, and sections 5 to 8 pass. |
| 11.13 | Shop that already had an API key in 1.3.0 / 1.4.0. | Same key after the upgrade, no call to the API v1, and the application ID and password left in the configuration are erased. |

### From 1.1.x or earlier (PrestaShop 1.7)

Before the upgrade, `override/classes/form/CustomerFormatter.php` exists and the birthdate is
required at sign up. After it, the Cocolis part of the override is removed (the file is deleted
when no other module overrides the class) and the birthdate is optional again.

## 12. Cleanup

- In the sandbox, delete the webhooks pointing to the ngrok domain.
- In the sandbox account, delete the API keys created for the tests.
- Stop ngrok and the containers (`docker compose down -v` to delete the test data).

## Known limitations

- When the ride creation fails at payment (Cocolis API unavailable), it is not retried: the error
  is only logged.
- A ride created by a version before 1.5.0 is only known through its webhooks: when none was
  received for an order, confirming its payment again after the upgrade creates a new ride.
- The quotations of the carts that are never paid are deleted after 30 days.
- Postal code 15000 makes the sandbox answer that the delivery is impossible only when the
  `FAKE_CAN_MATCH` simulation works on the sandbox.
