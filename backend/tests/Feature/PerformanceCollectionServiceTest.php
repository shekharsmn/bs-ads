<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdAccount;
use App\Models\Client;
use App\Models\ConversionMapping;
use App\Models\MetricSnapshot;
use App\Models\PlatformConnection;
use App\Services\PerformanceCollectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PerformanceCollectionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_collection_defaults_to_the_last_30_completed_days(): void
    {
        $this->travelTo(Carbon::parse('2026-11-03 12:00:00', 'Asia/Kolkata'));
        $account = $this->metaAccount('initial-window');
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);

        app(PerformanceCollectionService::class)->collect($account);

        $this->assertSame([
            ['since' => '2026-10-04', 'until' => '2026-11-02'],
        ], $this->recordedTimeRanges());
    }

    public function test_existing_account_collection_keeps_a_14_day_completed_window(): void
    {
        $this->travelTo(Carbon::parse('2026-11-03 12:00:00', 'Asia/Kolkata'));
        $account = $this->metaAccount('incremental-window', '2026-11-01 12:00:00');
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);

        app(PerformanceCollectionService::class)->collect($account);

        $this->assertSame([
            ['since' => '2026-10-20', 'until' => '2026-11-02'],
        ], $this->recordedTimeRanges());
    }

    public function test_unmapped_google_conversions_fall_back_to_the_client_objective(): void
    {
        $client = Client::create(['name' => 'Acme', 'slug' => 'google-fallback', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create([
            'platform' => 'google', 'name' => 'Google', 'scope' => 'agency',
            'credentials' => ['refresh_token' => 'secret'], 'status' => 'healthy',
        ]);
        $account = AdAccount::create([
            'client_id' => $client->id, 'platform_connection_id' => $connection->id,
            'platform' => 'google', 'external_id' => '123', 'name' => 'Acme Google',
            'currency' => 'INR', 'timezone' => 'Asia/Kolkata',
        ]);
        $method = new \ReflectionMethod(PerformanceCollectionService::class, 'googleFallbackMetrics');
        $metrics = $method->invoke(app(PerformanceCollectionService::class), $account, [
            'conversions' => 7, 'conversionsValue' => 1400,
        ]);

        $this->assertSame(7.0, $metrics['conversions']);
        $this->assertSame(7.0, $metrics['leads']);
        $this->assertSame(0.0, $metrics['purchases']);
    }

    public function test_google_app_install_override_uses_native_installs_without_creating_leads(): void
    {
        $client = Client::create(['name' => 'App Co', 'slug' => 'google-app', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create(['platform' => 'google', 'name' => 'Google', 'scope' => 'agency', 'credentials' => ['refresh_token' => 'secret'], 'status' => 'healthy']);
        $account = AdAccount::create([
            'client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => 'google',
            'external_id' => 'app-123', 'name' => 'App installs', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata',
            'reporting_objective' => 'app_installs',
        ]);
        $method = new \ReflectionMethod(PerformanceCollectionService::class, 'googleFallbackMetrics');
        $metrics = $method->invoke(app(PerformanceCollectionService::class), $account, [
            'conversions' => 9, 'conversionsValue' => 0, 'biddableAppInstallConversions' => 8,
        ]);

        $this->assertSame(9.0, $metrics['conversions']);
        $this->assertSame(8.0, $metrics['installs']);
        $this->assertSame(0.0, $metrics['leads']);
        $this->assertSame(0.0, $metrics['purchases']);
    }

    public function test_google_hierarchy_queries_do_not_request_campaign_only_install_metrics(): void
    {
        $collector = app(PerformanceCollectionService::class);
        $assetGroupQuery = (new \ReflectionMethod($collector, 'googleAssetGroupPerformanceQuery'))
            ->invoke($collector, '2026-11-01', '2026-11-30');
        $hierarchyMethod = new \ReflectionMethod($collector, 'googleHierarchyPerformanceQuery');
        $adGroupQuery = $hierarchyMethod->invoke($collector, '2026-11-01', '2026-11-30', 'ad_group', 'ad_group.status, ad_group.type, ');
        $adQuery = $hierarchyMethod->invoke($collector, '2026-11-01', '2026-11-30', 'ad_group_ad', 'ad_group_ad.ad.id, ');

        foreach ([$assetGroupQuery, $adGroupQuery, $adQuery] as $query) {
            $this->assertStringNotContainsString('metrics.biddable_app_install_conversions', $query);
            $this->assertStringContainsString('metrics.conversions', $query);
            $this->assertStringContainsString('metrics.conversions_value', $query);
        }
    }

    public function test_google_ad_query_selects_the_video_asset_leaf_instead_of_the_prohibited_parent(): void
    {
        $source = file_get_contents(app_path('Services/PerformanceCollectionService.php'));

        $this->assertStringContainsString("'ad_group_ad.ad.video_ad.video.asset'", $source);
        $this->assertStringNotContainsString("'ad_group_ad.ad.video_ad.video'", $source);
    }

    public function test_meta_sales_results_use_one_primary_purchase_action_without_alias_double_counting(): void
    {
        $client = Client::create(['name' => 'GRS Fantasy Park', 'slug' => 'grs', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create([
            'platform' => 'meta', 'name' => 'Meta', 'scope' => 'agency',
            'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy',
        ]);
        $account = AdAccount::create([
            'client_id' => $client->id, 'platform_connection_id' => $connection->id,
            'platform' => 'meta', 'external_id' => '123', 'name' => 'GRS Meta',
            'currency' => 'INR', 'timezone' => 'Asia/Kolkata',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [[
            'campaign_id' => '120252514359850520',
            'campaign_name' => 'BS_Dasara_Scaling_13.10.2026',
            'objective' => 'OUTCOME_SALES',
            'spend' => '19200', 'impressions' => '10000', 'reach' => '8000', 'clicks' => '500',
            'date_start' => '2026-10-20', 'date_stop' => '2026-10-20',
            'actions' => [
                ['action_type' => 'web_in_store_purchase', 'value' => '99'],
                ['action_type' => 'web_app_in_store_purchase', 'value' => '99'],
                ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '96'],
                ['action_type' => 'purchase', 'value' => '96'],
                ['action_type' => 'omni_purchase', 'value' => '120'],
                ['action_type' => 'offline_conversion.purchase', 'value' => '24'],
                ['action_type' => 'lead', 'value' => '2'],
            ],
            'action_values' => [
                ['action_type' => 'web_in_store_purchase', 'value' => '495000'],
                ['action_type' => 'web_app_in_store_purchase', 'value' => '495000'],
                ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '480000'],
                ['action_type' => 'purchase', 'value' => '480000'],
                ['action_type' => 'omni_purchase', 'value' => '600000'],
            ],
        ]]])]);

        app(PerformanceCollectionService::class)->collect($account, '2026-10-20', '2026-10-20');

        Http::assertSent(fn ($request) => ($request->data()['use_unified_attribution_setting'] ?? null) === true);
        $snapshot = MetricSnapshot::query()->where('scope', 'campaign')->firstOrFail();
        $this->assertSame('99.000000', $snapshot->purchases);
        $this->assertSame('99.000000', $snapshot->conversions);
        $this->assertSame('0.000000', $snapshot->leads);
        $this->assertSame('495000.000000', $snapshot->conversion_value);
        $this->assertSame('OUTCOME_SALES', $snapshot->campaign->type);
    }

    public function test_meta_app_install_aliases_use_the_strongest_value_without_double_counting(): void
    {
        $account = $this->metaAccount('app-installs');
        $account->update(['reporting_objective' => 'app_installs']);
        Http::fake(['graph.facebook.com/*' => Http::response(['data' => [[
            'campaign_id' => 'app-campaign', 'campaign_name' => 'Install campaign', 'objective' => 'OUTCOME_APP_PROMOTION',
            'spend' => '240', 'impressions' => '1000', 'reach' => '800', 'clicks' => '60',
            'date_start' => '2026-11-01', 'date_stop' => '2026-11-01',
            'actions' => [
                ['action_type' => 'app_install', 'value' => '10'],
                ['action_type' => 'mobile_app_install', 'value' => '11'],
                ['action_type' => 'omni_app_install', 'value' => '12'],
            ],
        ]]])]);

        app(PerformanceCollectionService::class)->collect($account->fresh(), '2026-11-01', '2026-11-01');

        $snapshot = MetricSnapshot::query()->where('scope', 'campaign')->firstOrFail();
        $this->assertSame('12.000000', $snapshot->installs);
        $this->assertSame('12.000000', $snapshot->conversions);
        $this->assertSame('0.000000', $snapshot->leads);
        $this->assertSame('0.000000', $snapshot->purchases);
    }

    public function test_meta_whatsapp_conversations_are_canonical_leads_with_or_without_other_mappings(): void
    {
        $collector = app(PerformanceCollectionService::class);
        $row = [
            'objective' => 'OUTCOME_LEADS',
            'actions' => [[
                'action_type' => 'onsite_conversion.messaging_conversation_started_7d',
                'value' => '6',
            ]],
        ];

        $fallback = (new \ReflectionMethod($collector, 'metaCanonicalMetrics'))
            ->invoke($collector, $row, collect());
        $this->assertSame(6.0, $fallback['leads']);
        $this->assertSame(6.0, $fallback['conversions']);

        $unrelatedMappings = collect([
            new ConversionMapping([
                'external_action' => 'purchase',
                'canonical_metric' => 'purchases',
                'weight' => 1,
            ]),
        ])->keyBy('external_action');
        $mapped = (new \ReflectionMethod($collector, 'metaCanonicalMetrics'))
            ->invoke($collector, $row, $unrelatedMappings);

        $this->assertSame(6.0, $mapped['leads']);
        $this->assertSame(6.0, $mapped['conversions']);
    }

    public function test_meta_hierarchy_collection_is_idempotent(): void
    {
        $client = Client::create(['name' => 'Acme', 'slug' => 'acme-hierarchy', 'objective' => 'both', 'currency' => 'INR']);
        $connection = PlatformConnection::create(['platform' => 'meta', 'name' => 'Meta', 'scope' => 'agency', 'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy']);
        $account = AdAccount::create(['client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => '456', 'name' => 'Acme Meta', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata']);
        Http::fake(function ($request) {
            if (! ($request->data()['level'] ?? null)) {
                $path = parse_url($request->url(), PHP_URL_PATH);
                if (str_ends_with($path, '/adsets')) {
                    return Http::response(['data' => [['id' => 'g1', 'name' => 'Ad set', 'status' => 'PAUSED', 'optimization_goal' => 'LEAD_GENERATION']]]);
                }

                return Http::response(['data' => [[
                    'id' => 'a1', 'name' => 'Creative', 'status' => 'ACTIVE', 'adset_id' => 'g1',
                    'creative' => [
                        'id' => 'creative-1', 'object_type' => 'SHARE', 'thumbnail_url' => 'https://cdn.example/creative.jpg',
                        'object_story_spec' => ['link_data' => ['message' => 'Primary copy', 'name' => 'Headline', 'description' => 'Description', 'link' => 'https://example.com']],
                    ],
                ]]]);
            }
            $level = $request->data()['level'];
            $row = ['campaign_id' => 'c1', 'campaign_name' => 'Campaign', 'objective' => 'OUTCOME_LEADS', 'spend' => '100', 'impressions' => '1000', 'reach' => '800', 'clicks' => '50', 'date_start' => '2026-10-20', 'date_stop' => '2026-10-20', 'actions' => [['action_type' => 'lead', 'value' => '5']]];
            if ($level === 'adset') {
                $row += ['adset_id' => 'g1', 'adset_name' => 'Ad set'];
            }
            if ($level === 'ad') {
                $row += ['adset_id' => 'g1', 'adset_name' => 'Ad set', 'ad_id' => 'a1', 'ad_name' => 'Creative'];
            }

            return Http::response(['data' => [$row]]);
        });

        $collector = app(PerformanceCollectionService::class);
        $collector->collect($account, '2026-10-20', '2026-10-20');
        $collector->collect($account->fresh(), '2026-10-20', '2026-10-20');

        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/ads')
            && ($request->data()['limit'] ?? null) === 50);
        $this->assertDatabaseCount('ad_groups', 1);
        $this->assertDatabaseCount('ads', 1);
        $this->assertDatabaseHas('ad_groups', ['external_id' => 'g1', 'status' => 'PAUSED']);
        $this->assertDatabaseHas('ads', ['external_id' => 'a1', 'status' => 'ACTIVE']);
        $creative = Ad::query()->where('external_id', 'a1')->firstOrFail()->creative;
        $this->assertSame('Headline', $creative['headlines'][0]);
        $this->assertSame('Primary copy', $creative['primary_texts'][0]);
        $this->assertSame('https://cdn.example/creative.jpg', $creative['media'][0]['url']);
        $this->assertDatabaseCount('metric_snapshots', 4);
        $this->assertDatabaseHas('metric_snapshots', ['scope' => 'ad_group', 'leads' => 5]);
        $this->assertDatabaseHas('metric_snapshots', ['scope' => 'ad', 'leads' => 5]);
    }

    public function test_temporary_meta_history_keeps_metrics_when_historical_creative_is_unavailable(): void
    {
        $account = $this->metaAccount('temporary-window');
        $account->update(['client_id' => null, 'temporary' => true]);
        Http::fake(function ($request) {
            $level = $request->data()['level'] ?? null;
            if (! $level) {
                return Http::response(['error' => ['code' => 100]], 400);
            }
            $row = ['campaign_id' => 'c1', 'campaign_name' => 'Campaign', 'spend' => '100', 'impressions' => '1000', 'date_start' => '2026-10-20'];
            if ($level !== 'campaign') $row += ['adset_id' => 'g1', 'adset_name' => 'Ad set'];
            if ($level === 'ad') $row += ['ad_id' => 'a1', 'ad_name' => 'Ad'];
            return Http::response(['data' => [$row]]);
        });
        app(PerformanceCollectionService::class)->collect($account, '2026-10-20', '2026-10-26');
        $this->assertDatabaseHas('metric_snapshots', ['ad_account_id' => $account->id, 'scope' => 'ad', 'spend' => 100]);
        Http::assertNotSent(fn ($request) => in_array(basename(parse_url($request->url(), PHP_URL_PATH)), ['ads', 'adsets'], true));
    }

    public function test_meta_creative_normalizes_carousel_dynamic_assets_and_runtime_video(): void
    {
        $method = new \ReflectionMethod(PerformanceCollectionService::class, 'metaCreative');
        $creative = $method->invoke(app(PerformanceCollectionService::class), [
            'id' => 'creative-1', 'object_type' => 'VIDEO', 'thumbnail_url' => 'https://scontent.xx.fbcdn.net/main.jpg',
            '_video_sources' => [
                'v1' => ['source' => 'https://video.xx.fbcdn.net/main.mp4', 'picture' => 'https://scontent.xx.fbcdn.net/main.jpg'],
                'v2' => ['source' => 'https://video.xx.fbcdn.net/card.mp4', 'picture' => 'https://scontent.xx.fbcdn.net/card.jpg'],
            ],
            'object_story_spec' => ['video_data' => ['video_id' => 'v1', 'message' => 'Primary', 'title' => 'Video title'], 'link_data' => [
                'child_attachments' => [['video_id' => 'v2', 'link' => 'https://example.com/card']],
            ]],
            'asset_feed_spec' => [
                'titles' => [['text' => 'Dynamic headline']], 'bodies' => [['text' => 'Dynamic body']],
                'images' => [['url' => 'https://scontent.xx.fbcdn.net/dynamic.jpg', 'hash' => 'img1']],
                'link_urls' => [['website_url' => 'https://example.com/dynamic']],
            ],
        ]);

        $this->assertSame('ad', $creative['entity_kind']);
        $this->assertSame(['Video title', 'Dynamic headline'], $creative['headlines']);
        $this->assertSame(['Primary', 'Dynamic body'], $creative['primary_texts']);
        $this->assertCount(3, $creative['media']);
        $this->assertSame('https://video.xx.fbcdn.net/main.mp4', $creative['media'][0]['source_url']);
        $this->assertEqualsCanonicalizing(['https://example.com/card', 'https://example.com/dynamic'], $creative['destination_urls']);
    }

    public function test_google_creative_normalizes_asset_backed_image_text_and_youtube_video(): void
    {
        $method = new \ReflectionMethod(PerformanceCollectionService::class, 'googleCreative');
        $creative = $method->invoke(app(PerformanceCollectionService::class), [
            'type' => 'RESPONSIVE_DISPLAY_AD', 'finalUrls' => ['https://example.com'],
            'responsiveDisplayAd' => [
                'headlines' => [['text' => 'Embedded headline']],
                'marketingImages' => [['asset' => 'customers/1/assets/10']],
                'youtubeVideos' => [['asset' => 'customers/1/assets/11']],
            ],
        ], [
            'customers/1/assets/10' => ['image_url' => 'https://lh3.googleusercontent.com/image.jpg'],
            'customers/1/assets/11' => ['youtube_id' => 'abc123', 'youtube_title' => 'Demo'],
        ]);

        $this->assertSame('ad', $creative['entity_kind']);
        $this->assertContains('Embedded headline', $creative['headlines']);
        $this->assertSame('image', $creative['media'][0]['type']);
        $this->assertTrue($creative['media'][0]['downloadable']);
        $this->assertSame('youtube_video', $creative['media'][1]['type']);
        $this->assertFalse($creative['media'][1]['downloadable']);
        $this->assertSame('https://www.youtube.com/embed/abc123', $creative['media'][1]['embed_url']);
    }

    private function metaAccount(string $suffix, ?string $lastCollectedAt = null): AdAccount
    {
        $client = Client::create(['name' => 'Acme '.$suffix, 'slug' => $suffix, 'objective' => 'ecommerce', 'currency' => 'INR']);
        $connection = PlatformConnection::create([
            'platform' => 'meta', 'name' => 'Meta '.$suffix, 'scope' => 'agency',
            'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy',
        ]);

        return AdAccount::create([
            'client_id' => $client->id, 'platform_connection_id' => $connection->id,
            'platform' => 'meta', 'external_id' => 'act_'.$suffix, 'name' => 'Acme Meta '.$suffix,
            'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'last_collected_at' => $lastCollectedAt,
        ]);
    }

    private function recordedTimeRanges(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $record) => $record[0]->data()['time_range'] ?? null)
            ->filter()
            ->map(fn (string $range) => json_decode($range, true, flags: JSON_THROW_ON_ERROR))
            ->unique(fn (array $range) => json_encode($range))
            ->values()
            ->all();
    }
}
