# Taxmod AliExpress

AliExpress connection for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler) (WordPress plugin).

**Status (needs the modeller named in `Plugin::MIN_MODELLER`; Taxmod Stock with `breaks`):**

- **Offers from the AliExpress Open Platform** (dropshipping API). With an app's key and secret and the account's grant
  (OAuth), the purchasing page «Einkauf» of [Taxmod Stock](https://github.com/sfambach/wp_tax_stock) shows AliExpress
  offers per position in the AliExpress column (filter `taxmod_supplier_offers`, D-1027 E6):
  - words → `aliexpress.ds.text.search` (up to 10 products, the price AliExpress shows for Germany in euro);
  - an AliExpress product id (digits only) → `aliexpress.ds.product.get`, one offer per variant with its price and stock.
  - Prices are per piece of the listing (one break from 1), **shipping not included**; a search is kept for an hour.
- Calls go through the modeller's limited port (D-1713: 1 call a second, 500 a day). App key, app secret and the tokens
  are sealed in the modeller's vault (D-951); key and secret may come from `TAXALIEXPRESS_APP_KEY` /
  `TAXALIEXPRESS_APP_SECRET` in wp-config.php (D-944). The access token is renewed with the refresh token shortly before
  it runs out.
- The tab «AliExpress» (Logistik › Einstellungen › Module) joins the mail part of
  [Taxmod Mail Readers](https://github.com/sfambach/wp_tax_api_mailreaders), which reads AliExpress's mails since D-1591;
  the mail reader that lived here up to 0.0.7 moved there.
- **Orders (step 2, Stefan 18.12.2026 «ja vor 1.0»)** — a source of the modeller's inbox (`taxmod_import_sources`):
  - *Completion* (`EnrichingSource`): AliExpress proposals of [Mail Readers](https://github.com/sfambach/wp_tax_api_mailreaders)
    get from `aliexpress.trade.ds.order.get` the unit prices (the mails name only the total), product ids, the shop,
    tracking numbers and the shipping service. The API is the truth for the prices (D-950), but only when every line of
    the mail finds its item — mail euros are never mixed with API prices of another currency. Lines are found by
    product id, else by shared title words; nothing is added, the kind stays the mail's.
  - *«Fetch this order»* (`SearchingSource`): one order by its number, with lines, prices, total, shop, tracking and
    its status as the proposal's kind (ordered, shipped, delivered, cancelled).
  - No duty row: the platform lists no orders of a buyer, so new orders still come from the mails; an answer is kept
    ten minutes. A failed completion leaves the proposal as it is and shows in the tab.
- **Not:** ordering through the API (orders are sent by hand), shipping costs per offer.

Every shop connection is a module of its own (D-1006,
[concept](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md)).

- **Read ability** `taxmod-aliexpress/order` (Abilities API / MCP, read only): up to 20 orders by number with status, kind,
  date, total, shop, tracking, shipper and lines, plus the field paths of the answer (never their values, so no address).

## Setup

1. At [openservice.aliexpress.com](https://openservice.aliexpress.com) sign in with the AliExpress account, register as
   a developer and create an app of the kind «Dropshipping».
2. Activate this module. *Logistik › Einstellungen › Module › AliExpress*: copy the **Callback URL** shown there into the
   app's settings.
3. Enter the app key and app secret, save, then click **Grant access** and allow the app on AliExpress's page; you come
   back to the tab. (If the way back fails, paste the `code` from the address AliExpress opened into «Authorization code».)
4. Try the test search with words or a product id.

## Development

`composer install` (or `COMPOSER=composer.dev.json` with a local modeller checkout), then `vendor/bin/phpunit` (core
suite, no WordPress), `php scripts/dev/load-order-check.php` and `php scripts/dev/boundary-check.php` (vault, port,
token renewal, filter and inbox source with WordPress's storage and HTTP replaced). The answers in `tests/Core/fixtures` are synthetic.

## License

Copyright (C) 2026 Stefan Fambach (SteFam), https://www.fambach.net — [PolyForm Noncommercial 1.0.0](LICENSE.md).
Commercial use needs the owner's prior consent.

## Authors

- **Stefan Fambach** (SteFam) – idea and concept, review and testing – https://www.fambach.net
- **Claude** (Anthropic AI) – implementation, via Claude Code

## AI disclosure

This project is built with AI assistance. Stefan Fambach had the idea, wrote the concept and reviews and tests every change; the implementation (code and documentation) is written largely by Claude (Anthropic) via Claude Code.
