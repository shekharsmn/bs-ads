<?php

namespace App\Jobs;

use App\Services\AuditMcp\GeminiCreativeAudit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class RunMcpCreativeAnalysisJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 450;
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $runId)
    {
        $this->onQueue(config('workloads.queues.ad_library_analysis', 'ad-library-analysis'));
    }

    public function handle(GeminiCreativeAudit $analysis): void
    {
        $analysis->run($this->runId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(GeminiCreativeAudit::class)->failCache($this->runId);
        DB::table('mcp_creative_runs')->where('id', $this->runId)->whereIn('status', ['pending', 'running'])->update(['status' => 'failed', 'error' => 'Analysis timed out or failed. No automatic paid retry.', 'updated_at' => now()]);
    }
}
