<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsConnection;
use App\Models\Client;
use App\Services\ClientAccess;
use App\Services\WorkloadQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AnalyticsConnectionController extends Controller
{
    public function index(Request $request)
    {
        $clientIds = ClientAccess::clientsFor($request->user())->pluck('id');

        return AnalyticsConnection::query()->whereIn('client_id', $clientIds)
            ->with('client:id,name,primary_analytics_connection_id')->orderBy('name')->get()
            ->each(fn (AnalyticsConnection $connection) => $connection->setAttribute('is_primary', $connection->client?->primary_analytics_connection_id === $connection->id));
    }

    public function pending(Request $request)
    {
        $pending = Cache::get('analytics_oauth_pending:'.$request->user()->id);

        return $pending ? [
            'client_id' => $pending['client_id'],
            'connection_id' => $pending['connection_id'] ?? null,
            'properties' => $pending['properties'] ?? [],
        ] : response()->json(['message' => 'No pending Google Analytics authorization.'], 404);
    }

    public function events(Request $request)
    {
        $data = $request->validate(['property_id' => 'required|string|max:32']);
        $pending = Cache::get('analytics_oauth_pending:'.$request->user()->id);
        abort_unless($pending && collect($pending['properties'])->contains('property_id', $data['property_id']), 422, 'Property is not available in the pending authorization.');
        $response = Http::withToken($pending['access_token'])->timeout(30)->post(
            'https://analyticsdata.googleapis.com/v1beta/properties/'.$data['property_id'].':runReport',
            ['dateRanges' => [['startDate' => '90daysAgo', 'endDate' => 'yesterday']], 'dimensions' => [['name' => 'eventName']], 'metrics' => [['name' => 'eventCount']], 'limit' => '500']
        );
        $response->throw();

        return ['events' => collect($response->json('rows', []))->map(fn ($row) => [
            'name' => data_get($row, 'dimensionValues.0.value'),
            'count' => (float) data_get($row, 'metricValues.0.value', 0),
        ])->filter(fn ($row) => filled($row['name']))->sortByDesc('count')->values()];
    }

    public function prepareProperty(Request $request)
    {
        $data = $request->validate(['client_id' => 'required|integer|exists:clients,id']);
        $connection = AnalyticsConnection::query()->where('client_id', $data['client_id'])->oldest()->first();
        abort_unless($connection, 404, 'Connect Google Analytics once before adding a property.');

        $token = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('google_ads.client_id'),
            'client_secret' => config('google_ads.client_secret'),
            'refresh_token' => $connection->credentials['refresh_token'] ?? '',
            'grant_type' => 'refresh_token',
        ]);
        if (! $token->successful()) {
            $message = $token->json('error') === 'invalid_grant'
                ? 'Google Analytics authorization has expired. Reconnect the Google account once, then add the property.'
                : 'Google Analytics authorization could not be refreshed. Reconnect the Google account and try again.';

            return response()->json(['message' => $message, 'reconnect_required' => true], 409);
        }

        $accessToken = (string) $token->json('access_token', '');
        $summary = Http::withToken($accessToken)->timeout(20)
            ->get('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', ['pageSize' => 200]);
        if (! $summary->successful()) {
            return response()->json([
                'message' => $summary->status() === 403
                    ? 'Google denied Analytics property discovery. Confirm that the Google user can access the property and that the Analytics Admin API is enabled.'
                    : 'Google Analytics properties could not be loaded. Try again.',
            ], 422);
        }

        $properties = collect($summary->json('accountSummaries', []))->flatMap(fn (array $account) =>
            collect($account['propertySummaries'] ?? [])->map(fn (array $property) => [
                'property_id' => str_replace('properties/', '', (string) ($property['property'] ?? '')),
                'name' => $property['displayName'] ?? 'Untitled property',
                'account_name' => $account['displayName'] ?? null,
            ])
        )->filter(fn (array $property) => $property['property_id'] !== '')->values()->all();
        $pending = [
            'refresh_token' => $connection->credentials['refresh_token'],
            'access_token' => $accessToken,
            'client_id' => (int) $data['client_id'],
            'connection_id' => $connection->id,
            'properties' => $properties,
        ];
        Cache::put('analytics_oauth_pending:'.$request->user()->id, $pending, now()->addMinutes(20));

        return [
            'client_id' => $pending['client_id'],
            'connection_id' => $pending['connection_id'],
            'properties' => $pending['properties'],
        ];
    }

    public function store(Request $request, WorkloadQueue $queue)
    {
        $cacheKey = 'analytics_oauth_pending:'.$request->user()->id;
        $pending = Cache::get($cacheKey);
        abort_unless($pending, 422, 'Google Analytics authorization expired. Connect again.');
        $data = $request->validate([
            'property_id' => 'required|string|max:32',
            'name' => 'nullable|string|max:255',
        ]);
        $property = collect($pending['properties'])->firstWhere('property_id', $data['property_id']);
        abort_unless($property, 422, 'Selected property is not available to this Google account.');
        $metadata = Http::withToken($pending['access_token'])->timeout(20)
            ->get('https://analyticsadmin.googleapis.com/v1beta/properties/'.$data['property_id']);
        $metadata->throw();
        $connection = AnalyticsConnection::updateOrCreate(
            ['client_id' => $pending['client_id'], 'property_id' => $data['property_id']],
            [
                'name' => ($data['name'] ?? null) ?: ($property['name'].' GA4'), 'property_name' => $property['name'],
                'timezone' => $metadata->json('timeZone'), 'currency' => $metadata->json('currencyCode'),
                'credentials' => ['refresh_token' => $pending['refresh_token']],
                'lead_events' => null, 'status' => 'pending', 'last_error' => null,
            ]
        );
        $client = Client::findOrFail($pending['client_id']);
        if (! $client->primary_analytics_connection_id) {
            $client->update(['primary_analytics_connection_id' => $connection->id]);
        }
        $end = CarbonImmutable::now()->subDay()->toDateString();
        $start = CarbonImmutable::parse($end)->subDays(29)->toDateString();
        if ($client->primary_analytics_connection_id === $connection->id) $queue->clientAnalytics($client->id, $start, $end, refresh: 'analytics-'.$connection->id);
        Cache::forget($cacheKey);

        return response()->json($connection->setAttribute('is_primary', $client->primary_analytics_connection_id === $connection->id), 201);
    }

    public function update(Request $request, AnalyticsConnection $analyticsConnection)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
        ]);
        $analyticsConnection->update($data);

        return $analyticsConnection->fresh();
    }

    public function destroy(AnalyticsConnection $analyticsConnection)
    {
        $client = $analyticsConnection->client;
        if ($client?->primary_analytics_connection_id === $analyticsConnection->id) {
            $replacement = AnalyticsConnection::query()->where('client_id', $client->id)->where('id', '!=', $analyticsConnection->id)->oldest()->first();
            abort_if($replacement, 422, 'Choose another primary property in Client Settings before removing this property.');
            $client->update(['primary_analytics_connection_id' => null]);
        }
        $analyticsConnection->delete();

        return response()->noContent();
    }
}
