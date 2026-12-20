<?php

namespace App\Jobs;

use App\Models\AdAccount;
use App\Services\PerformanceCollectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class CollectTemporaryAuditWindowJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 300;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $windowId)
    {
        $this->onQueue(config('workloads.queues.collection', 'collection'));
    }

    public function handle(PerformanceCollectionService $collector): void
    {
        $window = DB::table('temporary_audit_windows')->where('id', $this->windowId)->first();
        if (! $window) return;
        $account = AdAccount::where('temporary', true)->where('status', 'active')->find($window->ad_account_id);
        if (! $account || ! DB::table('temporary_audit_windows')->where('id', $this->windowId)->where('status', 'pending')->update(['status' => 'running', 'updated_at' => now()])) return;

        try {
            $collector->collect($account, substr($window->start_date, 0, 10), substr($window->end_date, 0, 10));
            DB::table('temporary_audit_windows')->where('id', $this->windowId)->update(['status' => 'complete', 'updated_at' => now()]);
        } catch (Throwable $error) {
            $this->failed($error);
            // Provider errors can contain credentials. Fail with a generic message.
            throw new \RuntimeException('Temporary audit collection failed.');
        }
    }

    public function failed(?Throwable $error): void
    {
        DB::table('temporary_audit_windows')->where('id', $this->windowId)->whereIn('status', ['pending', 'running'])->update(['status' => 'failed', 'updated_at' => now()]);
    }
}
