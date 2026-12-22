<?php

namespace App\Jobs;

use App\Models\AdAccount;
use App\Services\AuditMcp\TemporaryAuditProvider;
use App\Services\AuditMcp\TemporaryAuditRequests;
use App\Services\MetaCollectionException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class CollectTemporaryAuditRequest implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 300;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $requestId, public readonly string $token)
    {
        $this->onQueue(config('workloads.queues.collection', 'collection'));
    }

    public function handle(TemporaryAuditProvider $provider, TemporaryAuditRequests $requests): void
    {
        $query = DB::table('temporary_audit_requests')->where('id', $this->requestId)->where('lease_token', $this->token);
        if (! (clone $query)->where('status', 'queued')->update(['status' => 'running', 'attempts' => DB::raw('attempts + 1'), 'processed_rows' => 0, 'updated_at' => now()])) return;
        $request = $query->first();
        $account = AdAccount::with('connection')->where('temporary', true)->where('status', 'active')->find($request->ad_account_id);
        if (! $account) { $this->failed(null); return; }
        try {
            $plan = $requests->dailyPlan($account, $request);
            $rows = $plan['rows'];
            foreach ($plan['ranges'] as [$start, $end]) {
                $segment = clone $request;
                $segment->start_date = $start;
                $segment->end_date = $end;
                $baseCount = count($rows);
                $rows = array_merge($rows, $provider->collect($account, $segment, function (int $count) use ($query, $baseCount) {
                    if (! (clone $query)->where('status', 'running')->update(['processed_rows' => $baseCount + $count, 'updated_at' => now()])) throw new MetaCollectionException('request_cancelled');
                }));
                if (count($rows) > 12000) throw new MetaCollectionException('request_row_limit');
            }
            $requests->publish($account, $request, $this->token, $rows, $plan['freshness']);
        } catch (\Throwable $error) {
            $code = $error instanceof MetaCollectionException ? $error->reason : ($error instanceof \Google\ApiCore\ApiException ? 'google_'.$error->getStatus() : 'collection_'.class_basename($error));
            if ($error instanceof \Google\Ads\GoogleAds\Lib\V23\GoogleAdsException) {
                foreach ($error->getGoogleAdsFailure()->getErrors() as $providerError) {
                    $errorCode = json_decode($providerError->getErrorCode()?->serializeToJsonString() ?? '{}', true) ?: [];
                    $detail = reset($errorCode);
                    if (is_string($detail) && preg_match('/^[A-Z0-9_]+$/', $detail)) { $code = substr('google_'.$detail, 0, 100); break; }
                }
            }
            $retryable = $error instanceof MetaCollectionException ? $error->retryable : ($error instanceof \Google\ApiCore\ApiException && in_array($error->getStatus(), ['UNAVAILABLE', 'DEADLINE_EXCEEDED', 'RESOURCE_EXHAUSTED', 'INTERNAL'], true));
            $retry = $retryable && $request->attempts < 3;
            $delay = max(60 * (2 ** $request->attempts), $error instanceof MetaCollectionException ? $error->retryAfter : 0);
            $query->where('status', 'running')->update(['status' => $retry ? 'pending' : 'failed', 'lease_token' => null, 'error_code' => $code, 'retry_at' => $retry ? now()->addSeconds($delay) : null, 'updated_at' => now()]);
            Log::warning('Temporary audit request failed', ['account_id' => $account->id, 'request_id' => $request->id, 'scope' => $request->scope, 'error_code' => $code]);
        }
        if (config('queue.default') !== 'sync') $requests->dispatch($account->id);
    }

    public function failed(?\Throwable $error): void
    {
        DB::table('temporary_audit_requests')->where('id', $this->requestId)->where('lease_token', $this->token)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'lease_token' => null, 'error_code' => 'worker_timeout_or_failure', 'updated_at' => now()]);
    }
}
