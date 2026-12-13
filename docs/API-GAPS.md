# SalenGo API calls missing for the sync

Checked against `Salengo-com/SalenGo-2025` (controllers under `Controllers/API`).

| # | Priority | Missing call | Why | Plugin behaviour until it exists |
| --- | --- | --- | --- | --- |
| 1 | Blocking | `POST /api/Stock/movement` (and `GET /api/Stock/level`). All actions in `StockController` are `private`, so no HTTP route exists. | Push WooCommerce stock to SalenGo | Stock is read from `GET /api/Catalog/product` (`stock.stock_level`) but not written |
| 2 | Blocking | `GET /api/Catalog/product/by-reference?reference=` | Find a product by SKU on first sync | Checks `product/reference_available`, then searches `GET /api/Catalog/products?query=` and reads each hit |
| 3 | Blocking | `GET /api/Client/by-external?external_reference_id=` and `GET /api/Client/by-email?email=` | Match a WooCommerce customer to an existing client | Searches `GET /api/Client/list/clients?query=<email>` and reads each hit |
| 4 | High | `updated_since` filter on `GET /api/Catalog/products`, `GET /api/Client/list/clients`, `POST /api/Document/list` | Pull only changes | Walks the full lists in batches and skips unchanged records by hash |
| 5 | High | Outbound webhooks (`/api/Webhook/subscriptions`, events `product.*`, `client.*`, `document.*`) | Real-time SalenGo → WooCommerce | Recurring pull (default 15 min) |
| 6 | Medium | `external_reference_id` on catalog items and documents, with lookup | Robust links when SKU/order number change | Order number stored in `general.ponumber`, `general.source = "woocommerce"` |
| 7 | Medium | `PATCH /api/Document/status` for one document | Mirror order status | `POST /api/Document/list/action` with `STATUS_VOID` and one id |

Also to check on the SalenGo side: `POST /api/Document/create` refuses issue dates in the past when the company setting forbids it, and invoices for clients flagged "end of month billing" return `validation_required`. The plugin leaves `dateissue` empty (today) for that reason.
