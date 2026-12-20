<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CleanupMcpGeminiFiles extends Command
{
    protected $signature = 'audit-mcp:cleanup-gemini-files';
    protected $description = 'Retry deletion of temporary Gemini video uploads';

    public function handle(): int
    {
        $key = config('ad_library_audit.providers.gemini.api_key');
        if (! $key) return self::SUCCESS;
        $base = rtrim(config('ad_library_audit.providers.gemini.base_url'), '/');
        foreach (DB::table('mcp_gemini_file_cleanup')->where('created_at', '<', now()->subHour())->limit(100)->pluck('name') as $name) {
            if (! preg_match('#^files/[A-Za-z0-9_-]+$#', $name)) continue;
            try {
                $response = Http::withHeaders(['x-goog-api-key' => $key])->timeout(10)->delete($base.'/'.$name);
                if ($response->successful() || $response->status() === 404) DB::table('mcp_gemini_file_cleanup')->where('name', $name)->delete();
            } catch (\Throwable) {
                // Keep the identifier for a subsequent cleanup attempt.
            }
        }
        return self::SUCCESS;
    }
}
