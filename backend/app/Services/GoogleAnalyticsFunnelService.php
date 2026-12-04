<?php

namespace App\Services;

use App\Models\AdAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleAnalyticsFunnelService
{
    public function collect(AdAccount $account, string $start, string $end): void
    {
        $connection = $account->analyticsConnection;
        if (! $connection) {
            return;
        }

        $accessToken = $this->accessToken($connection->credentials['refresh_token'] ?? '');
        $diagnostics = array_filter([
            'timezone_mismatch' => $connection->timezone && $connection->timezone !== $account->timezone
                ? ['analytics' => $connection->timezone, 'ad_account' => $account->timezone]
                : null,
        ]);
        $encodedDiagnostics = $diagnostics ? json_encode($diagnostics) : null;

        $reports = [];
        foreach (['campaign', 'ad_group', 'ad'] as $scope) {
            $dimensions = ['date', 'sessionGoogleAdsCustomerId', 'sessionGoogleAdsCampaignId'];
            if ($scope !== 'campaign') {
                $dimensions[] = 'sessionGoogleAdsAdGroupId';
            }
            if ($scope === 'ad') {
                $dimensions[] = 'sessionGoogleAdsCreativeId';
            }
            $reports[$scope] = $this->report($connection->property_id, $accessToken, $start, $end, $dimensions, $connection->lead_events ?: ['generate_lead']);
        }

        DB::table('metric_snapshots')->where('ad_account_id', $account->id)
            ->whereBetween('metric_date', [$start, $end])
            ->update([
                'page_visits' => 0, 'add_to_carts' => 0, 'checkouts' => 0,
                'funnel_leads' => 0, 'funnel_purchases' => 0,
                'funnel_source' => 'ga4', 'funnel_diagnostics' => $encodedDiagnostics,
            ]);

        $campaigns = DB::table('campaigns')->where('ad_account_id', $account->id)->pluck('id', 'external_id');
        $groups = DB::table('ad_groups')->join('campaigns', 'campaigns.id', '=', 'ad_groups.campaign_id')
            ->where('campaigns.ad_account_id', $account->id)
            ->get(['ad_groups.id', 'ad_groups.external_id', 'campaigns.external_id as campaign_external_id'])
            ->keyBy(fn ($row) => $row->campaign_external_id.'|'.$row->external_id);
        $ads = DB::table('ads')->join('ad_groups', 'ad_groups.id', '=', 'ads.ad_group_id')
            ->join('campaigns', 'campaigns.id', '=', 'ad_groups.campaign_id')
            ->where('campaigns.ad_account_id', $account->id)
            ->get(['ads.id', 'ads.external_id', 'ad_groups.external_id as group_external_id', 'campaigns.external_id as campaign_external_id'])
            ->keyBy(fn ($row) => $row->campaign_external_id.'|'.$row->group_external_id.'|'.$row->external_id);

        $campaignTotals = [];
        foreach (['campaign', 'ad_group', 'ad'] as $scope) {
            foreach ($reports[$scope] as $row) {
                if ($this->digits($row['sessionGoogleAdsCustomerId'] ?? '') !== $this->digits($account->external_id)) {
                    continue;
                }
                $campaignExternal = (string) ($row['sessionGoogleAdsCampaignId'] ?? '');
                $campaignId = $campaigns[$campaignExternal] ?? null;
                $groupExternal = (string) ($row['sessionGoogleAdsAdGroupId'] ?? '');
                $adExternal = (string) ($row['sessionGoogleAdsCreativeId'] ?? '');
                $entityId = match ($scope) {
                    'campaign' => $campaignId,
                    'ad_group' => $groups->get($campaignExternal.'|'.$groupExternal)?->id,
                    'ad' => $ads->get($campaignExternal.'|'.$groupExternal.'|'.$adExternal)?->id,
                };
                if (! $entityId) {
                    continue;
                }
                $metrics = [
                    'page_visits' => (float) ($row['sessions'] ?? 0),
                    'add_to_carts' => (float) ($row['addToCarts'] ?? 0),
                    'checkouts' => (float) ($row['checkouts'] ?? 0),
                    'funnel_purchases' => (float) ($row['ecommercePurchases'] ?? 0),
                    'funnel_leads' => (float) ($row['leadEvents'] ?? 0),
                ];
                $column = $scope === 'campaign' ? 'campaign_id' : ($scope === 'ad_group' ? 'ad_group_id' : 'ad_id');
                DB::table('metric_snapshots')->where('ad_account_id', $account->id)->where('scope', $scope)
                    ->where($column, $entityId)->whereDate('metric_date', $row['date'])->update($metrics);
                if ($scope === 'campaign') {
                    foreach ($metrics as $key => $value) {
                        $campaignTotals[$row['date']][$key] = ($campaignTotals[$row['date']][$key] ?? 0) + $value;
                    }
                }
            }
        }

        foreach ($campaignTotals as $date => $metrics) {
            DB::table('metric_snapshots')->where('ad_account_id', $account->id)->where('scope', 'account')
                ->whereDate('metric_date', $date)->update($metrics);
        }

        $connection->update(['status' => 'healthy', 'last_synced_at' => now(), 'last_healthy_at' => now(), 'last_error' => null]);
    }

    private function report(string $propertyId, string $token, string $start, string $end, array $dimensions, array $leadEvents): array
    {
        $payload = [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'dimensions' => array_map(fn ($name) => ['name' => $name], $dimensions),
            'metrics' => array_map(fn ($name) => ['name' => $name], ['sessions', 'addToCarts', 'checkouts', 'ecommercePurchases']),
            'limit' => '100000',
        ];
        $response = Http::withToken($token)->timeout(45)->post(
            'https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport',
            $payload
        );
        $response->throw();
        $rows = $this->rows($response->json());

        if ($leadEvents) {
            $leadPayload = $payload;
            $leadPayload['dimensions'][] = ['name' => 'eventName'];
            $leadPayload['metrics'] = [['name' => 'eventCount']];
            $leadPayload['dimensionFilter'] = ['filter' => [
                'fieldName' => 'eventName',
                'inListFilter' => ['values' => array_values($leadEvents), 'caseSensitive' => true],
            ]];
            $leadResponse = Http::withToken($token)->timeout(45)->post(
                'https://analyticsdata.googleapis.com/v1beta/properties/'.$propertyId.':runReport',
                $leadPayload
            );
            $leadResponse->throw();
            $baseKeys = $dimensions;
            $leads = collect($this->rows($leadResponse->json()))->groupBy(
                fn ($row) => implode('|', array_map(fn ($key) => $row[$key] ?? '', $baseKeys))
            )->map->sum('eventCount');
            foreach ($rows as &$row) {
                $key = implode('|', array_map(fn ($dimension) => $row[$dimension] ?? '', $baseKeys));
                $row['leadEvents'] = (float) ($leads[$key] ?? 0);
            }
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
            foreach ($dimensions as $index => $name) {
                $values[$name] = data_get($row, "dimensionValues.$index.value");
            }
            foreach ($metrics as $index => $name) {
                $values[$name] = (float) data_get($row, "metricValues.$index.value", 0);
            }
            if (isset($values['date']) && preg_match('/^\d{8}$/', $values['date'])) {
                $values['date'] = substr($values['date'], 0, 4).'-'.substr($values['date'], 4, 2).'-'.substr($values['date'], 6, 2);
            }

            return $values;
        })->all();
    }

    private function accessToken(string $refreshToken): string
    {
        if ($refreshToken === '') {
            throw new RuntimeException('Google Analytics refresh token is missing.');
        }
        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('google_ads.client_id'),
            'client_secret' => config('google_ads.client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);
        $response->throw();
        $token = (string) $response->json('access_token', '');
        if ($token === '') {
            throw new RuntimeException('Google Analytics access token was not returned.');
        }

        return $token;
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }
}
