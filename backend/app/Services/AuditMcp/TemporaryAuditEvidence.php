<?php

namespace App\Services\AuditMcp;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdGroup;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TemporaryAuditEvidence
{
    public function __construct(private TemporaryAuditRequests $requests) {}

    public function read(AdAccount $account, string $tool, array $range, array $input, bool $collect = true): array
    {
        $level = $tool === 'get_audit_overview' ? 'account' : ($tool === 'get_creative_performance' ? 'ad' : ($input['level'] ?? 'campaign'));
        $days = (int) CarbonImmutable::parse($range[0])->diffInDays(CarbonImmutable::parse($range[1]), true) + 1;
        $grain = $input['grain'] ?? ($level === 'account' ? ($days <= 60 ? 'day' : 'month') : ($days > 90 && $level === 'campaign' ? 'month' : 'period'));
        if ($grain === 'week') $grain = 'day';
        $filters = $this->filters($account, $level, $input);
        $states = [];
        $campaigns = null;
        if ($level === 'account' || (in_array($level, ['ad_group', 'ad'], true) && ! $filters)) {
            $campaigns = $this->find($account, 'campaign', $days > 90 ? 'month' : 'period', $range, [], $collect, $input['retry'] ?? false);
            if ($campaigns) $states[] = $this->requests->status($campaigns);
            if ($level !== 'account') {
                if (! $campaigns || $campaigns->status !== 'complete') return $this->response($account, $range, $level, [], $states, $input, $days);
                $selected = $this->requests->select($this->requests->rows($campaigns), $account, $input['business_context'] ?? []);
                $filters['campaign'] = array_column(array_column($selected, 'entity'), 'external_id');
                if (! $filters['campaign']) return $this->response($account, $range, $level, [], $states, $input, $days) + ['selection' => [], 'reason' => 'No material spend-bearing campaigns in the requested period.'];
            }
        }
        $request = $this->find($account, $level, $grain, $range, $filters, $collect, $input['retry'] ?? false);
        if ($request) $states[] = $this->requests->status($request);
        $rows = $request ? $this->requests->rows($request) : [];
        $comparison = null;
        if (isset($input['comparison_start'], $input['comparison_end'])) {
            $previous = [$input['comparison_start'], $input['comparison_end']];
            $first = CarbonImmutable::parse($previous[0], $account->timezone);
            $last = CarbonImmutable::parse($previous[1], $account->timezone);
            abort_if($first->gt($last) || $first->lt($last->addDay()->subYear()) || $last->gte(CarbonImmutable::now($account->timezone)->startOfDay()), 422, 'Choose up to 12 months of completed comparison dates.');
            $comparison = $this->find($account, $level, $grain, $previous, $filters, $collect, $input['retry'] ?? false);
            if ($comparison) $states[] = $this->requests->status($comparison);
        }
        if ($tool === 'get_creative_performance' && $request?->status === 'complete' && $rows) {
            $selected = $this->requests->select($rows, $account, $input['business_context'] ?? [], 10);
            $ids = array_column(array_column($selected, 'entity'), 'external_id');
            if ($ids) {
                $creative = $this->find($account, 'ad', 'period', $range, ['ad' => $ids, 'creative' => true], $collect, $input['retry'] ?? false);
                if ($creative) $states[] = $this->requests->status($creative);
                $rows = $creative ? $this->requests->rows($creative) : [];
                $request = $creative;
            }
        }
        foreach ($rows as &$row) {
            unset($row['creative']);
            if (isset($row['entity']['creative'])) $row['entity']['creative'] = AuditEvidenceService::creativeContent($row['entity']['creative']);
        }
        unset($row);
        if (isset($input['objective'])) $rows = array_values(array_filter($rows, fn ($row) => strcasecmp((string) $row['objective'], $input['objective']) === 0));
        if (isset($input['status'])) $rows = array_values(array_filter($rows, fn ($row) => strcasecmp((string) ($row['entity']['status'] ?? ''), $input['status']) === 0));
        if (isset($input['media_type'])) $rows = array_values(array_filter($rows, fn ($row) => collect($row['entity']['creative']['media'] ?? [])->contains(fn ($media) => str_contains(strtolower((string) ($media['type'] ?? '')), $input['media_type'])) || str_contains(strtolower((string) ($row['entity']['creative']['format'] ?? '')), $input['media_type'])));
        $result = $this->response($account, $range, $level, $rows, $states, $input, $days, $request?->status === 'complete');
        if ($level === 'account') {
            $campaignRows = $campaigns ? $this->requests->rows($campaigns) : [];
            $result['accounts'] = [['account' => $account->only(['id', 'name', 'external_id', 'currency', 'platform', 'timezone', 'temporary']), 'current' => $this->requests->totals($rows), 'comparison' => $comparison ? $this->requests->totals($this->requests->rows($comparison)) : null, 'series' => $rows, 'monthly_history' => $grain === 'month' ? $rows : [], 'freshness' => $request?->completed_at]];
            $result['campaign_selection'] = $this->requests->select($campaignRows, $account, $input['business_context'] ?? []);
            $result['campaign_monthly_series'] = $days > 90 ? array_slice($campaignRows, 0, 100) : [];
            $result['campaign_collection'] = $campaigns ? $this->requests->status($campaigns) : null;
        } elseif ($level === 'campaign') {
            $result['selection'] = $this->requests->select($rows, $account, $input['business_context'] ?? []);
        }
        if ($comparison && $level !== 'account') {
            $previousRows = collect($this->requests->rows($comparison))->groupBy(fn ($row) => $row['entity']['id']);
            foreach ($result['rows'] as &$row) $row['comparison_metrics'] = $this->requests->totals($previousRows->get($row['entity']['id'], collect())->all());
            unset($row);
        }
        $result['selection_scope'] = $filters;
        return $result;
    }

    private function find(AdAccount $account, string $scope, string $grain, array $range, array $filters, bool $collect, bool $retry): ?object
    {
        if ($collect) return $this->requests->request($account, $scope, $grain, $range, $filters, false, $retry);
        ksort($filters);
        foreach ($filters as &$values) if (is_array($values)) { $values = array_values(array_unique(array_map('strval', $values))); sort($values); }
        unset($values);
        $key = hash('sha256', json_encode([$account->platform_connection_id, $account->effective_reporting_objective, $scope, $grain, $range, $filters]));
        return DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('request_key', $key)->first();
    }

    private function filters(AdAccount $account, string $level, array $input): array
    {
        $campaigns = Campaign::where('ad_account_id', $account->id);
        $groups = AdGroup::whereIn('campaign_id', (clone $campaigns)->select('id'));
        $ads = Ad::whereIn('ad_group_id', (clone $groups)->select('id'));
        $filters = [];
        if (isset($input['parent_id'])) {
            $model = match ($level) { 'ad_group' => (clone $campaigns), 'ad' => (clone $groups), default => null };
            abort_unless($model, 422, 'Select a valid parent entity.');
            $parent = $model->find($input['parent_id']);
            abort_unless($parent, 404);
            $filters[$level === 'ad' ? 'ad_group' : 'campaign'] = [$parent->external_id];
        }
        if (! empty($input['entity_ids'])) {
            $model = match ($level) { 'campaign' => $campaigns, 'ad_group' => $groups, 'ad' => $ads, default => null };
            abort_unless($model, 422);
            $ids = $model->whereIn('id', $input['entity_ids'])->pluck('external_id')->all();
            abort_unless(count($ids) === count(array_unique($input['entity_ids'])), 404);
            $filters[$level] = $ids;
        }
        if (isset($input['provider_campaign_id'])) {
            abort_unless((clone $campaigns)->where('external_id', $input['provider_campaign_id'])->exists(), 404);
            $filters['campaign'] = [$input['provider_campaign_id']];
        }
        return $filters;
    }

    private function response(AdAccount $account, array $range, string $level, array $rows, array $states, array $input, int $days, bool $complete = false): array
    {
        $grouped = collect($rows)->groupBy(fn ($row) => $row['entity']['id'])->map(fn ($group) => ['account_id' => $account->id, 'currency' => $account->currency, 'entity' => $group->first()['entity'], 'objective' => $group->first()['objective'] ?? null, 'metrics' => $this->requests->totals($group->all()), 'series' => $group->all()])->values();
        $sort = $input['sort'] ?? 'spend';
        $grouped = $grouped->sortByDesc('metrics.'.$sort)->values();
        $offset = (int) ($input['cursor'] ?? 0);
        $limit = (int) ($input['limit'] ?? 25);
        $page = $grouped->slice($offset, $limit)->values()->all();
        $status = collect($states)->contains('status', 'failed') ? 'failed' : (collect($states)->contains(fn ($state) => $state['status'] !== 'complete') ? 'collecting' : ($complete ? 'complete' : 'unavailable'));
        return ['period' => ['start' => $range[0], 'end' => $range[1], 'timezone' => $account->timezone], 'level' => $level, 'status' => $status, 'collection_requests' => $states, 'coverage' => [['account_id' => $account->id, 'verified_days' => $complete ? $days : 0, 'requested_days' => $days, 'status' => $complete ? 'complete_dates' : 'unavailable']], 'rows' => $page, 'total_rows' => $grouped->count(), 'next_cursor' => $offset + count($page) < $grouped->count() ? $offset + count($page) : null];
    }
}
