# SalenGo API calls used by the sync

The calls the sync was missing are added in [SalenGo-2025#10](https://github.com/Salengo-com/SalenGo-2025/pull/10). Until that is deployed, the plugin detects a missing endpoint (404 with no body), remembers it for a day and uses the fallback.

| Need | New endpoint (SalenGo-2025#10) | Fallback on older SalenGo servers |
| --- | --- | --- |
| Read stock | `GET api/Stock/level?product_id=` | `stock.stock_level` from `GET api/Catalog/product` |
| Write stock | `POST api/Stock/level` `{ product_id, quantity, notes }` (absolute quantity) | Stock is not written |
| Product by SKU | `GET api/Catalog/product/by-reference?reference=` | `product/reference_available`, then search `GET api/Catalog/products?query=` |
| Client by Woo ID | `GET api/Client/by-external?external_reference_id=wc:<id>` | — |
| Client by e-mail | `GET api/Client/by-email?email=` | Search `GET api/Client/list/clients` (it does not search e-mails, so matches are rare) |
| Changed products | `GET api/Catalog/products/sync?updated_since=` | Walk the whole catalog, 100 per run |
| Changed clients | `GET api/Client/sync?updated_since=` | Walk all clients, 30 per run |
| New documents | `GET api/Document/sync?type=&created_since=` | Walk `POST api/Document/list` |
| Void a document | `PATCH api/Document/status` `{ document_id, status }` | `POST api/Document/list/action` `STATUS_VOID` |

## Still missing

| Need | Why it is not in #10 | Plugin behaviour |
| --- | --- | --- |
| Outbound webhooks (`product.*`, `client.*`, `document.*`) | Needs a subscriptions table and a dispatcher | Recurring pull (default every 15 min) |
| `external_reference_id` on products and documents | Needs a schema change | SKU for products; `general.ponumber` + `general.source = "woocommerce"` for documents |
| `updated_at` on `dbo.Documents` | Needs a schema change | Status of linked documents is re-read one by one (50 per run) |

Also on the SalenGo side: `POST api/Document/create` refuses issue dates in the past when the company setting forbids it, and invoices for clients flagged "end of month billing" return `validation_required`. The plugin leaves `dateissue` empty (today) for that reason.
