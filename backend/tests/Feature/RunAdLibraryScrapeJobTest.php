<?php

namespace Tests\Feature;

use App\Jobs\RunAdLibraryScrapeJob;
use App\Models\AdLibraryRun;
use App\Models\AdLibrarySearch;
use App\Services\AdLibrary\AdLibraryProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunAdLibraryScrapeJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_imports_normalized_results_and_is_idempotent(): void
    {
        $run = $this->createRun();
        $provider = new class implements AdLibraryProvider
        {
            public function scrape(AdLibraryRun $run): array
            {
                return ['schema_version' => 1, 'request_id' => (string) $run->id, 'status' => 'complete', 'stop_reason' => 'complete', 'reported_total' => 120, 'capped' => true, 'metadata' => ['engine' => 'playwright'], 'error' => null, 'ads' => [[
                    'ad_id' => '123', 'advertiser_name' => 'Acme', 'body' => 'Buy now', 'is_active' => true,
                    'platforms_json' => '["FACEBOOK","INSTAGRAM"]', 'image_urls_json' => '["https://example.com/a.jpg"]',
                ], [
                    'ad_id' => '123', 'advertiser_name' => 'Duplicate',
                ]]];
            }
        };

        (new RunAdLibraryScrapeJob($run->id))->handle($provider);
        (new RunAdLibraryScrapeJob($run->id))->handle($provider);

        $run->refresh();
        $this->assertSame('complete', $run->status);
        $this->assertTrue($run->capped);
        $this->assertSame(1, $run->result_count);
        $this->assertSame(['FACEBOOK', 'INSTAGRAM'], $run->results()->first()->platforms);
    }

    public function test_partial_response_keeps_usable_rows(): void
    {
        $run = $this->createRun();
        $provider = new class implements AdLibraryProvider
        {
            public function scrape(AdLibraryRun $run): array
            {
                return ['schema_version' => 1, 'request_id' => (string) $run->id, 'status' => 'partial', 'stop_reason' => 'stalled', 'ads' => [['ad_id' => '456']], 'metadata' => []];
            }
        };

        (new RunAdLibraryScrapeJob($run->id))->handle($provider);
        $this->assertSame('partial', $run->fresh()->status);
        $this->assertDatabaseHas('ad_library_results', ['library_ad_id' => '456']);
    }

    public function test_job_preserves_long_creative_text_fields(): void
    {
        $run = $this->createRun();
        $longText = str_repeat('Long creative copy ', 40);
        $provider = new class($longText) implements AdLibraryProvider
        {
            public function __construct(private readonly string $longText) {}

            public function scrape(AdLibraryRun $run): array
            {
                return [
                    'schema_version' => 1,
                    'request_id' => (string) $run->id,
                    'status' => 'complete',
                    'stop_reason' => 'complete',
                    'ads' => [[
                        'ad_id' => 'long-copy',
                        'title' => $this->longText,
                        'link_title' => $this->longText,
                        'link_description' => $this->longText,
                    ]],
                    'metadata' => [],
                ];
            }
        };

        (new RunAdLibraryScrapeJob($run->id))->handle($provider);

        $result = $run->results()->firstOrFail();
        $this->assertSame($longText, $result->title);
        $this->assertSame($longText, $result->link_title);
        $this->assertSame($longText, $result->link_description);
    }

    public function test_recovery_preserves_existing_rows_and_favourites(): void
    {
        $run = $this->createRun();
        $row = $run->results()->create(['library_ad_id' => 'kept', 'rank' => 2, 'body' => 'Richer copy', 'raw_payload' => ['ad_id' => 'kept', 'body' => 'Richer copy', 'image_urls_json' => '["https://example.com/image.jpg"]']]);
        $run->results()->create(['library_ad_id' => 'previous', 'rank' => 1, 'raw_payload' => ['ad_id' => 'previous']]);
        $user = \App\Models\User::factory()->create();
        $row->favoritedBy()->attach($user->id);
        $provider = new class implements AdLibraryProvider
        {
            public function scrape(AdLibraryRun $run): array
            {
                return ['status' => 'partial', 'stop_reason' => 'stalled', 'ads' => [['ad_id' => 'new', 'position' => 1], ['ad_id' => 'kept', 'position' => 1, 'image_urls_json' => '[]']], 'metadata' => ['recovery_attempts' => 1]];
            }
        };
        (new RunAdLibraryScrapeJob($run->id))->handle($provider);
        $this->assertSame($row->id, $run->results()->where('library_ad_id', 'kept')->first()->id);
        $this->assertSame('Richer copy', $row->fresh()->body);
        $this->assertSame('Richer copy', $row->fresh()->raw_payload['body']);
        $this->assertTrue($row->fresh()->favoritedBy()->whereKey($user->id)->exists());
        $this->assertSame('["https://example.com/image.jpg"]', $row->fresh()->raw_payload['image_urls_json']);
        $this->assertEquals([1, 2, 3], $run->results()->orderBy('rank')->pluck('rank')->all());
        $this->assertSame(3, $run->fresh()->result_count);
    }

    public function test_http_success_with_failed_outcome_fails_the_workflow(): void
    {
        $run = $this->createRun();
        $provider = new class implements AdLibraryProvider
        {
            public function scrape(AdLibraryRun $run): array
            {
                return ['status' => 'failed', 'ads' => [], 'error' => 'Browser failed.'];
            }
        };
        (new RunAdLibraryScrapeJob($run->id))->handle($provider);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertDatabaseHas('workflow_attempts', ['status' => 'failed', 'stage' => 'scrape_failed']);
    }

    public function test_duplicate_delivery_cannot_enter_an_owned_run(): void
    {
        $run = $this->createRun();
        $lock = \Illuminate\Support\Facades\Cache::lock('ad-library-run:'.$run->id, 930);
        $lock->get();
        $provider = $this->mock(AdLibraryProvider::class);
        $provider->shouldNotReceive('scrape');
        try {
            (new RunAdLibraryScrapeJob($run->id))->handle($provider);
            $this->assertSame('pending', $run->fresh()->status);
        } finally {
            $lock->release();
        }
    }

    public function test_transport_retry_keeps_deadline_and_original_parameters(): void
    {
        $run = $this->createRun();
        config(['services.ad_library.url' => 'http://scraper.test', 'services.ad_library.token' => 'test', 'services.ad_library.connect_timeout' => 1, 'services.ad_library.read_timeout' => 10, 'services.ad_library.max_response_bytes' => 10000]);
        \Illuminate\Support\Facades\Http::fakeSequence()->push([], 503)->push(['schema_version' => 1, 'request_id' => (string) $run->id, 'status' => 'complete', 'ads' => [['ad_id' => 'new']]]);
        $provider = new \App\Services\AdLibrary\ScraperAdLibraryProvider;
        try {
            (new RunAdLibraryScrapeJob($run->id))->handle($provider);
            $this->fail('Expected a transient failure');
        } catch (\App\Services\AdLibrary\TransientAdLibraryException) {
            $this->assertTrue($run->fresh()->provider_metadata['retrying']);
        }
        $deadline = $run->fresh()->provider_metadata['deadline_at'];
        $run->search->update(['query' => 'changed']);
        $this->travel(1)->minutes();
        (new RunAdLibraryScrapeJob($run->id))->handle($provider);
        $this->assertSame($deadline, $run->fresh()->provider_metadata['deadline_at']);
        $requests = \Illuminate\Support\Facades\Http::recorded();
        $this->assertTrue($requests[0][0]['recovery_allowed']);
        $this->assertFalse($requests[1][0]['recovery_allowed']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => $request['query'] === 'shoes' && $request['deadline_at'] === $deadline);
        $this->assertSame('complete', $run->fresh()->status);
    }

    public function test_busy_before_admission_does_not_consume_scrape_budget(): void
    {
        $run = $this->createRun();
        config(['services.ad_library.url' => 'http://scraper.test', 'services.ad_library.token' => 'test']);
        \Illuminate\Support\Facades\Http::fake(['scraper.test/*' => \Illuminate\Support\Facades\Http::response([], 429)]);
        try {
            (new \App\Services\AdLibrary\ScraperAdLibraryProvider)->scrape($run);
            $this->fail('Expected service busy');
        } catch (\App\Services\AdLibrary\TransientAdLibraryException) {
            $this->assertArrayNotHasKey('deadline_at', $run->fresh()->provider_metadata);
        }
    }

    public function test_expired_deadline_skips_remote_work_and_exhaustion_updates_activity(): void
    {
        $run = $this->createRun();
        $run->update(['provider_metadata' => ['deadline_at' => now()->timestamp - 1]]);
        config(['services.ad_library.url' => 'http://scraper.test', 'services.ad_library.token' => 'test']);
        \Illuminate\Support\Facades\Http::fake();
        (new RunAdLibraryScrapeJob($run->id))->handle(new \App\Services\AdLibrary\ScraperAdLibraryProvider);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertSame('failed', $run->fresh()->status);
        $other = $this->createRun();
        (new RunAdLibraryScrapeJob($other->id))->failed(new \RuntimeException('Connection failed'));
        $this->assertDatabaseHas('workflow_activities', ['entity_id' => (string) $other->id, 'status' => 'failed']);
    }

    private function createRun(): AdLibraryRun
    {
        $search = AdLibrarySearch::create(['company_name' => 'Acme Running', 'company_type' => 'competitor', 'name' => 'Search', 'search_mode' => 'keyword', 'query' => 'shoes']);

        return $search->runs()->create(['status' => 'pending']);
    }
}
