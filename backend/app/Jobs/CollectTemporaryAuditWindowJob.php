<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class CollectTemporaryAuditWindowJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $windowId)
    {
        $this->onQueue(config('workloads.queues.collection', 'collection'));
    }

    public function handle(): void
    {
        // Serialized jobs from the former broad collector are intentionally retired.
        DB::table('temporary_audit_windows')->where('id', $this->windowId)
            ->whereIn('status', ['pending', 'running', 'failed'])
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
    }
}
