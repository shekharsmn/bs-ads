<?php

namespace App\Jobs;

use App\Models\Client;
use App\Services\GoogleAnalyticsFunnelService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class CollectClientAnalyticsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;
    public int $tries = 2;
    public int $backoff = 60;
    public int $uniqueFor = 3300;

    public function __construct(public readonly int $clientId, public readonly ?string $startDate = null, public readonly ?string $endDate = null, public readonly ?string $refreshToken = null)
    {
        $this->onQueue(config('workloads.queues.collection', 'collection'));
    }

    public function uniqueId(): string
    {
        return 'client-analytics:'.$this->clientId.':'.($this->startDate ?? 'incremental').':'.($this->endDate ?? 'current').':'.($this->refreshToken ?? 'scheduled');
    }

    public function handle(GoogleAnalyticsFunnelService $collector): void
    {
        $client = Client::with('primaryAnalyticsConnection')->findOrFail($this->clientId);
        if (! $client->primaryAnalyticsConnection) return;
        $end = $this->endDate ?? CarbonImmutable::now($client->timezone)->subDay()->toDateString();
        $start = $this->startDate ?? CarbonImmutable::parse($end, $client->timezone)->subDays(2)->toDateString();
        try {
            $collector->collect($client, $start, $end);
        } catch (\Throwable $error) {
            $client->primaryAnalyticsConnection->update(['status' => 'error', 'last_synced_at' => now(), 'last_error' => $error->getMessage()]);
            Log::error('Client analytics collection failed', ['client_id' => $client->id, 'exception' => $error::class, 'message' => $error->getMessage()]);
            throw $error;
        }
    }
}
