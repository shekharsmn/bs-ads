<?php

namespace App\Services\AuditMcp;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Services\MetricCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CreativeAuditScreening
{
    private const CORE = ['spend', 'impressions', 'clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts'];
    private const VIDEO = ['plays', 'three_second_plays', 'thruplays', 'p25', 'p50', 'p75', 'p95', 'p100'];
    private const BUCKETS = ['winner', 'inefficient_high_spend', 'deteriorating', 'emerging_winner', 'engagement_without_conversion', 'representative'];

    public function shortlist(Collection $accounts, array $current, array $previous, int $limit, array $filters = []): array
    {
        $pools = array_fill_keys(self::BUCKETS, collect());
        $screened = [];
        foreach ($accounts as $account) {
            $rows = $this->rows($account, $current, $previous, $filters);
            $verified = $account->platform->value === 'meta' ? app(\App\Services\MetaCollectionCoverage::class)->inspect($account, 'ad', $previous)['verified_complete'] : false;
            $screened[] = ['account_id' => $account->id, 'ads_screened' => $rows->count(), 'currency' => $account->currency, 'comparison_verified' => $verified];
            $objectiveGroups = $rows->groupBy('objective');
            $perGroup = max(2, min($limit, (int) ceil($limit * 2 / max(1, $accounts->count() * $objectiveGroups->count()))));
            foreach ($objectiveGroups as $objective => $group) {
                $baseline = $this->metrics($group->reduce(function (array $total, $row) {
                    foreach (self::CORE as $metric) if ($row->{'current_'.$metric} !== null) $total[$metric] = ($total[$metric] ?? 0) + (float) $row->{'current_'.$metric};
                    return $total;
                }, []), $objective);
                $candidates = $group->map(function ($row) use ($objective, $baseline, $account) {
                    $metrics = $this->values($row, 'current_', $objective);
                    $prior = $this->values($row, 'previous_', $objective);
                    return ['ad_id' => (int) $row->ad_id, 'campaign_id' => (int) $row->campaign_id, 'ad_group_id' => (int) $row->ad_group_id, 'account_id' => $account->id, 'objective' => $objective, 'currency' => $account->currency, 'current' => $metrics, 'previous' => $prior, 'benchmark' => ['cost_per_result' => $baseline['cost_per_result'], 'roas' => $baseline['roas'], 'ctr' => $baseline['ctr']]];
                });
                foreach ($this->rank($candidates, $baseline, $verified) as $bucket => $items) {
                    $pools[$bucket] = $pools[$bucket]->concat($items->take($perGroup));
                }
            }
        }
        $ids = collect($pools)->flatten(1)->pluck('ad_id')->unique();
        $ads = collect();
        foreach ($ids->chunk(500) as $chunk) $ads = $ads->union(Ad::whereIn('id', $chunk)->get(['id', 'name', 'type', 'creative'])->keyBy('id'));
        $picked = [];
        $seen = [];
        // Round robin across signal categories, then across objective/account groups in each category.
        foreach ($pools as $bucket => $items) $pools[$bucket] = $items->groupBy(function ($item) use ($ads) {
            $ad = $ads->get($item['ad_id']);
            return $item['account_id'].'|'.$item['objective'].'|'.($ad?->creative['format'] ?? $ad?->type ?? 'unknown');
        })->values();
        $remaining = true;
        while (count($picked) < $limit && $remaining) {
            $remaining = false;
            foreach ($pools as $bucket => $groups) {
                foreach ($groups as $group) {
                    if ($group->isEmpty()) continue;
                    $remaining = true;
                    $item = $group->shift();
                    $ad = $ads->get($item['ad_id']);
                    if (! $ad) continue;
                    $creative = $ad->creative ?? [];
                    $identity = $item['account_id'].':'.($creative['creative_id'] ?? $ad->id);
                    if (isset($seen[$identity])) {
                        $picked[$seen[$identity]]['signals'] = array_values(array_unique([...$picked[$seen[$identity]]['signals'], $bucket]));
                        continue;
                    }
                    $seen[$identity] = count($picked);
                    $media = [];
                    foreach ($creative['media'] ?? [] as $index => $asset) if (is_array($asset)) $media[] = ['media_index' => $index, 'type' => $asset['type'] ?? null, 'asset_id' => $asset['asset_id'] ?? null];
                    $picked[] = $item + ['ad_name' => $ad->name, 'creative_id' => $creative['creative_id'] ?? null, 'format' => $creative['format'] ?? $ad->type, 'persona' => $creative['persona'] ?? null, 'angle' => $creative['angle'] ?? null, 'media' => array_slice($media, 0, 10), 'signals' => [$bucket]];
                    if (count($picked) >= $limit) break 2;
                }
            }
        }
        return ['current_range' => $current, 'comparison_range' => $previous, 'screened' => $screened, 'shortlist' => $picked, 'selection_basis' => 'Current creative metadata; verified content deduplication occurs during media quotation. Native period frequency must be obtained from platform diagnostics. Deterioration is a potential fatigue signal, not proof of fatigue.'];
    }

    private function rows(AdAccount $account, array $current, array $previous, array $filters): Collection
    {
        $current = [$current[0], CarbonImmutable::parse($current[1])->addDay()->toDateString()];
        $previous = [$previous[0], CarbonImmutable::parse($previous[1])->addDay()->toDateString()];
        $query = DB::table('metric_snapshots AS m')->join('campaigns AS c', 'c.id', '=', 'm.campaign_id')->where('m.ad_account_id', $account->id)->where('m.scope', 'ad')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('m.metric_date', '>=', $current[0])->where('m.metric_date', '<', $current[1]))->orWhere(fn ($q) => $q->where('m.metric_date', '>=', $previous[0])->where('m.metric_date', '<', $previous[1])))
            ->select('m.ad_id', 'm.campaign_id', 'm.ad_group_id')->selectRaw('COALESCE(c.type, ?) AS objective', [$account->effective_reporting_objective])->groupBy('m.ad_id', 'm.campaign_id', 'm.ad_group_id', 'c.type');
        if (isset($filters['objective'])) $query->where('c.type', $filters['objective']);
        if (isset($filters['parent_id'])) $query->where('m.ad_group_id', $filters['parent_id']);
        if (isset($filters['entity_ids'])) $query->whereIn('m.ad_id', $filters['entity_ids']);
        if (isset($filters['status']) || isset($filters['media_type'])) {
            $query->join('ads AS a', 'a.id', '=', 'm.ad_id');
            if (isset($filters['status'])) $query->whereRaw('LOWER(a.status) = ?', [strtolower($filters['status'])]);
            if (isset($filters['media_type'])) $query->whereRaw('LOWER(a.type) LIKE ?', ['%'.$filters['media_type'].'%']);
        }
        foreach (['current_' => $current, 'previous_' => $previous] as $prefix => $range) {
            foreach (self::CORE as $metric) $query->selectRaw("CASE WHEN COUNT(CASE WHEN m.metric_date >= ? AND m.metric_date < ? THEN 1 END) = COUNT(CASE WHEN m.metric_date >= ? AND m.metric_date < ? THEN m.$metric END) THEN SUM(CASE WHEN m.metric_date >= ? AND m.metric_date < ? THEN m.$metric END) ELSE NULL END AS $prefix$metric", [...$range, ...$range, ...$range]);
        }
        $metrics = $query->havingRaw('SUM(CASE WHEN m.metric_date >= ? AND m.metric_date < ? THEN m.spend ELSE 0 END) > 0', $current)->get();
        if ($metrics->isEmpty()) return $metrics;
        $video = DB::table('meta_video_metrics')->where('ad_account_id', $account->id)->where('metric_date', '>=', min($previous[0], $current[0]))->where('metric_date', '<', max($previous[1], $current[1]))->select('ad_id')->groupBy('ad_id');
        foreach (['current_' => $current, 'previous_' => $previous] as $prefix => $range) foreach (self::VIDEO as $metric) $video->selectRaw("SUM(CASE WHEN metric_date >= ? AND metric_date < ? THEN $metric END) AS $prefix$metric", $range);
        $videoRows = $video->get()->keyBy('ad_id');
        $videoCoverage = [];
        foreach (['current_' => $current, 'previous_' => $previous] as $prefix => $range) $videoCoverage[$prefix] = $account->platform->value === 'meta' && app(\App\Services\MetaCollectionCoverage::class)->inspect($account, 'video', [$range[0], CarbonImmutable::parse($range[1])->subDay()->toDateString()])['verified_complete'];
        return $metrics->map(function ($row) use ($videoRows, $videoCoverage) {
            $video = $videoRows->get($row->ad_id);
            foreach (['current_', 'previous_'] as $prefix) foreach (self::VIDEO as $metric) $row->{$prefix.$metric} = $videoCoverage[$prefix] ? ($video?->{$prefix.$metric} ?? null) : null;
            return $row;
        });
    }

    private function values(object $row, string $prefix, string $objective): array
    {
        $values = [];
        foreach ([...self::CORE, ...self::VIDEO] as $metric) $values[$metric] = $row->{$prefix.$metric} === null ? null : (float) $row->{$prefix.$metric};
        return $this->metrics($values, $objective);
    }

    private function metrics(array $values, string $objective): array
    {
        $type = strtolower($objective);
        $resultKey = str_contains($type, 'sale') || str_contains($type, 'purchase') || str_contains($type, 'ecommerce') ? 'purchases' : (str_contains($type, 'lead') ? 'leads' : (str_contains($type, 'install') || str_contains($type, 'app') ? 'installs' : 'conversions'));
        $ratio = fn ($numerator, $denominator, $factor = 1) => isset($values[$numerator], $values[$denominator]) ? MetricCalculator::divide($values[$numerator] * $factor, $values[$denominator]) : null;
        return $values + ['result_key' => $resultKey, 'results' => $values[$resultKey] ?? null, 'cost_per_result' => $ratio('spend', $resultKey), 'roas' => $ratio('conversion_value', 'spend'), 'ctr' => $ratio('clicks', 'impressions', 100), 'cpm' => $ratio('spend', 'impressions', 1000), 'hook_rate' => $ratio('three_second_plays', 'impressions', 100), 'hold_rate' => $ratio('thruplays', 'three_second_plays', 100), 'thruplay_rate' => $ratio('thruplays', 'impressions', 100), 'completion_rate' => $ratio('p100', 'plays', 100), 'landing_rate' => $ratio('page_visits', 'link_clicks', 100), 'checkout_rate' => $ratio('checkouts', 'page_visits', 100), 'purchase_rate' => $ratio('purchases', 'checkouts', 100), 'frequency' => null];
    }

    private function rank(Collection $items, array $baseline, bool $comparisonVerified): array
    {
        $reliable = $items->filter(fn ($item) => $item['current']['impressions'] >= 1000);
        $sales = ($baseline['result_key'] ?? '') === 'purchases';
        $winners = $reliable->filter(fn ($item) => $item['current']['results'] >= 3 && ($sales
            ? $item['current']['roas'] !== null && $baseline['roas'] > 0 && $item['current']['roas'] >= $baseline['roas']
            : $item['current']['cost_per_result'] !== null && $baseline['cost_per_result'] !== null && $item['current']['cost_per_result'] <= $baseline['cost_per_result']));
        $inefficient = $reliable->filter(fn ($item) => $item['current']['results'] === 0.0 || ($sales
            ? $item['current']['roas'] !== null && $baseline['roas'] > 0 && $item['current']['roas'] < $baseline['roas'] * 0.75
            : $item['current']['cost_per_result'] !== null && $baseline['cost_per_result'] !== null && $item['current']['cost_per_result'] > $baseline['cost_per_result'] * 1.25));
        $deteriorating = $reliable->filter(fn ($item) => $item['previous']['impressions'] >= 1000 && (($item['current']['cost_per_result'] !== null && $item['previous']['cost_per_result'] !== null && $item['current']['cost_per_result'] > $item['previous']['cost_per_result'] * 1.25) || ($item['current']['ctr'] !== null && $item['previous']['ctr'] > 0 && $item['current']['ctr'] < $item['previous']['ctr'] * 0.75)));
        $emerging = $winners->filter(fn ($item) => ($comparisonVerified && ($item['previous']['spend'] ?? 0) <= 0) || ($item['previous']['cost_per_result'] !== null && $item['current']['cost_per_result'] !== null && $item['current']['cost_per_result'] < $item['previous']['cost_per_result'] * 0.8));
        $engaged = $inefficient->filter(fn ($item) => $baseline['ctr'] > 0 && $item['current']['ctr'] >= 1.25 * $baseline['ctr']);
        $sort = fn (Collection $rows) => $rows->sortBy([['current.spend', 'desc'], ['ad_id', 'asc']])->values();
        return ['winner' => $sort($winners), 'inefficient_high_spend' => $sort($inefficient), 'deteriorating' => $sort($deteriorating), 'emerging_winner' => $sort($emerging), 'engagement_without_conversion' => $sort($engaged), 'representative' => $sort($items)];
    }
}
