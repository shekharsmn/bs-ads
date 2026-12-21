<?php

namespace App\Services\AuditMcp;

use App\Models\AdAccount;
use App\Services\GoogleAdsClientFactory;
use App\Services\GoogleFetchService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class AuditProviderDiagnostics
{
    public function periodReach(AdAccount $account, string $level, array $range, array $externalIds, int $limit): array
    {
        $base = ['account_id' => $account->id, 'period' => $range, 'level' => $level, 'category' => 'period_reach', 'source' => 'provider_api'];
        if ($account->platform->value !== 'meta' || ! config('audit_mcp.provider_reads') || ! $account->connection) return $base + ['status' => 'unavailable'];
        $providerLevel = $level === 'ad_group' ? 'adset' : $level;
        $id = 'act_'.preg_replace('/^act_/', '', $account->external_id);
        sort($externalIds);
        $key = 'audit-mcp:period-reach:'.hash('sha256', json_encode([$account->id, $account->platform_connection_id, $providerLevel, $range, $externalIds, $limit, 'unified']));
        try {
            $fetch = function () use ($account, $id, $providerLevel, $range, $externalIds, $limit) {
                $params = ['level' => $providerLevel, 'time_range' => json_encode(['since' => $range[0], 'until' => $range[1]]), 'use_unified_attribution_setting' => true, 'fields' => ($providerLevel === 'account' ? '' : $providerLevel.'_id,').'reach,frequency,impressions,date_start,date_stop'];
                if ($externalIds && $providerLevel !== 'account') $params['filtering'] = json_encode([['field' => $providerLevel.'.id', 'operator' => 'IN', 'value' => $externalIds]]);
                return ['status' => 'observed', 'data' => $this->metaPage($account, "$id/insights", $params, $limit), 'as_of' => now()->toIso8601String(), 'note' => 'Native values are valid only for each exact entity and period.'];
            };
            return $base + ($account->temporary ? $fetch() : Cache::remember($key, now()->addMinutes(15), $fetch));
        } catch (Throwable) {
            return $base + ['status' => 'unavailable', 'reason' => 'Native period reach or frequency could not be retrieved.'];
        }
    }

    public function read(AdAccount $account, string $category, array $range, int $limit, ?string $campaignId = null, ?string $pixelId = null): array
    {
        $base = ['account_id' => $account->id, 'platform' => $account->platform->value, 'category' => $category, 'period' => $range, 'currency' => $account->currency, 'source' => 'provider_api'];
        if (! config('audit_mcp.provider_reads') || ! $account->connection) {
            return $base + ['status' => 'unavailable', 'reason' => 'Provider diagnostics are disabled or the account has no connection.'];
        }
        $key = 'audit-mcp:diagnostics:'.hash('sha256', json_encode([$account->id, $account->platform_connection_id, $category, $range, $limit, $campaignId, $pixelId]));
        try {
            $fetch = fn () => $account->platform->value === 'meta' ? $this->meta($account, $category, $range, $limit, $campaignId, $pixelId) : $this->google($account, $category, $range, $limit, $campaignId);
            $result = $account->temporary ? $fetch() : Cache::remember($key, now()->addMinutes(15), $fetch);

            return $base + $result;
        } catch (Throwable $error) {
            // Provider exceptions may contain credentials or request URLs. Return a safe reason only.
            return $base + ['status' => 'unavailable', 'reason' => 'The provider rejected this diagnostic or timed out. Check account permissions and supported fields.', 'error_type' => class_basename($error)];
        }
    }

    private function meta(AdAccount $account, string $category, array $range, int $limit, ?string $campaignId, ?string $pixelId): array
    {
        $id = 'act_'.preg_replace('/^act_/', '', $account->external_id);
        $fields = 'spend,impressions,reach,frequency,clicks,inline_link_clicks,actions,action_values,date_start,date_stop';
        $parameters = ['time_range' => json_encode(['since' => $range[0], 'until' => $range[1]]), 'use_unified_attribution_setting' => true];
        if ($campaignId !== null) $parameters['filtering'] = json_encode([['field' => 'campaign.id', 'operator' => 'IN', 'value' => [$campaignId]]]);
        $path = "$id/insights";
        $note = 'Native period reach and frequency are deduplicated within each returned row; do not sum reach. Action names and values reflect platform attribution.';
        switch ($category) {
            case 'history':
                $parameters += ['level' => 'account', 'time_increment' => 'monthly', 'fields' => $fields];
                break;
            case 'audience':
                $parameters += ['level' => 'account', 'breakdowns' => 'age,gender', 'fields' => $fields, 'sort' => 'spend_descending'];
                break;
            case 'placement':
                $parameters += ['level' => 'account', 'breakdowns' => 'publisher_platform,platform_position', 'fields' => $fields, 'sort' => 'spend_descending'];
                break;
            case 'creative_video':
                $parameters += ['level' => 'ad', 'fields' => 'ad_id,ad_name,campaign_id,adset_id,'.$fields.',video_play_actions,video_avg_time_watched_actions,video_thruplay_watched_actions,video_p25_watched_actions,video_p50_watched_actions,video_p75_watched_actions,video_p100_watched_actions', 'sort' => 'spend_descending'];
                break;
            case 'delivery':
                $delivery = $this->metaPage($account, "$id/adsets", ['fields' => 'id,name,campaign_id,status,effective_status,optimization_goal,billing_event,bid_strategy,bid_amount,daily_budget,lifetime_budget,promoted_object,targeting,attribution_spec,start_time,end_time'], $limit);
                $campaigns = $this->metaPage($account, "$id/campaigns", ['fields' => 'id,name,status,effective_status,objective,bid_strategy,daily_budget,lifetime_budget,start_time,stop_time'], $limit);
                $frequency = $this->metaPage($account, $path, $parameters + ['level' => 'campaign', 'fields' => 'campaign_id,campaign_name,'.$fields, 'sort' => 'spend_descending'], $limit);
                $accountPerformance = $this->metaPage($account, $path, $parameters + ['level' => 'account', 'fields' => $fields], 1);

                return ['status' => 'observed', 'ad_sets' => $delivery, 'campaigns' => $campaigns, 'campaign_performance' => $frequency, 'account_performance' => $accountPerformance, 'learning_stage' => ['status' => 'unavailable', 'reason' => 'Use conversion volume and delivery status as evidence. The learning-stage API field is not verified.'], 'settings_as_of' => now()->toIso8601String(), 'note' => $note, 'as_of' => now()->toIso8601String()];
            case 'conversion_actions':
                $pixels = $this->metaPage($account, "$id/adspixels", ['fields' => 'id,name,last_fired_time,is_unavailable,creation_time'], $limit);
                $custom = $this->metaPage($account, "$id/customconversions", ['fields' => 'id,name,pixel,custom_event_type,last_fired_time,is_unavailable'], $limit);
                $events = $this->metaPage($account, $path, $parameters + ['level' => 'account', 'fields' => 'actions,action_values,date_start,date_stop'], 1);

                return ['status' => 'observed', 'pixels' => $pixels, 'custom_conversions' => $custom, 'attributed_events' => $events, 'event_match_quality' => ['status' => 'requires_pixel_drilldown', 'reason' => 'Use category pixel_health with an account-linked pixel ID to request available event match quality and event volumes.'], 'as_of' => now()->toIso8601String()];
            case 'pixel_health':
                $pixels = $this->metaPage($account, "$id/adspixels", ['fields' => 'id'], 100);
                if (! $pixelId || ! collect($pixels['rows'])->contains(fn ($row) => (string) $row['id'] === $pixelId)) {
                    return ['status' => 'unavailable', 'reason' => 'Choose a pixel ID visible in this account’s conversion_actions diagnostic.'];
                }

                return $this->pixelHealth($account, $pixelId, $limit);
            case 'change_history':
                return ['status' => 'unavailable', 'reason' => 'Meta account activity history is not verified for this connection.'];
            default:
                return ['status' => 'unsupported', 'reason' => 'This diagnostic is not applicable to Meta Ads.'];
        }

        return ['status' => 'observed', 'data' => $this->metaPage($account, $path, $parameters, $limit), 'note' => $note, 'as_of' => now()->toIso8601String()];
    }

    private function metaPage(AdAccount $account, string $path, array $parameters, int $limit): array
    {
        $response = Http::withToken($account->connection->credentials['access_token'])->connectTimeout(5)->timeout(20)->get('https://graph.facebook.com/v24.0/'.$path, $parameters + ['limit' => min($limit + 1, 100)])->throw();
        $rows = $response->json('data', []);

        return ['rows' => array_slice($rows, 0, $limit), 'returned_rows' => min($limit, count($rows)), 'truncated' => count($rows) > $limit || filled($response->json('paging.next'))];
    }

    private function pixelHealth(AdAccount $account, string $pixelId, int $limit): array
    {
        $start = now()->subDays(6)->startOfDay();
        $end = now();
        $stats = [];
        foreach (['WEB_ONLY', 'SERVER_ONLY'] as $source) {
            try {
                $stats[$source] = ['status' => 'observed'] + $this->metaPage($account, "$pixelId/stats", ['aggregation' => 'event', 'event_source' => $source, 'start_time' => $start->timestamp, 'end_time' => $end->timestamp], $limit);
            } catch (Throwable) {
                $stats[$source] = ['status' => 'unavailable', 'reason' => 'Pixel event volumes were not accessible for this source.'];
            }
        }
        try {
            $response = Http::withToken($account->connection->credentials['access_token'])->connectTimeout(5)->timeout(20)->get('https://graph.facebook.com/v24.0/dataset_quality', ['dataset_id' => $pixelId, 'fields' => 'web{event_name,event_match_quality}'])->throw();
            $web = $response->json('web.data', $response->json('web', $response->json('data.0.web.data', $response->json('data.0.web', []))));
            $scores = collect(is_array($web) ? $web : [])->filter(fn ($item) => is_array($item) && isset($item['event_name']) && is_numeric($item['event_match_quality'] ?? null))->map(fn ($item) => ['event_name' => (string) $item['event_name'], 'event_match_quality' => (float) $item['event_match_quality']])->take($limit)->values()->all();
            $quality = $scores ? ['status' => 'observed', 'scores' => $scores] : ['status' => 'unavailable', 'reason' => 'No event-level match quality scores were returned.'];
        } catch (Throwable) {
            $quality = ['status' => 'unavailable', 'reason' => 'Dataset Quality API is not accessible for this account or API version.'];
        }

        return ['status' => 'observed', 'pixel_id' => $pixelId, 'event_volume_period' => ['start' => $start->toIso8601String(), 'end' => $end->toIso8601String()], 'event_volumes' => $stats, 'event_match_quality' => $quality, 'note' => 'Pixel event statistics are recent received signals, distinct from ad-attributed conversions. The API limits recent coverage and may restrict event match quality.', 'as_of' => now()->toIso8601String()];
    }

    private function google(AdAccount $account, string $category, array $range, int $limit, ?string $campaignId): array
    {
        if (! in_array($category, ['delivery', 'history', 'device', 'geo', 'search_terms', 'keywords', 'negatives', 'conversion_actions', 'change_history'], true)) {
            return ['status' => 'unsupported', 'reason' => 'This diagnostic is not applicable to Google Ads.'];
        }
        $credentials = $account->connection->credentials;
        $client = GoogleAdsClientFactory::fromRefreshToken($credentials['refresh_token'], $account->manager_external_id ?? $credentials['login_customer_id'] ?? $account->connection->manager_external_id);
        $fetch = new GoogleFetchService($client, $account->external_id);
        $dates = "segments.date BETWEEN '{$range[0]}' AND '{$range[1]}'";
        $campaign = $campaignId === null ? '' : ' AND campaign.id = '.(int) $campaignId;
        $metrics = 'metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value';
        $where = " WHERE $dates$campaign";
        $query = match ($category) {
            'history' => "SELECT segments.month, $metrics FROM customer WHERE $dates ORDER BY segments.month",
            'delivery' => 'SELECT campaign.id, campaign.name, campaign.status, campaign.advertising_channel_type, campaign.bidding_strategy_type, campaign.network_settings.target_search_network, campaign.network_settings.target_content_network, campaign.geo_target_type_setting.positive_geo_target_type, campaign_budget.amount_micros, '.$metrics.', metrics.search_impression_share, metrics.search_budget_lost_impression_share, metrics.search_rank_lost_impression_share FROM campaign'.$where.' ORDER BY metrics.cost_micros DESC',
            'device' => 'SELECT campaign.id, segments.device, segments.ad_network_type, '.$metrics.' FROM campaign'.$where.' ORDER BY metrics.cost_micros DESC',
            'geo' => 'SELECT campaign.id, geographic_view.country_criterion_id, geographic_view.location_type, '.$metrics.' FROM geographic_view'.$where.' ORDER BY metrics.cost_micros DESC',
            'search_terms' => 'SELECT campaign.id, ad_group.id, search_term_view.search_term, search_term_view.status, segments.search_term_match_type, segments.keyword.info.text, segments.keyword.info.match_type, '.$metrics.' FROM search_term_view'.$where.' ORDER BY metrics.cost_micros DESC',
            'keywords' => 'SELECT campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.status, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, ad_group_criterion.quality_info.quality_score, '.$metrics.' FROM keyword_view'.$where.' ORDER BY metrics.cost_micros DESC',
            'negatives' => 'SELECT campaign.id, campaign_criterion.criterion_id, campaign_criterion.keyword.text, campaign_criterion.keyword.match_type FROM campaign_criterion WHERE campaign_criterion.negative = TRUE AND campaign_criterion.type = KEYWORD'.$campaign.' ORDER BY campaign.id, campaign_criterion.criterion_id',
            'conversion_actions' => 'SELECT conversion_action.id, conversion_action.name, conversion_action.category, conversion_action.type, conversion_action.status, conversion_action.primary_for_goal, conversion_action.counting_type, conversion_action.click_through_lookback_window_days, conversion_action.view_through_lookback_window_days FROM conversion_action ORDER BY conversion_action.id',
            'change_history' => null,
        };
        if ($query === null) {
            $earliest = now()->subDays(29)->toDateString();
            $start = max($range[0], $earliest);
            if ($start > $range[1]) return ['status' => 'unavailable', 'reason' => 'Google change events are only retained for 30 days.'];
            $query = "SELECT change_event.change_date_time, change_event.change_resource_type, change_event.resource_change_operation, change_event.changed_fields FROM change_event WHERE change_event.change_date_time BETWEEN '{$start} 00:00:00' AND '{$range[1]} 23:59:59' ORDER BY change_event.change_date_time DESC";
        }
        $result = $this->googleRows($fetch, $query, $limit);
        if ($category === 'conversion_actions') {
            $result['customer_tracking'] = $fetch->fetchCustomerRow();
            $result['action_performance'] = $this->googleRows($fetch, 'SELECT segments.conversion_action_name, segments.conversion_action_category, metrics.conversions, metrics.conversions_value FROM customer WHERE '.$dates.' ORDER BY metrics.conversions DESC', $limit);
            $result['merchant_center'] = ['status' => 'unavailable', 'reason' => 'Merchant Center product-data permissions and diagnostic coverage are not verified.'];
        }
        if ($category === 'negatives') {
            $result['ad_group_negatives'] = $this->googleRows($fetch, 'SELECT campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type FROM ad_group_criterion WHERE ad_group_criterion.negative = TRUE AND ad_group_criterion.type = KEYWORD'.$campaign.' ORDER BY ad_group.id, ad_group_criterion.criterion_id', $limit);
            $result['shared_negatives'] = $this->googleRows($fetch, 'SELECT shared_set.id, shared_criterion.criterion_id, shared_criterion.keyword.text, shared_criterion.keyword.match_type FROM shared_criterion WHERE shared_set.type = NEGATIVE_KEYWORDS ORDER BY shared_set.id, shared_criterion.criterion_id', $limit);
        }

        return ['status' => 'observed', 'data' => $result, 'as_of' => now()->toIso8601String(), 'note' => 'Google cost_micros is in millionths of account currency. Conversion metrics are Google native; settings are current. Search terms can be withheld by the provider.'];
    }

    private function googleRows(GoogleFetchService $fetch, string $query, int $limit): array
    {
        $rows = $fetch->fetchAuditRows($query.' LIMIT '.($limit + 1), $limit + 1);

        return ['rows' => array_slice($rows, 0, $limit), 'returned_rows' => min($limit, count($rows)), 'truncated' => count($rows) > $limit];
    }
}
