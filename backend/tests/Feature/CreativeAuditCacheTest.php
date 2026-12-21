<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\AdGroup;
use App\Models\AiModel;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\PlatformConnection;
use App\Models\User;
use App\Services\AdLibraryAudit\SafePublicUrl;
use App\Services\AuditMcp\CreativeAuditScreening;
use App\Services\AuditMcp\GeminiCreativeAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CreativeAuditCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_identical_image_content_is_quoted_once_and_reused_after_url_rotation(): void
    {
        [$account, $group] = $this->account();
        $user = User::factory()->create(['role' => 'admin']);
        $first = Ad::create(['ad_group_id' => $group->id, 'external_id' => 'a1', 'name' => 'Ad one', 'creative' => ['media' => [['type' => 'image', 'source_url' => 'https://scontent.example.fbcdn.net/one.png']]]]);
        $second = Ad::create(['ad_group_id' => $group->id, 'external_id' => 'a2', 'name' => 'Ad two', 'creative' => ['media' => [['type' => 'image', 'source_url' => 'https://scontent.example.fbcdn.net/two.png']]]]);
        $this->mock(SafePublicUrl::class)->shouldReceive('assert')->andReturnUsing(fn ($url) => $url);
        config(['ad_library_audit.providers.gemini.api_key' => 'test-key']);
        AiModel::updateOrCreate(['provider' => 'gemini', 'model' => 'gemini-2.5-flash'], ['label' => 'Flash', 'capabilities' => ['video'], 'enabled' => true, 'is_default' => true, 'input_price' => 0.3, 'output_price' => 2.5]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1cAAAAASUVORK5CYII=');
        Http::fake(['https://scontent.example.fbcdn.net/*' => Http::response($png, 200, ['Content-Type' => 'image/png']), '*generateContent*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"hook":"Opening image"}']]]]], 'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 100]])]);
        Queue::fake();
        $service = app(GeminiCreativeAudit::class);
        $quote = $service->estimate($user, ['account_id' => $account->id, 'items' => [['ad_id' => $first->id, 'media_index' => 0], ['ad_id' => $second->id, 'media_index' => 0]]]);
        $this->assertGreaterThan(0, $quote['items'][0]['estimated_cost']);
        $this->assertSame(0, $quote['items'][1]['estimated_cost']);
        $service->execute($user, ['quote_id' => $quote['quote_id'], 'confirmed' => true]);
        $ids = DB::table('mcp_creative_runs')->orderBy('item_index')->pluck('id');
        $service->run($ids[1]);
        $service->run($ids[0]);
        $status = $service->status($user, ['quote_id' => $quote['quote_id']]);
        $this->assertSame('complete', $status['runs'][1]['status']);
        $this->assertTrue($status['runs'][1]['result']['cache_hit']);
        $this->assertDatabaseCount('mcp_creative_ai_usage', 1);
        $second->update(['creative' => ['media' => [['type' => 'image', 'source_url' => 'https://scontent.example.fbcdn.net/rotated.png']]]]);
        $reused = $service->estimate($user, ['account_id' => $account->id, 'items' => [['ad_id' => $second->id, 'media_index' => 0]]]);
        $this->assertSame(0.0, $reused['rough_estimated_cost']);
        $this->assertTrue($reused['items'][0]['cache_hit']);
        config(['audit_mcp.creative_model_revision' => 'new-revision']);
        $changed = $service->estimate($user, ['account_id' => $account->id, 'items' => [['ad_id' => $second->id, 'media_index' => 0]]]);
        $this->assertGreaterThan(0, $changed['rough_estimated_cost']);
    }

    public function test_shortlist_includes_paused_ads_and_keeps_objective_evidence_bounded(): void
    {
        [$account, $group] = $this->account();
        $ad = Ad::create(['ad_group_id' => $group->id, 'external_id' => 'paused', 'name' => 'Paused winner', 'status' => 'PAUSED', 'creative' => ['creative_id' => 'asset-one']]);
        DB::table('metric_snapshots')->insert(['ad_account_id' => $account->id, 'campaign_id' => $group->campaign_id, 'ad_group_id' => $group->id, 'ad_id' => $ad->id, 'scope' => 'ad', 'scope_key' => 'ad:'.$ad->id, 'metric_date' => '2026-12-01', 'currency' => 'INR', 'spend' => 100, 'impressions' => 2000, 'clicks' => 100, 'conversions' => 10, 'leads' => 10, 'collected_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $result = app(CreativeAuditScreening::class)->shortlist(collect([$account]), ['2026-12-01', '2026-12-01'], ['2026-11-30', '2026-11-30'], 30);
        $this->assertSame(1, $result['screened'][0]['ads_screened']);
        $this->assertCount(1, $result['shortlist']);
        $this->assertSame($ad->id, $result['shortlist'][0]['ad_id']);
        $this->assertSame(10.0, $result['shortlist'][0]['current']['cost_per_result']);
        $this->assertNull($result['shortlist'][0]['current']['frequency']);
    }

    public function test_ten_thousand_ads_are_screened_into_a_bounded_shortlist(): void
    {
        [$account, $group] = $this->account();
        $now = now();
        for ($offset = 0; $offset < 10000; $offset += 200) {
            $ads = [];
            for ($i = $offset; $i < $offset + 200; $i++) $ads[] = ['ad_group_id' => $group->id, 'external_id' => 'synthetic-'.$i, 'name' => 'Ad '.$i, 'status' => 'ACTIVE', 'created_at' => $now, 'updated_at' => $now];
            DB::table('ads')->insert($ads);
        }
        DB::table('ads')->where('ad_group_id', $group->id)->orderBy('id')->chunkById(200, function ($ads) use ($account, $group, $now) {
            $metrics = [];
            foreach ($ads as $ad) $metrics[] = ['ad_account_id' => $account->id, 'campaign_id' => $group->campaign_id, 'ad_group_id' => $group->id, 'ad_id' => $ad->id, 'scope' => 'ad', 'scope_key' => 'ad:'.$ad->id, 'metric_date' => '2026-12-01', 'currency' => 'INR', 'spend' => 50 + $ad->id % 100, 'impressions' => 2000, 'clicks' => 100, 'conversions' => $ad->id % 10, 'leads' => $ad->id % 10, 'collected_at' => $now, 'created_at' => $now, 'updated_at' => $now];
            DB::table('metric_snapshots')->insert($metrics);
        });
        $result = app(CreativeAuditScreening::class)->shortlist(collect([$account]), ['2026-12-01', '2026-12-01'], ['2026-11-30', '2026-11-30'], 30);
        $this->assertSame(10000, $result['screened'][0]['ads_screened']);
        $this->assertCount(30, $result['shortlist']);
        $this->assertLessThan(100000, strlen(json_encode($result, JSON_THROW_ON_ERROR)));
    }

    private function account(): array
    {
        $client = Client::create(['name' => 'Creative cache', 'slug' => 'creative-cache', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create(['platform' => 'meta', 'name' => 'Meta', 'scope' => 'agency', 'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy']);
        $account = AdAccount::create(['client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => '123', 'name' => 'Meta', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata']);
        $campaign = Campaign::create(['ad_account_id' => $account->id, 'external_id' => 'c1', 'name' => 'Campaign', 'type' => 'OUTCOME_LEADS']);
        $group = AdGroup::create(['campaign_id' => $campaign->id, 'external_id' => 'g1', 'name' => 'Group']);
        return [$account, $group];
    }
}
