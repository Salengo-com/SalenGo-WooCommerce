# SalenGo for WooCommerce

WordPress plugin that syncs **products, customers and orders** between WooCommerce and [SalenGo](https://www.salengo.com), both ways.

## Install

1. Copy this folder to `wp-content/plugins/salengo-woocommerce` (or zip it and upload it under Plugins > Add New).
2. Activate it. WooCommerce 8.0+ and PHP 7.4+ are required. HPOS is supported.
3. In SalenGo, create an API key (Settings > API keys).
4. In WordPress, go to **WooCommerce > Settings > SalenGo**, paste the API key, keep the API URL `https://dashboard.salengo.com`, save, then click **Test connection**.
5. Click **Run full sync now** for the first sync.

## What syncs

| Entity | WooCommerce → SalenGo | SalenGo → WooCommerce | Matching key |
| --- | --- | --- | --- |
| Products | On save, stock change, trash (deactivates the SalenGo item) | Recurring pull (default every 15 min) | SKU ↔ `information.Reference` |
| Customers | On account create/update and at checkout (guests too) | Recurring pull updates billing details of linked customers; never creates WordPress accounts | `External_Reference_Id = "wc:<id>"`, then e-mail |
| Orders | When the order reaches a selected status (default processing, completed) → SalenGo Invoice (or Estimate / Delivery order) + payment; cancelled/refunded → document voided | Status mirrored (paid, void); documents created in SalenGo after activation are imported as orders | Woo order number ↔ `general.ponumber`, `general.source = "woocommerce"` |

Each entity can be set to *Both ways*, *WooCommerce to SalenGo only*, *SalenGo to WooCommerce only* or *Off*.

## How it works

- Pushes run in the background through WooCommerce's Action Scheduler (group `salengo`, see WooCommerce > Status > Scheduled Actions), so saving a product or placing an order is not slowed down.
- A link table `wp_salengo_map` stores WooCommerce ID ↔ SalenGo ID and a hash of the last synced data. Unchanged records are skipped and a change written by the sync is not sent back.
- When both sides changed, the most recent change wins.
- Updates to SalenGo read the existing record first and only overwrite the synced fields, so catalogs, suppliers, custom fields etc. set in SalenGo are kept.
- Logs: WooCommerce > Status > Logs, source `salengo`. Enable *Debug log* to log every API call.

## SalenGo API gaps

The sync uses the endpoints added in [SalenGo-2025#10](https://github.com/Salengo-com/SalenGo-2025/pull/10) (stock, lookups, change lists). On a SalenGo server without them, it falls back to slower calls. See [docs/API-GAPS.md](docs/API-GAPS.md).

## Files

```
salengo-woocommerce.php                       Plugin header and bootstrap
includes/class-salengo-plugin.php             Hooks WooCommerce events to background pushes
includes/class-salengo-api.php                SalenGo REST client (X-API-KEY)
includes/class-salengo-map.php                WooCommerce ↔ SalenGo link table
includes/class-salengo-settings.php           WooCommerce > Settings > SalenGo
includes/class-salengo-scheduler.php          Action Scheduler jobs (push, recurring pull)
includes/class-salengo-pull.php               Reads SalenGo change lists from the last sync date
includes/sync/class-salengo-sync-products.php
includes/sync/class-salengo-sync-customers.php
includes/sync/class-salengo-sync-orders.php
uninstall.php                                 Removes options and the link table
```
