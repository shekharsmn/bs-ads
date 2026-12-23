<?php

namespace App\Http\Controllers;

use App\Services\AuditMcp\AuditEvidenceService;
use App\Services\AuditMcp\CreativeAssetMedia;
use App\Services\AuditMcp\GeminiCreativeAudit;
use App\Services\AuditMcp\GoogleAuditReports;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AuditMcpController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __invoke(Request $request, AuditMcpOAuthController $oauth, AuditEvidenceService $evidence, CreativeAssetMedia $media, GeminiCreativeAudit $gemini)
    {
        abort_unless(AuditMcpOAuthController::enabled(), 404);
        $origin = $request->header('Origin');
        if ($origin && ! in_array($origin, [config('audit_mcp.issuer'), 'https://chatgpt.com'], true)) return response('', 403);
        $user = $oauth->user($request);
        if (! $user) {
            return response()->json(['error' => 'invalid_token'], 401)->header('WWW-Authenticate', 'Bearer resource_metadata="'.config('audit_mcp.issuer').'/.well-known/oauth-protected-resource/mcp", scope="'.AuditMcpOAuthController::SCOPE.'"');
        }
        if (! $request->isMethod('POST')) return response('', 405)->header('Allow', 'POST');
        if (! $request->isJson() || strlen($request->getContent()) > 65536) return response()->json(['error' => 'Expected bounded JSON request.'], 400);
        $rpc = json_decode($request->getContent(), true);
        if (! is_array($rpc) || ($rpc['jsonrpc'] ?? null) !== '2.0' || ! is_string($rpc['method'] ?? null)) return $this->error(null, -32600, 'Invalid JSON-RPC request.');
        $id = $rpc['id'] ?? null;
        if (! array_key_exists('id', $rpc)) return response('', 202);
        if (! is_int($id) && ! is_string($id)) return $this->error(null, -32600, 'Invalid request ID.');
        $params = $rpc['params'] ?? [];
        if (! is_array($params)) return $this->error($id, -32602, 'Invalid parameters.');
        $method = $rpc['method'];
        if ($method === 'initialize') {
            $requested = $params['protocolVersion'] ?? null;
            return $this->result($id, ['protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0], 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'sharkads-account-audit', 'version' => '1.1.0'], 'instructions' => 'Advertising audit with read-only account tools and optional paid Gemini video analysis. Always present each new Gemini quote and wait for explicit user approval in the connected MCP client before calling the paid tool. Begin by resolving client/account IDs and retrieving the overview. For temporary accounts, request only the needed dates and grain, wait for collection using get_audit_collection_status, then repeat the original read to retrieve results. Start with account and campaign summaries, use campaign_selection and selection to drill down via parent_id only for material high- or low-performing campaigns, and request creative analysis only for selected ads. Do not request every diagnostic for temporary accounts. For a comprehensive permanent-client Google Ads audit, call get_platform_diagnostics with category comprehensive for the same scope and dates, and automatically follow every next_cursor as diagnostic_cursor until null; this retrieves the relevant native reports for all Google accounts in scope. Use report_manifest and report_outcomes to identify missing evidence. For targeted evidence use get_platform_diagnostics category batch with report_names (up to six reports for one account) to reduce per-call confirmations, then continue only the reports needing more rows. For PMax campaigns request pmax_audience_signals and pmax_search_themes using provider_campaign_id when auditing specific campaigns. Follow all continuation cursors. If a broader report is unavailable, retry the individual report and narrow to the affected campaign or asset group before concluding the evidence is inaccessible. For unresolved audience definitions use audience_definitions with provider_audience_id from the linked resource name. Retrieve entity performance and targeted diagnostics as needed. Prioritize five to eight quantified findings, including winning and wasteful creatives and actionable priorities. Use actual benchmarks and attribution, disclose missing coverage, and distinguish hypotheses from observed facts.']);
        }
        if ($method === 'ping') return $this->result($id, (object) []);
        if ($method === 'tools/list') return $this->result($id, ['tools' => $this->tools()]);
        if ($method !== 'tools/call') return $this->error($id, -32601, 'Method not found.');
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        $tools = collect($this->tools())->keyBy('name');
        if (! is_string($name) || ! $tools->has($name) || ! is_array($arguments)) return $this->error($id, -32602, 'Unknown tool or invalid arguments.');
        $properties = $tools->get($name)['inputSchema']['properties'];
        if (array_diff_key($arguments, $properties)) return $this->toolError($id, 'Unexpected tool input fields.');
        try {
            $blocks = [];
            if ($name === 'get_creative_media') {
                $result = $media->evidence($user, $arguments);
                $output = $result['payload'];
                $blocks = $result['content'];
            } else {
                $output = match ($name) {
                    'list_audit_scopes' => $evidence->scopes($user, $arguments),
                    'estimate_gemini_creative_analysis' => $gemini->estimate($user, $arguments),
                    'run_gemini_creative_analysis' => $gemini->execute($user, $arguments),
                    'get_gemini_creative_analysis' => $gemini->status($user, $arguments),
                    'get_audit_collection_status' => $this->collectionStatus($user, $arguments),
                    default => $evidence->read($user, $name, $arguments),
                };
            }
            $text = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => $text], ...$blocks], 'structuredContent' => $output, 'isError' => false]);
        } catch (ValidationException $exception) {
            return $this->toolError($id, implode(' ', collect($exception->errors())->flatten()->all()));
        } catch (HttpExceptionInterface $exception) {
            return $this->toolError($id, match ($exception->getStatusCode()) {
                403, 404 => 'The requested scope or entity is unavailable to this user.',
                422 => $exception->getMessage(),
                default => 'Unable to retrieve audit evidence.',
            });
        } catch (Throwable $exception) {
            return $this->toolError($id, 'Unable to retrieve audit evidence. Try a narrower range or check source availability.');
        }
    }

    private function collectionStatus($user, array $arguments): array
    {
        $data = \Illuminate\Support\Facades\Validator::make($arguments, ['account_id' => 'required|integer|min:1', 'request_id' => 'required|integer|min:1'])->validate();
        $account = \App\Services\AuditMcp\AuditAccountAccess::authorize($user, $data['account_id']);
        abort_unless($account->temporary, 404);
        $request = \Illuminate\Support\Facades\DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->find($data['request_id']);
        abort_unless($request, 404);
        return app(\App\Services\AuditMcp\TemporaryAuditRequests::class)->status($request);
    }
    private function tools(): array
    {
        $date = ['type' => 'string', 'format' => 'date', 'description' => 'Calendar date YYYY-MM-DD.'];
        $id = ['type' => 'integer', 'minimum' => 1];
        $index = ['type' => 'integer', 'minimum' => 0];
        $quote = ['type' => 'string', 'format' => 'uuid'];
        $page = ['cursor' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]];
        $scope = ['scope' => ['type' => 'string', 'enum' => ['account', 'client']], 'scope_id' => $id, 'start' => $date, 'end' => $date];
        $filters = ['parent_id' => $id, 'entity_ids' => ['type' => 'array', 'items' => $id, 'maxItems' => 100], 'status' => ['type' => 'string'], 'objective' => ['type' => 'string'], 'sort' => ['type' => 'string', 'enum' => ['spend', 'conversions', 'leads', 'purchases', 'conversion_value']]] + $page;
        $business = ['type' => 'object', 'properties' => ['objective' => ['type' => 'string'], 'persona' => ['type' => 'string'], 'target_cpa' => ['type' => 'number', 'minimum' => 0], 'target_cpl' => ['type' => 'number', 'minimum' => 0], 'target_roas' => ['type' => 'number', 'minimum' => 0], 'aov' => ['type' => 'number', 'minimum' => 0], 'qualified_leads' => ['type' => 'number', 'minimum' => 0], 'actual_sales' => ['type' => 'number', 'minimum' => 0]], 'additionalProperties' => false];
        $tools = [
            ['get_creative_media', 'Retrieve actual static images or video frames and available audio using ad IDs and media indexes from creative performance. Report actual coverage.', ['account_id' => $id, 'ad_id' => $id, 'media_indexes' => ['type' => 'array', 'items' => $index, 'minItems' => 1, 'maxItems' => 3]], ['account_id', 'ad_id', 'media_indexes']],
            ['estimate_gemini_creative_analysis', 'Free estimate for up to five selected images or full videos per batch. Cached identical verified content has zero estimated inference cost. Present cost and assets and wait for explicit approval for each quote. No Gemini inference is performed.', ['account_id' => $id, 'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => ['type' => 'object', 'properties' => ['ad_id' => $id, 'media_index' => $index, 'media_indexes' => ['type' => 'array', 'items' => $index, 'minItems' => 2, 'maxItems' => 10]], 'required' => ['ad_id', 'media_index'], 'additionalProperties' => false]]], ['account_id', 'items']],
            ['run_gemini_creative_analysis', 'Start paid Gemini video analysis only after the user explicitly confirms the cost for this exact quote in the connected MCP client. Same quote is idempotent. Poll get_gemini_creative_analysis for results.', ['quote_id' => $quote, 'confirmed' => ['type' => 'boolean', 'enum' => [true]]], ['quote_id', 'confirmed']],
            ['get_gemini_creative_analysis', 'Read approved Gemini video analysis status, findings and estimated billed cost. Does not start inference.', ['quote_id' => $quote], ['quote_id']],
            ['list_audit_scopes', 'Find accessible clients and advertising accounts by name. Use the returned numeric IDs in audit tools.', ['search' => ['type' => 'string'], 'platform' => ['type' => 'string', 'enum' => ['meta', 'google']]] + $page, []],
            ['get_audit_overview', 'Get account-level goals, spend, conversion metrics, current and comparison periods and monthly historical trends up to twelve months. Returns per-account values for clients. Default range is 30 completed days.', $scope + ['comparison_start' => $date, 'comparison_end' => $date, 'grain' => ['type' => 'string', 'enum' => ['day', 'week', 'month']], 'business_context' => $business, 'retry' => ['type' => 'boolean']], ['scope', 'scope_id']],
            ['get_entity_performance', 'Rank campaign, ad set/ad group or ad performance by spend or conversions, including paused entities with recorded spend. Use parent_id for specific drilldowns.', $scope + ['level' => ['type' => 'string', 'enum' => ['campaign', 'ad_group', 'ad']], 'comparison_start' => $date, 'comparison_end' => $date, 'grain' => ['type' => 'string', 'enum' => ['period', 'day', 'month']], 'business_context' => $business, 'retry' => ['type' => 'boolean']] + $filters, ['scope', 'scope_id']],
            ['get_audit_collection_status', 'Check a temporary account evidence request. When complete, repeat the original evidence read; do not start another request while this is pending.', ['account_id' => $id, 'request_id' => $id], ['account_id', 'request_id']],
            ['get_tracking_and_funnel', 'Inspect conversion mappings, attributed funnel stages, provider tracking and conversion goals, and separate client GA4 and commerce outcomes.', $scope, ['scope', 'scope_id']],
            ['get_creative_performance', 'Inspect ad-level performance and creative metadata. Set shortlist=true to screen all spend-bearing ads and return up to 40 objective-specific creative candidates with current/prior signals. Use native platform diagnostics for exact period reach and frequency.', $scope + ['media_type' => ['type' => 'string', 'enum' => ['image', 'video', 'carousel', 'text']], 'shortlist' => ['type' => 'boolean'], 'comparison_start' => $date, 'comparison_end' => $date, 'grain' => ['type' => 'string', 'enum' => ['period', 'day', 'month']], 'business_context' => $business, 'retry' => ['type' => 'boolean']] + $filters, ['scope', 'scope_id']],
            ['get_platform_diagnostics', 'Retrieve native platform evidence. For comprehensive permanent-client Google Ads audits use category comprehensive; for temporary accounts choose targeted reports relevant to the audit (account or client scope), then automatically pass each next_cursor as diagnostic_cursor with the original dates and filters until null. Reports include PMax themes and audience signals, assets, search queries and channels, Demand Gen targeting/video, Search keywords and AI Max, products, conversion goals, placements, bidding and other diagnostics. For a specific report choose category google_report and report. For several targeted diagnostics use category batch with report_names (up to six Google report names or Meta diagnostic categories for one account). Individual reports include their own continuation cursors, and remaining_report_names identifies work not yet started. Use native provider_campaign_id or provider_asset_group_id for targeted PMax audience signals and themes. Signal reports include linked audience definitions where accessible. Use provider_audience_id with audience_definitions to resolve a specific audience. Retry unavailable reports using a narrower scope. Other categories are individual-account diagnostics; Meta pixel_health accepts an account-linked pixel_id.', $scope + ['category' => ['type' => 'string', 'enum' => ['delivery', 'audience', 'placement', 'device', 'geo', 'search_terms', 'keywords', 'negatives', 'conversion_actions', 'pixel_health', 'change_history', 'creative_video', 'history', 'comprehensive', 'google_report', 'period_reach', 'batch']], 'reach_level' => ['type' => 'string', 'enum' => ['account', 'campaign', 'ad_group', 'ad']], 'entity_ids' => ['type' => 'array', 'items' => $id, 'maxItems' => 100], 'report' => ['type' => 'string', 'enum' => array_keys(GoogleAuditReports::reports())], 'report_names' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 6, 'uniqueItems' => true, 'description' => 'For category batch, list Google native report names or Meta diagnostic categories for this account.'],  'diagnostic_cursor' => ['type' => 'string', 'description' => 'Opaque next_cursor from the preceding comprehensive/google_report call. Repeat the same scope, dates and filters.'], 'campaign_id' => $id, 'provider_campaign_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'], 'provider_ad_group_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'], 'provider_asset_group_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$'], 'provider_audience_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,20}$', 'description' => 'Native audience ID; use with report audience_definitions.'], 'pixel_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,32}$'], 'limit' => $page['limit']], ['scope', 'scope_id', 'category']],
        ];

        return array_map(fn ($tool) => ['name' => $tool[0], 'description' => $tool[1], 'inputSchema' => ['type' => 'object', 'properties' => $tool[2], 'required' => $tool[3], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => $tool[0] !== 'run_gemini_creative_analysis', 'destructiveHint' => $tool[0] === 'run_gemini_creative_analysis', 'idempotentHint' => true, 'openWorldHint' => true]], $tools);
    }

    private function toolError(int|string $id, string $message)
    {
        return $this->result($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => $message]]]);
    }

    private function result(int|string $id, mixed $result)
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result])->header('Cache-Control', 'no-store');
    }

    private function error(int|string|null $id, int $code, string $message)
    {
        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]])->header('Cache-Control', 'no-store');
    }
}
