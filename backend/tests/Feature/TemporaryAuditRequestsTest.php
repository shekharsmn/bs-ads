<?php

namespace Tests\Feature;

use App\Jobs\CollectTemporaryAuditRequest;
use App\Models\AdAccount;
use App\Models\PlatformConnection;
use App\Models\User;
use App\Services\AuditMcp\AuditEvidenceService;
use App\Services\AuditMcp\TemporaryAuditEvidence;
use App\Services\AuditMcp\TemporaryAuditProvider;
use App\Services\AuditMcp\TemporaryAuditRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TemporaryAuditRequestsTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_listings_select_status_without_large_evidence_payloads(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $connection = PlatformConnection::create(['platform' => 'google', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['refresh_token' => 'test'], 'status' => 'healthy']);
        $account = AdAccount::create(['temporary' => true, 'platform_connection_id' => $connection->id, 'platform' => 'google', 'external_id' => '12345678', 'name' => 'Google Prospect', 'timezone' => 'UTC', 'currency' => 'INR', 'status' => 'active']);
        $requests = app(TemporaryAuditRequests::class);
        $initial = $requests->initialize($account);
        $year = $requests->request($account, 'campaign', 'month', ['2025-12-22', '2026-12-21']);
        DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->update(['status' => 'complete', 'completed_at' => now(), 'rows' => json_encode([['payload' => str_repeat('x', 1024 * 1024)]]), 'row_count' => 1]);

        DB::enableQueryLog();
        try {
            $this->actingAs($admin)->getJson('/api/temporary-audit-accounts')->assertOk()
                ->assertJsonPath('0.initial_status', 'ready')->assertJsonPath('0.initial_complete', 2)
                ->assertJsonPath('0.windows.0.id', $initial[1]->id)->assertJsonPath('0.windows.2.id', $year->id)
                ->assertJsonPath('0.windows.2.row_count', 1);
            $scopes = app(AuditEvidenceService::class)->scopes($admin, ['platform' => 'google']);
            $this->assertSame($year->id, $scopes['rows'][0]['collection_requests'][2]['id']);

            $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'temporary_audit_requests') && str_starts_with(strtolower($sql), 'select'));
            $this->assertCount(2, $queries);
            foreach ($queries as $sql) {
                $this->assertStringNotContainsString('*', $sql);
                $this->assertDoesNotMatchRegularExpression('/["`]rows["`]/i', $sql);
            }
        } finally {
            DB::disableQueryLog();
        }
    }

    public function test_google_initial_requests_use_only_two_scopes(): void
    {
        Queue::fake();
        $connection = PlatformConnection::create(['platform' => 'google', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['refresh_token' => 'test'], 'status' => 'healthy']);
        $account = AdAccount::create(['temporary' => true, 'platform_connection_id' => $connection->id, 'platform' => 'google', 'external_id' => '12345678', 'name' => 'Google Prospect', 'timezone' => 'UTC', 'currency' => 'INR', 'status' => 'active']);
        $requests = app(TemporaryAuditRequests::class);
        $requests->dispatch();
        $initial = DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->orderBy('id')->get();
        $this->assertSame(['account', 'campaign'], $initial->pluck('scope')->all());
        $this->assertSame(['day', 'period'], $initial->pluck('grain')->all());
        $this->assertDatabaseCount('temporary_audit_windows', 0);
        DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->update(['status' => 'complete', 'rows' => '[]', 'completed_at' => now(), 'updated_at' => now()]);
        $this->travel(3)->days();
        $requests->dispatch();
        $this->assertDatabaseCount('temporary_audit_requests', 2);
        $this->assertSame(2, DB::table('temporary_audit_requests')->where('status', 'complete')->count());
    }

    public function test_migration_retires_old_windows_and_keeps_completed_evidence(): void
    {
        $connection = PlatformConnection::create(['platform' => 'meta', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['access_token' => 'test'], 'status' => 'healthy']);
        $account = AdAccount::create(['temporary' => true, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => 'act_55', 'name' => 'Prospect', 'timezone' => 'UTC', 'currency' => 'INR', 'status' => 'active']);
        $migration = require database_path('migrations/2026_12_22_000001_create_temporary_audit_requests.php');
        $migration->down();
        $base = ['ad_account_id' => $account->id, 'scope' => 'ad', 'start_date' => '2026-11-01', 'end_date' => '2026-11-02', 'mapping_version' => 1, 'priority' => 2, 'created_at' => now(), 'updated_at' => now()];
        $complete = DB::table('meta_collection_windows')->insertGetId($base + ['state' => 'complete']);
        $queued = DB::table('meta_collection_windows')->insertGetId($base + ['state' => 'queued', 'lease_token' => (string) \Illuminate\Support\Str::uuid(), 'lease_until' => now()->addMinutes(5)]);
        DB::table('metric_snapshots')->insert(['ad_account_id' => $account->id, 'scope' => 'account', 'scope_key' => 'account', 'metric_date' => '2026-11-01', 'currency' => 'INR', 'spend' => 123, 'collected_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $legacy = DB::table('temporary_audit_windows')->insertGetId(['ad_account_id' => $account->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-07', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $this->assertDatabaseHas('meta_collection_windows', ['id' => $complete, 'state' => 'complete']);
        $this->assertDatabaseHas('meta_collection_windows', ['id' => $queued, 'state' => 'cancelled', 'lease_token' => null]);
        $this->assertDatabaseHas('temporary_audit_windows', ['id' => $legacy, 'status' => 'cancelled']);
        $this->assertDatabaseHas('metric_snapshots', ['ad_account_id' => $account->id, 'spend' => 123]);
    }

    public function test_meta_initial_import_is_bounded_and_deep_requests_are_targeted(): void
    {
        Queue::fake();
        $connection = PlatformConnection::create(['platform' => 'meta', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['access_token' => 'test'], 'status' => 'healthy']);
        $account = AdAccount::create(['temporary' => true, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => 'act_18', 'name' => 'Prospect', 'timezone' => 'UTC', 'currency' => 'INR', 'status' => 'active', 'reporting_objective' => 'ecommerce']);
        $requests = app(TemporaryAuditRequests::class);
        $evidence = app(TemporaryAuditEvidence::class);
        $initial = $requests->initialize($account);
        $this->assertSame(['account', 'campaign'], array_column($initial, 'scope'));
        $this->assertSame(['day', 'period'], array_column($initial, 'grain'));
        $this->assertCount(0, $requests->initialize($account));
        $range = [$initial[0]->start_date, $initial[0]->end_date];
        Http::fake(function ($request) use ($range) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
            $dates = json_decode($params['time_range'], true);
            $base = ['date_start' => $dates['since'], 'date_stop' => $dates['until'], 'spend' => 1000, 'impressions' => 10000, 'clicks' => 100];
            if ($params['level'] === 'account') {
                $this->assertEquals(1, $params['time_increment']);
                return Http::response(['data' => [array_replace($base, ['date_stop' => $dates['since']])]]);
            }
            if ($params['level'] === 'campaign') {
                $this->assertArrayNotHasKey('time_increment', $params);
                return Http::response(['data' => [$base + ['campaign_id' => '123', 'campaign_name' => 'Material campaign', 'objective' => 'OUTCOME_SALES']]]);
            }
            $this->assertSame('adset', $params['level']);
            $this->assertSame(['123'], json_decode($params['filtering'], true)[0]['value']);
            return Http::response(['data' => [$base + ['campaign_id' => '123', 'campaign_name' => 'Material campaign', 'adset_id' => '456', 'adset_name' => 'Material group']]]);
        });
        $this->runQueued($requests, $account);
        $this->runQueued($requests, $account);
        $this->assertDatabaseCount('temporary_audit_requests', 2);
        $overview = $evidence->read($account, 'get_audit_overview', $range, []);
        $this->assertSame('complete', $overview['status']);
        $this->assertEquals(1000, $overview['accounts'][0]['current']['spend']);
        $this->assertSame('123', $overview['campaign_selection'][0]['entity']['external_id']);
        $this->assertDatabaseCount('temporary_audit_requests', 2);
        $deep = $evidence->read($account, 'get_entity_performance', $range, ['level' => 'ad_group']);
        $this->assertSame(['123'], $deep['selection_scope']['campaign']);
        $this->runQueued($requests, $account);
        $deep = $evidence->read($account, 'get_entity_performance', $range, ['level' => 'ad_group']);
        $this->assertSame('complete', $deep['status']);
        $this->assertSame('456', $deep['rows'][0]['entity']['external_id']);
        $this->assertDatabaseCount('temporary_audit_requests', 3);
        Http::assertSentCount(3);

        $older = \Carbon\CarbonImmutable::parse($range[0])->subDay()->toDateString();
        $requests->request($account, 'account', 'day', [$older, $range[1]]);
        $this->runQueued($requests, $account);
        Http::assertSent(fn ($http) => str_contains($http->url(), $older) && ! str_contains($http->url(), $range[1]));
        Http::assertSentCount(4);
    }

    private function runQueued(TemporaryAuditRequests $requests, AdAccount $account): void
    {
        $requests->dispatch($account->id);
        $queued = DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('status', 'queued')->first();
        $this->assertNotNull($queued);
        (new CollectTemporaryAuditRequest($queued->id, $queued->lease_token))->handle(app(TemporaryAuditProvider::class), $requests);
        $this->assertDatabaseHas('temporary_audit_requests', ['id' => $queued->id, 'status' => 'complete']);
    }
}
