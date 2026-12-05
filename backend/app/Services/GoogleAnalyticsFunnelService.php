<?php

namespace App\Services;

use App\Models\Client;
use App\Models\ClientAnalyticsSnapshot;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleAnalyticsFunnelService
{
    public function collect(Client $client, string $start, string $end): void
    {
        $client->loadMissing('primaryAnalyticsConnection');
        $connection = $client->primaryAnalyticsConnection;
        if (! $connection) return;

        $token = $this->accessToken($connection->credentials['refresh_token'] ?? '');
        $dimensions = ['date', 'sessionDefaultChannelGroup'];
        $rows = $this->report($connection->property_id, $token, $start, $end, $dimensions, $this->usesLeads($client) ? $client->analytics_lead_event : null);
        $now = now();
        $payload = collect($rows)->map(fn (array $row) => [
            'client_id' => $client->id, 'analytics_connection_id' => $connection->id,
            'metric_date' => $row['date'], 'channel_group' => $row['sessionDefaultChannelGroup'] ?: 'Unassigned',
            'sessions' => (float) ($row['sessions'] ?? 0), 'add_to_carts' => (float) ($row['addToCarts'] ?? 0),
            'checkouts' => (float) ($row['checkouts'] ?? 0), 'purchases' => (float) ($row['ecommercePurchases'] ?? 0),
            'leads' => (float) ($row['leadEvents'] ?? 0), 'collected_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->all();

        ClientAnalyticsSnapshot::query()->where('analytics_connection_id', $connection->id)->whereBetween('metric_date', [$start, $end])->delete();
        foreach (array_chunk($payload, 500) as $chunk) {
            ClientAnalyticsSnapshot::upsert($chunk, ['analytics_connection_id', 'metric_date', 'channel_group'], [
                'client_id', 'sessions', 'add_to_carts', 'checkouts', 'purchases', 'leads', 'collected_at', 'updated_at',
            ]);
        }
        $connection->update(['status' => 'healthy', 'last_synced_at' => $now, 'last_healthy_at' => $now, 'last_error' => null]);
    }

    private function report(string $propertyId, string $token, string $start, string $end, array $dimensions, ?string $leadEvent): array
    {
        $payload = [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'dimensions' => array_map(fn ($name) => ['name' => $name], $dimensions),
            'metrics' => array_map(fn ($name) => ['name' => $name], ['sessions', 'addToCarts', 'checkouts', 'ecommercePurchases']),
            'limit' => '100000',
        ];
        $response = Http::withToken($token)->timeout(45)->post('https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport', $payload);
        $response->throw();
        $rows = $this->rows($response->json());

        if ($leadEvent) {
            $leadPayload = $payload;
            $leadPayload['dimensions'][] = ['name' => 'eventName'];
            $leadPayload['metrics'] = [['name' => 'eventCount']];
            $leadPayload['dimensionFilter'] = ['filter' => ['fieldName' => 'eventName', 'stringFilter' => ['value' => $leadEvent, 'matchType' => 'EXACT', 'caseSensitive' => true]]];
            $leadResponse = Http::withToken($token)->timeout(45)->post('https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport', $leadPayload);
            $leadResponse->throw();
            $leads = collect($this->rows($leadResponse->json()))->groupBy(fn ($row) => implode('|', array_map(fn ($key) => $row[$key] ?? '', $dimensions)))->map->sum('eventCount');
            foreach ($rows as &$row) $row['leadEvents'] = (float) ($leads[implode('|', array_map(fn ($key) => $row[$key] ?? '', $dimensions))] ?? 0);
            unset($row);
        }

        return $rows;
    }

    private function rows(array $report): array
    {
        $dimensions = collect($report['dimensionHeaders'] ?? [])->pluck('name')->all();
        $metrics = collect($report['metricHeaders'] ?? [])->pluck('name')->all();
        return collect($report['rows'] ?? [])->map(function (array $row) use ($dimensions, $metrics): array {
            $values = [];
            foreach ($dimensions as $index => $name) $values[$name] = data_get($row, "dimensionValues.$index.value");
            foreach ($metrics as $index => $name) $values[$name] = (float) data_get($row, "metricValues.$index.value", 0);
            if (isset($values['date']) && preg_match('/^\d{8}$/', $values['date'])) $values['date'] = substr($values['date'], 0, 4).'-'.substr($values['date'], 4, 2).'-'.substr($values['date'], 6, 2);
            return $values;
        })->all();
    }

    private function accessToken(string $refreshToken): string
    {
        if ($refreshToken === '') throw new RuntimeException('Google Analytics refresh token is missing.');
        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('google_ads.client_id'), 'client_secret' => config('google_ads.client_secret'),
            'refresh_token' => $refreshToken, 'grant_type' => 'refresh_token',
        ]);
        $response->throw();
        $token = (string) $response->json('access_token', '');
        if ($token === '') throw new RuntimeException('Google Analytics access token was not returned.');
        return $token;
    }

    private function usesLeads(Client $client): bool
    {
        return in_array((string) $client->objective, ['lead_gen', 'both'], true);
    }
}
