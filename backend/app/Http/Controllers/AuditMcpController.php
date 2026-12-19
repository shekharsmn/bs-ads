<?php

namespace App\Http\Controllers;

use App\Services\AuditMcp\AuditEvidenceService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AuditMcpController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    public function __invoke(Request $request, AuditMcpOAuthController $oauth, AuditEvidenceService $evidence)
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
            return $this->result($id, ['protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0], 'capabilities' => ['tools' => ['listChanged' => false]], 'serverInfo' => ['name' => 'sharkads-account-audit', 'version' => '1.0.0'], 'instructions' => 'Read-only advertising audit. Begin by resolving client/account IDs and retrieving the overview; follow with targeted evidence. Prioritize five to eight quantified findings, including winning and wasteful creatives and actionable priorities. Use actual benchmarks and attribution, disclose missing coverage, and distinguish hypotheses from observed facts.']);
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
            $output = $name === 'list_audit_scopes' ? $evidence->scopes($user, $arguments) : $evidence->read($user, $name, $arguments);
            $text = json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => $text]], 'structuredContent' => $output, 'isError' => false]);
        } catch (ValidationException $exception) {
            return $this->toolError($id, implode(' ', collect($exception->errors())->flatten()->all()));
        } catch (HttpExceptionInterface $exception) {
            return $this->toolError($id, in_array($exception->getStatusCode(), [403, 404], true) ? 'The requested scope or entity is unavailable to this user.' : 'Unable to retrieve audit evidence.');
        } catch (Throwable $exception) {
            return $this->toolError($id, 'Unable to retrieve audit evidence. Try a narrower range or check source availability.');
        }
    }

    private function tools(): array
    {
        $date = ['type' => 'string', 'format' => 'date', 'description' => 'Calendar date YYYY-MM-DD.'];
        $id = ['type' => 'integer', 'minimum' => 1];
        $page = ['cursor' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]];
        $scope = ['scope' => ['type' => 'string', 'enum' => ['account', 'client']], 'scope_id' => $id, 'start' => $date, 'end' => $date];
        $filters = ['parent_id' => $id, 'entity_ids' => ['type' => 'array', 'items' => $id, 'maxItems' => 100], 'status' => ['type' => 'string'], 'objective' => ['type' => 'string'], 'sort' => ['type' => 'string', 'enum' => ['spend', 'conversions', 'leads', 'purchases', 'conversion_value']]] + $page;
        $business = ['type' => 'object', 'properties' => ['objective' => ['type' => 'string'], 'persona' => ['type' => 'string'], 'target_cpa' => ['type' => 'number', 'minimum' => 0], 'target_cpl' => ['type' => 'number', 'minimum' => 0], 'target_roas' => ['type' => 'number', 'minimum' => 0], 'aov' => ['type' => 'number', 'minimum' => 0], 'qualified_leads' => ['type' => 'number', 'minimum' => 0], 'actual_sales' => ['type' => 'number', 'minimum' => 0]], 'additionalProperties' => false];
        $tools = [
            ['list_audit_scopes', 'Find accessible clients and advertising accounts by name. Use the returned numeric IDs in audit tools.', ['search' => ['type' => 'string'], 'platform' => ['type' => 'string', 'enum' => ['meta', 'google']]] + $page, []],
            ['get_audit_overview', 'Get account-level goals, spend, conversion metrics, current and comparison periods and monthly historical trends up to twelve months. Returns per-account values for clients. Default range is 30 completed days.', $scope + ['comparison_start' => $date, 'comparison_end' => $date, 'grain' => ['type' => 'string', 'enum' => ['day', 'week', 'month']], 'business_context' => $business], ['scope', 'scope_id']],
            ['get_entity_performance', 'Rank campaign, ad set/ad group or ad performance by spend or conversions, including paused entities with recorded spend. Use parent_id for specific drilldowns.', $scope + ['level' => ['type' => 'string', 'enum' => ['campaign', 'ad_group', 'ad']]] + $filters, ['scope', 'scope_id']],
            ['get_tracking_and_funnel', 'Inspect conversion mappings, attributed funnel stages, provider tracking and conversion goals, and separate client GA4 and commerce outcomes.', $scope, ['scope', 'scope_id']],
            ['get_creative_performance', 'Inspect ad-level performance, creative copy, format and available media metadata. Compare winners and losers using business goals. Use creative_video platform diagnostics for Meta retention.', $scope + ['media_type' => ['type' => 'string', 'enum' => ['image', 'video', 'carousel', 'text']]] + $filters, ['scope', 'scope_id']],
            ['get_platform_diagnostics', 'Retrieve live native platform evidence for one account. Meta pixel_health accepts a pixel_id from conversion_actions to inspect browser/server signal volume and available event match quality. Other categories cover delivery, targeting, search queries, keywords, negatives, change history, video metrics and monthly history.', $scope + ['category' => ['type' => 'string', 'enum' => ['delivery', 'audience', 'placement', 'device', 'geo', 'search_terms', 'keywords', 'negatives', 'conversion_actions', 'pixel_health', 'change_history', 'creative_video', 'history']], 'campaign_id' => $id, 'pixel_id' => ['type' => 'string', 'pattern' => '^[0-9]{1,32}$'], 'limit' => $page['limit']], ['scope', 'scope_id', 'category']],
        ];

        return array_map(fn ($tool) => ['name' => $tool[0], 'description' => $tool[1], 'inputSchema' => ['type' => 'object', 'properties' => $tool[2], 'required' => $tool[3], 'additionalProperties' => false], 'annotations' => ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true]], $tools);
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
