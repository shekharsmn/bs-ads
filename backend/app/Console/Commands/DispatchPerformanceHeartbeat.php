<?php

namespace App\Console\Commands;

use App\Services\WorkloadQueue;
use App\Models\AdAccount;
use App\Models\Client;
use Illuminate\Console\Command;

class DispatchPerformanceHeartbeat extends Command
{
    protected $signature = 'performance:heartbeat {--sync : Run jobs synchronously}';

    protected $description = 'Dispatch lightweight metric collection for every active ad account';

    public function handle(WorkloadQueue $queue): int
    {
        $count = 0;
        AdAccount::query()->where('status', 'active')->whereHas('client', fn ($q) => $q->where('active', true))->orderBy('id')->chunkById(100, function ($accounts) use (&$count, $queue) {
            foreach ($accounts as $account) {
                $count += (int) $queue->collection($account->id, sync: $this->option('sync'));
            }
        });
        $analyticsCount = 0;
        Client::query()->where('active', true)->whereNotNull('primary_analytics_connection_id')->orderBy('id')->chunkById(100, function ($clients) use (&$analyticsCount, $queue) {
            foreach ($clients as $client) $analyticsCount += (int) $queue->clientAnalytics($client->id, sync: $this->option('sync'));
        });
        $this->info("Dispatched $count account collection job(s) and $analyticsCount client analytics job(s).");

        return self::SUCCESS;
    }
}
