<?php

namespace App\Services\AuditMcp;

use App\Models\AdAccount;
use App\Services\GoogleAdsClientFactory;
use App\Services\MetaCollectionException;
use App\Services\MetaInsightsGateway;
use App\Services\PerformanceCollectionService;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V23\Services\SearchGoogleAdsStreamRequest;

final class TemporaryAuditProvider
{
    public function __construct(private MetaInsightsGateway $meta, private PerformanceCollectionService $metrics) {}

    public function collect(AdAccount $account, object $request, ?callable $progress = null): array
    {
        $filters = json_decode($request->filters, true, 512, JSON_THROW_ON_ERROR);
        $rows = $account->platform->value === 'meta' ? $this->metaRows($account, $request, $filters) : $this->googleRows($account, $request, $filters);
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            if (count($result) >= 12000) throw new MetaCollectionException('request_row_limit');
            if ($row['start'] < $request->start_date || $row['end'] > $request->end_date || $row['end'] < $row['start'] || ($request->grain === 'day' && $row['end'] !== $row['start'])) throw new MetaCollectionException('invalid_report_interval');
            if ($request->scope !== 'account' && empty($row[$request->scope.'_external_id'])) throw new MetaCollectionException('missing_report_entity');
            foreach (['campaign', 'ad_group', 'ad'] as $scope) {
                if (! empty($filters[$scope]) && ! in_array((string) $row[$scope.'_external_id'], array_map('strval', $filters[$scope]), true)) throw new MetaCollectionException('report_entity_outside_filter');
            }
            $key = implode(':', [$row['start'], $row['end'], $row['campaign_external_id'], $row['ad_group_external_id'], $row['ad_external_id']]);
            if (isset($seen[$key])) throw new MetaCollectionException('duplicate_report_row');
            $seen[$key] = true;
            $result[] = $row;
            if ($progress && count($result) % 500 === 0) $progress(count($result));
        }
        // Metadata is needed only when the selected ads are explicitly requested for creative analysis.
        if (! empty($filters['creative']) && $account->platform->value === 'meta') {
            $ids = array_unique(array_column($result, 'ad_external_id'));
            if (count($ids) > 50) throw new MetaCollectionException('select_fewer_creatives');
            $metadata = $this->meta->metadata($account, 'ad', $ids);
            foreach ($result as &$row) {
                $creative = $metadata[$row['ad_external_id']]['creative'] ?? null;
                if ($creative) $row['creative'] = $this->metrics->temporaryCreative('meta', $creative);
            }
            unset($row);
        }
        return $result;
    }

    private function metaRows(AdAccount $account, object $request, array $filters): \Generator
    {
        $providerFilters = [];
        foreach (['campaign' => 'campaign', 'ad_group' => 'adset', 'ad' => 'ad'] as $scope => $field) {
            if (! empty($filters[$scope])) $providerFilters[$field] = $filters[$scope];
        }
        foreach ($this->meta->pages($account, $request->scope, $request->start_date, $request->end_date, null, $request->grain, $providerFilters) as $page) {
            foreach ($page['rows'] as $row) {
                $start = $row['date_start'] ?? '';
                $end = $row['date_stop'] ?? '';
                if ($start < $request->start_date || $end > $request->end_date || $end < $start) throw new MetaCollectionException('insight_date_outside_window');
                yield ['start' => $start, 'end' => $end, 'campaign_external_id' => $row['campaign_id'] ?? null, 'campaign_name' => $row['campaign_name'] ?? null, 'objective' => $row['objective'] ?? null, 'ad_group_external_id' => $row['adset_id'] ?? null, 'ad_group_name' => $row['adset_name'] ?? null, 'ad_external_id' => $row['ad_id'] ?? null, 'ad_name' => $row['ad_name'] ?? null, 'metrics' => $this->metrics->temporaryMetaMetrics($row)];
            }
        }
    }

    private function googleRows(AdAccount $account, object $request, array $filters): \Generator
    {
        $credentials = $account->connection->credentials;
        $service = GoogleAdsClientFactory::fromRefreshToken($credentials['refresh_token'], $account->manager_external_id ?? $credentials['login_customer_id'] ?? $account->connection->manager_external_id)->getGoogleAdsServiceClient();
        $assetGroups = [];
        if (in_array($request->scope, ['ad_group', 'ad'], true)) {
            $pmaxCampaigns = $account->campaigns()->where('type', 'PERFORMANCE_MAX')->when(! empty($filters['campaign']), fn ($q) => $q->whereIn('external_id', $filters['campaign']))->pluck('external_id')->all();
            $assetGroups = array_values(array_filter(array_map(fn ($id) => preg_match('/^pmax-asset-group(?:-creative)?:(\d+)$/', $id, $match) ? $match[1] : null, array_merge($filters['ad_group'] ?? [], $filters['ad'] ?? []))));
            if ($assetGroups || ($pmaxCampaigns && empty($filters['ad_group']) && empty($filters['ad']))) {
                yield from $this->googleAssetGroups($service, $account, $request, $pmaxCampaigns, $assetGroups);
            }
            foreach (['ad_group', 'ad'] as $scope) {
                if (empty($filters[$scope])) continue;
                $filters[$scope] = array_values(array_filter($filters[$scope], fn ($id) => ! str_starts_with($id, 'pmax-asset-group')));
                if (! $filters[$scope]) return;
            }
            if (! empty($filters['campaign'])) {
                $filters['campaign'] = array_values(array_diff($filters['campaign'], $pmaxCampaigns));
                if (! $filters['campaign']) return;
            }
        }
        $from = match ($request->scope) { 'account' => 'customer', 'campaign' => 'campaign', 'ad_group' => 'ad_group', 'ad' => 'ad_group_ad' };
        $fields = match ($request->scope) {
            'account' => 'customer.id',
            'campaign' => 'campaign.id, campaign.name, campaign.advertising_channel_type',
            'ad_group' => 'campaign.id, campaign.name, campaign.advertising_channel_type, ad_group.id, ad_group.name',
            'ad' => 'campaign.id, campaign.name, campaign.advertising_channel_type, ad_group.id, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.ad.type',
        };
        if (! empty($filters['creative']) && $request->scope === 'ad') $fields .= ', '.PerformanceCollectionService::googleCreativeFields();
        $segment = match ($request->grain) { 'day' => 'segments.date', 'month' => 'segments.month', default => null };
        if ($segment) $fields .= ', '.$segment;
        $where = "segments.date BETWEEN '{$request->start_date}' AND '{$request->end_date}'";
        foreach (['campaign' => 'campaign.id', 'ad_group' => 'ad_group.id', 'ad' => 'ad_group_ad.ad.id'] as $scope => $field) {
            if (! empty($filters[$scope])) {
                $ids = array_filter($filters[$scope], fn ($id) => preg_match('/^\d+$/', $id));
                if (count($ids) !== count($filters[$scope])) throw new MetaCollectionException('invalid_provider_entity_id');
                $where .= ' AND '.$field.' IN ('.implode(',', $ids).')';
            }
        }
        $query = "SELECT $fields, metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value FROM $from WHERE $where";
        $creativeCache = [];
        foreach ($service->searchStream(SearchGoogleAdsStreamRequest::build($account->external_id, $query), ['timeoutMillis' => 45000])->readAll() as $chunk) {
            foreach ($chunk->getResults() as $result) {
                $row = json_decode($result->serializeToJsonString(), true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
                $start = $row['segments']['date'] ?? $row['segments']['month'] ?? $request->start_date;
                $end = $request->grain === 'month' ? min(CarbonImmutable::parse($start)->endOfMonth()->toDateString(), $request->end_date) : ($request->grain === 'day' ? $start : $request->end_date);
                $start = max($start, $request->start_date);
                $ad = $row['adGroupAd']['ad'] ?? [];
                $item = ['start' => $start, 'end' => $end, 'campaign_external_id' => $row['campaign']['id'] ?? null, 'campaign_name' => $row['campaign']['name'] ?? null, 'objective' => $row['campaign']['advertisingChannelType'] ?? null, 'ad_group_external_id' => $row['adGroup']['id'] ?? null, 'ad_group_name' => $row['adGroup']['name'] ?? null, 'ad_external_id' => $ad['id'] ?? null, 'ad_name' => $ad['name'] ?? null, 'metrics' => $this->metrics->temporaryGoogleMetrics($account, $row['metrics'] ?? [])];
                if (! empty($filters['creative']) && $ad) $item['creative'] = $creativeCache[$ad['id']] ??= $this->metrics->temporaryGoogleCreative($service, $account, $ad);
                yield $item;
            }
        }
    }

    private function googleAssetGroups($service, AdAccount $account, object $request, array $campaigns, array $assetGroups): \Generator
    {
        $segment = match ($request->grain) { 'day' => ', segments.date', 'month' => ', segments.month', default => '' };
        $where = "campaign.advertising_channel_type = 'PERFORMANCE_MAX' AND segments.date BETWEEN '{$request->start_date}' AND '{$request->end_date}'";
        if ($campaigns) $where .= ' AND campaign.id IN ('.implode(',', array_filter($campaigns, fn ($id) => preg_match('/^\d+$/', $id))).')';
        if ($assetGroups) $where .= ' AND asset_group.id IN ('.implode(',', $assetGroups).')';
        $filters = json_decode($request->filters, true, 512, JSON_THROW_ON_ERROR);
        $creatives = ! empty($filters['creative']) && $assetGroups ? $this->metrics->googleAssetGroupCreatives($service, $account, $assetGroups) : [];
        $query = "SELECT campaign.id, campaign.name, asset_group.id, asset_group.name, asset_group.final_urls{$segment}, metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value FROM asset_group WHERE $where";
        foreach ($service->searchStream(SearchGoogleAdsStreamRequest::build($account->external_id, $query), ['timeoutMillis' => 45000])->readAll() as $chunk) {
            foreach ($chunk->getResults() as $result) {
                $row = json_decode($result->serializeToJsonString(), true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
                $start = $row['segments']['date'] ?? $row['segments']['month'] ?? $request->start_date;
                $end = $request->grain === 'month' ? min(CarbonImmutable::parse($start)->endOfMonth()->toDateString(), $request->end_date) : ($request->grain === 'day' ? $start : $request->end_date);
                $group = $row['assetGroup'];
                $item = ['start' => max($start, $request->start_date), 'end' => $end, 'campaign_external_id' => $row['campaign']['id'], 'campaign_name' => $row['campaign']['name'] ?? null, 'objective' => 'PERFORMANCE_MAX', 'ad_group_external_id' => 'pmax-asset-group:'.$group['id'], 'ad_group_name' => $group['name'] ?? null, 'ad_external_id' => $request->scope === 'ad' ? 'pmax-asset-group-creative:'.$group['id'] : null, 'ad_name' => $group['name'] ?? null, 'metrics' => $this->metrics->temporaryGoogleMetrics($account, $row['metrics'] ?? [])];
                // Asset-level creative evidence is available through the targeted native Google asset reports.
                if ($request->scope === 'ad' && ! empty($filters['creative'])) $item['creative'] = array_replace(['provider' => 'google', 'entity_kind' => 'asset_group', 'format' => 'PERFORMANCE_MAX_ASSET_GROUP', 'media' => []], $creatives[$group['id']] ?? [], ['destination_urls' => $group['finalUrls'] ?? []]);
                yield $item;
            }
        }
    }
}
