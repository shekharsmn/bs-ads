<?php

namespace App\Services\AuditMcp;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdGroup;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\ConversionMapping;
use App\Models\User;
use App\Services\ClientAccess;
use App\Services\MetricCalculator;
use App\Shopify\CommerceReadService;
use App\Shopify\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AuditEvidenceService
{
    private const METRICS = ['spend', 'impressions', 'clicks', 'link_clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases'];

    public function __construct(private readonly AuditProviderDiagnostics $providers, private readonly CommerceReadService $commerce, private readonly GoogleAuditReports $googleReports) {}

    public function scopes(User $user, array $input): array
    {
        $data = Validator::make($input, ['search' => 'sometimes|string|max:100', 'platform' => 'sometimes|in:meta,google', 'cursor' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100'])->validate();
        $accounts = AdAccount::query()->with('client:id,name,objective,goals,primary_analytics_connection_id')->where(function ($query) use ($user) {
            $query->whereIn('client_id', ClientAccess::clientsFor($user)->select('clients.id'));
            if ($user->canRunPerformanceAudits() && ! $user->isClient()) {
                $query->orWhere(fn ($temp) => $temp->where('temporary', true)->whereNull('client_id')->where('status', 'active'));
            }
        });
        if (! empty($data['search'])) {
            $search = '%'.$data['search'].'%';
            $accounts->where(fn ($query) => $query->where('name', 'like', $search)->orWhere('external_id', 'like', $search)->orWhereHas('client', fn ($query) => $query->where('name', 'like', $search)));
        }
        if (! empty($data['platform'])) {
            $accounts->where('platform', $data['platform']);
        }
        $total = $accounts->count();
        $offset = (int) ($data['cursor'] ?? 0);
        $limit = (int) ($data['limit'] ?? 30);
        $rows = $accounts->orderBy('id')->offset($offset)->limit($limit)->get()->map(fn ($account) => $this->account($account))->all();

        return $this->page($rows, $total, $offset);
    }

    public function read(User $user, string $tool, array $input): array
    {
        $data = Validator::make($input, [
            'scope' => 'required|in:account,client', 'scope_id' => 'required|integer|min:1',
            'start' => 'sometimes|required_with:end|date_format:Y-m-d', 'end' => 'sometimes|required_with:start|date_format:Y-m-d',
            'comparison_start' => 'sometimes|required_with:comparison_end|date_format:Y-m-d', 'comparison_end' => 'sometimes|required_with:comparison_start|date_format:Y-m-d',
            'grain' => 'sometimes|in:day,week,month,period', 'level' => 'sometimes|in:campaign,ad_group,ad',
            'retry' => 'sometimes|boolean',
            'parent_id' => 'sometimes|integer|min:1', 'entity_ids' => 'sometimes|array|max:100', 'entity_ids.*' => 'integer|min:1',
            'status' => 'sometimes|string|max:40', 'objective' => 'sometimes|string|max:80', 'media_type' => 'sometimes|in:image,video,carousel,text',
            'sort' => 'sometimes|in:spend,conversions,leads,purchases,conversion_value', 'cursor' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100',
            'shortlist' => 'sometimes|boolean',
            'category' => 'sometimes|in:delivery,audience,placement,device,geo,search_terms,keywords,negatives,conversion_actions,pixel_health,change_history,creative_video,history,comprehensive,google_report,period_reach,batch',
            'reach_level' => 'sometimes|in:account,campaign,ad_group,ad',
            'report' => 'sometimes|string|in:'.implode(',', array_keys(GoogleAuditReports::reports())),
            'report_names' => 'sometimes|array|min:1|max:6',
            'report_names.*' => 'required|string|distinct|max:100',
            'diagnostic_cursor' => 'sometimes|string|max:60000',
            'provider_campaign_id' => 'sometimes|string|regex:/^[0-9]{1,20}$/',
            'provider_ad_group_id' => 'sometimes|string|regex:/^[0-9]{1,20}$/',
            'provider_asset_group_id' => 'sometimes|string|regex:/^[0-9]{1,20}$/',
            'provider_audience_id' => 'sometimes|string|regex:/^[0-9]{1,20}$/',
            'pixel_id' => 'sometimes|string|regex:/^[0-9]{1,32}$/',
            'campaign_id' => 'sometimes|integer|min:1', 'business_context' => 'sometimes|array:objective,target_cpa,target_cpl,target_roas,aov,qualified_leads,actual_sales,persona',
            'business_context.objective' => 'sometimes|string|max:300', 'business_context.persona' => 'sometimes|string|max:500',
            'business_context.target_cpa' => 'sometimes|numeric|min:0', 'business_context.target_cpl' => 'sometimes|numeric|min:0',
            'business_context.target_roas' => 'sometimes|numeric|min:0', 'business_context.aov' => 'sometimes|numeric|min:0',
            'business_context.qualified_leads' => 'sometimes|numeric|min:0', 'business_context.actual_sales' => 'sometimes|numeric|min:0',
        ])->validate();
        if (isset($data['start']) !== isset($data['end']) || isset($data['comparison_start']) !== isset($data['comparison_end'])) {
            throw ValidationException::withMessages(['dates' => 'Provide both dates for each range.']);
        }
        [$client, $accounts] = $this->resolve($user, $data['scope'], (int) $data['scope_id']);
        $timezone = $data['scope'] === 'account' ? $accounts->first()->timezone : $client->timezone;
        $end = CarbonImmutable::parse($data['end'] ?? CarbonImmutable::now($timezone)->subDay()->toDateString(), $timezone);
        $start = CarbonImmutable::parse($data['start'] ?? $end->subDays(29)->toDateString(), $timezone);
        $this->validateRange($start, $end, $timezone);
        $googleDiagnostic = $tool === 'get_platform_diagnostics' && in_array($data['category'] ?? '', ['comprehensive', 'google_report'], true);
        if ($tool === 'get_platform_diagnostics' && $data['scope'] !== 'account' && ! $googleDiagnostic) {
            throw ValidationException::withMessages(['scope' => 'Platform diagnostics require an individual account.']);
        }
        $range = [$start->toDateString(), $end->toDateString()];
        $base = ['scope' => $data['scope'], 'scope_id' => (int) $data['scope_id'], 'client_id' => $client?->id, 'temporary' => $client === null, 'period' => ['start' => $range[0], 'end' => $range[1], 'timezone' => $timezone], 'as_of' => now()->toIso8601String(), 'attribution' => 'Platform-reported conversions and conversion value; accounts retain separate attribution.', 'metric_definitions' => ['ctr' => 'All clicks divided by impressions (%)', 'link_ctr' => 'Reported link clicks divided by impressions (%)', 'conversion_rate' => 'Canonical conversions divided by all clicks (%)', 'roas' => 'Attributed conversion value divided by spend', 'reach_frequency' => 'Only provider-native period values are valid. Use platform diagnostics.']];

        if ($data['scope'] === 'account' && $accounts->first()->temporary && in_array($tool, ['get_audit_overview', 'get_entity_performance', 'get_creative_performance'], true)) {
            $account = $accounts->first();
            $result = app(TemporaryAuditEvidence::class)->read($account, $tool, $range, $data);
            app(TemporaryAuditRequests::class)->dispatch($account->id);
            AuditAccountAccess::authorize($user, $account->id);
            return $base + $result;
        }
        if ($data['scope'] === 'account' && $accounts->first()->temporary && $tool === 'get_tracking_and_funnel') {
            $account = $accounts->first();
            $requests = app(TemporaryAuditRequests::class);
            $request = $requests->request($account, 'account', $start->diffInDays($end, true) >= 60 ? 'month' : 'day', $range);
            $requests->dispatch($account->id);
            $metrics = $requests->totals($requests->rows($request));
            $result = $this->tracking(null, $accounts, $range);
            $result['platforms'][0]['funnel'] = $metrics === null ? null : array_intersect_key($metrics, array_flip(['impressions', 'clicks', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases']));
            $result['collection_requests'] = [$requests->status($request)];
            $result['coverage'] = [['account_id' => $account->id, 'status' => $request->status === 'complete' ? 'complete_dates' : 'unavailable', 'requested_days' => (int) $start->diffInDays($end, true) + 1, 'verified_days' => $request->status === 'complete' ? (int) $start->diffInDays($end, true) + 1 : 0]];
            AuditAccountAccess::authorize($user, $account->id);
            return $base + $result;
        }
        $result = $base + match ($tool) {
            'get_audit_overview' => $this->overview($client, $accounts, $start, $end, $data),
            'get_entity_performance' => $this->entities($accounts, $range, $data, false),
            'get_creative_performance' => ($data['shortlist'] ?? false) ? $this->creativeShortlist($accounts, $start, $end, $data) : $this->entities($accounts, $range, $data + ['level' => 'ad'], true),
            'get_tracking_and_funnel' => $this->tracking($client, $accounts, $range),
            'get_platform_diagnostics' => $googleDiagnostic ? $this->googleDiagnostics($accounts, $range, $data) : $this->diagnostics($accounts->first(), $range, $data),
            default => throw ValidationException::withMessages(['tool' => 'Unknown audit tool.']),
        };
        if ($data['scope'] === 'account') AuditAccountAccess::authorize($user, (int) $data['scope_id']);

        return $result;
    }

    private function resolve(User $user, string $scope, int $identifier): array
    {
        if ($scope === 'account') {
            $account = AuditAccountAccess::authorize($user, $identifier);
            $client = $account->client;

            return [$client, collect([$account])];
        }
        $client = ClientAccess::authorize($user, $identifier);

        return [$client, $client->adAccounts()->orderBy('id')->get()->each(fn ($account) => $account->setRelation('client', $client))];
    }

    private function validateRange(CarbonImmutable $start, CarbonImmutable $end, string $timezone): void
    {
        if ($start->gt($end) || $end->gt(CarbonImmutable::now($timezone)->subDay()->startOfDay()) || $start->lt($end->addDay()->subYear())) {
            throw ValidationException::withMessages(['period' => 'Choose up to 12 months of completed calendar days.']);
        }
    }

    private function account(AdAccount $account): array
    {
        $requests = $account->temporary ? app(TemporaryAuditRequests::class)->history($account->id, 20) : null;
        return $account->only(['id', 'client_id', 'external_id', 'name', 'platform', 'currency', 'timezone', 'status', 'temporary', 'effective_reporting_objective', 'monthly_budget', 'target_costs', 'last_collected_at']) + ['client' => $account->client?->only(['id', 'name', 'objective', 'goals']), 'ga4_connected' => (bool) $account->client?->primary_analytics_connection_id, 'collection_requests' => $requests];
    }

    private function query(Collection $accounts, string $level, array $range)
    {
        return DB::table('metric_snapshots')->whereIn('metric_snapshots.ad_account_id', $accounts->pluck('id'))->where('metric_snapshots.scope', $level)->where('metric_snapshots.metric_date', '>=', $range[0])->where('metric_snapshots.metric_date', '<', CarbonImmutable::parse($range[1])->addDay()->toDateString());
    }

    private function sums($query, array $groups = [])
    {
        $query->select($groups)->selectRaw('COUNT(*) AS row_count, COUNT(DISTINCT metric_date) AS data_days, MIN(metric_date) AS first_date, MAX(metric_date) AS last_date, MAX(collected_at) AS freshness');
        foreach (self::METRICS as $key) {
            $query->selectRaw("CASE WHEN COUNT({$key}) = COUNT(*) THEN SUM({$key}) ELSE NULL END AS {$key}");
        }

        return $groups ? $query->groupBy($groups) : $query;
    }

    private function metrics(?object $row): ?array
    {
        if (! $row || ! $row->row_count) {
            return null;
        }
        $values = [];
        foreach (self::METRICS as $key) {
            $values[$key] = $row->{$key} === null ? null : (float) $row->{$key};
        }
        $result = MetricCalculator::derived($values);
        unset($result['frequency']);
        $ratios = ['ctr' => ['clicks', 'impressions', 100], 'cpc' => ['spend', 'clicks', 1], 'cpm' => ['spend', 'impressions', 1000], 'cpa' => ['spend', 'conversions', 1], 'cpl' => ['spend', 'leads', 1], 'cpi' => ['spend', 'installs', 1], 'conversion_rate' => ['conversions', 'clicks', 100], 'roas' => ['conversion_value', 'spend', 1], 'cpp' => ['spend', 'purchases', 1], 'link_ctr' => ['link_clicks', 'impressions', 100]];
        foreach ($ratios as $key => [$numerator, $denominator, $factor]) {
            $result[$key] = ($values[$numerator] ?? null) === null || ($values[$denominator] ?? null) === null ? null : MetricCalculator::divide($values[$numerator] * $factor, $values[$denominator]);
        }

        return $result;
    }

    private function coverage(Collection $accounts, string $level, array $range): array
    {
        $dates = $this->query($accounts, $level, $range)->select('ad_account_id', 'metric_date')->distinct()->get()->groupBy('ad_account_id');
        $first = CarbonImmutable::parse($range[0]);
        $expected = collect(range(0, (int) $first->diffInDays(CarbonImmutable::parse($range[1]))))->map(fn ($day) => $first->addDays($day)->toDateString());

        return $accounts->map(function ($account) use ($dates, $expected, $level, $range) {
            $covered = $dates->get($account->id, collect())->pluck('metric_date')->map(fn ($date) => substr((string) $date, 0, 10))->sort()->values();
            $result = ['account_id' => $account->id, 'level' => $level, 'source' => 'sharkads_metric_snapshots', 'first_date' => $covered->first(), 'last_date' => $covered->last(), 'observed_days' => $covered->count(), 'requested_days' => $expected->count(), 'missing_dates' => $expected->diff($covered)->values()->all(), 'status' => $covered->isEmpty() ? 'unavailable' : ($covered->count() === $expected->count() ? 'complete_dates' : 'partial_dates')];
            if ($account->platform === \App\Enums\Platform::Meta) {
                $verified = app(\App\Services\MetaCollectionCoverage::class)->inspect($account, $level, $range);
                $result += $verified;
                if (\App\Services\MetaCollectionPlanner::enabled($account)) {
                    $result['missing_dates'] = $verified['unverified_dates'];
                    $result['status'] = $verified['verified_complete'] ? 'complete_dates' : ($covered->isEmpty() && ! $verified['verified_days'] ? 'unavailable' : 'partial_dates');
                }
            }
            return $result;
        })->all();
    }

    private function overview(?Client $client, Collection $accounts, CarbonImmutable $start, CarbonImmutable $end, array $data): array
    {
        $range = [$start->toDateString(), $end->toDateString()];
        $days = (int) $start->diffInDays($end) + 1;
        $compareEnd = CarbonImmutable::parse($data['comparison_end'] ?? $start->subDay()->toDateString(), $start->timezone);
        $compareStart = CarbonImmutable::parse($data['comparison_start'] ?? $compareEnd->subDays($days - 1)->toDateString(), $start->timezone);
        $this->validateRange($compareStart, $compareEnd, $start->timezoneName);
        $comparison = [$compareStart->toDateString(), $compareEnd->toDateString()];
        $historyRange = [$end->addDay()->subYear()->toDateString(), $range[1]];
        $byObjective = $this->sums($this->query($accounts, 'campaign', $range)->join('campaigns', 'campaigns.id', '=', 'metric_snapshots.campaign_id'), ['metric_snapshots.ad_account_id', 'campaigns.type'])->selectRaw('COUNT(DISTINCT metric_snapshots.campaign_id) AS campaign_count')->get()->groupBy('ad_account_id');
        $previousByObjective = $this->sums($this->query($accounts, 'campaign', $comparison)->join('campaigns', 'campaigns.id', '=', 'metric_snapshots.campaign_id'), ['metric_snapshots.ad_account_id', 'campaigns.type'])->selectRaw('COUNT(DISTINCT metric_snapshots.campaign_id) AS campaign_count')->get()->groupBy('ad_account_id');
        $accountRows = $accounts->map(function ($account) use ($range, $comparison, $historyRange, $data, $byObjective, $previousByObjective) {
            $one = collect([$account]);
            $current = $this->sums($this->query($one, 'account', $range))->first();
            $previous = $this->sums($this->query($one, 'account', $comparison))->first();
            $history = $this->dailySeries($one, $historyRange, 'month');
            $grain = $data['grain'] ?? 'week';

            $currentObjectives = $byObjective->get($account->id, collect())->keyBy('type');
            $previousObjectives = $previousByObjective->get($account->id, collect())->keyBy('type');
            $objectiveRows = $currentObjectives->keys()->merge($previousObjectives->keys())->unique()->map(function ($type) use ($currentObjectives, $previousObjectives) {
                $current = $currentObjectives->get($type);
                $previous = $previousObjectives->get($type);
                return ['current_campaign_type' => $type, 'campaign_count' => (int) ($current?->campaign_count ?? 0), 'metrics' => $this->metrics($current), 'comparison_metrics' => $this->metrics($previous)];
            })->values()->all();

            return ['account' => $this->account($account), 'current' => $this->metrics($current), 'comparison' => $this->metrics($previous), 'freshness' => $current?->freshness, 'series' => $this->dailySeries($one, $range, $grain), 'monthly_history' => $history, 'spend_by_objective' => $objectiveRows, 'history_coverage' => $this->coverage($one, 'account', $historyRange)[0], 'audit_readiness' => \App\Services\MetaCollectionPlanner::enabled($account) ? app(\App\Services\MetaCollectionCoverage::class)->readiness($account) : null];
        });
        $spendGroups = $accountRows->groupBy(fn ($row) => $row['account']['currency'])->map(fn ($rows, $currency) => ['currency' => $currency, 'observed_spend' => $rows->whereNotNull('current')->sum('current.spend'), 'accounts_with_metrics' => $rows->whereNotNull('current')->count(), 'account_count' => $rows->count()])->values();

        return ['client' => $client?->only(['id', 'name', 'objective', 'goals']), 'user_business_context' => $data['business_context'] ?? null, 'comparison_period' => ['start' => $comparison[0], 'end' => $comparison[1]], 'history_period' => ['start' => $historyRange[0], 'end' => $historyRange[1]], 'accounts' => $accountRows->all(), 'spend_by_currency' => $spendGroups->all(), 'coverage' => $this->coverage($accounts, 'account', $range), 'comparison_coverage' => $this->coverage($accounts, 'account', $comparison), 'history_note' => 'Missing dates are not zero. For native historical account aggregates use get_platform_diagnostics category history. For temporary accounts, admins can load additional normalized history in Connections.'];
    }

    private function dailySeries(Collection $accounts, array $range, string $grain): array
    {
        $rows = $this->sums($this->query($accounts, 'account', $range), ['metric_date'])->orderBy('metric_date')->get();
        return $rows->groupBy(function ($row) use ($grain) {
            $date = CarbonImmutable::parse($row->metric_date);

            return match ($grain) { 'month' => $date->format('Y-m'), 'week' => $date->startOfWeek()->toDateString(), default => $date->toDateString() };
        })->map(function ($group, $period) {
            $total = (object) ['row_count' => $group->sum('row_count')];
            foreach (self::METRICS as $key) {
                $total->{$key} = $group->whereNotNull($key)->count() !== $group->count() ? null : $group->sum($key);
            }

            return ['period' => $period, 'first_date' => $group->min('first_date'), 'last_date' => $group->max('last_date'), 'observed_days' => $group->count(), 'metrics' => $this->metrics($total)];
        })->values()->all();
    }

    private function entities(Collection $accounts, array $range, array $data, bool $creative): array
    {
        $level = $creative ? 'ad' : ($data['level'] ?? 'campaign');
        [$table, $id, $model, $parent] = match ($level) {
            'campaign' => ['campaigns', 'campaign_id', Campaign::class, null],
            'ad_group' => ['ad_groups', 'ad_group_id', AdGroup::class, 'campaign_id'],
            'ad' => ['ads', 'ad_id', Ad::class, 'ad_group_id'],
        };
        $query = $this->query($accounts, $level, $range)->join($table, "$table.id", '=', "metric_snapshots.$id");
        if (isset($data['parent_id'])) {
            if (! $parent) {
                throw ValidationException::withMessages(['parent_id' => 'Campaigns have no parent entity.']);
            }
            $query->where("metric_snapshots.$parent", $data['parent_id']);
        }
        if (isset($data['entity_ids'])) $query->whereIn("metric_snapshots.$id", $data['entity_ids']);
        if (isset($data['status'])) $query->whereRaw("LOWER($table.status) = ?", [strtolower($data['status'])]);
        if (isset($data['objective'])) {
            if ($level !== 'campaign') $query->join('campaigns', 'campaigns.id', '=', 'metric_snapshots.campaign_id');
            $query->where('campaigns.type', $data['objective']);
        }
        if ($creative && isset($data['media_type'])) {
            $query->whereRaw('LOWER(ads.type) LIKE ?', ['%'.$data['media_type'].'%']);
        }
        $grouped = $this->sums($query, ["metric_snapshots.$id", 'metric_snapshots.ad_account_id']);
        $total = DB::query()->fromSub(clone $grouped, 'audit_entities')->count();
        $offset = (int) ($data['cursor'] ?? 0);
        $limit = (int) ($data['limit'] ?? 25);
        $rows = $grouped->orderByDesc($data['sort'] ?? 'spend')->orderBy("metric_snapshots.$id")->offset($offset)->limit($limit)->get();
        $models = $model::whereIn('id', $rows->pluck($id))->get()->keyBy('id');
        if ($level === 'ad_group') $models->load('campaign:id,type');
        if ($level === 'ad') $models->load('adGroup.campaign:id,type');
        $start = CarbonImmutable::parse($range[0]);
        $days = (int) $start->diffInDays(CarbonImmutable::parse($range[1]), true) + 1;
        $previousEnd = CarbonImmutable::parse($data['comparison_end'] ?? $start->subDay()->toDateString());
        $previousStart = CarbonImmutable::parse($data['comparison_start'] ?? $previousEnd->subDays($days - 1)->toDateString());
        $comparison = [$previousStart->toDateString(), $previousEnd->toDateString()];
        if ($previousStart->gt($previousEnd) || $previousStart->lt($previousEnd->addDay()->subYear()) || $previousEnd->gt(CarbonImmutable::now($accounts->first()?->timezone ?? 'UTC')->subDay()->startOfDay())) throw ValidationException::withMessages(['comparison_period' => 'Choose up to 12 months of completed calendar days.']);
        $previousRows = $this->sums($this->query($accounts, $level, $comparison)->whereIn("metric_snapshots.$id", $rows->pluck($id)), [$id, 'ad_account_id'])->get()->keyBy(fn ($row) => $row->ad_account_id.':'.$row->{$id});
        $coverage = $this->coverage($accounts, $level, $range);
        $comparisonCoverage = $this->coverage($accounts, $level, $comparison);
        $verifiedAccounts = collect($coverage)->keyBy('account_id');
        $verifiedComparisons = collect($comparisonCoverage)->keyBy('account_id');
        $accountTotals = $this->sums($this->query($accounts, 'account', $range), ['ad_account_id'])->get()->keyBy('ad_account_id');
        $accountsById = $accounts->keyBy('id');
        $firstSeen = $creative ? DB::table('metric_snapshots')->whereIn('ad_account_id', $accounts->pluck('id'))->where('scope', 'ad')->whereIn('ad_id', $rows->pluck($id))->where('spend', '>', 0)->groupBy('ad_id')->selectRaw('ad_id, MIN(metric_date) AS first_spend_date')->pluck('first_spend_date', 'ad_id') : collect();
        $items = $rows->map(function ($row) use ($models, $id, $accountsById, $accountTotals, $creative, $firstSeen, $level, $previousRows, $verifiedAccounts, $verifiedComparisons) {
            $entity = $models->get($row->{$id});
            $account = $accountsById->get($row->ad_account_id);
            $metrics = $this->metrics($row);
            $previous = $this->metrics($previousRows->get($row->ad_account_id.':'.$row->{$id}));
            $totals = $accountTotals->get($row->ad_account_id);
            $payload = $entity->only(['id', 'external_id', 'name', 'type', 'status', 'campaign_id', 'ad_group_id', 'daily_budget', 'lifetime_budget']);
            if ($creative) {
                $payload['creative'] = self::creativeContent($entity->creative ?? []);
                $payload['creative_refreshed_at'] = $entity->creative_refreshed_at;
                $payload['first_observed_spend_date'] = $firstSeen->get($entity->id);
            }

            $objective = match ($level) {'campaign' => $entity->type, 'ad_group' => $entity->campaign?->type, 'ad' => $entity->adGroup?->campaign?->type} ?: $account->effective_reporting_objective;
            $verified = ($verifiedAccounts->get($account->id)['verified_complete'] ?? false) && ($verifiedComparisons->get($account->id)['verified_complete'] ?? false);
            return ['account_id' => $account->id, 'platform' => $account->platform->value, 'currency' => $account->currency, 'entity' => $payload, 'objective' => $objective, 'metrics' => $metrics, 'comparison_metrics' => $previous, 'signals' => $this->performanceSignals($objective, $metrics, $previous, $verified), 'observed_days' => $row->data_days, 'first_date' => $row->first_date, 'last_date' => $row->last_date, 'freshness' => $row->freshness, 'spend_share_of_account' => MetricCalculator::divide((float) $row->spend, (float) ($totals?->spend ?? 0)), 'conversion_share_of_account' => MetricCalculator::divide((float) $row->conversions, (float) ($totals?->conversions ?? 0))];
        })->all();

        return $this->page($items, $total, $offset) + ['level' => $level, 'coverage' => $coverage, 'comparison_period' => ['start' => $comparison[0], 'end' => $comparison[1]], 'comparison_coverage' => $comparisonCoverage, 'settings_as_of' => 'Current stored metadata, not historical configuration.', 'creative_video_metrics' => $creative ? 'Use shortlist=true for coverage-aware persisted video evidence and native diagnostics for period reach.' : null];
    }

    private function performanceSignals(string $objective, ?array $current, ?array $previous, bool $verified): array
    {
        if (! $current || ! $previous) return [];
        $type = strtolower($objective);
        $metric = str_contains($type, 'sale') || str_contains($type, 'ecommerce') ? 'roas' : (str_contains($type, 'lead') ? 'cpl' : (str_contains($type, 'install') || str_contains($type, 'app') ? 'cpi' : 'cpa'));
        $prior = $previous[$metric] ?? null;
        $today = $current[$metric] ?? null;
        if ($prior === null || $prior <= 0 || $today === null || ($current['impressions'] ?? 0) < 1000) return [];
        $change = ($today / $prior - 1) * 100;
        $declined = $metric === 'roas' ? $change < -25 : $change > 25;
        $improved = $metric === 'roas' ? $change > 25 : $change < -25;
        if (! $declined && ! $improved) return [];
        return [['signal' => $declined ? 'efficiency_deterioration' : 'efficiency_improvement', 'metric' => $metric, 'current' => $today, 'comparison' => $prior, 'change_percent' => round($change, 2), 'confidence' => $verified ? 'verified_date_coverage' : 'observed_data_only', 'recommendation' => $declined ? 'Inspect delivery, creative and conversion evidence before reallocating budget.' : 'Assess volume and business targets before increasing budget.']];
    }

    private function creativeShortlist(Collection $accounts, CarbonImmutable $start, CarbonImmutable $end, array $data): array
    {
        $days = (int) $start->diffInDays($end) + 1;
        $previousEnd = CarbonImmutable::parse($data['comparison_end'] ?? $start->subDay()->toDateString(), $start->timezone);
        $previousStart = CarbonImmutable::parse($data['comparison_start'] ?? $previousEnd->subDays($days - 1)->toDateString(), $start->timezone);
        $this->validateRange($previousStart, $previousEnd, $start->timezoneName);
        $current = [$start->toDateString(), $end->toDateString()];
        $previous = [$previousStart->toDateString(), $previousEnd->toDateString()];
        return app(CreativeAuditScreening::class)->shortlist($accounts, $current, $previous, min(40, (int) ($data['limit'] ?? 30)), $data) + ['coverage' => $this->coverage($accounts, 'ad', $current), 'comparison_coverage' => $this->coverage($accounts, 'ad', $previous)];
    }

    public static function creativeContent(array $creative): array
    {
        $result = array_intersect_key($creative, array_flip(['creative_id', 'type', 'format', 'headline', 'headlines', 'descriptions', 'body', 'message', 'primary_text', 'primary_texts', 'title', 'call_to_action', 'cta', 'destination_url', 'destination_urls', 'final_urls', 'link_url', 'concept', 'persona', 'angle', 'analysis']));
        $result['media'] = collect($creative['media'] ?? [])->filter(fn ($item) => is_array($item))->take(10)->map(function ($item, $index) {
            $media = array_intersect_key($item, array_flip(['type', 'asset_id', 'video_id', 'name', 'title', 'description', 'provider']));
            $media['media_index'] = $index;
            foreach (['preview_url', 'provider_url'] as $field) {
                $url = $item[$field] ?? null;
                $host = is_string($url) ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
                if (is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https' && preg_match('/(^|\.)(fbcdn\.net|googleusercontent\.com|gstatic\.com|ytimg\.com|youtube\.com)$/', $host) && ! preg_match('/[?&](access_token|token|key|secret)=/i', $url)) $media[$field] = $url;
            }

            return $media;
        })->values()->all();

        return $result;
    }

    private function tracking(?Client $client, Collection $accounts, array $range): array
    {
        $platforms = $accounts->map(function ($account) use ($range, $accounts) {
            $row = $this->sums($this->query(collect([$account]), 'account', $range))->first();
            $metrics = $this->metrics($row);
            return ['account' => $this->account($account), 'funnel' => $metrics === null ? null : array_intersect_key($metrics, array_flip(['impressions', 'clicks', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases'])), 'conversion_mappings' => ConversionMapping::where('client_id', $account->client_id)->where('platform', $account->platform->value)->where('active', true)->get(['external_action', 'canonical_metric', 'weight', 'version']), 'provider_tracking' => $accounts->count() === 1 ? $this->providers->read($account, 'conversion_actions', $range, 50) : ['status' => 'requires_account_drilldown', 'reason' => 'Use get_platform_diagnostics category conversion_actions on this individual account.']];
        });
        if ($client === null) {
            return ['platforms' => $platforms->all(), 'coverage' => $this->coverage($accounts, 'account', $range), 'ga4' => ['status' => 'unavailable', 'reason' => 'Temporary accounts have no client analytics.'], 'shopify' => ['status' => 'unavailable'], 'qualified_crm_leads' => ['status' => 'unavailable']];
        }
        $ga4Query = DB::table('client_analytics_snapshots')->where('client_id', $client->id)->where('analytics_connection_id', $client->primary_analytics_connection_id)->whereBetween('metric_date', $range);
        $ga4 = $ga4Query->select('channel_group')->selectRaw('SUM(sessions) AS sessions, SUM(add_to_carts) AS add_to_carts, SUM(checkouts) AS checkouts, SUM(purchases) AS purchases, SUM(leads) AS leads, MIN(metric_date) AS first_date, MAX(metric_date) AS last_date, COUNT(DISTINCT metric_date) AS observed_days, MAX(collected_at) AS freshness')->groupBy('channel_group')->get();
        $stores = config('shopify.enabled') ? Store::where('client_id', $client->id)->get()->map(fn (Store $store) => $this->commerce->report($store, ['period' => 'custom', 'from' => $range[0], 'to' => $range[1]]))->all() : [];

        return ['platforms' => $platforms->all(), 'coverage' => $this->coverage($accounts, 'account', $range), 'ga4' => ['scope' => 'client_wide_website', 'lead_event' => $client->analytics_lead_event, 'status' => $ga4->isEmpty() ? 'unavailable' : 'observed', 'channels' => $ga4->all()], 'shopify' => ['scope' => 'client_wide_commerce', 'status' => $stores ? 'observed' : 'unavailable', 'stores' => $stores], 'qualified_crm_leads' => ['status' => 'unavailable', 'reason' => 'No linked CRM outcomes in SharkAds.']];
    }

    private function diagnostics(AdAccount $account, array $range, array $data): array
    {
        if (($data['category'] ?? '') === 'batch') {
            return $this->diagnosticBatch($account, $range, $data);
        }
        if ($account->platform->value === 'google') {
            $reports = match ($data['category'] ?? '') {
                'placement' => ['placements', 'placement_groups', 'pmax_placements', 'campaign_channels'],
                'audience' => ['ad_group_audiences', 'pmax_audience_signals', 'audience_definitions', 'audience_performance'],
                'creative_video' => ['video_engagement'],
                default => [],
            };
            if ($reports !== []) {
                return $this->diagnosticBatch($account, $range, array_replace($data, ['category' => 'batch', 'report_names' => $reports]));
            }
        }
        if (($data['category'] ?? '') === 'period_reach') {
            $level = $data['reach_level'] ?? 'account';
            $ids = $data['entity_ids'] ?? [];
            $external = [];
            if ($ids && $level !== 'account') {
                $query = match ($level) {
                    'campaign' => Campaign::where('ad_account_id', $account->id),
                    'ad_group' => AdGroup::whereHas('campaign', fn ($q) => $q->where('ad_account_id', $account->id)),
                    'ad' => Ad::whereHas('adGroup.campaign', fn ($q) => $q->where('ad_account_id', $account->id)),
                };
                $external = $query->whereIn('id', $ids)->pluck('external_id')->all();
                abort_unless(count($external) === count(array_unique($ids)), 404);
            }
            return $this->providers->periodReach($account, $level, $range, $external, $level === 'account' ? 1 : (int) ($data['limit'] ?? 50));
        }
        $campaign = isset($data['campaign_id']) ? $account->campaigns()->findOrFail($data['campaign_id']) : null;

        return $this->providers->read($account, $data['category'] ?? 'delivery', $range, (int) ($data['limit'] ?? 50), $campaign?->external_id, $data['pixel_id'] ?? null);
    }

    private function diagnosticBatch(AdAccount $account, array $range, array $data): array
    {
        $names = $data['report_names'] ?? [];
        $google = $account->platform->value === 'google';
        $allowed = $google ? array_keys(GoogleAuditReports::reports()) : ['delivery', 'audience', 'placement', 'device', 'geo', 'conversion_actions', 'creative_video', 'history', 'period_reach', 'pixel_health'];
        if (! $names || array_diff($names, $allowed) || isset($data['diagnostic_cursor'])) {
            throw ValidationException::withMessages(['report_names' => 'Choose up to six report names for this account platform. Use individual report calls for continuation cursors.']);
        }
        $started = microtime(true);
        $results = [];
        // Keep one tool response small enough for both MCP clients. Each report retains its own cursor.
        $limit = min((int) ($data['limit'] ?? 20), intdiv(100, count($names)));
        foreach ($names as $name) {
            $input = array_replace($data, ['limit' => $limit, 'category' => $google ? 'google_report' : $name, 'report' => $name]);
            $results[$name] = $google ? $this->googleDiagnostics(collect([$account]), $range, $input) : $this->diagnostics($account, $range, $input);
            if (microtime(true) - $started >= 12) {
                break;
            }
        }
        $remaining = array_values(array_diff($names, array_keys($results)));

        return ['status' => $remaining || collect($results)->contains(fn ($result) => in_array($result['status'] ?? '', ['partial', 'unavailable', 'unsupported'], true)) ? 'partial' : 'complete', 'reports' => $results, 'remaining_report_names' => $remaining, 'note' => 'Continue individual report next_cursor values with category google_report and that report name. Reuse category batch for remaining_report_names.'];
    }

    private function googleDiagnostics(Collection $accounts, array $range, array $data): array
    {
        $report = $data['category'] === 'google_report' ? ($data['report'] ?? null) : null;
        if ($data['category'] === 'google_report' && $report === null) {
            throw ValidationException::withMessages(['report' => 'Choose a Google report name.']);
        }
        $accounts = $accounts->filter(fn (AdAccount $account) => $account->platform->value === 'google')->values();
        if ($accounts->isEmpty()) {
            return ['status' => 'unsupported', 'reason' => 'No Google Ads account is available in this scope.', 'next_cursor' => null];
        }
        $filters = array_filter([
            'campaign' => $data['provider_campaign_id'] ?? null,
            'ad_group' => $data['provider_ad_group_id'] ?? null,
            'asset_group' => $data['provider_asset_group_id'] ?? null,
            'audience' => $data['provider_audience_id'] ?? null,
        ]);
        if (isset($filters['audience']) && $report !== 'audience_definitions') {
            throw ValidationException::withMessages(['provider_audience_id' => 'Use this filter with the audience_definitions report.']);
        }
        if (isset($data['campaign_id'])) {
            if ($data['scope'] !== 'account') {
                throw ValidationException::withMessages(['campaign_id' => 'Campaign filters require account scope.']);
            }
            $filters['campaign'] = $accounts->first()->campaigns()->findOrFail($data['campaign_id'])->external_id;
        }
        if ($filters && $data['scope'] !== 'account') {
            throw ValidationException::withMessages(['scope' => 'Entity filters require an individual account.']);
        }
        $signature = hash('sha256', json_encode([$data['scope'], $data['scope_id'], $range, $report, $filters]));
        $index = 0;
        $reportCursor = null;
        if (isset($data['diagnostic_cursor'])) {
            try {
                $state = json_decode(Crypt::decryptString($data['diagnostic_cursor']), true, flags: JSON_THROW_ON_ERROR);
                if ($state['signature'] !== $signature) {
                    throw new \InvalidArgumentException('Mismatched scope');
                }
                $index = $accounts->search(fn (AdAccount $account) => $account->id === $state['account_id']);
                if ($index === false) {
                    throw new \InvalidArgumentException('Account no longer available');
                }
                $reportCursor = $state['report_cursor'];
            } catch (\Throwable) {
                throw ValidationException::withMessages(['diagnostic_cursor' => 'Invalid or expired audit cursor. Restart with the original scope and date range.']);
            }
        }
        $result = $this->googleReports->read($accounts[$index], $range, (int) ($data['limit'] ?? 50), $report, $reportCursor, $filters);
        $nextReport = $result['next_cursor'];
        $nextAccount = $nextReport ? $accounts[$index] : $accounts->get($index + 1);
        $result['account_status'] = $result['status'];
        if ($nextAccount) {
            $result['status'] = 'partial';
        }
        $result['next_cursor'] = $nextAccount ? Crypt::encryptString(json_encode(['signature' => $signature, 'account_id' => $nextAccount->id, 'report_cursor' => $nextReport])) : null;
        $result['account_ids'] = $accounts->pluck('id')->all();
        $result['has_more_accounts'] = $index + 1 < $accounts->count();

        return $result;
    }

    private function page(array $rows, int $total, int $offset): array
    {
        $next = $offset + count($rows);

        return ['rows' => $rows, 'total_rows' => $total, 'returned_rows' => count($rows), 'next_cursor' => $rows && $next < $total ? $next : null];
    }
}
