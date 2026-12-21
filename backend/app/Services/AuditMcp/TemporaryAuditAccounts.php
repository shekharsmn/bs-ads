<?php

namespace App\Services\AuditMcp;

use App\Jobs\CollectTemporaryAuditWindowJob;
use App\Models\AdAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class TemporaryAuditAccounts
{
    public function history(AdAccount $account, int $days, bool $refresh = false): array
    {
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
        foreach ($ids as $id) {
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
        return DB::table('temporary_audit_windows')->where('ad_account_id', $accountId)->orderBy('start_date')->get(['start_date', 'end_date', 'status', 'updated_at'])->all();
    }
}
