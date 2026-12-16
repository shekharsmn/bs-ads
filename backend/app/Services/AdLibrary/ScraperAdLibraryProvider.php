<?php

namespace App\Services\AdLibrary;

use App\Models\AdLibraryRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ScraperAdLibraryProvider implements AdLibraryProvider
{
    public function scrape(AdLibraryRun $run): array
    {
        if (blank(config('services.ad_library.url')) || blank(config('services.ad_library.token'))) {
            throw new RuntimeException('The Ad Library scraper service is not configured.');
        }

        $metadata = $run->provider_metadata ?? [];
        $hadDeadline = isset($metadata['deadline_at']);
        $metadata['request'] ??= $run->search->only(AdLibraryRun::REQUEST_FIELDS);
        $metadata['deadline_at'] ??= now()->timestamp + 720;
        $run->update(['provider_metadata' => $metadata]);
        if ($metadata['deadline_at'] <= now()->timestamp) {
            return ['status' => 'failed', 'stop_reason' => 'timeout', 'ads' => [], 'error' => 'The total 12-minute scrape budget expired.'];
        }
        // An uncertain earlier response may already have used recovery. A
        // transport retry must not grant another recovery allowance.
        $payload = array_merge($metadata['request'], ['request_id' => (string) $run->id, 'deadline_at' => $metadata['deadline_at'], 'recovery_allowed' => ! $hadDeadline]);

        try {
            $response = Http::baseUrl(rtrim(config('services.ad_library.url'), '/'))
                ->withToken(config('services.ad_library.token'))
                ->acceptJson()
                ->connectTimeout(config('services.ad_library.connect_timeout'))
                ->timeout(config('services.ad_library.read_timeout'))
                ->post('/v1/scrapes', $payload);
        } catch (ConnectionException $e) {
            throw new TransientAdLibraryException('The Ad Library scraper could not be reached.', previous: $e);
        }

        if ($response->status() === 429 && ! $hadDeadline) {
            // Busy means no browser was admitted; allow a full budget next time.
            unset($metadata['deadline_at']);
            $run->update(['provider_metadata' => $metadata]);
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new TransientAdLibraryException('The Ad Library scraper is temporarily unavailable.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('The Ad Library scraper rejected the request.');
        }
        if (strlen($response->body()) > config('services.ad_library.max_response_bytes')) {
            throw new RuntimeException('The Ad Library scraper response exceeded the configured size limit.');
        }

        $data = $response->json();
        if (! is_array($data) || ($data['schema_version'] ?? null) !== 1 || ! is_array($data['ads'] ?? null) || (string) ($data['request_id'] ?? '') !== (string) $run->id) {
            throw new RuntimeException('The Ad Library scraper returned an invalid response.');
        }

        return $data;
    }
}
