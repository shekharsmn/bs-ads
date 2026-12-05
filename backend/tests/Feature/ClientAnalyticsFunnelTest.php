<?php

namespace Tests\Feature;

use App\Models\AnalyticsConnection;
use App\Models\Client;
use App\Services\GoogleAnalyticsFunnelService;
use App\Services\PerformanceReadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClientAnalyticsFunnelTest extends TestCase
{
    use RefreshDatabase;

    public function test_ecommerce_client_collects_sessions_and_outcomes_by_channel_without_a_lead_query(): void
    {
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-token']),
            'https://analyticsdata.googleapis.com/*' => Http::response($this->report([
                ['20261201', 'Paid Search', 100, 20, 10, 5],
                ['20261201', 'Organic Search', 50, 8, 4, 2],
            ])),
        ]);
        [$client, $property] = $this->clientWithProperty('ecommerce');

        app(GoogleAnalyticsFunnelService::class)->collect($client, '2026-12-01', '2026-12-01');
        $payload = app(PerformanceReadService::class)->clientOverview($client->fresh(), '2026-12-01', '2026-12-01')['analytics_funnel'];

        $this->assertSame(150.0, $payload['modes']['ecommerce']['stages'][0]['value']);
        $this->assertSame(7.0, $payload['modes']['ecommerce']['stages'][3]['value']);
        $this->assertSame(['Paid', 'Organic'], $payload['channels']->pluck('label')->all());
        $this->assertSame($property->id, $payload['property']['id']);
        Http::assertSentCount(2);
    }

    public function test_lead_client_uses_the_client_level_event_override(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'oauth2.googleapis.com')) return Http::response(['access_token' => 'access-token']);
            $body = $request->data();
            if (data_get($body, 'metrics.0.name') === 'eventCount') {
                return Http::response([
                    'dimensionHeaders' => [['name' => 'date'], ['name' => 'sessionDefaultChannelGroup'], ['name' => 'eventName']],
                    'metricHeaders' => [['name' => 'eventCount']],
                    'rows' => [['dimensionValues' => [['value' => '20261201'], ['value' => 'Organic Search'], ['value' => 'book_demo']], 'metricValues' => [['value' => '6']]]],
                ]);
            }
            return Http::response($this->report([['20261201', 'Organic Search', 80, 0, 0, 0]]));
        });
        [$client] = $this->clientWithProperty('lead_gen', 'book_demo');

        app(GoogleAnalyticsFunnelService::class)->collect($client, '2026-12-01', '2026-12-01');
        $payload = app(PerformanceReadService::class)->clientOverview($client->fresh(), '2026-12-01', '2026-12-01')['analytics_funnel'];

        $this->assertSame(6.0, $payload['modes']['leads']['stages'][1]['value']);
        Http::assertSent(fn (Request $request) => data_get($request->data(), 'dimensionFilter.filter.stringFilter.value') === 'book_demo');
    }

    private function clientWithProperty(string $objective, string $leadEvent = 'generate_lead'): array
    {
        $client = Client::create(['name' => 'Acme', 'slug' => 'analytics-'.strtolower($objective), 'objective' => $objective, 'analytics_lead_event' => $leadEvent]);
        $property = AnalyticsConnection::create([
            'client_id' => $client->id, 'name' => 'Main GA4', 'property_id' => '1001', 'property_name' => 'Main',
            'credentials' => ['refresh_token' => 'refresh-token'], 'status' => 'pending',
        ]);
        $client->update(['primary_analytics_connection_id' => $property->id]);

        return [$client->fresh('primaryAnalyticsConnection'), $property];
    }

    private function report(array $rows): array
    {
        return [
            'dimensionHeaders' => [['name' => 'date'], ['name' => 'sessionDefaultChannelGroup']],
            'metricHeaders' => [['name' => 'sessions'], ['name' => 'addToCarts'], ['name' => 'checkouts'], ['name' => 'ecommercePurchases']],
            'rows' => array_map(fn ($row) => [
                'dimensionValues' => [['value' => $row[0]], ['value' => $row[1]]],
                'metricValues' => [['value' => (string) $row[2]], ['value' => (string) $row[3]], ['value' => (string) $row[4]], ['value' => (string) $row[5]]],
            ], $rows),
        ];
    }
}
