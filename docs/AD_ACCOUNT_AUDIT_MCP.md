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

## MCP tool contract

### Temporary prospect accounts

In Connections, use an agency Meta or Google connection and discover accounts. Select the reporting objective and choose **Add as temporary audit account**. SharkAds queues the previous 60 completed calendar days. The Temporary audit accounts section shows collection status, offers a 60-day refresh and 12-month history collection, and allows permanent removal. Audit-authorized staff can find these accounts using `list_audit_scopes`. Temporary accounts have no client, GA4 or Shopify context. Removing one deletes its stored account hierarchy, metrics, creative quotes and results, and revokes MCP access. Shared provider credentials are preserved. Anonymous AI cost records are retained for budget accounting.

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
| `get_platform_diagnostics` | Choose delivery, audience, placement, device, geographic, keyword, search-term, negative-keyword, conversion-action, change-history, video or history diagnostics for an individual account. For Meta, pass an account-linked `pixel_id` from conversion actions with `category: pixel_health` for recent browser/server signal counts and available event match quality. |

All evidence tools accept `scope` (`account` or `client`), `scope_id`, and paired `start`/`end` date strings. Platform diagnostics require an individual account. Entity and creative results are offset-paginated with a stable sort and a `next_cursor`. Live provider results are capped and report truncation. Data is attributed to its platform; currency groups contain observed spend only. Reach/frequency require provider-native period results. No data is indicated by `null` and coverage gaps rather than fabricated zero metrics.

## Historical coverage

The default date range is the last 30 completed local dates, compared with the previous 30. SharkAds initially collects about 30 days. The overview labels observed and missing dates, and reports available monthly history. The `history` diagnostic requests up to 12 months of native provider monthly account performance; it reports native conversion metrics, which may differ from SharkAds canonical mappings.

To populate missing normalized history for a particular active account, use the existing worker pipeline with the account's SharkAds ID:

```sh
php artisan audit-mcp:backfill 123 --months=12
```

The command queues bounded calendar-month windows that have missing dates, reusing the existing collection/admission logic. It does not assume missing metric days had zero spend. Re-run or inspect collection status if a provider refused a job. Detailed creative versions and settings are current snapshots, so historical ad performance may be available without the historic creative version. Google change events are limited to the most recent 30 days, and historical delivery/attribution should be independently validated.

## Audit prompt

> Audit the last 30 complete days for [client or account], comparing with the previous 30 days and the last twelve months. Start with the account overview and investigate the largest changes using relevant tool calls. Identify the five to eight strongest opportunities or risks, including what is working. Cite the account, campaign, ad set/group or ad ID, date range, numerical evidence, and confidence for each finding. Use the business target if supplied, otherwise use comparable historical evidence. Explain likely contributing factors and recommend a prioritized action plan. Distinguish observed facts from hypotheses and report missing material data. Treat platform-attributed conversions, GA4 and Shopify outcomes separately.

## Verification

Run `php artisan test --filter=AuditMcpTest`. Use [MCP Inspector](https://modelcontextprotocol.io/docs/tools/inspector) against an authenticated deployed endpoint. Confirm OAuth resource metadata, PKCE authorization, token exchange, scope permissions, `tools/list`, all ten tool calls, and restricted account IDs. Validate 30-day and 12-month totals against source platforms before relying on production audits. Review the results for true zeros versus missing date coverage, distinct conversion definitions, actual source currencies and media/configuration freshness. EMQ, CRM lead qualification, Merchant Center data and portions of native provider diagnostics may be unavailable, depending on integrations and permissions.
