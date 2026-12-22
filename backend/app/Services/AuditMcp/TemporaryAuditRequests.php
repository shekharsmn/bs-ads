<?php

namespace App\Services\AuditMcp;

use App\Jobs\CollectTemporaryAuditRequest;
use App\Models\AdAccount;
use App\Models\Ad;
use App\Models\AdGroup;
use App\Models\Campaign;
use App\Services\MetricCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class TemporaryAuditRequests
{
    public function initialize(AdAccount $account): array
    {
        $end = CarbonImmutable::now($account->timezone)->subDay();
        $range = [$end->subDays(29)->toDateString(), $end->toDateString()];
        return DB::transaction(function () use ($account, $range) {
            $account = AdAccount::where('temporary', true)->where('status', 'active')->lockForUpdate()->findOrFail($account->id);
            if ($account->temporary_audit_initialized_at) return [];
            $requests = [$this->request($account, 'account', 'day', $range, [], true), $this->request($account, 'campaign', 'period', $range, [], true)];
            $account->forceFill(['temporary_audit_initialized_at' => now()])->save();
            return $requests;
        });
    }

    public function request(AdAccount $account, string $scope, string $grain, array $range, array $filters = [], bool $initial = false, bool $retry = false): object
    {
        ksort($filters);
        foreach ($filters as &$values) if (is_array($values)) { $values = array_values(array_unique(array_map('strval', $values))); sort($values); }
        unset($values);
        $key = hash('sha256', json_encode([$account->platform_connection_id, $account->effective_reporting_objective, $scope, $grain, $range, $filters]));
        return DB::transaction(function () use ($account, $scope, $grain, $range, $filters, $initial, $retry, $key) {
            AdAccount::where('temporary', true)->where('status', 'active')->lockForUpdate()->findOrFail($account->id);
            $query = DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('request_key', $key);
            $existing = $query->first();
            $freshSeconds = CarbonImmutable::parse($range[1])->lt(now($account->timezone)->subDays(28)) ? 30 * 86400 : 6 * 3600;
            if ($existing) {
                $stale = $existing->status === 'complete' && CarbonImmutable::parse($existing->completed_at)->lt(now()->subSeconds($freshSeconds));
                if ($stale || ($retry && $existing->status === 'failed')) {
                    $query->update(['status' => 'pending', 'attempts' => 0, 'lease_token' => null, 'retry_at' => null, 'error_code' => null, 'updated_at' => now()]);
                }
                return $query->first();
            }
            $reused = $this->reuse($account, $scope, $grain, $range, $filters, $freshSeconds, $initial);
            $id = DB::table('temporary_audit_requests')->insertGetId(['ad_account_id' => $account->id, 'request_key' => $key, 'scope' => $scope, 'grain' => $grain, 'start_date' => $range[0], 'end_date' => $range[1], 'filters' => json_encode($filters), 'initial' => $initial, 'created_at' => now(), 'updated_at' => now()] + ($reused === null ? [] : ['status' => 'complete', 'completed_at' => $reused['completed_at'], 'rows' => json_encode($reused['rows'], JSON_THROW_ON_ERROR), 'row_count' => count($reused['rows'])]));
            return DB::table('temporary_audit_requests')->find($id);
        });
    }

    private function reuse(AdAccount $account, string $scope, string $grain, array $range, array $filters, int $freshSeconds, bool $initial): ?array
    {
        // A completed daily report can answer a smaller range or a coarser grain losslessly.
        foreach (DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('scope', $scope)->where('grain', 'day')->where('status', 'complete')->where('start_date', '<=', $range[0])->where('end_date', '>=', $range[1])->where('completed_at', '>=', now()->subSeconds($freshSeconds))->latest('completed_at')->limit(10)->get() as $source) {
            $expectedKey = hash('sha256', json_encode([$account->platform_connection_id, $account->effective_reporting_objective, $scope, 'day', [$source->start_date, $source->end_date], $filters]));
            if ($source->request_key !== $expectedKey) continue;
            $rows = array_values(array_filter($this->rows($source), fn ($row) => $row['start'] >= $range[0] && $row['end'] <= $range[1]));
            return ['rows' => $this->rollup($rows, $range, $grain), 'completed_at' => $source->completed_at];
        }
        if ($filters || ! in_array($scope, ['account', 'campaign'], true)) return null;
        // Preserve and reuse legacy snapshots only when the former collector verified every requested date.
        if ($account->platform->value === 'meta') {
            $coverage = app(\App\Services\MetaCollectionCoverage::class)->inspect($account, $scope, $range);
            if (! $coverage['verified_complete']) return null;
            $freshness = DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->where('mapping_version', \App\Services\MetaCollectionPlanner::mappingVersion($account))->whereBetween('metric_date', $range)->min('verified_at');
        } else {
            $covered = [];
            $freshness = null;
            foreach (DB::table('temporary_audit_windows')->where('ad_account_id', $account->id)->where('status', 'complete')->where('start_date', '<=', $range[1])->where('end_date', '>=', $range[0])->get() as $window) {
                for ($date = CarbonImmutable::parse(max($window->start_date, $range[0])); $date->toDateString() <= min($window->end_date, $range[1]); $date = $date->addDay()) $covered[$date->toDateString()] = true;
                $freshness = $freshness ? min($freshness, $window->updated_at) : $window->updated_at;
            }
            if (count($covered) !== (int) CarbonImmutable::parse($range[0])->diffInDays(CarbonImmutable::parse($range[1]), true) + 1) return null;
        }
        if (! $freshness || (! $initial && CarbonImmutable::parse($freshness)->lt(now()->subSeconds($freshSeconds)))) return null;
        $snapshots = DB::table('metric_snapshots')->where('ad_account_id', $account->id)->where('scope', $scope)->where('metric_date', '>=', $range[0])->where('metric_date', '<', CarbonImmutable::parse($range[1])->addDay()->toDateString())->limit(12001)->get();
        if ($snapshots->count() > 12000) return null;
        $campaigns = Campaign::where('ad_account_id', $account->id)->whereIn('id', $snapshots->pluck('campaign_id')->filter()->unique())->get()->keyBy('id');
        $rows = $snapshots->map(function ($row) use ($account, $campaigns) {
            $campaign = $campaigns->get($row->campaign_id);
            return ['start' => substr($row->metric_date, 0, 10), 'end' => substr($row->metric_date, 0, 10), 'entity' => $campaign ? $campaign->only(['id', 'external_id', 'name', 'type', 'status']) : $account->only(['id', 'external_id', 'name']), 'objective' => $campaign?->type, 'metrics' => array_intersect_key((array) $row, array_flip(['spend', 'impressions', 'clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases']))];
        })->all();
        return ['rows' => $this->rollup($rows, $range, $grain), 'completed_at' => $freshness];
    }

    private function rollup(array $rows, array $range, string $grain): array
    {
        if ($grain === 'day') return $rows;
        return collect($rows)->groupBy(fn ($row) => $row['entity']['id'].':'.($grain === 'month' ? substr($row['start'], 0, 7) : 'period'))->map(function ($group) use ($range, $grain) {
            $row = $group->first();
            $row['start'] = $grain === 'month' ? max(CarbonImmutable::parse($row['start'])->startOfMonth()->toDateString(), $range[0]) : $range[0];
            $row['end'] = $grain === 'month' ? min(CarbonImmutable::parse($row['start'])->endOfMonth()->toDateString(), $range[1]) : $range[1];
            $row['metrics'] = $this->totals($group->all());
            return $row;
        })->values()->all();
    }

    public function dispatch(?int $accountId = null): void
    {
        if ($accountId === null) AdAccount::where('temporary', true)->where('status', 'active')->whereNull('temporary_audit_initialized_at')->chunkById(50, fn ($accounts) => $accounts->each(fn ($account) => $this->initialize($account)));
        // Recover a lost queue delivery or a worker that died before publishing.
        DB::table('temporary_audit_requests')->when($accountId, fn ($q) => $q->where('ad_account_id', $accountId))->whereIn('status', ['queued', 'running'])->where('updated_at', '<', now()->subMinutes(20))->update(['status' => 'failed', 'lease_token' => null, 'error_code' => 'worker_timeout', 'updated_at' => now()]);
        foreach (DB::table('temporary_audit_requests')->when($accountId, fn ($q) => $q->where('ad_account_id', $accountId))->where('status', 'pending')->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))->orderByDesc('initial')->orderBy('id')->limit(50)->get(['id', 'ad_account_id']) as $request) {
            $token = (string) Str::uuid();
            $claimed = DB::transaction(function () use ($request, $token) {
                $account = AdAccount::where('temporary', true)->where('status', 'active')->lockForUpdate()->find($request->ad_account_id);
                if (! $account || DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->whereIn('status', ['queued', 'running'])->exists()) return false;
                if ($account->platform->value === 'meta' && Cache::has('meta-collection:cooldown:'.$account->platform_connection_id)) return false;
                return DB::table('temporary_audit_requests')->where('id', $request->id)->where('status', 'pending')->update(['status' => 'queued', 'lease_token' => $token, 'updated_at' => now()]);
            });
            if (! $claimed) continue;
            try { CollectTemporaryAuditRequest::dispatch($request->id, $token); }
            catch (\Throwable) { DB::table('temporary_audit_requests')->where('id', $request->id)->where('lease_token', $token)->update(['status' => 'pending', 'lease_token' => null, 'retry_at' => now()->addMinute(), 'updated_at' => now()]); }
        }
    }

    public function history(int $accountId, int $limit): array
    {
        // Never sort or transfer the potentially large JSON evidence for a status listing.
        return DB::table('temporary_audit_requests')->where('ad_account_id', $accountId)
            ->orderByDesc('initial')->orderByDesc('id')->limit($limit)
            ->get(['id', 'scope', 'grain', 'start_date', 'end_date', 'initial', 'status', 'error_code', 'completed_at', 'row_count', 'processed_rows'])
            ->map(fn ($request) => $this->status($request))->all();
    }

    public function status(object $request): array
    {
        return ['id' => $request->id, 'scope' => $request->scope, 'grain' => $request->grain, 'start_date' => $request->start_date, 'end_date' => $request->end_date, 'initial' => (bool) $request->initial, 'status' => $request->status, 'error_code' => $request->error_code, 'completed_at' => $request->completed_at, 'row_count' => $request->row_count, 'processed_rows' => $request->processed_rows];
    }

    public function rows(object $request): array
    {
        return $request->rows ? json_decode($request->rows, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function dailyPlan(AdAccount $account, object $request): array
    {
        $range = [$request->start_date, $request->end_date];
        if ($request->grain !== 'day') return ['rows' => [], 'ranges' => [$range], 'freshness' => null];
        $filters = json_decode($request->filters, true, 512, JSON_THROW_ON_ERROR);
        $covered = [];
        $rows = [];
        $freshness = null;
        foreach (DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('scope', $request->scope)->where('grain', 'day')->where('status', 'complete')->where('start_date', '<=', $range[1])->where('end_date', '>=', $range[0])->where('completed_at', '>=', now()->subHours(6))->latest('completed_at')->limit(20)->get() as $source) {
            $expected = hash('sha256', json_encode([$account->platform_connection_id, $account->effective_reporting_objective, $request->scope, 'day', [$source->start_date, $source->end_date], $filters]));
            if ($source->request_key !== $expected) continue;
            $dates = [];
            for ($date = CarbonImmutable::parse(max($source->start_date, $range[0])); $date->toDateString() <= min($source->end_date, $range[1]); $date = $date->addDay()) {
                if (! isset($covered[$date->toDateString()])) $dates[$date->toDateString()] = true;
            }
            foreach ($this->rows($source) as $row) if (isset($dates[$row['start']])) $rows[] = $row;
            if ($dates) $freshness = $freshness ? min($freshness, $source->completed_at) : $source->completed_at;
            $covered += $dates;
        }
        $missing = [];
        for ($date = CarbonImmutable::parse($range[0]); $date->toDateString() <= $range[1]; $date = $date->addDay()) {
            if (isset($covered[$date->toDateString()])) continue;
            $last = array_key_last($missing);
            if ($last !== null && $missing[$last][1] === $date->subDay()->toDateString()) $missing[$last][1] = $date->toDateString();
            else $missing[] = [$date->toDateString(), $date->toDateString()];
        }
        return ['rows' => $rows, 'ranges' => $missing, 'freshness' => $freshness];
    }

    public function publish(AdAccount $account, object $request, string $token, array $rows, ?string $freshness = null): void
    {
        DB::transaction(function () use ($account, $request, $token, $rows, $freshness) {
            $account = AdAccount::where('temporary', true)->where('status', 'active')->lockForUpdate()->find($account->id);
            $query = DB::table('temporary_audit_requests')->where('id', $request->id)->where('lease_token', $token)->where('status', 'running');
            if (! $account || ! $query->exists()) return;
            $entities = [];
            foreach ($rows as &$row) {
                if (isset($row['entity'])) continue;
                $key = implode(':', [$row['campaign_external_id'], $row['ad_group_external_id'], $row['ad_external_id']]);
                if (! array_key_exists($key, $entities)) $entities[$key] = $this->entity($account, $row);
                $row['entity'] = $entities[$key];
            }
            unset($row);
            $query->update(['status' => 'complete', 'lease_token' => null, 'completed_at' => $freshness ?? now(), 'error_code' => null, 'row_count' => count($rows), 'processed_rows' => count($rows), 'rows' => json_encode($rows, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            $account->forceFill(['last_collected_at' => now()])->save();
        });
    }

    private function entity(AdAccount $account, array $row): array
    {
        if (! $row['campaign_external_id']) return ['id' => $account->id, 'name' => $account->name, 'external_id' => $account->external_id];
        $campaign = Campaign::firstOrCreate(['ad_account_id' => $account->id, 'external_id' => $row['campaign_external_id']], ['name' => $row['campaign_name'] ?? $row['campaign_external_id'], 'status' => 'unknown', 'type' => $row['objective'] ?? 'unknown']);
        if (! $row['ad_group_external_id']) return $campaign->only(['id', 'external_id', 'name', 'type', 'status']);
        $group = AdGroup::firstOrCreate(['campaign_id' => $campaign->id, 'external_id' => $row['ad_group_external_id']], ['name' => $row['ad_group_name'] ?? $row['ad_group_external_id'], 'status' => 'unknown']);
        if (! $row['ad_external_id']) return $group->only(['id', 'external_id', 'name', 'campaign_id', 'status']);
        $ad = Ad::firstOrCreate(['ad_group_id' => $group->id, 'external_id' => $row['ad_external_id']], ['name' => $row['ad_name'] ?? $row['ad_external_id'], 'status' => 'unknown']);
        if (! empty($row['creative'])) $ad->update(['creative' => $row['creative'], 'creative_refreshed_at' => now()]);
        return $ad->only(['id', 'external_id', 'name', 'ad_group_id', 'status', 'creative']);
    }

    public function totals(array $rows): ?array
    {
        if (! $rows) return null;
        $totals = [];
        foreach (['spend', 'impressions', 'clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases'] as $metric) {
            $values = array_column(array_column($rows, 'metrics'), $metric);
            $totals[$metric] = count($values) === count($rows) && ! in_array(null, $values, true) ? array_sum($values) : null;
        }
        $result = MetricCalculator::derived($totals);
        unset($result['frequency']);
        if ($totals['conversion_value'] === null) $result['roas'] = null;
        return $result;
    }

    public function select(array $rows, AdAccount $account, array $context = [], int $limit = 8): array
    {
        $groups = collect($rows)->groupBy(fn ($row) => $row['entity']['id'])->map(fn ($group) => ['entity' => $group->first()['entity'], 'metrics' => $this->totals($group->all()), 'objective' => $group->first()['objective'] ?? null])->values();
        $totalSpend = $groups->sum('metrics.spend');
        $ranked = $groups->filter(fn ($row) => $row['metrics']['spend'] > 0)->sortByDesc('metrics.spend')->values();
        $minimumSpend = max($totalSpend * 0.005, (float) $ranked->pluck('metrics.spend')->median() / 2);
        $selected = [];
        foreach ($ranked as $row) {
            $share = $totalSpend > 0 ? $row['metrics']['spend'] / $totalSpend : 0;
            if ($row['metrics']['spend'] < $minimumSpend) continue;
            $objective = strtolower((string) ($context['objective'] ?? $row['objective'] ?? $account->effective_reporting_objective));
            $sales = str_contains($objective, 'sales') || str_contains($objective, 'ecommerce') || str_contains($objective, 'purchase') || ($row['metrics']['conversion_value'] ?? 0) > 0;
            $metric = $sales ? 'roas' : 'cpa';
            $value = $row['metrics'][$metric];
            $peers = $ranked->filter(fn ($peer) => $peer['objective'] === $row['objective'] && $peer['metrics'][$metric] !== null)->pluck('metrics.'.$metric);
            $benchmark = $context[$sales ? 'target_roas' : 'target_cpa'] ?? $peers->median();
            $deviation = $value !== null && $benchmark > 0 ? abs($value / $benchmark - 1) : 0;
            $noConversions = $row['metrics']['conversions'] === 0.0 || $row['metrics']['conversions'] === 0;
            if ($share < 0.03 && $deviation < 0.5 && ! $noConversions) continue;
            $row['spend_share'] = round($share, 4);
            $row['benchmark_metric'] = $metric;
            $row['benchmark'] = $benchmark;
            $row['selection_reason'] = $noConversions ? 'spend_without_conversions' : ($deviation >= 0.25 ? 'efficiency_outlier' : 'material_spend');
            $row['score'] = $share * (1 + min(3, $deviation) + ($noConversions ? 1 : 0));
            $selected[] = $row;
        }
        return collect($selected)->sortByDesc('score')->take($limit)->values()->all();
    }
}
