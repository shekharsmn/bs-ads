<?php

namespace App\Services;

use App\Models\AdAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class MetaCollectionCoverage
{
    public function inspect(AdAccount $account, string $scope, array $range): array
    {
        $expected = [];
        for ($date = CarbonImmutable::parse($range[0]); $date->lte(CarbonImmutable::parse($range[1])); $date = $date->addDay()) $expected[] = $date->toDateString();
        $coverage = DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->where('mapping_version', MetaCollectionPlanner::mappingVersion($account))->whereBetween('metric_date', $range)->whereNotNull('verified_at')->get()->keyBy('metric_date');
        $observed = $scope === 'video' ? [] : ($account->meta_coverage_seeded_at
            ? DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->whereBetween('metric_date', $range)->whereNull('verified_at')->distinct()->pluck('metric_date')->all()
            : DB::table('metric_snapshots')->where('ad_account_id', $account->id)->where('scope', $scope)->where('metric_date', '>=', $range[0])->where('metric_date', '<', CarbonImmutable::parse($range[1])->addDay()->toDateString())->distinct()->pluck('metric_date')->map(fn ($date) => substr((string) $date, 0, 10))->unique()->all());
        $verified = $coverage->keys()->all();
        return [
            'verified_dates' => $verified,
            'verified_days' => count($verified),
            'confirmed_empty_dates' => $coverage->filter(fn ($row) => (int) $row->row_count === 0)->keys()->all(),
            'legacy_observed_dates' => array_values(array_diff($observed, $verified)),
            'unverified_dates' => array_values(array_diff($expected, $verified)),
            'verified_complete' => count($verified) === count($expected),
            'last_verified_at' => $coverage->max('verified_at'),
        ];
    }

    public function readiness(AdAccount $account): array
    {
        $end = CarbonImmutable::now($account->timezone)->subDay();
        $levels = config('meta_collection.history');
        $version = MetaCollectionPlanner::mappingVersion($account);
        $verifiedRows = DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('mapping_version', $version)->whereNotNull('verified_at')->whereBetween('metric_date', [$end->subDays(max($levels) - 1)->toDateString(), $end->toDateString()])->get()->groupBy('scope');
        $reports = [];
        foreach (['quick' => 30, 'comprehensive' => 60, 'historical' => null] as $key => $days) {
            $scopes = [];
            foreach ($levels as $scope => $historyDays) {
                if ($scope === 'video') continue;
                $scopes[$scope] = $this->summarize($verifiedRows->get($scope, collect()), $end, $days ?? $historyDays);
            }
            $reports[$key] = ['ready' => collect($scopes)->every(fn ($scope) => $scope['verified_complete']), 'coverage' => $scopes];
        }
        $video = $this->summarize($verifiedRows->get('video', collect()), $end, 60);
        $quantitativeReady = $reports['comprehensive']['ready'] && $video['verified_complete'];
        $reports['deep_creative'] = ['quantitative_ready' => $quantitativeReady, 'status' => $quantitativeReady ? 'media_analysis_on_demand' : 'insufficient_quantitative_coverage', 'video_coverage' => $video, 'media_analysis' => 'On demand; readiness depends on shortlist media availability and approved analysis.'];
        $reports['windows'] = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->select('state')->selectRaw('COUNT(*) AS count')->groupBy('state')->pluck('count', 'state');
        $reports['recent_errors'] = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->whereNotNull('error_code')->latest('updated_at')->limit(10)->get(['scope', 'start_date', 'end_date', 'state', 'error_code', 'retry_at']);
        $reports['collection_stats'] = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->where('created_at', '>=', now()->subDays(7))->selectRaw('SUM(page_count) AS pages, SUM(response_bytes) AS response_bytes, SUM(row_count) AS `rows`')->first();
        $pending = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->whereIn('state', ['pending', 'queued', 'running', 'retry'])->select('scope')->selectRaw('COUNT(*) AS count')->groupBy('scope')->pluck('count', 'scope');
        $timings = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->where('state', 'complete')->whereNotNull('started_at')->latest('completed_at')->limit(100)->get(['scope', 'started_at', 'completed_at'])->groupBy('scope');
        $estimate = 0;
        foreach ($pending as $scope => $count) {
            $samples = $timings->get($scope, collect());
            if ($samples->isEmpty()) { $estimate = null; break; }
            $estimate += $count * $samples->avg(fn ($window) => CarbonImmutable::parse($window->started_at)->diffInSeconds(CarbonImmutable::parse($window->completed_at), true));
        }
        $reports['estimated_active_seconds_remaining'] = $estimate === null ? null : (int) ceil($estimate);
        $reports['estimate_note'] = 'Based on recent completed window timings; excludes queue wait, provider polling and future throttling.';
        return $reports;
    }

    private function summarize($rows, CarbonImmutable $end, int $days): array
    {
        $start = $end->subDays($days - 1);
        $covered = $rows->where('metric_date', '>=', $start->toDateString())->pluck('metric_date')->flip();
        $missing = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            if ($covered->has($date)) continue;
            $last = array_key_last($missing);
            if ($last !== null && CarbonImmutable::parse($missing[$last]['end'])->addDay()->toDateString() === $date) $missing[$last]['end'] = $date;
            else $missing[] = ['start' => $date, 'end' => $date];
        }
        return ['verified_days' => count($covered), 'requested_days' => $days, 'missing_ranges' => $missing, 'verified_complete' => count($covered) === $days];
    }
}
