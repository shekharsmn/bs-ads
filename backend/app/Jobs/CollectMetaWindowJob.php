<?php

namespace App\Jobs;

use App\Services\MetaCollectionException;
use App\Services\MetaCollectionPlanner;
use App\Services\MetaWindowCollector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CollectMetaWindowJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 300;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $windowId, public readonly string $leaseToken, bool $historical = false)
    {
        $this->onQueue($historical ? 'collection-history' : config('workloads.queues.collection', 'collection'));
    }

    public function handle(MetaWindowCollector $collector, MetaCollectionPlanner $planner): void
    {
        $query = DB::table('meta_collection_windows')->where('id', $this->windowId)->where('lease_token', $this->leaseToken)->where('state', 'queued')->where('lease_until', '>=', now());
        if (! $query->update(['state' => 'running', 'attempts' => DB::raw('attempts + 1'), 'lease_until' => now()->addSeconds(config('meta_collection.lease_seconds')), 'started_at' => now(), 'updated_at' => now()])) return;
        $window = DB::table('meta_collection_windows')->where('id', $this->windowId)->first();
        if (! $window) return;
        DB::table('meta_collection_staging')->where('window_id', $this->windowId)->where('lease_token', '!=', $this->leaseToken)->delete();
        try {
            $collector->collect($window, $this->leaseToken);
        } catch (\Throwable $error) {
            $failure = $error instanceof MetaCollectionException ? $error : new MetaCollectionException('collection_failed_'.class_basename($error), true);
            $planner->fail($window, $this->leaseToken, $failure);
            Log::warning('Meta collection window failed', ['account_id' => $window->ad_account_id, 'window_id' => $window->id, 'scope' => $window->scope, 'reason' => $failure->reason]);
            $this->dispatchNext($planner);
            return;
        }
        $account = \App\Models\AdAccount::with('connection')->where('temporary', false)->where('status', 'active')->find($window->ad_account_id);
        if ($account && $window->scope === 'campaign' && $window->end_date === now($account->timezone)->subDay()->toDateString()) {
            try {
                app(\App\Services\AlertEngine::class)->evaluateAccount($account);
                app(\App\Services\DataQualityMonitor::class)->inspect($account);
            } catch (\Throwable $error) {
                Log::warning('Meta collection health evaluation failed', ['account_id' => $account->id, 'exception' => class_basename($error)]);
            }
        }
        $this->dispatchNext($planner);
    }

    private function dispatchNext(MetaCollectionPlanner $planner): void
    {
        if (config('queue.default') !== 'sync' && ! ($this->job instanceof \Illuminate\Queue\Jobs\SyncJob)) {
            try { $planner->dispatchReady(); } catch (\Throwable $error) {
                Log::warning('Meta collection successor dispatch failed', ['exception' => class_basename($error)]);
            }
        }
    }

    public function failed(?\Throwable $error): void
    {
        $window = DB::table('meta_collection_windows')->where('id', $this->windowId)->first();
        if ($window) app(MetaCollectionPlanner::class)->fail($window, $this->leaseToken, new MetaCollectionException('worker_timeout_or_failure', true, true));
    }
}
