<?php

namespace App\Console\Commands;

use App\Models\AdAccount;
use App\Services\WorkloadQueue;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class BackfillPerformanceFunnels extends Command
{
    protected $signature = 'performance:backfill-funnels {--days=30 : Completed days to refresh} {--account= : One ad account ID}';

    protected $description = 'Queue a bounded refresh of attributed funnel metrics for active ad accounts.';

    public function handle(WorkloadQueue $queue): int
    {
        $days = max(1, min(90, (int) $this->option('days')));
        $accounts = AdAccount::query()->where('status', 'active')->where('temporary', false)
            ->when($this->option('account'), fn ($query, $id) => $query->whereKey($id))
            ->orderBy('id')->get(['id', 'timezone']);
        $queued = 0;
        foreach ($accounts as $account) {
            $end = CarbonImmutable::now($account->timezone)->subDay()->toDateString();
            $start = CarbonImmutable::parse($end, $account->timezone)->subDays($days - 1)->toDateString();
            $queued += $queue->collection($account->id, $start, $end, refresh: 'funnel-backfill-'.now()->timestamp) ? 1 : 0;
        }
        $this->info("Queued {$queued} of {$accounts->count()} account funnel backfills for {$days} completed days.");

        return self::SUCCESS;
    }
}
