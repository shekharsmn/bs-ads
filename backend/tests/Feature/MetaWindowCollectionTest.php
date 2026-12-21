<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\Client;
use App\Models\PlatformConnection;
use App\Models\User;
use App\Services\MetaCollectionCoverage;
use App\Services\MetaCollectionPlanner;
use App\Services\OperationsReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MetaWindowCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_windowed_temporary_account_is_listed_with_readiness_and_collection_stats(): void
    {
        config(['meta_collection.enabled' => true, 'meta_collection.pilot_accounts' => []]);
        Queue::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $connection = PlatformConnection::create(['platform' => 'meta', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy']);
        Cache::put('temporary-audit-discovery:'.$admin->id.':'.$connection->id, [['external_id' => 'act_1234', 'name' => 'Prospect', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'selectable' => true]], 600);

        $accountId = $this->actingAs($admin)->postJson('/api/connections/'.$connection->id.'/temporary-accounts', ['external_id' => 'act_1234'])->assertCreated()->json('account.id');

        $response = $this->getJson('/api/temporary-audit-accounts')->assertOk()
            ->assertJsonPath('0.id', $accountId)
            ->assertJsonPath('0.name', 'Prospect')
            ->assertJsonPath('0.audit_readiness.quick.ready', false)
            ->assertJsonPath('0.audit_readiness.comprehensive.ready', false);
        $this->assertSame(0, (int) $response->json('0.audit_readiness.collection_stats.rows'));
        $this->getJson('/api/temporary-audit-accounts/'.$accountId.'/data?days=30&level=account')->assertOk()
            ->assertJsonPath('coverage.0.verified_days', 0)->assertJsonPath('rows.0.metrics', null);
        $this->getJson('/api/temporary-audit-accounts/'.$accountId.'/data?days=30&level=campaign')->assertOk()
            ->assertJsonPath('coverage.0.verified_days', 0)->assertJsonCount(0, 'rows');

        $operations = app(OperationsReadinessService::class)->inspect();
        $this->assertEquals(0, $operations['checks']['meta_collection']['recent']->rows);
    }

    public function test_meta_pagination_preserves_provider_cursor_and_date_range(): void
    {
        $account = $this->account();
        $date = now($account->timezone)->subDay()->toDateString();
        $next = 'https://graph.facebook.com/v24.0/act_123/insights?after=cursor&time_increment=1&since='.$date;
        Http::fakeSequence()->push(['data' => [], 'paging' => ['next' => $next]])->push(['data' => []]);
        $pages = iterator_to_array(app(\App\Services\MetaInsightsGateway::class)->pages($account, 'ad', $date, $date));
        $this->assertCount(2, $pages);
        Http::assertSent(fn ($request) => $request->url() === $next);
    }

    public function test_scope_windows_publish_verified_empty_and_native_metrics_without_overlaps(): void
    {
        config(['meta_collection.enabled' => true]);
        $account = $this->account();
        $date = now($account->timezone)->subDay()->toDateString();
        Http::fake(function ($request) use ($date) {
            if (str_contains($request->url(), '/insights')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
                if ($params['level'] === 'account') return Http::response(['data' => [['date_start' => $date, 'date_stop' => $date, 'spend' => 25, 'impressions' => 100, 'reach' => 80]]]);
                return Http::response(['data' => []]);
            }
            return Http::response([]);
        });
        $planner = app(MetaCollectionPlanner::class);
        $this->assertSame(5, $planner->plan($account, $date, $date));
        $this->assertSame(0, $planner->plan($account, $date, $date));
        while ($planner->dispatchReady($account->id, true)) {}
        $this->assertDatabaseHas('metric_snapshots', ['ad_account_id' => $account->id, 'scope' => 'account', 'metric_date' => $date, 'reach' => 80]);
        $this->assertSame(5, DB::table('meta_collection_windows')->where('state', 'complete')->count());
        $coverage = app(MetaCollectionCoverage::class)->inspect($account, 'ad', [$date, $date]);
        $this->assertTrue($coverage['verified_complete']);
        $this->assertSame([$date], $coverage['confirmed_empty_dates']);
        $this->assertSame(0, $planner->plan($account, $date, $date));
    }

    public function test_provider_rate_limit_preserves_unverified_coverage_and_schedules_retry(): void
    {
        config(['meta_collection.enabled' => true]);
        $account = $this->account();
        $date = now($account->timezone)->subDay()->toDateString();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 4]], 400, ['Retry-After' => '120'])]);
        $planner = app(MetaCollectionPlanner::class);
        $planner->plan($account, $date, $date);
        $planner->dispatchReady($account->id, true);
        $window = DB::table('meta_collection_windows')->where('scope', 'account')->first();
        $this->assertSame('retry', $window->state);
        $this->assertSame('meta_400_4_0', $window->error_code);
        $this->assertDatabaseCount('meta_collection_coverage', 0);
    }

    public function test_ad_and_video_rows_are_published_with_stable_entity_ids_and_cached_metadata(): void
    {
        config(['meta_collection.enabled' => true]);
        $account = $this->account();
        $date = now($account->timezone)->subDay()->toDateString();
        Http::fake(function ($request) use ($date) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
            if (! str_contains($request->url(), '/insights')) {
                return Http::response(['11' => ['id' => '11', 'name' => 'Campaign', 'status' => 'ACTIVE'], '22' => ['id' => '22', 'name' => 'Group', 'status' => 'ACTIVE'], '33' => ['id' => '33', 'name' => 'Ad', 'status' => 'ACTIVE', 'creative' => ['id' => '44', 'object_type' => 'VIDEO', 'object_story_spec' => ['video_data' => ['video_id' => '55']]]]]);
            }
            $base = ['date_start' => $date, 'date_stop' => $date, 'spend' => 20, 'impressions' => 100, 'reach' => 80, 'clicks' => 5];
            if ($params['level'] !== 'account') $base += ['campaign_id' => '11', 'campaign_name' => 'Campaign'];
            if (in_array($params['level'], ['adset', 'ad'])) $base += ['adset_id' => '22', 'adset_name' => 'Ad set'];
            if ($params['level'] === 'ad') $base += ['ad_id' => '33', 'ad_name' => 'Ad', 'actions' => [['action_type' => 'video_view', 'value' => '45']], 'video_play_actions' => [['action_type' => 'video_view', 'value' => '60']]];
            return Http::response(['data' => [$base]]);
        });
        $planner = app(MetaCollectionPlanner::class);
        $planner->plan($account, $date, $date);
        while ($planner->dispatchReady($account->id, true)) {}
        $this->assertDatabaseCount('metric_snapshots', 4);
        $this->assertDatabaseHas('meta_video_metrics', ['ad_account_id' => $account->id, 'plays' => 60, 'three_second_plays' => 45]);
        $snapshot = DB::table('metric_snapshots')->where('scope', 'ad')->first();
        $this->assertSame('55', json_decode(DB::table('ads')->where('id', $snapshot->ad_id)->value('creative'), true)['media'][0]['asset_id']);
        $planner->plan($account, $date, $date, true);
        while ($planner->dispatchReady($account->id, true)) {}
        $this->assertDatabaseCount('metric_snapshots', 4);
        $this->assertSame($snapshot->id, DB::table('metric_snapshots')->where('scope', 'ad')->value('id'));
        $this->assertDatabaseCount('meta_creative_manifests', 1);
        $this->assertDatabaseCount('meta_ad_creative_versions', 1);
    }

    public function test_oversized_window_splits_without_publishing_partial_pages(): void
    {
        config(['meta_collection.enabled' => true, 'meta_collection.max_window_rows' => 1]);
        $account = $this->account();
        $last = now($account->timezone)->subDay()->toDateString();
        $first = now($account->timezone)->subDays(2)->toDateString();
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [['date_start' => $first, 'date_stop' => $first, 'spend' => 10], ['date_start' => $last, 'date_stop' => $last, 'spend' => 20]]])]);
        $planner = app(MetaCollectionPlanner::class);
        $planner->plan($account, $first, $last);
        $planner->dispatchReady($account->id, true);
        $this->assertDatabaseHas('meta_collection_windows', ['scope' => 'account', 'start_date' => $first, 'end_date' => $last, 'state' => 'split']);
        $this->assertSame(2, DB::table('meta_collection_windows')->where('scope', 'account')->where('state', 'pending')->count());
        $this->assertDatabaseCount('meta_collection_coverage', 0);
        $this->assertDatabaseCount('metric_snapshots', 0);
    }

    public function test_async_report_id_survives_polling_and_is_not_resubmitted(): void
    {
        config(['meta_collection.enabled' => true, 'meta_collection.async_enabled' => true]);
        $account = $this->account();
        $date = now($account->timezone)->subDay()->toDateString();
        Http::fake(function ($request) use ($date) {
            if ($request->method() === 'POST') return Http::response(['report_run_id' => '12345']);
            if (str_contains($request->url(), '/12345/insights')) return Http::response(['data' => [['date_start' => $date, 'date_stop' => $date, 'spend' => 10]]]);
            return Http::response(['async_status' => 'Job Completed', 'async_percent_completion' => 100]);
        });
        $planner = app(MetaCollectionPlanner::class);
        $planner->plan($account, $date, $date);
        DB::table('meta_collection_windows')->where('scope', 'account')->update(['use_async' => true]);
        $planner->dispatchReady($account->id, true);
        $this->assertDatabaseHas('meta_collection_windows', ['scope' => 'account', 'provider_report_id' => '12345', 'state' => 'retry', 'attempts' => 0]);
        $this->assertDatabaseCount('meta_collection_coverage', 0);
        DB::table('meta_collection_windows')->where('scope', 'account')->update(['retry_at' => now()->subMinute()]);
        $planner->dispatchReady($account->id, true);
        $this->assertDatabaseHas('meta_collection_windows', ['scope' => 'account', 'provider_report_id' => '12345', 'state' => 'complete']);
        $this->assertDatabaseHas('metric_snapshots', ['scope' => 'account', 'spend' => 10]);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_existing_older_metrics_are_seeded_as_observed_without_automatic_recollection(): void
    {
        config(['meta_collection.enabled' => true]);
        $account = $this->account();
        $date = now($account->timezone)->subDays(100)->toDateString();
        DB::table('metric_snapshots')->insert(['ad_account_id' => $account->id, 'scope' => 'account', 'scope_key' => 'account:'.$account->id, 'currency' => 'INR', 'metric_date' => $date, 'spend' => 100, 'collected_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        app(MetaCollectionPlanner::class)->plan($account);
        $this->assertDatabaseHas('meta_collection_coverage', ['ad_account_id' => $account->id, 'scope' => 'account', 'metric_date' => $date, 'verified_at' => null]);
        $this->assertFalse(DB::table('meta_collection_windows')->where('scope', 'account')->where('start_date', '<=', $date)->where('end_date', '>=', $date)->exists());
        $coverage = app(MetaCollectionCoverage::class)->inspect($account->fresh(), 'account', [$date, $date]);
        $this->assertFalse($coverage['verified_complete']);
        $this->assertSame([$date], $coverage['legacy_observed_dates']);
    }

    private function account(): AdAccount
    {
        $client = Client::create(['name' => 'Window account', 'slug' => 'window-account', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create(['platform' => 'meta', 'name' => 'Meta', 'scope' => 'agency', 'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy']);
        return AdAccount::create(['client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => '123', 'name' => 'Meta', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'status' => 'active']);
    }
}
