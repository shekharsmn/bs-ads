<?php

namespace App\Services;

use App\Models\AdAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

final class MetaInsightsGateway
{
    private const BASE = 'https://graph.facebook.com/v24.0/';

    public function pages(AdAccount $account, string $scope, string $start, string $end, ?string $reportId = null, string $grain = 'day', array $filters = []): \Generator
    {
        [$url, $params] = $this->insightRequest($account, $scope, $start, $end);
        if ($grain === 'period') unset($params['time_increment']);
        elseif ($grain === 'month') $params['time_increment'] = 'monthly';
        if ($filters) $params['filtering'] = json_encode(array_map(fn ($field, $ids) => ['field' => $field.'.id', 'operator' => 'IN', 'value' => $ids], array_keys($filters), array_values($filters)));
        if ($reportId !== null) {
            if (! preg_match('/^[0-9]+$/', $reportId)) throw new MetaCollectionException('invalid_async_report_id');
            $status = $this->request($account, self::BASE.$reportId, ['fields' => 'async_status,async_percent_completion'])->json('async_status');
            if ($status !== 'Job Completed') {
                if (in_array($status, ['Job Failed', 'Job Skipped'], true)) throw new MetaCollectionException('async_report_failed', true, true);
                throw new MetaCollectionException('async_report_pending', true, false, 30);
            }
            $url = self::BASE.$reportId.'/insights';
            $params = ['limit' => 500];
        }
        $seen = [];
        do {
            $hash = hash('sha256', $url);
            if (isset($seen[$hash])) throw new MetaCollectionException('repeated_paging_cursor', true, true);
            $seen[$hash] = true;
            $response = $this->request($account, $url, $params);
            $data = $response->json('data');
            if (! is_array($data)) throw new MetaCollectionException('invalid_provider_response', true);
            yield ['rows' => $data, 'bytes' => strlen($response->body())];
            $url = $response->json('paging.next');
            $params = [];
        } while ($url);
    }

    public function startAsync(AdAccount $account, string $scope, string $start, string $end): string
    {
        [$url, $params] = $this->insightRequest($account, $scope, $start, $end);
        $reportId = (string) $this->request($account, $url, $params, 'POST')->json('report_run_id');
        if (! preg_match('/^[0-9]+$/', $reportId)) throw new MetaCollectionException('invalid_async_report_id');
        return $reportId;
    }

    private function insightRequest(AdAccount $account, string $scope, string $start, string $end): array
    {
        $level = match ($scope) { 'ad_group' => 'adset', 'video' => 'ad', default => $scope };
        $entityFields = match ($level) {
            'account' => '',
            'campaign' => 'campaign_id,campaign_name,objective,',
            'adset' => 'campaign_id,campaign_name,adset_id,adset_name,objective,',
            'ad' => 'campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,objective,',
        };
        $fields = $scope === 'video'
            ? $entityFields.'date_start,date_stop,actions,video_play_actions,video_thruplay_watched_actions,video_p25_watched_actions,video_p50_watched_actions,video_p75_watched_actions,video_p95_watched_actions,video_p100_watched_actions'
            : $entityFields.'spend,impressions,reach,clicks,inline_link_clicks,actions,action_values,date_start,date_stop';
        $external = str_starts_with($account->external_id, 'act_') ? $account->external_id : 'act_'.$account->external_id;
        $url = self::BASE.$external.'/insights';
        $params = ['level' => $level, 'fields' => $fields, 'time_increment' => 1, 'time_range' => json_encode(['since' => $start, 'until' => $end]), 'use_unified_attribution_setting' => true, 'limit' => 500];
        return [$url, $params];
    }

    public function metadata(AdAccount $account, string $scope, array $ids): array
    {
        $fields = match ($scope) {
            'campaign' => 'id,name,status,effective_status,objective,daily_budget,lifetime_budget',
            'ad_group' => 'id,name,status,effective_status,optimization_goal,daily_budget',
            'ad' => 'id,name,status,effective_status,creative{id,name,object_type,thumbnail_url,image_url,instagram_permalink_url,effective_object_story_id,object_story_spec,asset_feed_spec,url_tags}',
        };
        $result = [];
        foreach (array_chunk(array_values(array_unique($ids)), 20) as $chunk) {
            try {
                $response = $this->request($account, self::BASE, ['ids' => implode(',', $chunk), 'fields' => $fields]);
                foreach ($response->json() ?: [] as $row) {
                    if (is_array($row) && isset($row['id'])) $result[(string) $row['id']] = $row;
                }
            } catch (MetaCollectionException $error) {
                if ($error->retryable) throw $error;
                // Historical entities may no longer be accessible; their metrics remain valid.
            }
        }
        return $result;
    }

    private function request(AdAccount $account, string $url, array $params, string $method = 'GET'): Response
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'graph.facebook.com' || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_PASS)) {
            throw new MetaCollectionException('invalid_paging_url');
        }
        $started = microtime(true);
        try {
            $client = Http::withToken($account->connection->credentials['access_token'])->connectTimeout(10)->timeout(45);
            $response = $method === 'POST' ? $client->asForm()->post($url, $params) : ($params ? $client->get($url, $params) : $client->get($url));
        } catch (ConnectionException) {
            throw new MetaCollectionException('provider_connection', true, true);
        }
        $code = (int) $response->json('error.code');
        $subcode = (int) $response->json('error.error_subcode');
        Log::info('Meta collection request', ['account_id' => $account->id, 'status' => $response->status(), 'provider_code' => $code, 'provider_subcode' => $subcode, 'bytes' => strlen($response->body()), 'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'app_usage' => $response->header('x-app-usage'), 'account_usage' => $response->header('x-ad-account-usage'), 'business_usage' => $response->header('x-business-use-case-usage')]);
        if ($response->successful() && ! $code) return $response;
        $retryAfter = max(0, min(86400, (int) $response->header('Retry-After')));
        $rateLimited = $response->status() === 429 || in_array($code, [4, 17, 32, 613, 80000, 80004], true);
        if ($rateLimited) {
            $retryAfter = max(60, $retryAfter);
            $usage = json_decode((string) $response->header('x-business-use-case-usage'), true);
            foreach (is_array($usage) ? $usage : [] as $limits) {
                if (! is_array($limits)) continue;
                foreach ($limits as $limit) if (is_array($limit)) $retryAfter = max($retryAfter, min(86400, (int) ($limit['estimated_time_to_regain_access'] ?? 0) * 60));
            }
            Cache::put('meta-collection:cooldown:'.$account->platform_connection_id, true, now()->addSeconds($retryAfter));
        }
        $tooLarge = $code === 100 && preg_match('/reduce the amount of data|too much data|response size|request timed out/i', (string) $response->json('error.message'));
        $split = ! $rateLimited && ($response->serverError() || in_array($code, [1, 2, 2635], true) || $tooLarge);
        throw new MetaCollectionException('meta_'.$response->status().'_'.$code.'_'.$subcode, $rateLimited || $split || (bool) $response->json('error.is_transient'), $split, $retryAfter);
    }
}
