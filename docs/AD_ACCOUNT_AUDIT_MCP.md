# SharkAds audit MCP

The server exposes six read-only evidence tools for Meta and Google Ads. The LLM uses the data to compose an audit. No ad changes or report-generation jobs are exposed.

## Deployment and connection

The HTTPS endpoint is `/mcp` on the existing SharkAds host. The Nginx configuration routes the MCP and OAuth discovery paths to Laravel. Deploy the backend and web configuration together using the existing deployment process.

Set these values in the deployed backend environment and rebuild its configuration cache through your normal deployment process:

```dotenv
AUDIT_MCP_ENABLED=true
AUDIT_MCP_ISSUER=https://sharkads.brandshark.in
AUDIT_MCP_CLIENT_ID=sharkads-chatgpt
AUDIT_MCP_CLIENT_SECRET=<random unique secret>
AUDIT_MCP_REDIRECT_URIS=https://chatgpt.com/connector_platform_oauth_redirect
AUDIT_MCP_PROVIDER_READS=true
```

Generate the client secret with a cryptographically secure generator and retain it in the deployment secret store. The resource identifier is the issuer plus `/mcp`. Do not use a trailing slash in the URL. Use shared persistent cache storage (database or Redis); tokens and authorization codes rely on its TTLs and atomic locks. The MCP token is tied to the selected resource and the user's existing SharkAds role and client access. Only staff with permission to run performance audits can link; client portal users cannot link to this server. Sign-in uses existing workspace SSO.

Verify discovery (no token required):

```sh
curl -fsS https://sharkads.brandshark.in/.well-known/oauth-protected-resource/mcp
curl -fsS https://sharkads.brandshark.in/.well-known/oauth-authorization-server
```

The MCP endpoint must return a 401 with the resource metadata challenge when called without a token. With authorization, its Streamable HTTP endpoint accepts `initialize`, `ping`, `tools/list` and `tools/call`.

In ChatGPT, go to [Plugins](https://chatgpt.com/plugins), select **+**, and choose **Add custom MCP server**. Enter the name `SharkAds Audit`, the URL `https://sharkads.brandshark.in/mcp`, and OAuth using the predefined client ID and secret above. Check the redirect URI shown by ChatGPT against the deployed exact allowlist; if it differs, add the exact URI before connecting. Create the plugin, review the ten tools, including the optional paid Gemini tool, and authorize with work SSO and the consent screen. Workspace custom MCP permissions apply. For local testing, use a secure HTTPS tunnel and the tunnel's issuer/redirect settings.

References: [OpenAI MCP authentication](https://developers.openai.com/plugins/build/auth) and [Connecting and testing MCP servers in ChatGPT](https://developers.openai.com/plugins/deploy/connect-chatgpt).

### Connecting Gemini

Use the same MCP URL, configured OAuth client ID and secret. Append the exact callback URI displayed by Gemini to `AUDIT_MCP_REDIRECT_URIS`, preserving the existing ChatGPT callback. For example:

```dotenv
AUDIT_MCP_REDIRECT_URIS=https://chatgpt.com/connector_platform_oauth_redirect,https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-<your-connector-id>
```

Replace the example callback with the full URI from your Gemini authorization request. Do not allow an entire callback domain or wildcard. Rebuild Laravel's configuration cache after changing the deployed environment, then start a new connection in Gemini. The authorization endpoint accepts opaque OAuth state values up to 4,096 characters and returns the same state to the registered callback. Verify consent, code exchange and tool discovery in Gemini before relying on the integration.

Gemini controls tool confirmations. In Gemini, open **Customize > Connectors > SharkAds Account Audit > App actions** to review read-only actions and their permission preferences. When offered, **Allow for this chat** applies to the current thread. **Always allow** can be selected for individual read actions if desired. Gemini may still show a confirmation based on its safeguards. Refresh the connector's tool schema after server updates (Developer Mode > Tool Schemas > Sync schema). All diagnostic actions declare `readOnlyHint: true`; the paid creative analysis action remains separately confirmed. See [Gemini app permissions](https://support.google.com/gemini/answer/18766567) and [Gemini MCP safety annotations](https://developers.google.com/connected-apps/mcp/dev-mode).

## MCP tool contract

### Temporary prospect accounts

In Connections, discover accounts using an agency Meta or Google connection. Choose the reporting objective and **Add temporary**. SharkAds initially requests 30 completed calendar days of daily account metrics and period campaign summaries. Select **View data** to inspect coverage, request a period and level, drill into selected entities, or retry failed requests. Temporary accounts refresh only when an audit or user-requested data view needs fresh evidence.

Audit-authorized staff can find accounts using `list_audit_scopes`. For temporary accounts, use `get_audit_overview` for the relevant dates. Long ranges return monthly account and campaign evidence. Inspect `campaign_selection` and request relevant entity performance using `parent_id` or `entity_ids`; use `get_creative_performance` for selected creative candidates. If a response contains `collection_requests`, use `get_audit_collection_status` with the returned account and request IDs, then repeat the original evidence read when complete. Existing verified data is reused when available. Paid Gemini analysis still requires approval of the quote.

Temporary accounts have no client, GA4 or Shopify context. Removing one deletes its stored account hierarchy, metrics, scoped evidence requests, creative quotes and results, and revokes MCP access. Shared provider credentials are preserved. Anonymous AI cost records are retained for budget accounting.

### Creative media and Gemini

`get_creative_performance` returns indexed media metadata. Pass the returned account ID, ad ID and up to three media indexes to `get_creative_media` to retrieve available static images, carousel cards, timestamped video frames and an audio sample. Public YouTube assets expose their playback URL and thumbnail. Provider permissions, unavailable source files and media size/duration limits can reduce coverage.

For deeper video analysis, enable a supported Gemini video model with current numeric input/output prices in AI Model Settings and configure the existing Gemini API key. `estimate_gemini_creative_analysis` takes an account ID and up to five selected ad/media-index pairs and produces a 15-minute USD quote. It makes no Gemini inference request. ChatGPT must display the quote and request explicit confirmation for that specific estimate before calling `run_gemini_creative_analysis` with the quote ID and confirmed=true. The paid tool is non-read-only and requests host approval. The server checks quote ownership, expiry, asset and model changes, and prevents duplicate runs. The host and model handle the interactive confirmation itself.

Call `get_gemini_creative_analysis` to check progress and retrieve findings, token usage and estimated billed cost. Supported downloadable videos are limited to 50 MB and 180 seconds. Eligible public YouTube references use Gemini's native video input, capped at 180 seconds. Costs are approximate and provider results depend on availability. Ensure the existing collection and ad-library-analysis workers, scheduler and FFmpeg are running. After deploying the migration, refresh the existing ChatGPT app's tools so these four new tools are discoverable.

| Tool | Use |
| --- | --- |
| `list_audit_scopes` | Search accessible clients and accounts, get scope IDs, account currency and configured goals. |
| `get_audit_overview` | Get account totals, equal prior comparison by default, week/day/month series and up to 12 months of stored monthly history. Supply optional `business_context` with CPA/CPL/ROAS targets, AOV, qualified leads, sales and persona. |
| `get_entity_performance` | Rank the campaign, ad group/ad set or ad hierarchy using date range, parent/entity, objective and status filters. Spend-bearing paused entities remain visible. |
| `get_tracking_and_funnel` | Retrieve canonical conversion mappings, native tracking/config where available, platform funnel stages, and separate client-wide GA4 and Shopify outcomes. |
| `get_creative_performance` | Retrieve ad performance, creative copy, format and available media references; use platform diagnostics for video retention. |
| `get_platform_diagnostics` | Use `category: comprehensive` for automatic Google Ads audit report selection across an account or client, or `category: google_report` plus a report name for an individual native report. Other categories cover delivery, audience, placement, device, geographic, keyword, search-term, negative-keyword, conversion-action, change-history, video or history diagnostics for an individual account. For Meta, pass an account-linked `pixel_id` from conversion actions with `category: pixel_health` for recent browser/server signal counts and available event match quality. |

All evidence tools accept `scope` (`account` or `client`), `scope_id`, and paired `start`/`end` date strings. Comprehensive Google diagnostics support both scopes; legacy platform categories require an individual account. Entity and creative results are offset-paginated with a stable sort and a `next_cursor`. Native Google report results use opaque provider-backed continuations. Data is attributed to its platform; currency groups contain observed spend only. Reach/frequency require provider-native period results. No data is indicated by `null` and coverage gaps rather than fabricated zero metrics.

### Comprehensive Google Ads audits

Start with the normal synced overview, then call `get_platform_diagnostics` with `category: comprehensive`, the same account or client scope, and the same date range. The service uses live campaign inventory to choose applicable native report families and retrieves bounded batches. Repeat the call with the returned `next_cursor` as `diagnostic_cursor` until it is null, preserving scope, dates and filters. This is part of the server's MCP initialization instructions so the auditor automatically retrieves the available evidence.

For targeted diagnostics, use `category: batch` with `report_names` (up to six native Google report names or Meta diagnostic categories for one account). For example, `['pmax_search_themes', 'pmax_audience_signals', 'pmax_asset_performance', 'shopping_products']` for a selected PMax campaign. For Meta, use categories such as `['placement', 'audience', 'delivery']`. This groups several read actions into one MCP call. Each Google report returns its own continuation cursor when more records are available. Continue it using `category: google_report` with the original report name, dates and filters. `remaining_report_names` lists reports that could not start within the batch's time budget.

Native Google diagnostics use the REST Search endpoint with Google Ads' fixed pages of up to 10,000 rows. The server returns and caches only the requested slice, avoids large protobuf allocations in web workers, and preserves the native page token and offset. Search-term matched-keyword detail, placement group detail and Merchant Center feed/country breakdowns are separate reports so unsupported optional dimensions cannot block the main evidence. The core product, placement and search-term reports can fall back to their supported essential fields if Google rejects the full query, and report the omitted fields and safe Google error codes.

| Area | Native evidence |
| --- | --- |
| Performance Max | Asset groups, current search themes and approval, audience signals and definitions, asset strength and coverage, asset and channel performance, top combinations, queries and search categories, placements, listing groups and URL automation. |
| Demand Gen | Channel controls, audience criteria and definitions, creative formats, channel performance, video engagement, reach/frequency, placements and products when applicable. |
| Search | Keywords and quality score components, historical quality score, search terms and match sources, negatives and shared lists, RSA assets, AI Max, impression share and lost impression share. |
| Shopping, Display, Video and other types | Applicable targeting, creatives, campaign performance, placements, product reporting and product eligibility when available. |
| Account-wide | Tracking and conversion goals, budgets and bidding targets, campaign and ad group settings, assets, demographics, geography, devices, schedule, landing pages, recommendations, change history and conversion attribution. |

For a specific Performance Max campaign, request `google_report` with `report: pmax_audience_signals` and `provider_campaign_id` (or `provider_asset_group_id`). Signal rows include campaign and asset group names and statuses, plus the linked audience definitions with demographic dimensions, segment references and exclusions when available. If a definition could not be resolved, the response retains the observed signal and lists its unresolved resource name. Request `report: audience_definitions` with `provider_audience_id` to look up that audience directly without paging through every audience in the account. For search themes, use the same campaign or asset group filter with `report: pmax_search_themes`. Retry an unavailable broad report at campaign or asset group scope before marking it inaccessible.

`category: google_report` with a `report` name from the tool schema retrieves a single report. The optional `provider_campaign_id`, `provider_ad_group_id`, and `provider_asset_group_id` accept native numeric identifiers for an individual account. An account-level or shared report may not support a particular filter; inspect its `applied_filters`. The `campaign_id` field instead accepts the SharkAds campaign ID. Each request returns a report manifest, completed report outcomes and a continuation when more rows or reports remain. `empty` indicates a successful query with no rows, `unavailable` indicates a provider error or coverage restriction, and `partial` indicates more rows or incomplete coverage. Reports are cached for 15 minutes for regular accounts; temporary account data is not cached. Costs are in currency micros, and asset metrics, audience segments and reach are non-additive across overlapping rows. Current configuration is not a historical snapshot.

Google restricts search term visibility and some demographic, product and placement data. PMax channel reporting begins June 2025 and the API does not expose performance for individual automatically assembled PMax ads. Change history is limited to the most recent 30 days. Report availability depends on campaign types, Google Ads API field compatibility and account permissions. The API reports explicit failures independently so they can be disclosed without dropping the other evidence.

## Historical coverage

The default date range is the last 30 completed local dates, compared with the previous 30. SharkAds initially collects about 30 days. The overview labels observed and missing dates, and reports available monthly history. The `history` diagnostic requests up to 12 months of native provider monthly account performance; it reports native conversion metrics, which may differ from SharkAds canonical mappings.

To populate missing normalized history for a particular active account, use the existing worker pipeline with the account's SharkAds ID:

```sh
php artisan audit-mcp:backfill 123 --months=12
```

The command queues bounded calendar-month windows that have missing dates, reusing the existing collection/admission logic. It does not assume missing metric days had zero spend. Re-run or inspect collection status if a provider refused a job. Detailed creative versions and settings are current snapshots, so historical ad performance may be available without the historic creative version. Google change events are limited to the most recent 30 days, and historical delivery/attribution should be independently validated.

## Large-account Meta pilot

The windowed collector is opt-in while production throughput, Meta field availability and legacy report parity are validated. Apply the new additive database migrations, then set `META_WINDOW_COLLECTION_ENABLED=true` and `META_WINDOW_COLLECTION_ACCOUNTS` to a comma-separated list of SharkAds account IDs. An empty list enables all Meta accounts, so use a nonempty pilot list during validation. Keep the collection and collection-history queues running. Leave the old queue consumer in place until in-flight legacy collection has finished. The scheduler plans eligible account windows hourly, dispatches ready work every minute, and continues dispatching as jobs finish. Google Ads retains its existing collector.

- P0/P1 prioritize the latest 30 completed days, P2 collects the preceding 30, and remaining granular history follows the configured 365/180/90/90-day account/campaign/ad-set/ad policy. Video engagement is collected separately for 60 days after core comparative data; media is retrieved on demand.
- The current seven completed days refresh daily and days 8–28 refresh weekly, with account and connection concurrency limits. An account's `meta_collection_policy` can override `daily_refresh_days`, `weekly_refresh_days` and `creative_monthly_budget` via its existing account settings API.
- Successful fully paginated windows publish snapshots and coverage atomically. Coverage stores verified days, including successful empty days; older existing rows are seeded as observed history and do not count as verified until collected. Rate-limit retries use the connection cooldown and provider error signals. Oversized windows split. Optional `META_COLLECTION_ASYNC_ENABLED=true` enables durable async report IDs for high-density windows after pilot verification.
- `get_audit_overview` now includes `audit_readiness` for pilot accounts and objective-specific comparison values. `get_entity_performance` adds the equal preceding period, objective-specific efficiency-change signals, and scope coverage for campaign, ad-set and ad drilldowns. `coverage.verified_complete`, `verified_days`, `confirmed_empty_dates`, `legacy_observed_dates`, and `unverified_dates` distinguish observed or missing data from verified coverage.
- `get_creative_performance` with `shortlist=true` screens spend-bearing ads across the requested and preceding periods and returns at most 40 candidates with objective-specific evidence and available video metrics. Set `limit` to the desired shortlist size; 30 is the default. `get_platform_diagnostics` with `category=period_reach`, `reach_level=account|campaign|ad_group|ad`, and optional SharkAds `entity_ids` retrieves provider-native reach and frequency for the exact period. Do not aggregate those values across rows.
- `estimate_gemini_creative_analysis` supports actual images, complete downloadable videos and ordered static carousel assets (`media_index` is the first index, optional `media_indexes` lists two to ten image indexes in order). Quotes are bounded to five assets/variants each to keep media retrieval bounded; a 20–40 creative shortlist may use several quotes. Verified unchanged content within an account and model/schema version is reused at zero inference cost. The returned provider model version is recorded when supplied. Bump `AUDIT_MCP_CREATIVE_MODEL_REVISION` if the configured Gemini alias changes underlying models. Mutable unverified YouTube references are excluded from content caching. Every quote still requires explicit approval before paid work; optional quote and monthly account spending ceilings are available in `.env.example`.
- `META_LEGACY_SNAPSHOT_AUDIT_ENABLED=true` enables the legacy snapshot report adapter for verified date ranges. It retains native current configuration checks, makes missing period frequency explicit, uses the deterministic shortlist and reuses approved cached content analysis when available. Incomplete coverage falls back to the existing live evidence path with no new automatic Gemini inference in pilot mode. Leave this flag disabled until report parity is validated.

For storage review, `php artisan performance:prune-history --tiered` reports expired candidate rows for pilot accounts without deleting them. After reviewing the counts, `--tiered --apply` runs bounded pruning and respects recent on-demand retention and active collection windows. The existing 24-month pruning command continues to run for legacy history. Do not enable tiered deletion until historical data preservation and reporting needs have been reviewed.

Validate the pilot with `php artisan test --filter='MetaWindowCollectionTest|CreativeAuditCacheTest|AuditMcpTest|PerformanceHierarchyApiTest'`. Use the operations readiness endpoint and sanitized Meta request logs to measure pages, response bytes, provider usage, queue delays, estimated remaining work and MySQL data/index bytes. Compare actual 30/60-day scope coverage and source-platform totals. Target first recent slice in five minutes, 10k-ad comprehensive coverage within two hours subject to provider availability, p95 dashboard queries within two seconds, evidence retrieval within ten seconds and daily refresh before the next cycle. Those are pilot targets, not established production measurements.

## Audit prompt

> Audit the last 30 complete days for [client or account], comparing with the previous 30 days and the last twelve months. Start with the account overview and investigate the largest changes using relevant tool calls. Identify the five to eight strongest opportunities or risks, including what is working. Cite the account, campaign, ad set/group or ad ID, date range, numerical evidence, and confidence for each finding. Use the business target if supplied, otherwise use comparable historical evidence. Explain likely contributing factors and recommend a prioritized action plan. Distinguish observed facts from hypotheses and report missing material data. Treat platform-attributed conversions, GA4 and Shopify outcomes separately.

## Verification

Run `php artisan test --filter=AuditMcpTest`. Use [MCP Inspector](https://modelcontextprotocol.io/docs/tools/inspector) against an authenticated deployed endpoint. Confirm OAuth resource metadata, PKCE authorization, token exchange, scope permissions, `tools/list`, all ten tool calls, and restricted account IDs. Validate 30-day and 12-month totals against source platforms before relying on production audits. Review the results for true zeros versus missing date coverage, distinct conversion definitions, actual source currencies and media/configuration freshness. EMQ, CRM lead qualification, Merchant Center data and portions of native provider diagnostics may be unavailable, depending on integrations and permissions.
