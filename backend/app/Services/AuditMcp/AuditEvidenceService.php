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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AuditEvidenceService
{
    private const METRICS = ['spend', 'impressions', 'clicks', 'link_clicks', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases'];

    public function __construct(private readonly AuditProviderDiagnostics $providers, private readonly CommerceReadService $commerce) {}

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
            'grain' => 'sometimes|in:day,week,month', 'level' => 'sometimes|in:campaign,ad_group,ad',
            'parent_id' => 'sometimes|integer|min:1', 'entity_ids' => 'sometimes|array|max:100', 'entity_ids.*' => 'integer|min:1',
            'status' => 'sometimes|string|max:40', 'objective' => 'sometimes|string|max:80', 'media_type' => 'sometimes|in:image,video,carousel,text',
            'sort' => 'sometimes|in:spend,conversions,leads,purchases,conversion_value', 'cursor' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100',
            'category' => 'sometimes|in:delivery,audience,placement,device,geo,search_terms,keywords,negatives,conversion_actions,pixel_health,change_history,creative_video,history',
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
        if ($tool === 'get_platform_diagnostics' && $data['scope'] !== 'account') {
            throw ValidationException::withMessages(['scope' => 'Platform diagnostics require an individual account.']);
        }
        $range = [$start->toDateString(), $end->toDateString()];
        $base = ['scope' => $data['scope'], 'scope_id' => (int) $data['scope_id'], 'client_id' => $client?->id, 'temporary' => $client === null, 'period' => ['start' => $range[0], 'end' => $range[1], 'timezone' => $timezone], 'as_of' => now()->toIso8601String(), 'attribution' => 'Platform-reported conversions and conversion value; accounts retain separate attribution.', 'metric_definitions' => ['ctr' => 'All clicks divided by impressions (%)', 'link_ctr' => 'Reported link clicks divided by impressions (%)', 'conversion_rate' => 'Canonical conversions divided by all clicks (%)', 'roas' => 'Attributed conversion value divided by spend', 'reach_frequency' => 'Only provider-native period values are valid. Use platform diagnostics.']];

        $result = $base + match ($tool) {
            'get_audit_overview' => $this->overview($client, $accounts, $start, $end, $data),
            'get_entity_performance' => $this->entities($accounts, $range, $data, false),
            'get_creative_performance' => $this->entities($accounts, $range, $data + ['level' => 'ad'], true),
            'get_tracking_and_funnel' => $this->tracking($client, $accounts, $range),
            'get_platform_diagnostics' => $this->diagnostics($accounts->first(), $range, $data),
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
        return $account->only(['id', 'client_id', 'external_id', 'name', 'platform', 'currency', 'timezone', 'status', 'temporary', 'effective_reporting_objective', 'monthly_budget', 'target_costs', 'last_collected_at']) + ['client' => $account->client?->only(['id', 'name', 'objective', 'goals']), 'ga4_connected' => (bool) $account->client?->primary_analytics_connection_id, 'collection_windows' => $account->temporary ? TemporaryAuditAccounts::windows($account->id) : null];
    }

    private function query(Collection $accounts, string $level, array $range)
    {
        return DB::table('metric_snapshots')->whereIn('metric_snapshots.ad_account_id', $accounts->pluck('id'))->where('metric_snapshots.scope', $level)->whereDate('metric_snapshots.metric_date', '>=', $range[0])->whereDate('metric_snapshots.metric_date', '<=', $range[1]);
    }

    private function sums($query, array $groups = [])
    {
        $query->select($groups)->selectRaw('COUNT(*) AS row_count, COUNT(DISTINCT metric_date) AS data_days, MIN(metric_date) AS first_date, MAX(metric_date) AS last_date, MAX(collected_at) AS freshness');
        foreach (self::METRICS as $key) {
            $query->selectRaw("SUM({$key}) AS {$key}");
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
        $result['cpp'] = MetricCalculator::divide((float) $values['spend'], (float) $values['purchases']);
        $result['link_ctr'] = $values['link_clicks'] === null ? null : MetricCalculator::divide($values['link_clicks'] * 100, (float) $values['impressions']);

        return $result;
    }

    private function coverage(Collection $accounts, string $level, array $range): array
    {
        $dates = $this->query($accounts, $level, $range)->select('ad_account_id', 'metric_date')->distinct()->get()->groupBy('ad_account_id');
        $first = CarbonImmutable::parse($range[0]);
        $expected = collect(range(0, (int) $first->diffInDays(CarbonImmutable::parse($range[1]))))->map(fn ($day) => $first->addDays($day)->toDateString());

        return $accounts->map(function ($account) use ($dates, $expected, $level) {
            $covered = $dates->get($account->id, collect())->pluck('metric_date')->map(fn ($date) => substr((string) $date, 0, 10))->sort()->values();

            return ['account_id' => $account->id, 'level' => $level, 'source' => 'sharkads_metric_snapshots', 'first_date' => $covered->first(), 'last_date' => $covered->last(), 'observed_days' => $covered->count(), 'requested_days' => $expected->count(), 'missing_dates' => $expected->diff($covered)->values()->all(), 'status' => $covered->isEmpty() ? 'unavailable' : ($covered->count() === $expected->count() ? 'complete_dates' : 'partial_dates')];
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
        $accountRows = $accounts->map(function ($account) use ($range, $comparison, $historyRange, $data, $byObjective) {
            $one = collect([$account]);
            $current = $this->sums($this->query($one, 'account', $range))->first();
            $previous = $this->sums($this->query($one, 'account', $comparison))->first();
            $history = $this->dailySeries($one, $historyRange, 'month');
            $grain = $data['grain'] ?? 'week';

            $objectiveRows = $byObjective->get($account->id, collect())->map(fn ($row) => ['current_campaign_type' => $row->type, 'campaign_count' => (int) $row->campaign_count, 'metrics' => $this->metrics($row)])->all();

            return ['account' => $this->account($account), 'current' => $this->metrics($current), 'comparison' => $this->metrics($previous), 'freshness' => $current?->freshness, 'series' => $this->dailySeries($one, $range, $grain), 'monthly_history' => $history, 'spend_by_objective' => $objectiveRows, 'history_coverage' => $this->coverage($one, 'account', $historyRange)[0]];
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
                $total->{$key} = $group->whereNotNull($key)->isEmpty() ? null : $group->sum($key);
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
        $accountTotals = $this->sums($this->query($accounts, 'account', $range), ['ad_account_id'])->get()->keyBy('ad_account_id');
        $accountsById = $accounts->keyBy('id');
        $firstSeen = $creative ? DB::table('metric_snapshots')->whereIn('ad_account_id', $accounts->pluck('id'))->where('scope', 'ad')->whereIn('ad_id', $rows->pluck($id))->where('spend', '>', 0)->groupBy('ad_id')->selectRaw('ad_id, MIN(metric_date) AS first_spend_date')->pluck('first_spend_date', 'ad_id') : collect();
        $items = $rows->map(function ($row) use ($models, $id, $accountsById, $accountTotals, $creative, $firstSeen) {
            $entity = $models->get($row->{$id});
            $account = $accountsById->get($row->ad_account_id);
            $metrics = $this->metrics($row);
            $totals = $accountTotals->get($row->ad_account_id);
            $payload = $entity->only(['id', 'external_id', 'name', 'type', 'status', 'campaign_id', 'ad_group_id', 'daily_budget', 'lifetime_budget']);
            if ($creative) {
                $payload['creative'] = $this->creativeContent($entity->creative ?? []);
                $payload['creative_refreshed_at'] = $entity->creative_refreshed_at;
                $payload['first_observed_spend_date'] = $firstSeen->get($entity->id);
            }

            return ['account_id' => $account->id, 'platform' => $account->platform->value, 'currency' => $account->currency, 'entity' => $payload, 'metrics' => $metrics, 'observed_days' => $row->data_days, 'first_date' => $row->first_date, 'last_date' => $row->last_date, 'freshness' => $row->freshness, 'spend_share_of_account' => MetricCalculator::divide((float) $row->spend, (float) ($totals?->spend ?? 0)), 'conversion_share_of_account' => MetricCalculator::divide((float) $row->conversions, (float) ($totals?->conversions ?? 0))];
        })->all();

        return $this->page($items, $total, $offset) + ['level' => $level, 'coverage' => $this->coverage($accounts, $level, $range), 'settings_as_of' => 'Current stored metadata, not historical configuration.', 'creative_video_metrics' => $creative ? 'Use get_platform_diagnostics category creative_video for Meta native video metrics.' : null];
    }

    private function creativeContent(array $creative): array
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
        $campaign = isset($data['campaign_id']) ? $account->campaigns()->findOrFail($data['campaign_id']) : null;

        return $this->providers->read($account, $data['category'] ?? 'delivery', $range, (int) ($data['limit'] ?? 50), $campaign?->external_id, $data['pixel_id'] ?? null);
    }

    private function page(array $rows, int $total, int $offset): array
    {
        $next = $offset + count($rows);

        return ['rows' => $rows, 'total_rows' => $total, 'returned_rows' => count($rows), 'next_cursor' => $rows && $next < $total ? $next : null];
    }
}
