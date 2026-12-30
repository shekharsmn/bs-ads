# Implementation verification

## Sync performance and connected-state update — 30 December 2026

Local branch: `feature/shopify-sync-performance`. No deployment, Shopify CLI release,
permission change, production URL change, or database migration is included.

- Live read-only baseline: the verified development store
  `sharkads-testing.myshopify.com` has three orders and is linked to agency client 15.
  Recent incremental runs processed three records in 45–48 seconds.
- The previous history pipeline bulk-exported IDs, then read each order, its
  agreements, its sales, and its final revision separately. Every small step
  required a new queue execution.
- Incremental refresh now starts with cursor pagination instead of waiting for a
  bulk export. Historical/reconciliation imports retain the bulk-ID export and
  its cursor fallback. Timestamp search values are quoted; a live comparison
  confirmed Shopify search warnings for the old unquoted syntax.
- A bounded combined query reads order identity, the first five agreements, and
  the first 20 sales per agreement. All remaining agreements/sales are paginated;
  the final source-revision check is retained. The query was executed read-only
  against the development store successfully.
- A worker executes up to 50 checkpointed steps or a 20-second work slice before
  yielding. An individual in-flight operation can extend that slice; the longest
  configured operation is the 60-second export download, below the 90-second job
  timeout when combined with the slice budget. Existing store locking, attempt
  limits, backoff, throttle handling and generation checks remain in place.
- Publishing an order snapshot, counting the record, and advancing its checkpoint
  commit in one transaction. Regression coverage includes checkpoint-write failure,
  changed source revisions, paginated agreements/sales, revocation, and duplicate
  delivery of a completed job.
- A simulated 1,000-order cursor import completes with correct order/sales totals
  and 2,020 mocked API reads. This is correctness/request-count evidence, not a
  measured Shopify network import time. The real 1,000-order benchmark remains
  blocked: the Shopify connector grants `write_orders` but Shopify rejects
  `orderCreate`; that mutation requires offline access. No test orders were created.
  Use separate authorized development-store offline access rather than expanding
  SharkAds' public `read_orders` scope. Shopify documents a five-orders-per-minute
  development-store limit for `orderCreate` (at least 3h20m for 1,000 orders).
- Agency linking is hidden for linked stores and restored when report polling
  confirms unlinking. Successful linking clears the code; failed linking retains
  it. The dashboard adds stage/count information and improves text readability.

Validation: Shopify frontend tests/lint/build passed; desktop/mobile browser
fixtures and link/unlink/progress checks passed. Laravel Shopify regression tests
passed on SQLite and an isolated local MySQL database. The required Graphify
rebuild was attempted; `npx graphify hook-rebuild` fails because the available npm
package exposes no executable. No graph artifacts were changed.

Live release gate: create 1,000 tagged synthetic test orders without customer
notifications, real payments, inventory changes or fulfillment; record cold-history
and subsequent incremental sync durations, reconcile counts/net merchandise sales,
and verify the deployed dashboard on the development store before broad rollout.

Local verification on 4 November 2026:

| Check | Result |
| --- | --- |
| Laravel regression suite | 194 tests, 921 assertions passed |
| Real MySQL 8 migration suite | 4 tests, 118 assertions passed |
| Final fresh MySQL chain after larger encrypted payload columns | 1 test, 106 assertions passed |
| Agency frontend | 77 tests passed; lint and production build passed |
| Shopify frontend | 5 tests passed; lint and production build passed |
| Agency browser fixture | Shopify-only client scenario passed |
| Isolated deployment/recovery suite | 14 tests passed |
| Production Dockerfile checks | Both passed; full release images were not built |

The MySQL fixture was local, restricted to a dedicated test database, and removed after verification. Production and application `.env` files were not changed. No changes were committed or deployed.

## Outstanding release gates

- Configure an authorized Shopify development registration/store and deploy its CLI configuration.
- Verify managed installation, App Bridge, framing, expiring token exchange/refresh, and uninstall against Shopify itself.
- Execute the pinned GraphQL queries against real orders, including large nested histories and financial adjustments. Compare resulting orders and revenue against source records.
- Exercise privacy exports/redaction and custom-to-public replacement on an authorized development store.
- Verify applicable protected-data access; historical order import is limited to 60 days.
- Build and rehearse the actual release images and BS Ads-only production rollout before enabling clients.
- Complete the public listing, reviewer instructions, and approval process.

These remain release gates, not results implied by passing mocked tests. Shopify is enabled by default; actual store access still requires registration, permissions and installation.

The required Graphify rebuild was attempted, but the available `npx graphify hook-rebuild` invocation failed because the package exposed no executable. No graph artifacts were generated.

## XAMPP compatibility follow-up

The existing local database uses MariaDB 10.4 with legacy timestamp defaults. A required sync deadline failed table creation under that configuration. Required sync/link deadlines now use DATETIME, and a forward migration repairs previously created timestamp columns without clearing rows. The pending migrations were successfully resumed on the existing local database; Laravel reports nothing pending. The backend regression suite still passes (194 tests, 921 assertions).

An additional real MySQL regression check with `explicit_defaults_for_timestamp=OFF` passed (1 test, 3 assertions), covering fresh sync-table creation and forward repair. Its disposable database container was removed afterward.

## Development-store reporting follow-up

Shopify verified the isolated testing store as a partner development store. Its imported test order now appears in reporting: 1 order and INR 785.950000 net sales. Test-order inclusion is restricted to Shopify-verified dev stores; real stores continue to exclude test orders. Recent date ranges include today. The backend suite passes 203 tests and 953 assertions. This verifies one live source order, not the complete financial edge-case matrix.

## Connections card and merchant dashboard refresh

Shopify now appears as a compact card within the client Connections tab. Existing commerce URLs resolve to Connections. The merchant dashboard layout was refreshed while preserving reporting, date selection, refresh/reconnect, privacy and disconnect actions. Agency frontend: 81 tests passed. Merchant frontend: 6 tests passed. Both lint and production builds passed. Browser and rendered visual checks were explicitly excluded by the user and were not performed.
