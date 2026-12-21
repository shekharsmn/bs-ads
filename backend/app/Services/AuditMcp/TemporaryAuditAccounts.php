<?php

namespace App\Services\AuditMcp;

use App\Jobs\CollectTemporaryAuditWindowJob;
use App\Models\AdAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TemporaryAuditAccounts
{
    public function history(AdAccount $account, int $days, bool $refresh = false, bool $tiered = false): array
    {
        if (\App\Services\MetaCollectionPlanner::enabled($account)) {
            $end = CarbonImmutable::now($account->timezone)->subDay();
            $planner = app(\App\Services\MetaCollectionPlanner::class);
            $count = $planner->plan($account, $end->subDays($days - 1)->toDateString(), $end->toDateString(), $refresh, $tiered);
            $planner->dispatchReady($account->id);
            return ['queued_windows' => $count, 'windows' => self::windows($account->id)];
        }
        $ids = DB::transaction(function () use ($account, $days, $refresh) {
            $account = AdAccount::where('temporary', true)->where('status', 'active')->lockForUpdate()->findOrFail($account->id);
            $end = CarbonImmutable::now($account->timezone)->subDay()->startOfDay();
            $start = $end->subDays($days - 1);
            DB::table('temporary_audit_windows')->where('ad_account_id', $account->id)
                ->where('status', 'running')->where('updated_at', '<', now()->subMinutes(20))
                ->update(['status' => 'failed', 'updated_at' => now()]);
            // Replace failed historical windows with smaller bounded requests.
            DB::table('temporary_audit_windows')->where('ad_account_id', $account->id)
                ->where('status', 'failed')->where('start_date', '>=', $start->toDateString())
                ->where('end_date', '<=', $end->toDateString())->delete();
            $windows = DB::table('temporary_audit_windows')->where('ad_account_id', $account->id)->get();
            $covered = [];
            foreach ($windows as $window) {
                if (! in_array($window->status, $refresh ? ['pending', 'running'] : ['pending', 'running', 'complete'], true)) continue;
                $date = CarbonImmutable::parse($window->start_date);
                while ($date->toDateString() <= substr($window->end_date, 0, 10)) {
                    $covered[$date->toDateString()] = true;
                    $date = $date->addDay();
                }
            }
            $ids = [];
            $date = $start;
            while ($date->lte($end)) {
                if (isset($covered[$date->toDateString()])) {
                    $date = $date->addDay();
                    continue;
                }
                $first = $date;
                while ($date->lt($end) && $first->diffInDays($date) < 6 && ! isset($covered[$date->addDay()->toDateString()])) $date = $date->addDay();
                $key = ['ad_account_id' => $account->id, 'start_date' => $first->toDateString(), 'end_date' => $date->toDateString()];
                $existing = DB::table('temporary_audit_windows')->where($key)->first();
                if ($existing) {
                    DB::table('temporary_audit_windows')->where('id', $existing->id)->update(['status' => 'pending', 'updated_at' => now()]);
                    $ids[] = $existing->id;
                } else {
                    $ids[] = DB::table('temporary_audit_windows')->insertGetId($key + ['status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                }
                $date = $date->addDay();
            }

            return $ids;
        });
        foreach (array_reverse($ids) as $id) {
            try {
                CollectTemporaryAuditWindowJob::dispatch($id);
            } catch (\Throwable) {
                DB::table('temporary_audit_windows')->where('id', $id)->where('status', 'pending')->update(['status' => 'failed', 'updated_at' => now()]);
            }
        }

        return ['queued_windows' => count($ids), 'windows' => self::windows($account->id)];
    }

    public static function windows(int $accountId): array
    {
        $account = AdAccount::find($accountId);
        if ($account && \App\Services\MetaCollectionPlanner::enabled($account)) {
            return DB::table('meta_collection_windows')->where('ad_account_id', $accountId)->where('state', '!=', 'split')->orderBy('priority')->orderByDesc('end_date')->get(['scope', 'start_date', 'end_date', 'state', 'error_code', 'updated_at'])->map(function ($window) {
                $window->status = match ($window->state) { 'blocked' => 'failed', 'queued', 'retry' => 'pending', default => $window->state };
                return $window;
            })->all();
        }
        return DB::table('temporary_audit_windows')->where('ad_account_id', $accountId)->orderBy('start_date')->get(['start_date', 'end_date', 'status', 'updated_at'])->all();
    }

    public static function readiness(AdAccount $account, array $windows): array
    {
        if (\App\Services\MetaCollectionPlanner::enabled($account)) return app(\App\Services\MetaCollectionCoverage::class)->readiness($account);

        $covered = [];
        foreach ($windows as $window) {
            if ($window->status !== 'complete') continue;
            for ($date = CarbonImmutable::parse($window->start_date); $date->lte(CarbonImmutable::parse($window->end_date)); $date = $date->addDay()) {
                $covered[$date->toDateString()] = true;
            }
        }
        $end = CarbonImmutable::now($account->timezone)->subDay();
        $reports = [];
        foreach (['quick' => 30, 'comprehensive' => 60, 'historical' => 365] as $report => $days) {
            $verified = 0;
            $missing = [];
            for ($date = $end->subDays($days - 1); $date->lte($end); $date = $date->addDay()) {
                if (isset($covered[$date->toDateString()])) { $verified++; continue; }
                $last = array_key_last($missing);
                if ($last !== null && $missing[$last]['end'] === $date->subDay()->toDateString()) $missing[$last]['end'] = $date->toDateString();
                else $missing[] = ['start' => $date->toDateString(), 'end' => $date->toDateString()];
            }
            $reports[$report] = ['ready' => $verified === $days, 'coverage' => ['account' => ['verified_days' => $verified, 'requested_days' => $days, 'missing_ranges' => $missing]]];
        }
        return $reports + ['deep_creative' => ['status' => 'on_demand'], 'windows' => collect($windows)->countBy('status')];
    }
}
