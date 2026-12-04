<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdAccount;
use App\Models\AnalyticsConnection;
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
            ->with(['client:id,name', 'adAccounts:id,client_id,analytics_connection_id,name,external_id'])
            ->withCount('adAccounts')->orderBy('name')->get();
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

    public function store(Request $request, WorkloadQueue $queue)
    {
        $cacheKey = 'analytics_oauth_pending:'.$request->user()->id;
        $pending = Cache::get($cacheKey);
        abort_unless($pending, 422, 'Google Analytics authorization expired. Connect again.');
        $data = $request->validate([
            'property_id' => 'required|string|max:32',
            'name' => 'nullable|string|max:255',
            'ad_account_ids' => 'required|array|min:1',
            'ad_account_ids.*' => 'integer|exists:ad_accounts,id',
            'lead_events' => 'sometimes|array|max:20',
            'lead_events.*' => 'string|max:100',
        ]);
        $property = collect($pending['properties'])->firstWhere('property_id', $data['property_id']);
        abort_unless($property, 422, 'Selected property is not available to this Google account.');
        $accounts = AdAccount::query()->whereIn('id', $data['ad_account_ids'])->where('client_id', $pending['client_id'])
            ->where('platform', 'google')->get();
        abort_unless($accounts->count() === count(array_unique($data['ad_account_ids'])), 422, 'All assigned accounts must be Google Ads accounts for the selected client.');

        $metadata = Http::withToken($pending['access_token'])->timeout(20)
            ->get('https://analyticsadmin.googleapis.com/v1beta/properties/'.$data['property_id']);
        $metadata->throw();
        $connection = AnalyticsConnection::updateOrCreate(
            ['client_id' => $pending['client_id'], 'property_id' => $data['property_id']],
            [
                'name' => ($data['name'] ?? null) ?: ($property['name'].' GA4'), 'property_name' => $property['name'],
                'timezone' => $metadata->json('timeZone'), 'currency' => $metadata->json('currencyCode'),
                'credentials' => ['refresh_token' => $pending['refresh_token']],
                'lead_events' => $data['lead_events'] ?? ['generate_lead'], 'status' => 'pending', 'last_error' => null,
            ]
        );
        AdAccount::query()->where('analytics_connection_id', $connection->id)->whereNotIn('id', $accounts->pluck('id'))->update(['analytics_connection_id' => null]);
        AdAccount::query()->whereIn('id', $accounts->pluck('id'))->update(['analytics_connection_id' => $connection->id]);
        $end = CarbonImmutable::now()->subDay()->toDateString();
        $start = CarbonImmutable::parse($end)->subDays(29)->toDateString();
        foreach ($accounts as $account) {
            $queue->collection($account->id, $start, $end, refresh: 'analytics-'.$connection->id);
        }
        Cache::forget($cacheKey);

        return response()->json($connection->load('adAccounts:id,client_id,analytics_connection_id,name,external_id'), 201);
    }

    public function update(Request $request, AnalyticsConnection $analyticsConnection, WorkloadQueue $queue)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'lead_events' => 'sometimes|array|max:20', 'lead_events.*' => 'string|max:100',
            'ad_account_ids' => 'sometimes|array|min:1', 'ad_account_ids.*' => 'integer|exists:ad_accounts,id',
        ]);
        $analyticsConnection->update(collect($data)->except('ad_account_ids')->all());
        if (isset($data['ad_account_ids'])) {
            $accounts = AdAccount::query()->whereIn('id', $data['ad_account_ids'])->where('client_id', $analyticsConnection->client_id)->where('platform', 'google')->get();
            abort_unless($accounts->count() === count(array_unique($data['ad_account_ids'])), 422, 'All assigned accounts must belong to this client.');
            AdAccount::query()->where('analytics_connection_id', $analyticsConnection->id)->whereNotIn('id', $accounts->pluck('id'))->update(['analytics_connection_id' => null]);
            AdAccount::query()->whereIn('id', $accounts->pluck('id'))->update(['analytics_connection_id' => $analyticsConnection->id]);
            foreach ($accounts as $account) {
                $queue->collection($account->id, refresh: 'analytics-update-'.$analyticsConnection->id);
            }
        }

        return $analyticsConnection->fresh()->load('adAccounts:id,client_id,analytics_connection_id,name,external_id');
    }

    public function destroy(AnalyticsConnection $analyticsConnection)
    {
        $analyticsConnection->delete();

        return response()->noContent();
    }
}
