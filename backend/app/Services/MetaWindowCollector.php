<?php

namespace App\Services;

use App\Models\AdAccount;
use App\Models\ConversionMapping;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class MetaWindowCollector
{
    public function __construct(private readonly MetaInsightsGateway $gateway, private readonly PerformanceCollectionService $normalizer) {}

    public function collect(object $window, string $token): void
    {
        $account = AdAccount::with('connection')->where('status', 'active')->where(fn ($q) => $q->where('temporary', true)->orWhereHas('client', fn ($client) => $client->where('active', true)))->findOrFail($window->ad_account_id);
        $scope = $window->scope;
        $seen = [];
        $rows = $pages = $bytes = 0;
        $reportId = $window->provider_report_id;
        if ($window->use_async && ! $reportId) {
            $reportId = $this->gateway->startAsync($account, $scope, $window->start_date, $window->end_date);
            DB::transaction(function () use ($window, $token, $reportId) {
                $this->assertLease($window, $token);
                DB::table('meta_collection_windows')->where('id', $window->id)->update(['provider_report_id' => $reportId, 'provider_report_started_at' => now()]);
            });
            throw new MetaCollectionException('async_report_pending', true, false, 30);
        }
        if ($reportId && $window->provider_report_started_at && CarbonImmutable::parse($window->provider_report_started_at)->lt(now()->subHours(2))) throw new MetaCollectionException('async_report_expired', true, true);
        foreach ($this->gateway->pages($account, $scope, $window->start_date, $window->end_date, $reportId) as $page) {
            $rows += count($page['rows']);
            $pages++;
            $bytes += $page['bytes'];
            if ($window->start_date !== $window->end_date && ($rows > config('meta_collection.max_window_rows') || $bytes > config('meta_collection.max_window_bytes'))) throw new MetaCollectionException('window_response_limit', true, true);
            $metadata = $this->metadata($account, $scope, $page['rows'], $seen);
            $staged = [];
            foreach ($page['rows'] as $row) {
                $date = $row['date_start'] ?? '';
                $id = $this->entityId($scope, $row);
                if (! $id) throw new MetaCollectionException('insight_missing_entity_id');
                if (! $date || $date < $window->start_date || $date > $window->end_date) throw new MetaCollectionException('insight_date_outside_window');
                if (($row['date_stop'] ?? $date) !== $date) throw new MetaCollectionException('insight_non_daily_interval');
                if ($scope !== 'account' && empty($row['campaign_id'])) throw new MetaCollectionException('missing_campaign_id');
                if (in_array($scope, ['ad_group', 'ad', 'video'], true) && empty($row['adset_id'])) throw new MetaCollectionException('missing_ad_set_id');
                if (isset($metadata[$id])) {
                    $row['_metadata'] = $metadata[$id];
                    unset($metadata[$id]);
                }
                $staged[] = ['window_id' => $window->id, 'lease_token' => $token, 'metric_date' => $date, 'entity_id' => $id, 'payload' => json_encode($row, JSON_THROW_ON_ERROR)];
            }
            DB::transaction(function () use ($window, $token, $staged, $rows, $pages, $bytes) {
                $this->assertLease($window, $token);
                foreach (array_chunk($staged, 100) as $chunk) DB::table('meta_collection_staging')->upsert($chunk, ['window_id', 'lease_token', 'metric_date', 'entity_id'], ['payload']);
                DB::table('meta_collection_windows')->where('id', $window->id)->update(['row_count' => $rows, 'page_count' => $pages, 'response_bytes' => $bytes, 'lease_until' => now()->addSeconds(config('meta_collection.lease_seconds')), 'updated_at' => now()]);
            });
        }
        $this->publish($account, $window, $token);
    }

    private function entityId(string $scope, array $row): string
    {
        return (string) match ($scope) {'account' => 'account', 'campaign' => $row['campaign_id'] ?? '', 'ad_group' => $row['adset_id'] ?? '', default => $row['ad_id'] ?? ''};
    }

    private function metadata(AdAccount $account, string $scope, array $rows, array &$seen): array
    {
        if (! in_array($scope, ['campaign', 'ad_group', 'ad'], true)) return [];
        $ids = array_values(array_filter(array_unique(array_map(fn ($row) => $this->entityId($scope, $row), $rows)), fn ($id) => ! isset($seen[$id])));
        if (! $ids) return [];
        $seen += array_fill_keys($ids, true);
        [$table, $alias] = match ($scope) { 'campaign' => ['campaigns', 'campaigns'], 'ad_group' => ['ad_groups', 'ad_groups'], 'ad' => ['ads', 'ads'] };
        $query = DB::table($table);
        if ($scope === 'ad') $query->join('ad_groups', 'ad_groups.id', '=', 'ads.ad_group_id');
        if ($scope !== 'campaign') $query->join('campaigns', 'campaigns.id', '=', 'ad_groups.campaign_id');
        $fresh = $query->where('campaigns.ad_account_id', $account->id)->whereIn($alias.'.external_id', $ids)
            ->where($alias.($scope === 'ad' ? '.creative_refreshed_at' : '.updated_at'), '>=', now()->subHours(config('meta_collection.metadata_refresh_hours')))->pluck($alias.'.external_id')->all();
        return $this->gateway->metadata($account, $scope, array_values(array_diff($ids, $fresh)));
    }

    private function assertLease(object $window, string $token): void
    {
        if (! AdAccount::whereKey($window->ad_account_id)->where('status', 'active')->where(fn ($q) => $q->where('temporary', true)->orWhereHas('client', fn ($client) => $client->where('active', true)))->lockForUpdate()->first(['id']) || ! DB::table('meta_collection_windows')->where('id', $window->id)->where('lease_token', $token)->where('state', 'running')->lockForUpdate()->first(['id'])) throw new MetaCollectionException('lease_lost');
    }

    private function publish(AdAccount $account, object $window, string $token): void
    {
        DB::transaction(function () use ($account, $window, $token) {
            $this->assertLease($window, $token);
            $window->retain_until = DB::table('meta_collection_windows')->where('id', $window->id)->value('retain_until');
            if (MetaCollectionPlanner::mappingVersion($account) !== (int) $window->mapping_version) throw new MetaCollectionException('mapping_changed');
            $mappings = ConversionMapping::where('client_id', $account->client_id)->where('platform', 'meta')->where('active', true)->get()->keyBy('external_action');
            $staging = DB::table('meta_collection_staging')->where('window_id', $window->id)->where('lease_token', $token);
            $counts = (clone $staging)->select('metric_date')->selectRaw('COUNT(*) AS total')->groupBy('metric_date')->pluck('total', 'metric_date');
            $now = now();
            // A complete, unfiltered provider result replaces the window; the transaction preserves old data on failure.
            // Retain historical observations until a successful authoritative refresh for that scope.
            $scope = $window->scope;
            $target = $scope === 'video' ? 'meta_video_metrics' : 'metric_snapshots';
            $oldRows = DB::table($target)->where('ad_account_id', $account->id)->where('metric_date', '>=', $window->start_date)->where('metric_date', '<', CarbonImmutable::parse($window->end_date)->addDay()->toDateString());
            if ($scope !== 'video') $oldRows->where('scope', $scope);
            // Only replace stale rows after all provider pages were successfully received.
            (clone $staging)->orderBy('id')->chunkById(200, function ($chunk) use ($account, $window, $scope, $mappings, $now) {
                $rows = $chunk->map(fn ($item) => json_decode($item->payload, true, 512, JSON_THROW_ON_ERROR))->all();
                [$campaigns, $groups, $ads] = $this->entities($account, $scope, $rows, $now);
                $snapshots = [];
                $published = [];
                foreach ($rows as $index => $row) {
                    $campaign = $campaigns[$row['campaign_id'] ?? ''] ?? null;
                    $group = $groups[$row['adset_id'] ?? ''] ?? null;
                    $ad = $ads[$row['ad_id'] ?? ''] ?? null;
                    if ($scope === 'video') {
                        $published[] = (array) $chunk[$index];
                        $published[array_key_last($published)]['published_entity_id'] = $ad;
                        $snapshots[] = ['ad_account_id' => $account->id, 'ad_id' => $ad, 'metric_date' => $row['date_start'], 'collected_at' => $now] + $this->videoMetrics($row);
                        continue;
                    }
                    $id = match ($scope) {'account' => $account->id, 'campaign' => $campaign, 'ad_group' => $group, 'ad' => $ad};
                    if (! $id) throw new MetaCollectionException('missing_entity');
                    $published[] = (array) $chunk[$index];
                    $published[array_key_last($published)]['published_entity_id'] = $id;
                    $snapshots[] = $this->normalizer->normalizeMetaMetrics($row, $mappings) + ['ad_account_id' => $account->id, 'campaign_id' => $campaign, 'ad_group_id' => $group, 'ad_id' => $ad, 'scope' => $scope, 'scope_key' => $scope.':'.$id, 'metric_date' => $row['date_start'], 'currency' => $account->currency, 'mapping_version' => $window->mapping_version, 'collected_at' => $now, 'created_at' => $now, 'updated_at' => $now];
                }
                if ($snapshots) {
                    $key = $scope === 'video' ? ['ad_account_id', 'ad_id', 'metric_date'] : ['ad_account_id', 'scope_key', 'metric_date'];
                    $updates = array_values(array_diff(array_keys($snapshots[0]), $key, ['created_at']));
                    DB::table($scope === 'video' ? 'meta_video_metrics' : 'metric_snapshots')->upsert($snapshots, $key, $updates);
                    DB::table('meta_collection_staging')->upsert($published, ['id'], ['published_entity_id']);
                }
            });
            $entityColumn = match ($scope) {'account' => 'ad_account_id', 'campaign' => 'campaign_id', 'ad_group' => 'ad_group_id', default => 'ad_id'};
            $oldRows->whereNotExists(function ($q) use ($window, $token, $target, $entityColumn) {
                $q->selectRaw('1')->from('meta_collection_staging')->where('window_id', $window->id)->where('lease_token', $token)
                    ->whereColumn('meta_collection_staging.metric_date', $target.'.metric_date')->whereColumn('meta_collection_staging.published_entity_id', $target.'.'.$entityColumn);
            })->delete();
            $coverage = [];
            for ($day = CarbonImmutable::parse($window->start_date); $day->lte(CarbonImmutable::parse($window->end_date)); $day = $day->addDay()) {
                $date = $day->toDateString();
                $coverage[] = ['ad_account_id' => $account->id, 'scope' => $scope, 'metric_date' => $date, 'mapping_version' => $window->mapping_version, 'row_count' => (int) $counts->get($date, 0), 'verified_at' => $now, 'retain_until' => $window->retain_until];
            }
            DB::table('meta_collection_coverage')->upsert($coverage, ['ad_account_id', 'scope', 'metric_date', 'mapping_version'], ['row_count', 'verified_at']);
            if ($window->retain_until) DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->whereBetween('metric_date', [$window->start_date, $window->end_date])->where(fn ($q) => $q->whereNull('retain_until')->orWhere('retain_until', '<', $window->retain_until))->update(['retain_until' => $window->retain_until]);
            if ($scope === 'account' && $window->end_date === CarbonImmutable::now($account->timezone)->subDay()->toDateString()) {
                $account->update(['last_collected_at' => $now, 'last_error' => null]);
                $account->connection->update(['status' => 'healthy', 'last_synced_at' => $now, 'last_healthy_at' => $now, 'last_error' => null]);
            }
            DB::table('meta_collection_windows')->where('id', $window->id)->update(['state' => 'complete', 'lease_token' => null, 'lease_until' => null, 'completed_at' => $now, 'error_code' => null, 'updated_at' => $now]);
            $staging->delete();
        }, 3);
    }

    private function entities(AdAccount $account, string $scope, array $rows, $now): array
    {
        if ($scope === 'account') return [[], [], []];
        $campaigns = $groups = $ads = [];
        $campaignRows = [];
        $campaignMetadata = [];
        foreach ($rows as $row) {
            $metadata = $scope === 'campaign' ? ($row['_metadata'] ?? []) : [];
            $id = (string) $row['campaign_id'];
            $campaignRows[$id] = ['ad_account_id' => $account->id, 'external_id' => $id, 'name' => $metadata['name'] ?? $row['campaign_name'] ?? 'Unknown campaign', 'status' => $metadata['effective_status'] ?? $metadata['status'] ?? 'UNKNOWN', 'type' => $metadata['objective'] ?? $row['objective'] ?? null, 'created_at' => $now, 'updated_at' => $now];
            if ($metadata) $campaignMetadata[$id] = $campaignRows[$id] + $this->budgets($account, $metadata, ['daily_budget', 'lifetime_budget']);
        }
        DB::table('campaigns')->insertOrIgnore(array_values($campaignRows));
        $campaigns = DB::table('campaigns')->where('ad_account_id', $account->id)->whereIn('external_id', array_keys($campaignRows))->pluck('id', 'external_id')->all();
        if ($scope === 'campaign') {
            $this->upsertMetadata('campaigns', $campaignMetadata, ['ad_account_id', 'external_id']);
            return [$campaigns, [], []];
        }
        $groupRows = [];
        $groupMetadata = [];
        foreach ($rows as $row) {
            $metadata = $scope === 'ad_group' ? ($row['_metadata'] ?? []) : [];
            $id = (string) $row['adset_id'];
            $groupRows[$id] = ['campaign_id' => $campaigns[$row['campaign_id']], 'external_id' => $id, 'name' => $metadata['name'] ?? $row['adset_name'] ?? 'Unknown ad set', 'status' => $metadata['effective_status'] ?? $metadata['status'] ?? 'UNKNOWN', 'type' => $metadata['optimization_goal'] ?? null, 'created_at' => $now, 'updated_at' => $now];
            if ($metadata) $groupMetadata[$id] = $groupRows[$id] + $this->budgets($account, $metadata, ['daily_budget']);
        }
        DB::table('ad_groups')->insertOrIgnore(array_values($groupRows));
        $groups = DB::table('ad_groups')->whereIn('campaign_id', array_values($campaigns))->whereIn('external_id', array_keys($groupRows))->pluck('id', 'external_id')->all();
        if ($scope === 'ad_group') {
            $this->upsertMetadata('ad_groups', $groupMetadata, ['campaign_id', 'external_id']);
            return [$campaigns, $groups, []];
        }
        $adRows = [];
        foreach ($rows as $row) {
            $id = (string) $row['ad_id'];
            $adRows[$id] = ['ad_group_id' => $groups[$row['adset_id']], 'external_id' => $id, 'name' => $row['ad_name'] ?? 'Unknown ad', 'status' => 'UNKNOWN', 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('ads')->insertOrIgnore(array_values($adRows));
        $ads = DB::table('ads')->whereIn('ad_group_id', array_values($groups))->whereIn('external_id', array_keys($adRows))->pluck('id', 'external_id')->all();
        if ($scope === 'ad') {
            $adMetadata = $manifests = [];
            foreach ($rows as $row) {
                if (! $metadata = $row['_metadata'] ?? null) continue;
                $update = array_replace($adRows[$row['ad_id']], ['name' => $metadata['name'] ?? $row['ad_name'] ?? 'Unknown ad', 'status' => $metadata['effective_status'] ?? $metadata['status'] ?? 'UNKNOWN']);
                if ($creative = $metadata['creative'] ?? null) {
                    $normalized = $this->normalizer->normalizeMetaCreative($creative);
                    $manifests[$ads[$row['ad_id']]] = $normalized;
                    $update += ['type' => $creative['object_type'] ?? null, 'creative' => json_encode($normalized, JSON_THROW_ON_ERROR), 'creative_refreshed_at' => $now];
                }
                $adMetadata[$row['ad_id']] = $update;
            }
            $this->upsertMetadata('ads', $adMetadata, ['ad_group_id', 'external_id']);
            $this->recordManifests($account, $manifests, $now);
        }
        return [$campaigns, $groups, $ads];
    }

    private function videoMetrics(array $row): array
    {
        $fields = ['plays' => 'video_play_actions', 'thruplays' => 'video_thruplay_watched_actions', 'p25' => 'video_p25_watched_actions', 'p50' => 'video_p50_watched_actions', 'p75' => 'video_p75_watched_actions', 'p95' => 'video_p95_watched_actions', 'p100' => 'video_p100_watched_actions'];
        $result = ['three_second_plays' => collect($row['actions'] ?? [])->firstWhere('action_type', 'video_view')['value'] ?? null];
        foreach ($fields as $name => $field) $result[$name] = collect($row[$field] ?? [])->firstWhere('action_type', 'video_view')['value'] ?? null;
        return $result;
    }

    private function budgets(AdAccount $account, array $metadata, array $fields): array
    {
        $units = config('meta_collection.budget_currency_minor_units.'.strtoupper($account->currency));
        if ($units === null) return [];
        $values = [];
        foreach ($fields as $field) if (isset($metadata[$field]) && is_numeric($metadata[$field])) $values[$field] = (float) $metadata[$field] / (10 ** $units);
        return $values;
    }

    private function upsertMetadata(string $table, array $rows, array $keys): void
    {
        foreach (collect($rows)->groupBy(fn ($row) => implode('|', array_keys($row))) as $group) {
            DB::table($table)->upsert($group->values()->all(), $keys, array_values(array_diff(array_keys($group->first()), $keys, ['created_at'])));
        }
    }

    private function recordManifests(AdAccount $account, array $creatives, $now): void
    {
        if (! $creatives) return;
        $records = $links = [];
        foreach ($creatives as $adId => $creative) {
            $identity = $creative;
            foreach ($identity['media'] ?? [] as $index => $asset) {
                if (! empty($asset['asset_id'])) {
                    foreach (['url', 'source_url', 'preview_url', 'downloadable'] as $field) unset($identity['media'][$index][$field]);
                }
            }
            $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            $records[$hash] = ['ad_account_id' => $account->id, 'manifest_hash' => $hash, 'provider_creative_id' => $creative['creative_id'] ?? null, 'metadata' => json_encode($creative, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now];
            $links[$adId] = $hash;
        }
        DB::table('meta_creative_manifests')->upsert(array_values($records), ['ad_account_id', 'manifest_hash'], ['metadata', 'updated_at']);
        $ids = DB::table('meta_creative_manifests')->where('ad_account_id', $account->id)->whereIn('manifest_hash', array_keys($records))->pluck('id', 'manifest_hash');
        $versions = [];
        foreach ($links as $adId => $hash) $versions[] = ['ad_id' => $adId, 'manifest_id' => $ids[$hash], 'first_observed_at' => $now, 'last_observed_at' => $now];
        DB::table('meta_ad_creative_versions')->upsert($versions, ['ad_id', 'manifest_id'], ['last_observed_at']);
    }
}
