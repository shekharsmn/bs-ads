<?php

namespace App\Console\Commands;

use App\Models\AdAccount;
use App\Models\MetricSnapshot;
use App\Services\WorkloadQueue;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class BackfillAuditHistory extends Command
{
    protected $signature = 'audit-mcp:backfill {account : SharkAds ad account ID} {--months=12 : Number of months of completed dates} {--sync : Collect synchronously}';

    protected $description = 'Collect missing account history in bounded month-sized windows for the audit MCP';

    public function handle(WorkloadQueue $queue): int
    {
        $account = AdAccount::query()->where('status', 'active')->whereHas('client', fn ($query) => $query->where('active', true))->find($this->argument('account'));
        if (! $account) {
            $this->error('No active account found.');

            return self::FAILURE;
        }
        $months = max(1, min(12, (int) $this->option('months')));
        $end = CarbonImmutable::now($account->timezone)->subDay()->startOfDay();
        $start = $end->addDay()->subMonthsNoOverflow($months);
        if (\App\Services\MetaCollectionPlanner::enabled($account)) {
            $accepted = $queue->collection($account->id, $start->toDateString(), $end->toDateString(), sync: $this->option('sync'));
            $this->info($accepted ? 'Accepted missing scope history windows.' : 'No new windows needed.');
            return self::SUCCESS;
        }
        $queued = 0;
        while ($start->lte($end)) {
            $last = $start->endOfMonth()->startOfDay()->min($end);
            $from = $start->toDateString();
            $to = $last->toDateString();
            $observed = MetricSnapshot::query()->where('ad_account_id', $account->id)->where('scope', 'account')->whereDate('metric_date', '>=', $from)->whereDate('metric_date', '<=', $to)->distinct()->count('metric_date');
            if ($observed < (int) $start->diffInDays($last) + 1) {
                if ($queue->collection($account->id, $from, $to, sync: $this->option('sync'))) $queued++;
            }
            $start = $last->addDay();
        }
        $this->info("Accepted {$queued} missing-month collection jobs for account {$account->id}.");

        return self::SUCCESS;
    }
}
