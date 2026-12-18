![CI](https://github.com/Cocolis-1/cocolis-prestashop/workflows/CI/badge.svg)

# Cocolis prestashop

This is the repository for our Prestashop module to be able to add [Cocolis.fr](https://www.cocolis.fr/) carrier as a delivery method.

## Compatibility

| PrestaShop version | Module version |
|--------------------|----------------|
| 9.x                | 1.2.0 and later |
| 8.x                | 1.2.0 and later (not tested yet) |
| 1.7.x              | 1.2.0 and later (1.0.10 and earlier also work, but are no longer maintained) |
| 1.6.x and earlier  | Not supported |

PHP 7.1 to 8.5, within the PHP versions supported by your PrestaShop version, with the cURL
extension.

Version 1.5.0 uses the Cocolis API v2 and requires an API key. Shops configured with an
application ID and a password get their API key created automatically during the upgrade.

Version 1.2.0 was tested on PrestaShop 1.7.5, 1.7.8 and 9.1.5. Always upgrade to the latest
version: older versions no longer receive fixes, including security fixes, and cannot be installed
on PrestaShop 9. Shops installed with an older version are upgraded automatically when the new zip is
uploaded in *Modules > Module manager*.

# Documentation

You can find our documentation on [doc.cocolis.fr](https://doc.cocolis.fr/)

## Cocolis API

The module talks to the Cocolis public API v2 (`https://api.cocolis.fr/api/v2`, or
`https://sandbox-api.cocolis.fr/api/v2` in sandbox mode), authenticated with an API key
(`X-API-KEY` header). The key is the only credential of the configuration form; it is created in
the Cocolis account (*API keys* page) and is specific to each environment.

- HTTP calls are sent with the cURL extension (`classes/CocolisHttpClient.php`), and the API is
  wrapped by `classes/CocolisApiClient.php`. No SDK and no HTTP library are bundled: the module
  has no Composer dependency and no `vendor` directory.
- `lib/cocolis-api-v2/Model` holds the models of the generated API v2 PHP client (OpenAPI
  Generator). The generated models need PHP 7.4 (typed properties) while the module supports
  PHP 7.1: when the client is regenerated, replace the models of that directory (keep its
  `index.php`), then run
  `php scripts/make-models-php71-compatible.php` and lint the result on PHP 7.1 (see the header
  of the script). `ObjectSerializer.php` next to the directory is a reduced version kept by this
  module.
- Shops that were configured with the former application ID and password get their API key
  created automatically, once, through the API v1 (`classes/CocolisApiKeyMigration.php`).
- The quotation shown in the cart (`can_match`) is stored in the `cocolis_cart` table and sent
  back unchanged (`can_match_id` and `price`) when the ride is created; the ride of each order is
  stored in the `cocolis_order` table.

## Test it

You can use docker to test it :

`docker-compose up`

The validation procedure to run before each release is described in [docs/TESTING.md](docs/TESTING.md).
