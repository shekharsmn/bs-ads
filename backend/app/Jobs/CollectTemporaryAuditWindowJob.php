<?php

namespace App\Jobs;

use App\Models\AdAccount;
use App\Services\PerformanceCollectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        if ($account && \App\Services\MetaCollectionPlanner::enabled($account)) {
            $planner = app(\App\Services\MetaCollectionPlanner::class);
            $planner->plan($account, substr($window->start_date, 0, 10), substr($window->end_date, 0, 10));
            $planner->dispatchReady($account->id);
            return;
        }
        if (! $account || ! DB::table('temporary_audit_windows')->where('id', $this->windowId)->where('status', 'pending')->update(['status' => 'running', 'updated_at' => now()])) return;

        try {
            $collector->collect($account, substr($window->start_date, 0, 10), substr($window->end_date, 0, 10));
            DB::table('temporary_audit_windows')->where('id', $this->windowId)->update(['status' => 'complete', 'updated_at' => now()]);
        } catch (Throwable $error) {
            $this->failed($error);
            $context = ['account_id' => $account->id, 'platform' => $account->platform->value, 'window_id' => $this->windowId, 'start' => $window->start_date, 'end' => $window->end_date, 'exception' => class_basename($error)];
            if ($error instanceof \Illuminate\Http\Client\RequestException) {
                $context['http_status'] = $error->response->status();
                $context['provider_code'] = $error->response->json('error.code');
                $context['provider_subcode'] = $error->response->json('error.error_subcode');
            } elseif ($error instanceof \Illuminate\Database\QueryException) {
                $context['sqlstate'] = $error->errorInfo[0] ?? null;
                $context['database_code'] = $error->errorInfo[1] ?? null;
            } elseif ($error instanceof \Google\ApiCore\ApiException) {
                $context['provider_status'] = $error->getStatus();
                $context['provider_code'] = $error->getCode();
            }
            Log::warning('Temporary audit collection failed', $context);
            // Provider errors can contain credentials. Fail with a generic message.
            throw new \RuntimeException('Temporary audit collection failed.');
        }
    }

    public function failed(?Throwable $error): void
    {
        DB::table('temporary_audit_windows')->where('id', $this->windowId)->whereIn('status', ['pending', 'running'])->update(['status' => 'failed', 'updated_at' => now()]);
    }
}
