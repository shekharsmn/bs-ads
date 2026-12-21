<?php

namespace App\Services;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdGroup;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\ClientPortalAccountScope;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PerformanceReadService
{
    private const SUM_COLUMNS = ['spend', 'impressions', 'reach', 'clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value'];

    private const FUNNEL_COLUMNS = ['link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases'];

    public function __construct(
        private readonly PerformanceObjectiveClassifier $objectives,
        private readonly CreativePerformanceService $creatives,
    ) {}

    public function accounts(User $user): array
    {
        $clientIds = ClientAccess::clientsFor($user)->pluck('id');
        $accounts = AdAccount::query()->with('client:id,name,objective')->whereIn('client_id', $clientIds)
            ->where('status', 'active')->orderBy('name')->get();

        return $accounts->groupBy(fn (AdAccount $account) => $account->client_id.'|'.$account->platform->value.'|'.$account->currency)
            ->map(function ($platformAccounts): array {
                /** @var AdAccount $first */
                $first = $platformAccounts->first();
                $classifiedRows = $platformAccounts->flatMap(fn (AdAccount $account) => $this->commandCenterRows($account));
                $thirtyDaySpend = $classifiedRows->groupBy('result_type')->map->sum('spend');
                $resultType = $this->objectives->winning($thirtyDaySpend, $first->effective_reporting_objective);
                $windows = collect(['yesterday' => 1, 'last_7_days' => 7, 'last_30_days' => 30])
                    ->mapWithKeys(function (int $days, string $key) use ($classifiedRows, $resultType) {
                        $rows = $classifiedRows->where('result_type', $resultType)->filter(fn (array $row) => $row['days_ago'] < $days);
                        $spend = (float) $rows->sum('spend');
                        $results = (float) $rows->sum('results');

                        return [$key => [
                            'spend' => $spend,
                            'results' => $results,
                            'cpr' => MetricCalculator::divide($spend, $results),
                        ]];
                    });

                return [
                    'id' => $first->id,
                    'name' => $first->name,
                    'external_id' => $first->external_id,
                    'account_ids' => $platformAccounts->pluck('id')->values(),
                    'account_count' => $platformAccounts->count(),
                    'platform' => $first->platform->value,
                    'currency' => $first->currency,
                    'timezone' => $first->timezone,
                    'client' => $first->client,
                    'result_type' => $resultType,
                    'freshness_timestamp' => $platformAccounts->pluck('last_collected_at')->filter()->min()?->toIso8601String(),
                    'windows' => $windows,
                ];
            })->sortBy(fn (array $row) => strtolower(($row['client']['name'] ?? '').' '.$row['platform']))
            ->values()->all();
    }

    private function commandCenterRows(AdAccount $account)
    {
        $yesterday = CarbonImmutable::now($account->timezone)->subDay()->startOfDay();
        $start = $yesterday->subDays(29)->toDateString();
        $end = $yesterday->toDateString();
        $campaignRows = DB::table('metric_snapshots')
            ->leftJoin('campaigns', 'campaigns.id', '=', 'metric_snapshots.campaign_id')
            ->where('metric_snapshots.ad_account_id', $account->id)
            ->where('metric_snapshots.scope', 'campaign')
            ->whereDate('metric_snapshots.metric_date', '>=', $start)
            ->whereDate('metric_snapshots.metric_date', '<=', $end)
            ->get(['metric_snapshots.*', 'campaigns.type as campaign_type']);
        $campaignDates = $campaignRows->pluck('metric_date')->map(fn ($date) => CarbonImmutable::parse($date)->toDateString())->unique();
        $accountRows = DB::table('metric_snapshots')
            ->where('ad_account_id', $account->id)->where('scope', 'account')
            ->whereDate('metric_date', '>=', $start)->whereDate('metric_date', '<=', $end)->get()
            ->reject(fn ($row) => $campaignDates->contains(CarbonImmutable::parse($row->metric_date)->toDateString()));

        return $campaignRows->concat($accountRows)->map(function ($row) use ($account, $yesterday): array {
            $resultType = $this->objectives->classify($row, $account->effective_reporting_objective);
            $leads = (float) ($row->leads ?? 0);
            $purchases = (float) ($row->purchases ?? 0);
            $installs = (float) ($row->installs ?? 0);
            $results = match ($resultType) {
                'sales' => $purchases,
                'installs' => $installs,
                default => $leads,
            };
            if ($results <= 0 && $leads <= 0 && $purchases <= 0 && $installs <= 0) {
                $results = (float) ($row->conversions ?? 0);
            }

            return [
                'result_type' => $resultType,
                'spend' => (float) ($row->spend ?? 0),
                'results' => $results,
                'days_ago' => CarbonImmutable::parse($row->metric_date, $account->timezone)->startOfDay()->diffInDays($yesterday),
            ];
        });
    }

    public function overview(AdAccount $account, string $start, string $end): array
    {
        $summaryRow = $this->aggregate($account->id, 'account', $start, $end)->first();
        $seriesRows = $this->aggregate($account->id, 'account', $start, $end, ['metric_snapshots.metric_date'])
            ->orderBy('metric_snapshots.metric_date')->get();

        return [
            'account' => $this->accountPayload($account),
            'reporting_dates' => ['start' => $start, 'end' => $end],
            'freshness_timestamp' => $summaryRow?->freshness ? CarbonImmutable::parse($summaryRow->freshness)->toIso8601String() : null,
            'metrics' => $summaryRow ? $this->metrics($this->rowTotals($summaryRow)) : $this->metrics([]),
            'funnel' => $this->funnel($account, $summaryRow),
            'series' => $seriesRows->map(fn ($row) => [
                'date' => CarbonImmutable::parse($row->metric_date)->toDateString(),
                'metrics' => $this->metrics($this->rowTotals($row)),
            ])->values(),
            'creative_performance' => $this->creatives->account($account, $start, $end),
            'audit_readiness' => MetaCollectionPlanner::enabled($account) ? app(MetaCollectionCoverage::class)->readiness($account) : null,
        ];
    }

    public function portalOverview(AdAccount $account, ClientPortalAccountScope $scope, string $start, string $end): array
    {
        if ($scope->visibility_mode === ClientPortalAccountScope::ALL_CAMPAIGNS) {
            return $this->overview($account, $start, $end) + ['visibility_mode' => $scope->visibility_mode];
        }

        $campaignIds = $scope->campaignIds() ?? [];
        $summaryRow = $this->aggregateScope($account->id, 'campaign', $start, $end, [], $campaignIds)->first();
        $seriesRows = $this->aggregateScope($account->id, 'campaign', $start, $end, ['metric_snapshots.metric_date'], $campaignIds)
            ->orderBy('metric_snapshots.metric_date')->get();

        return [
            'account' => $this->accountPayload($account),
            'reporting_dates' => ['start' => $start, 'end' => $end],
            'freshness_timestamp' => $summaryRow?->freshness ? CarbonImmutable::parse($summaryRow->freshness)->toIso8601String() : null,
            'metrics' => $summaryRow ? $this->metrics($this->rowTotals($summaryRow)) : $this->metrics([]),
            'funnel' => $this->funnel($account, $summaryRow),
            'series' => $seriesRows->map(fn ($row) => [
                'date' => CarbonImmutable::parse($row->metric_date)->toDateString(),
                'metrics' => $this->metrics($this->rowTotals($row)),
            ])->values(),
            'visibility_mode' => $scope->visibility_mode,
            'creative_performance' => $this->creatives->account($account, $start, $end, $campaignIds),
        ];
    }

    public function portalClientOverview(Client $client, $scopes, string $start, string $end): array
    {
        $accounts = AdAccount::query()->with('client:id,name,objective')->whereIn('id', collect($scopes)->pluck('ad_account_id'))->orderBy('name')->get()->keyBy('id');
        $summaryRows = collect();
        $seriesRows = collect();
        $accountRows = collect($scopes)->map(function (ClientPortalAccountScope $scope) use ($accounts, $start, $end, $summaryRows, $seriesRows) {
            $account = $accounts->get($scope->ad_account_id);
            if (! $account) {
                return null;
            }
            $campaignIds = $scope->campaignIds();
            $sourceScope = $campaignIds === null ? 'account' : 'campaign';
            $summary = $this->aggregateScope($account->id, $sourceScope, $start, $end, [], $campaignIds)->first();
            $daily = $this->aggregateScope($account->id, $sourceScope, $start, $end, ['metric_snapshots.metric_date'], $campaignIds)
                ->orderBy('metric_snapshots.metric_date')->get();
            if ($summary) {
                $summaryRows->push((object) [...(array) $summary, 'currency' => $account->currency]);
            }
            $daily->each(fn ($row) => $seriesRows->push((object) [...(array) $row, 'currency' => $account->currency]));

            return [
                'account' => $this->accountPayload($account),
                'freshness_timestamp' => $summary?->freshness ? CarbonImmutable::parse($summary->freshness)->toIso8601String() : null,
                'metrics' => $summary ? $this->metrics($this->rowTotals($summary)) : $this->metrics([]),
                'visibility_mode' => $scope->visibility_mode,
            ];
        })->filter()->values();

        $currencyGroups = $accountRows->pluck('account.currency')->unique()->sort()->values()->map(function (string $currency) use ($summaryRows, $seriesRows) {
            $summaries = $summaryRows->where('currency', $currency);
            $daily = $seriesRows->where('currency', $currency)->groupBy(fn ($row) => CarbonImmutable::parse($row->metric_date)->toDateString());
            $freshness = $summaries->pluck('freshness')->filter()->max();

            return [
                'currency' => $currency,
                'freshness_timestamp' => $freshness ? CarbonImmutable::parse($freshness)->toIso8601String() : null,
                'metrics' => $this->metrics($this->sumRows($summaries)),
                'series' => $daily->map(fn ($rows, $date) => ['date' => $date, 'metrics' => $this->metrics($this->sumRows($rows))])->values(),
            ];
        });

        $campaignIdsByAccount = collect($scopes)->mapWithKeys(fn (ClientPortalAccountScope $scope) => [
            $scope->ad_account_id => $scope->campaignIds(),
        ])->all();

        return [
            'reporting_dates' => ['start' => $start, 'end' => $end],
            'accounts' => $accountRows,
            'currency_groups' => $currencyGroups,
            'analytics_funnel' => $this->clientAnalyticsFunnel($client, $start, $end),
            'creative_performance' => $this->creatives->client($client, $start, $end, $campaignIdsByAccount),
        ];
    }

    public function clientOverview(Client $client, string $start, string $end): array
    {
        $accounts = $client->adAccounts()->orderBy('name')->get();
        $accountIds = $accounts->pluck('id');
        $totalsByAccount = $this->aggregateMany($accountIds->all(), $start, $end, ['metric_snapshots.ad_account_id'])
            ->get()->keyBy('ad_account_id');

        $accountRows = $accounts->map(function (AdAccount $account) use ($client, $totalsByAccount): array {
            $row = $totalsByAccount->get($account->id);

            return [
                'account' => $this->accountPayload($account->setRelation('client', $client)),
                'freshness_timestamp' => $row?->freshness ? CarbonImmutable::parse($row->freshness)->toIso8601String() : null,
                'metrics' => $row ? $this->metrics($this->rowTotals($row)) : $this->metrics([]),
            ];
        })->values();

        $summaryRows = $this->aggregateMany($accountIds->all(), $start, $end, ['ad_accounts.currency'])
            ->get()->keyBy('currency');
        $seriesRows = $this->aggregateMany($accountIds->all(), $start, $end, ['ad_accounts.currency', 'metric_snapshots.metric_date'])
            ->orderBy('metric_snapshots.metric_date')->get()->groupBy('currency');

        $currencyGroups = $accounts->pluck('currency')->unique()->sort()->values()->map(function (string $currency) use ($summaryRows, $seriesRows): array {
            $summary = $summaryRows->get($currency);

            return [
                'currency' => $currency,
                'freshness_timestamp' => $summary?->freshness ? CarbonImmutable::parse($summary->freshness)->toIso8601String() : null,
                'metrics' => $summary ? $this->metrics($this->rowTotals($summary)) : $this->metrics([]),
                'series' => collect($seriesRows->get($currency, []))->map(fn ($row) => [
                    'date' => CarbonImmutable::parse($row->metric_date)->toDateString(),
                    'metrics' => $this->metrics($this->rowTotals($row)),
                ])->values(),
            ];
        });

        return [
            'reporting_dates' => ['start' => $start, 'end' => $end],
            'accounts' => $accountRows,
            'currency_groups' => $currencyGroups,
            'analytics_funnel' => $this->clientAnalyticsFunnel($client, $start, $end),
            'creative_performance' => $this->creatives->client($client, $start, $end),
        ];
    }

    public function account(AdAccount $account): array
    {
        return $this->accountPayload($account->loadMissing('client:id,name,objective'));
    }

    public function campaigns(AdAccount $account, string $start, string $end, ?array $campaignIds = null): array
    {
        $rows = $this->aggregateScope($account->id, 'campaign', $start, $end, ['metric_snapshots.campaign_id'], $campaignIds)->get();
        $models = Campaign::query()->whereIn('id', $rows->pluck('campaign_id')->filter())->get()->keyBy('id');

        return ['campaigns' => $rows->map(fn ($row) => [
            'campaign' => $models->get($row->campaign_id),
            'metrics' => $this->metrics($this->rowTotals($row)),
            'funnel' => $this->funnel($account, $row),
        ])->filter(fn ($row) => $row['campaign'])->sortByDesc('metrics.spend')->values()];
    }

    public function adGroups(AdAccount $account, Campaign $campaign, string $start, string $end): array
    {
        $rows = $this->aggregate($account->id, 'ad_group', $start, $end, ['metric_snapshots.ad_group_id'])
            ->where('metric_snapshots.campaign_id', $campaign->id)->get();
        $models = AdGroup::query()->whereIn('id', $rows->pluck('ad_group_id')->filter())->get()->keyBy('id');

        return [
            'campaign' => $campaign,
            'metrics' => $this->entityMetrics($account->id, 'campaign', 'campaign_id', $campaign->id, $start, $end),
            'funnel' => $this->entityFunnel($account, 'campaign', 'campaign_id', $campaign->id, $start, $end),
            'series' => $this->entitySeries($account->id, 'campaign', 'campaign_id', $campaign->id, $start, $end),
            'ad_groups' => $rows->map(fn ($row) => [
                'ad_group' => $models->get($row->ad_group_id),
                'metrics' => $this->metrics($this->rowTotals($row)),
                'funnel' => $this->funnel($account, $row),
            ])->filter(fn ($row) => $row['ad_group'])->sortByDesc('metrics.spend')->values(),
        ];
    }

    public function ads(AdAccount $account, Campaign $campaign, AdGroup $adGroup, string $start, string $end): array
    {
        $rows = $this->aggregate($account->id, 'ad', $start, $end, ['metric_snapshots.ad_id'])
            ->where('metric_snapshots.campaign_id', $campaign->id)
            ->where('metric_snapshots.ad_group_id', $adGroup->id)->get();
        $models = \App\Models\Ad::query()->whereIn('id', $rows->pluck('ad_id')->filter())->get()->keyBy('id');
        $creativePerformance = $this->creatives->account($account, $start, $end);
        $verdicts = collect([...$creativePerformance['winners'], ...$creativePerformance['did_not_work'], ...$creativePerformance['not_enough_data']])
            ->keyBy('ad.id');

        return [
            'campaign' => $campaign,
            'ad_group' => $adGroup,
            'metrics' => $this->entityMetrics($account->id, 'ad_group', 'ad_group_id', $adGroup->id, $start, $end),
            'funnel' => $this->entityFunnel($account, 'ad_group', 'ad_group_id', $adGroup->id, $start, $end),
            'series' => $this->entitySeries($account->id, 'ad_group', 'ad_group_id', $adGroup->id, $start, $end),
            'ads' => $rows->map(fn ($row) => [
                'ad' => $models->get($row->ad_id),
                'metrics' => $this->metrics($this->rowTotals($row)),
                'funnel' => $this->funnel($account, $row),
                'verdict' => $verdicts->get($row->ad_id)['verdict'] ?? null,
            ])->filter(fn ($row) => $row['ad'])->sortByDesc('metrics.spend')->values(),
        ];
    }

    public function ad(AdAccount $account, Campaign $campaign, AdGroup $adGroup, Ad $ad, string $start, string $end): array
    {
        return [
            'campaign' => $campaign,
            'ad_group' => $adGroup,
            'ad' => $ad,
            'metrics' => $this->entityMetrics($account->id, 'ad', 'ad_id', $ad->id, $start, $end),
            'funnel' => $this->entityFunnel($account, 'ad', 'ad_id', $ad->id, $start, $end),
            'series' => $this->entitySeries($account->id, 'ad', 'ad_id', $ad->id, $start, $end),
            'verdict' => $this->creatives->verdictFor($account, $ad, $start, $end),
        ];
    }

    private function entityMetrics(int $accountId, string $scope, string $column, int $id, string $start, string $end): array
    {
        $row = $this->aggregate($accountId, $scope, $start, $end)->where("metric_snapshots.{$column}", $id)->first();

        return $row ? $this->metrics($this->rowTotals($row)) : $this->metrics([]);
    }

    private function entitySeries(int $accountId, string $scope, string $column, int $id, string $start, string $end): array
    {
        return $this->aggregate($accountId, $scope, $start, $end, ['metric_snapshots.metric_date'])
            ->where("metric_snapshots.{$column}", $id)
            ->orderBy('metric_snapshots.metric_date')
            ->get()
            ->map(fn ($row) => [
                'date' => CarbonImmutable::parse($row->metric_date)->toDateString(),
                'metrics' => $this->metrics($this->rowTotals($row)),
            ])->values()->all();
    }

    private function entityFunnel(AdAccount $account, string $scope, string $column, int $id, string $start, string $end): array
    {
        $row = $this->aggregate($account->id, $scope, $start, $end)->where("metric_snapshots.{$column}", $id)->first();

        return $this->funnel($account, $row);
    }

    private function aggregate(int $accountId, string $scope, string $start, string $end, array $groups = []): Builder
    {
        $query = DB::table('metric_snapshots')->where('ad_account_id', $accountId)->where('scope', $scope)
            ->where('metric_date', '>=', $start)->where('metric_date', '<', CarbonImmutable::parse($end)->addDay()->toDateString())
            ->select($groups)->selectRaw('MAX(collected_at) as freshness');
        foreach (self::SUM_COLUMNS as $column) {
            if ($column === 'reach') {
                $day = $start === $end || in_array('metric_snapshots.metric_date', $groups, true);
                $source = $scope === 'account' ? ' AND EXISTS (SELECT 1 FROM meta_collection_coverage verified WHERE verified.ad_account_id = metric_snapshots.ad_account_id AND verified.metric_date = metric_snapshots.metric_date AND verified.scope = metric_snapshots.scope AND verified.mapping_version = metric_snapshots.mapping_version AND verified.verified_at IS NOT NULL)' : '';
                $query->selectRaw($day ? "CASE WHEN COUNT(*) = 1 AND COUNT(CASE WHEN 1=1{$source} THEN 1 END) = 1 THEN MAX(reach) ELSE NULL END AS reach" : 'NULL AS reach');
            } else $query->selectRaw("SUM({$column}) as {$column}");
        }
        foreach (self::FUNNEL_COLUMNS as $column) {
            $query->selectRaw("SUM({$column}) as {$column}");
        }
        $query->selectRaw('MAX(funnel_diagnostics) as funnel_diagnostics');

        return $groups ? $query->groupBy($groups) : $query;
    }

    private function aggregateScope(int $accountId, string $scope, string $start, string $end, array $groups = [], ?array $campaignIds = null): Builder
    {
        $query = $this->aggregate($accountId, $scope, $start, $end, $groups);
        if ($campaignIds !== null) {
            $query->whereIn('metric_snapshots.campaign_id', $campaignIds ?: [-1]);
        }

        return $query;
    }

    private function aggregateMany(array $accountIds, string $start, string $end, array $groups): Builder
    {
        $query = DB::table('metric_snapshots')
            ->join('ad_accounts', 'ad_accounts.id', '=', 'metric_snapshots.ad_account_id')
            ->whereIn('metric_snapshots.ad_account_id', $accountIds)
            ->where('metric_snapshots.scope', 'account')
            ->where('metric_snapshots.metric_date', '>=', $start)->where('metric_snapshots.metric_date', '<', CarbonImmutable::parse($end)->addDay()->toDateString())
            ->select($groups)
            ->selectRaw('MAX(metric_snapshots.collected_at) as freshness');
        foreach (self::SUM_COLUMNS as $column) {
            if ($column === 'reach') {
                $day = $start === $end || in_array('metric_snapshots.metric_date', $groups, true);
                $query->selectRaw($day ? "CASE WHEN COUNT(*) = 1 AND COUNT(CASE WHEN EXISTS (SELECT 1 FROM meta_collection_coverage verified WHERE verified.ad_account_id = metric_snapshots.ad_account_id AND verified.metric_date = metric_snapshots.metric_date AND verified.scope = 'account' AND verified.mapping_version = metric_snapshots.mapping_version AND verified.verified_at IS NOT NULL) THEN 1 END) = 1 THEN MAX(metric_snapshots.reach) ELSE NULL END AS reach" : 'NULL AS reach');
            } else $query->selectRaw("SUM(metric_snapshots.{$column}) as {$column}");
        }

        return $query->groupBy($groups);
    }

    private function rowTotals(object $row): array
    {
        return collect(self::SUM_COLUMNS)->mapWithKeys(fn ($column) => [$column => $column === 'reach' && $row->reach === null ? null : (float) ($row->{$column} ?? 0)])->all();
    }

    private function sumRows($rows): array
    {
        return collect(self::SUM_COLUMNS)->mapWithKeys(fn ($column) => [$column => $column === 'reach' ? ($rows->count() === 1 ? $rows->first()->reach : null) : (float) $rows->sum($column)])->all();
    }

    private function metrics(array $totals): array
    {
        $metrics = MetricCalculator::derived($totals + array_fill_keys(self::SUM_COLUMNS, 0));
        $metrics['cpp'] = MetricCalculator::divide((float) $metrics['spend'], (float) $metrics['purchases']);

        return $metrics;
    }

    private function funnel(AdAccount $account, ?object $row): array
    {
        $objective = $account->effective_reporting_objective;
        if ($objective === 'app_installs') {
            return ['objective' => $objective, 'available' => false, 'modes' => [], 'warnings' => ['Web funnel is not applicable to app-install accounts.']];
        }

        $spend = (float) ($row->spend ?? 0);
        $impressions = (float) ($row->impressions ?? 0);
        $clicks = $row && $row->link_clicks !== null ? (float) $row->link_clicks : (float) ($row->clicks ?? 0);
        $values = [
            'impressions' => $impressions,
            'clicks' => $clicks,
            'page_visits' => $row?->page_visits !== null ? (float) $row->page_visits : null,
            'add_to_carts' => $row?->add_to_carts !== null ? (float) $row->add_to_carts : null,
            'checkouts' => $row?->checkouts !== null ? (float) $row->checkouts : null,
            'leads' => $row?->funnel_leads !== null ? (float) $row->funnel_leads : null,
            'purchases' => $row?->funnel_purchases !== null ? (float) $row->funnel_purchases : null,
        ];
        $source = $account->platform->value === 'meta' ? 'meta_ads' : 'google_ads';
        $warnings = [];
        $diagnostics = json_decode((string) ($row->funnel_diagnostics ?? ''), true) ?: [];
        if ($diagnostics['approximated_clicks'] ?? false) {
            $warnings[] = 'Link clicks were unavailable, so total clicks are shown as an approximation.';
        }
        $modes = [];
        if (in_array($objective, ['ecommerce', 'both'], true)) {
            $modes['ecommerce'] = $this->funnelMode($values, ['impressions', 'clicks', 'page_visits', 'add_to_carts', 'checkouts', 'purchases'], $spend);
        }
        if (in_array($objective, ['lead_gen', 'both'], true)) {
            $modes['leads'] = $this->funnelMode($values, ['impressions', 'clicks', 'page_visits', 'leads'], $spend);
        }

        return [
            'objective' => $objective, 'available' => (bool) $row, 'source' => $source,
            'source_label' => $source === 'meta_ads' ? 'Meta attributed' : 'Google Ads',
            'cpm' => MetricCalculator::divide($spend * 1000, $impressions),
            'ctr' => MetricCalculator::divide($clicks * 100, $impressions),
            'modes' => $modes, 'warnings' => $warnings,
        ];
    }

    private function funnelMode(array $values, array $keys, float $spend): array
    {
        $labels = ['impressions' => 'Impressions', 'clicks' => 'Link clicks', 'page_visits' => 'Page visits', 'add_to_carts' => 'Add to cart', 'checkouts' => 'Checkout', 'purchases' => 'Purchases', 'leads' => 'Leads'];
        $previous = null;
        $stages = [];
        foreach ($keys as $key) {
            $value = $values[$key];
            $rate = $previous !== null && $value !== null ? MetricCalculator::divide($value * 100, $previous) : null;
            $stages[] = [
                'key' => $key, 'label' => $labels[$key], 'value' => $value, 'available' => $value !== null,
                'rate_from_previous' => $rate,
                'dropoff' => $previous !== null && $value !== null ? max(0, $previous - $value) : null,
                'over_attributed' => $previous !== null && $value !== null && $value > $previous,
                'cost_per' => $value !== null ? MetricCalculator::divide($spend, $value) : null,
            ];
            $previous = $value;
        }

        return ['stages' => $stages];
    }

    private function clientAnalyticsFunnel(Client $client, string $start, string $end): array
    {
        $client->loadMissing('primaryAnalyticsConnection:id,client_id,property_id,property_name,status,last_synced_at');
        $property = $client->primaryAnalyticsConnection;
        if (! $property) return ['available' => false, 'modes' => [], 'channels' => [], 'warnings' => ['Choose a primary GA4 property in Client Settings.']];

        $rows = DB::table('client_analytics_snapshots')->where('client_id', $client->id)
            ->where('analytics_connection_id', $property->id)->whereBetween('metric_date', [$start, $end])->get();
        $keys = ['sessions', 'add_to_carts', 'checkouts', 'purchases', 'leads'];
        $totals = collect($keys)->mapWithKeys(fn ($key) => [$key => (float) $rows->sum($key)])->all();
        $channels = $rows->groupBy(fn ($row) => $this->analyticsChannelBucket((string) $row->channel_group))->map(function ($bucket, $label) use ($keys) {
            return ['label' => $label, ...collect($keys)->mapWithKeys(fn ($key) => [$key => (float) $bucket->sum($key)])->all()];
        })->values();
        $modes = [];
        if (in_array((string) $client->objective, ['ecommerce', 'both'], true)) $modes['ecommerce'] = $this->analyticsFunnelMode($totals, ['sessions', 'add_to_carts', 'checkouts', 'purchases']);
        if (in_array((string) $client->objective, ['lead_gen', 'both'], true)) $modes['leads'] = $this->analyticsFunnelMode($totals, ['sessions', 'leads']);

        return [
            'available' => $rows->isNotEmpty(), 'source' => 'ga4', 'source_label' => 'GA4 all website traffic',
            'property' => $property->only(['id', 'property_id', 'property_name']),
            'freshness_timestamp' => $rows->max('collected_at'), 'modes' => $modes, 'channels' => $channels,
            'warnings' => $rows->isEmpty() ? ['No GA4 data has been collected for this period.'] : [],
        ];
    }

    private function analyticsFunnelMode(array $values, array $keys): array
    {
        $labels = ['sessions' => 'Sessions', 'add_to_carts' => 'Add to cart', 'checkouts' => 'Checkout', 'purchases' => 'Purchases', 'leads' => 'Leads'];
        $previous = null;
        return ['stages' => collect($keys)->map(function ($key) use ($values, $labels, &$previous) {
            $value = $values[$key];
            $stage = ['key' => $key, 'label' => $labels[$key], 'value' => $value, 'available' => true,
                'rate_from_previous' => $previous !== null ? MetricCalculator::divide($value * 100, $previous) : null,
                'dropoff' => $previous !== null ? max(0, $previous - $value) : null,
                'over_attributed' => $previous !== null && $value > $previous];
            $previous = $value;
            return $stage;
        })->all()];
    }

    private function analyticsChannelBucket(string $channel): string
    {
        if (in_array($channel, ['Paid Search', 'Paid Social', 'Paid Shopping', 'Paid Video', 'Display', 'Cross-network'], true)) return 'Paid';
        if (str_starts_with($channel, 'Organic')) return 'Organic';
        return 'Other';
    }

    private function accountPayload(AdAccount $account): array
    {
        return $account->only(['id', 'client_id', 'external_id', 'name', 'platform', 'currency', 'timezone', 'status', 'reporting_objective', 'effective_reporting_objective', 'target_costs']) + [
            'client' => $account->client?->only(['id', 'name', 'objective']),
        ];
    }
}
