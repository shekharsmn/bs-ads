<?php

namespace App\Services;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Services\AuditMcp\CreativeAuditScreening;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class LegacyMetaAuditEvidence
{
    public function fetch(AdAccount $account, MetaFetchService $fetcher, string $period): ?array
    {
        $days = match ($period) {'last_7d' => 7, 'last_90d' => 90, default => 30};
        $end = CarbonImmutable::now($account->timezone)->subDay();
        $start = $end->subDays($days - 1);
        $range = [$start->toDateString(), $end->toDateString()];
        foreach (['account', 'campaign', 'ad_group', 'ad'] as $scope) {
            if (! app(MetaCollectionCoverage::class)->inspect($account, $scope, $range)['verified_complete']) return null;
        }
        $config = $fetcher->fetchConfiguration();
        $rows = DB::table('metric_snapshots AS m')->join('ads AS a', 'a.id', '=', 'm.ad_id')->join('ad_groups AS g', 'g.id', '=', 'm.ad_group_id')->join('campaigns AS c', 'c.id', '=', 'm.campaign_id')
            ->where('m.ad_account_id', $account->id)->where('m.scope', 'ad')->where('m.metric_date', '>=', $range[0])->where('m.metric_date', '<', $end->addDay()->toDateString())
            ->select('m.ad_id', 'a.external_id AS external_ad', 'a.name AS ad_name', 'g.external_id AS external_group', 'c.external_id AS external_campaign', 'c.type AS objective')
            ->groupBy('m.ad_id', 'a.external_id', 'a.name', 'g.external_id', 'c.external_id', 'c.type');
        foreach (['spend', 'impressions', 'clicks', 'leads', 'purchases', 'conversion_value'] as $column) $rows->selectRaw("SUM(m.$column) AS $column");
        $insights = [];
        $ads = collect($config['ads'])->keyBy('id');
        $ids = [];
        foreach ($rows->cursor() as $row) {
            $ids[] = $row->ad_id;
            $ads->put($row->external_ad, $ads->get($row->external_ad) ?? ['id' => $row->external_ad, 'name' => $row->ad_name, 'adset_id' => $row->external_group, 'campaign_id' => $row->external_campaign]);
            $insights[$row->external_ad] = ['ad_id' => $row->external_ad, 'spend' => (float) $row->spend, 'impressions' => (float) $row->impressions, 'clicks' => (float) $row->clicks, 'ctr' => MetricCalculator::divide((float) $row->clicks * 100, (float) $row->impressions), 'cpc' => MetricCalculator::divide((float) $row->spend, (float) $row->clicks), 'objective' => $row->objective, 'actions' => [['action_type' => 'lead', 'value' => (float) $row->leads]], 'purchases' => (float) $row->purchases, 'conversion_value' => (float) $row->conversion_value, 'snapshot_normalized' => true];
        }
        $coverage = app(MetaCollectionCoverage::class)->inspect($account, 'video', $range);
        if ($coverage['verified_complete']) {
            $video = DB::table('meta_video_metrics AS v')->join('ads AS a', 'a.id', '=', 'v.ad_id')->where('v.ad_account_id', $account->id)->whereBetween('v.metric_date', $range)->select('a.external_id')->selectRaw('SUM(three_second_plays) AS plays, SUM(thruplays) AS thruplays')->groupBy('a.external_id')->get();
            foreach ($video as $row) if (isset($insights[$row->external_id])) {
                if ($row->plays !== null) $insights[$row->external_id]['actions'][] = ['action_type' => 'video_view', 'value' => (float) $row->plays];
                if ($row->thruplays !== null) $insights[$row->external_id]['video_thruplay_watched_actions'] = [['value' => (float) $row->thruplays]];
            }
        }
        $creatives = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (Ad::whereIn('id', $chunk)->get(['id', 'external_id', 'creative', 'type']) as $ad) {
                $creative = $ad->creative ?? [];
                if (! $creative) continue;
                $media = $creative['media'][0] ?? [];
                $copy = ['name' => $creative['headlines'][0] ?? null, 'message' => $creative['primary_texts'][0] ?? null, 'description' => $creative['descriptions'][0] ?? null, 'link' => $creative['destination_urls'][0] ?? null, 'call_to_action' => ['type' => $creative['cta'] ?? null]];
                $story = ($media['type'] ?? null) === 'video' ? ['video_data' => $copy + ['video_id' => $media['asset_id'] ?? null, 'title' => $copy['name']]] : ['link_data' => $copy];
                $creatives[] = ['_ad_id' => $ad->external_id, 'object_type' => $creative['format'] ?? $ad->type, 'title' => $copy['name'], 'body' => $copy['message'], 'object_story_spec' => $story];
            }
        }
        $previousEnd = $start->subDay();
        $shortlist = app(CreativeAuditScreening::class)->shortlist(collect([$account]), $range, [$previousEnd->subDays($days - 1)->toDateString(), $previousEnd->toDateString()], 30);
        return array_replace($config, ['active_ads' => $config['ads'], 'ads' => $ads->values()->all(), 'adInsightsMap' => $insights, 'adInsights' => array_values($insights), 'creatives' => $creatives, 'videos' => [], 'snapshot_normalized' => true, 'reporting_range' => $range, 'creative_shortlist' => $shortlist['shortlist'], 'video_coverage_complete' => $coverage['verified_complete'], 'reporting_objective' => $account->effective_reporting_objective]);
    }
}
