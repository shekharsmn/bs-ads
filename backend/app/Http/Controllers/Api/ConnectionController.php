<?php

namespace App\Http\Controllers\Api;

use App\Enums\ReportingObjective;
use App\Http\Controllers\Controller;
use App\Models\AdAccount;
use App\Models\Client;
use App\Models\PlatformConnection;
use App\Services\ClientAccess;
use App\Services\AuditMcp\TemporaryAuditRequests;
use App\Services\GoogleAdsAccountDiscovery;
use App\Services\WorkloadQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use RuntimeException;
use Throwable;

class ConnectionController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'client_id' => 'nullable|integer|exists:clients,id',
            'ad_account_id' => 'nullable|integer|exists:ad_accounts,id',
            'platform' => 'nullable|in:google,meta',
            'status' => 'nullable|in:pending,healthy,error,disconnected',
        ]);
        $clientIds = ClientAccess::clientsFor($request->user())->pluck('id');
        if ($filters['client_id'] ?? null) {
            ClientAccess::authorize($request->user(), Client::findOrFail($filters['client_id']));
        }
        if ($filters['ad_account_id'] ?? null) {
            $account = AdAccount::findOrFail($filters['ad_account_id']);
            ClientAccess::authorize($request->user(), Client::findOrFail($account->client_id));
            abort_if(($filters['client_id'] ?? null) && (int) $filters['client_id'] !== (int) $account->client_id, 422, 'The selected account does not belong to this client.');
        }

        return PlatformConnection::query()
            ->where(fn ($q) => $q->whereNull('client_id')->orWhereIn('client_id', $clientIds))
            ->when($filters['client_id'] ?? null, fn ($q, $id) => $q->whereHas('adAccounts', fn ($accounts) => $accounts->where('client_id', $id)))
            ->when($filters['ad_account_id'] ?? null, fn ($q, $id) => $q->whereHas('adAccounts', fn ($accounts) => $accounts->whereKey($id)))
            ->when($filters['platform'] ?? null, fn ($q, $value) => $q->where('platform', $value))
            ->when($filters['status'] ?? null, fn ($q, $value) => $q->where('status', $value))
            ->with([
                'client:id,name',
                'adAccounts' => fn ($q) => $q->whereIn('client_id', $clientIds)->select('id', 'client_id', 'platform_connection_id', 'external_id', 'manager_external_id', 'name', 'currency', 'timezone', 'status', 'reporting_objective'),
                'adAccounts.client:id,name,objective',
            ])
            ->withCount(['adAccounts' => fn ($q) => $q->whereIn('client_id', $clientIds)])
            ->orderBy('platform')
            ->orderBy('name')
            ->get();
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'client_id' => 'nullable|exists:clients,id', 'platform' => 'required|in:google,meta', 'name' => 'required|string|max:255',
            'scope' => 'required|in:agency,client', 'manager_external_id' => 'nullable|string|max:100', 'credentials' => 'required|array',
        ]);
        if ($data['scope'] === 'client') {
            $data['client_id'] = $data['client_id'] ?? abort(422, 'Client connection requires a client.');
        }
        if ($data['platform'] === 'meta') {
            $this->verifyMetaCredentials($data['credentials']);
        }

        return response()->json(PlatformConnection::create($data + ['status' => 'pending']), 201);
    }

    public function update(Request $request, PlatformConnection $connection)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'scope' => 'sometimes|in:agency,client',
            'client_id' => [Rule::requiredIf($request->input('scope', $connection->scope) === 'client'), 'nullable', 'integer', 'exists:clients,id'],
            'credentials' => 'sometimes|array',
            'credentials.access_token' => 'sometimes|required|string',
            'credentials.app_id' => 'nullable|string|max:255',
            'credentials.app_secret' => 'nullable|string|max:255',
            'manager_external_id' => 'nullable|string|max:100',
            'status' => 'sometimes|in:pending,healthy,error,disconnected',
        ]);

        $scope = $data['scope'] ?? $connection->scope;
        $clientId = $scope === 'client' ? (int) ($data['client_id'] ?? $connection->client_id) : null;
        if ($scope === 'client' && $connection->adAccounts()->where(fn ($query) => $query->where('client_id', '!=', $clientId)->orWhereNull('client_id'))->exists()) {
            abort(422, 'Move or remove accounts assigned to other clients before limiting this connection to one client.');
        }

        $data['client_id'] = $clientId;
        if (array_key_exists('credentials', $data)) {
            abort_unless($connection->platform->value === 'meta', 422, 'Google credentials must be updated by reconnecting with Google.');
            $credentials = array_filter($data['credentials'], fn ($value) => $value !== null && $value !== '');
            $this->verifyMetaCredentials($credentials);
            $data['credentials'] = array_merge($connection->credentials ?? [], $credentials);
            $data['status'] = 'pending';
            $data['last_error'] = null;
        }
        $connection->update($data);

        return $connection->fresh();
    }

    public function discover(Request $request, PlatformConnection $connection, GoogleAdsAccountDiscovery $googleDiscovery)
    {
        abort_unless($request->user()->isAdmin(), 403);
        try {
            $accounts = $connection->platform->value === 'google' ? $googleDiscovery->discover($connection) : $this->discoverMeta($connection);
            $assigned = $connection->adAccounts()->with('client:id,name,objective')->get()->keyBy('external_id');
            $accounts = array_map(function (array $account) use ($assigned): array {
                $existing = $assigned->get($account['external_id']);
                $account['assigned_account_id'] = $existing?->id;
                $account['assigned_client'] = $existing?->client?->only(['id', 'name']);
                $account['temporary'] = (bool) $existing?->temporary;
                $account['reporting_objective'] = $existing?->reporting_objective?->value;
                $account['effective_reporting_objective'] = $existing?->effective_reporting_objective;

                return $account;
            }, $accounts);
            $connection->update(['status' => 'healthy', 'last_synced_at' => now(), 'last_healthy_at' => now(), 'last_error' => null]);
            if ($connection->scope === 'agency') {
                Cache::put('temporary-audit-discovery:'.$request->user()->id.':'.$connection->id, $accounts, now()->addMinutes(10));
            }

            return ['accounts' => $accounts, 'warnings' => $connection->platform->value === 'google' ? $googleDiscovery->warnings() : []];
        } catch (\Throwable $e) {
            $connection->update(['status' => 'error', 'last_synced_at' => now(), 'last_error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function assignAccount(Request $request, PlatformConnection $connection)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['client_id' => 'required|exists:clients,id', 'external_id' => 'required|string', 'manager_external_id' => 'nullable|string', 'name' => 'required|string', 'currency' => 'required|string|size:3', 'timezone' => 'required|timezone:all_with_bc', 'reporting_objective' => ['nullable', new Enum(ReportingObjective::class)], 'monthly_budget' => 'nullable|numeric|min:0']);
        $account = DB::transaction(function () use ($connection, $data) {
            $locked = $this->lockPlatformConnections($connection);
            $this->ensureClientAssignment($locked, (int) $data['client_id']);
            $this->ensureNotTemporary($locked, $data['external_id']);
            return AdAccount::updateOrCreate(['platform_connection_id' => $locked->id, 'external_id' => $data['external_id']], $data + ['platform' => $locked->platform->value, 'status' => 'active']);
        });
        app(WorkloadQueue::class)->collection($account->id);

        return response()->json($account, 201);
    }

    public function assignAccounts(Request $request, PlatformConnection $connection)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'accounts' => 'required|array|min:1|max:500',
            'accounts.*.client_id' => 'required|exists:clients,id',
            'accounts.*.external_id' => 'required|string|max:100',
            'accounts.*.manager_external_id' => 'nullable|string|max:100',
            'accounts.*.name' => 'required|string|max:255',
            'accounts.*.currency' => 'required|string|size:3',
            'accounts.*.timezone' => 'required|timezone:all_with_bc',
            'accounts.*.reporting_objective' => ['nullable', new Enum(ReportingObjective::class)],
            'accounts.*.monthly_budget' => 'nullable|numeric|min:0',
        ]);
        $accounts = DB::transaction(function () use ($connection, $data) {
            $connection = $this->lockPlatformConnections($connection);
            return collect($data['accounts'])->map(function (array $account) use ($connection) {
                $this->ensureClientAssignment($connection, (int) $account['client_id']);
                $this->ensureNotTemporary($connection, $account['external_id']);
                return AdAccount::updateOrCreate(
                    ['platform_connection_id' => $connection->id, 'external_id' => $account['external_id']],
                    $account + ['platform' => $connection->platform->value, 'status' => 'active']
                );
            });
        });
        $accounts->each(fn (AdAccount $account) => app(WorkloadQueue::class)->collection($account->id));

        return response()->json(['accounts' => $accounts], 201);
    }

    public function destroy(Request $request, PlatformConnection $connection)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $connection->delete();

        return response()->noContent();
    }

    public function destroyAccount(Request $request, AdAccount $account)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_if($account->temporary, 422, 'Remove this account from Temporary accounts.');
        $account->delete();

        return response()->noContent();
    }

    public function updateAccount(Request $request, AdAccount $account)
    {
        ClientAccess::authorize($request->user(), $account->client_id, true);
        $account->loadMissing('client:id,name,objective');
        $oldObjective = $account->effective_reporting_objective;
        $data = $request->validate([
            'reporting_objective' => ['sometimes', 'nullable', new Enum(ReportingObjective::class)],
            'target_costs' => ['sometimes', 'nullable', 'array'],
            'target_costs.leads' => ['nullable', 'numeric', 'min:0.01'],
            'target_costs.purchases' => ['nullable', 'numeric', 'min:0.01'],
            'target_costs.installs' => ['nullable', 'numeric', 'min:0.01'],
            'meta_collection_policy' => ['sometimes', 'nullable', 'array:daily_refresh_days,weekly_refresh_days,creative_monthly_budget'],
            'meta_collection_policy.daily_refresh_days' => ['sometimes', 'integer', 'min:1', 'max:28'],
            'meta_collection_policy.weekly_refresh_days' => ['sometimes', 'integer', 'min:7', 'max:90'],
            'meta_collection_policy.creative_monthly_budget' => ['sometimes', 'numeric', 'min:0'],
        ]);
        abort_if($data === [], 422, 'Provide a reporting objective, target cost or collection policy.');
        if (array_key_exists('meta_collection_policy', $data)) {
            abort_unless($account->platform->value === 'meta', 422, 'Collection policy overrides apply to Meta accounts.');
            $daily = $data['meta_collection_policy']['daily_refresh_days'] ?? config('meta_collection.daily_refresh_days');
            $weekly = $data['meta_collection_policy']['weekly_refresh_days'] ?? config('meta_collection.weekly_refresh_days');
            abort_if($weekly < $daily, 422, 'The weekly refresh range must include the daily refresh range.');
        }
        if (array_key_exists('target_costs', $data)) {
            $data['target_costs'] = collect($data['target_costs'] ?? [])
                ->filter(fn ($value) => $value !== null && $value !== '')
                ->map(fn ($value) => (float) $value)
                ->all() ?: null;
        }
        $account->update($data);
        $account->refresh()->load('client:id,name,objective');
        $refreshRequired = $oldObjective !== $account->effective_reporting_objective;
        $queued = false;
        if ($refreshRequired) {
            $end = CarbonImmutable::now($account->timezone)->subDay();
            $queued = app(WorkloadQueue::class)->collection($account->id, $end->subDays(29)->toDateString(), $end->toDateString(), rerunIfActive: true);
        }

        return [
            'account' => $account,
            'refresh' => ['queued' => $queued, 'joined_existing' => $refreshRequired && ! $queued, 'days' => $refreshRequired ? 30 : 0],
        ];
    }

    private function ensureClientAssignment(PlatformConnection $connection, int $clientId): void
    {
        if ($connection->scope === 'client' && (int) $connection->client_id !== $clientId) {
            abort(422, 'A client-specific connection can only assign accounts to its selected client.');
        }
    }

    private function ensureNotTemporary(PlatformConnection $connection, string $externalId): void
    {
        abort_if(AdAccount::where('platform', $connection->platform->value)->where('external_id', $externalId)->where('temporary', true)->exists(), 422, 'Remove the temporary audit account before assigning it to a client.');
    }

    private function lockPlatformConnections(PlatformConnection $connection): PlatformConnection
    {
        return PlatformConnection::where('platform', $connection->platform->value)->orderBy('id')->lockForUpdate()->get()->findOrFail($connection->id);
    }

    public function temporaryAccounts(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        return AdAccount::where('temporary', true)->orderBy('name')->get()->map(function ($account) {
            $requests = app(\App\Services\AuditMcp\TemporaryAuditRequests::class);
            $windows = DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->orderByDesc('initial')->orderByDesc('id')->limit(50)->get()->map(fn ($row) => $requests->status($row))->all();
            $initial = collect($windows)->where('initial', true);
            return $account->toArray() + ['windows' => $windows, 'initial_status' => $initial->count() === 2 && $initial->every(fn ($row) => $row['status'] === 'complete') ? 'ready' : ($initial->contains('status', 'failed') ? 'failed' : 'collecting'), 'initial_complete' => $initial->where('status', 'complete')->count()];
        });
    }

    public function addTemporaryAccount(Request $request, PlatformConnection $connection, TemporaryAuditRequests $requests)
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($connection->scope === 'agency' && $connection->client_id === null, 422, 'Use an agency connection for temporary accounts.');
        $data = $request->validate(['external_id' => 'required|string|max:100', 'name' => 'nullable|string|max:255', 'reporting_objective' => ['nullable', new Enum(ReportingObjective::class)], 'target_costs' => 'nullable|array:leads,purchases,installs', 'target_costs.*' => 'numeric|min:0.01']);
        $discovered = collect(Cache::get('temporary-audit-discovery:'.$request->user()->id.':'.$connection->id, []))->firstWhere('external_id', $data['external_id']);
        abort_unless($discovered && ($discovered['selectable'] ?? false) && ! ($discovered['is_manager'] ?? false), 422, 'Discover accounts again and select an accessible ad account.');
        abort_unless(! empty($discovered['currency']) && ! empty($discovered['timezone']), 422, 'The provider must supply an account currency and timezone.');

        $account = Cache::lock('temporary-ad-account:'.$connection->platform->value.':'.$data['external_id'], 30)->block(5, fn () => DB::transaction(function () use ($connection, $data, $discovered) {
            $locked = $this->lockPlatformConnections($connection);
            abort_unless($locked->scope === 'agency' && $locked->client_id === null, 422);
            abort_if(AdAccount::where('platform', $locked->platform->value)->where('external_id', $data['external_id'])->exists(), 422, 'This advertising account is already connected.');

            return AdAccount::create([
                'client_id' => null, 'temporary' => true, 'platform_connection_id' => $locked->id, 'platform' => $locked->platform->value,
                'external_id' => $data['external_id'], 'manager_external_id' => $discovered['manager_external_id'] ?? null,
                'name' => $data['name'] ?? $discovered['name'], 'currency' => $discovered['currency'], 'timezone' => $discovered['timezone'],
                'status' => 'active', 'reporting_objective' => $data['reporting_objective'] ?? ReportingObjective::LeadGeneration->value,
                'target_costs' => $data['target_costs'] ?? null,
            ]);
        }));
        $history = array_map(fn ($row) => $requests->status($row), $requests->initialize($account));
        $requests->dispatch($account->id);

        return response()->json(['account' => $account, 'collection' => $history], 201);
    }

    public function temporaryHistory(Request $request, AdAccount $account, TemporaryAuditRequests $requests)
    {
        abort_unless($request->user()->isAdmin() && $account->temporary, 403);
        $data = $request->validate(['days' => 'required|integer|min:1|max:366', 'refresh' => 'sometimes|boolean', 'tiered' => 'sometimes|boolean']);

        $end = \Carbon\CarbonImmutable::now($account->timezone)->subDay();
        $range = [$end->subDays($data['days'] - 1)->toDateString(), $end->toDateString()];
        return ['requests' => [$requests->status($requests->request($account, 'account', $data['days'] > 60 ? 'month' : 'day', $range, [], false, true)), $requests->status($requests->request($account, 'campaign', $data['days'] > 90 ? 'month' : 'period', $range, [], false, true))]];
    }

    public function temporaryData(Request $request, AdAccount $account, \App\Services\AuditMcp\TemporaryAuditEvidence $evidence)
    {
        abort_unless($request->user()->isAdmin() && $account->temporary, 403);
        $data = $request->validate(['days' => 'required|integer|min:1|max:365', 'level' => 'required|in:account,campaign,ad_group,ad', 'cursor' => 'sometimes|integer|min:0', 'parent_id' => 'sometimes|integer|min:1', 'retry' => 'sometimes|boolean']);
        $end = \Carbon\CarbonImmutable::now($account->timezone)->subDay();
        $range = [$end->subDays($data['days'] - 1)->toDateString(), $end->toDateString()];
        $result = $evidence->read($account, $data['level'] === 'account' ? 'get_audit_overview' : 'get_entity_performance', $range, $data + ['limit' => 25], $request->isMethod('POST'));
        if ($request->isMethod('POST')) app(\App\Services\AuditMcp\TemporaryAuditRequests::class)->dispatch($account->id);
        return $result;
    }

    public function removeTemporaryAccount(Request $request, AdAccount $account)
    {
        abort_unless($request->user()->isAdmin() && $account->temporary, 403);
        DB::transaction(function () use ($account) {
            $current = AdAccount::where('temporary', true)->lockForUpdate()->findOrFail($account->id);
            $current->delete();
        });

        return response()->noContent();
    }

    public function retryTemporaryRequest(Request $request, AdAccount $account, int $collectionRequest, TemporaryAuditRequests $requests)
    {
        abort_unless($request->user()->isAdmin() && $account->temporary, 403);
        $query = DB::table('temporary_audit_requests')->where('ad_account_id', $account->id)->where('id', $collectionRequest);
        abort_unless($query->exists(), 404);
        (clone $query)->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'error_code' => null, 'retry_at' => null, 'lease_token' => null, 'updated_at' => now()]);
        $requests->dispatch($account->id);
        return $requests->status($query->first());
    }

    private function discoverMeta(PlatformConnection $connection): array
    {
        $response = Http::timeout(30)->get('https://graph.facebook.com/v24.0/me/adaccounts', ['access_token' => $connection->credentials['access_token'], 'fields' => 'id,name,currency,timezone_name', 'limit' => 200]);
        if (! $response->successful()) {
            throw new RuntimeException($this->metaAccessError($response->status()));
        }

        return array_map(fn ($a) => [
            'external_id' => $a['id'],
            'name' => $a['name'],
            'currency' => $a['currency'] ?? null,
            'timezone' => $a['timezone_name'] ?? null,
            'is_manager' => false,
            'selectable' => true,
            'level' => 0,
            'manager_external_id' => null,
        ], $response->json('data', []));
    }

    private function verifyMetaCredentials(array $credentials): void
    {
        $token = $credentials['access_token'] ?? null;
        abort_unless(is_string($token) && trim($token) !== '', 422, 'A Meta System User access token is required.');

        try {
            $response = Http::timeout(30)->get('https://graph.facebook.com/v24.0/me/adaccounts', [
                'access_token' => $token,
                'fields' => 'id',
                'limit' => 1,
            ]);
        } catch (Throwable) {
            abort(422, 'Meta could not be reached to verify this token. Please try again.');
        }
        abort_unless($response->successful(), 422, $this->metaAccessError($response->status()));
    }

    private function metaAccessError(int $status): string
    {
        return in_array($status, [400, 401, 403], true)
            ? 'Meta rejected this token. Confirm the System User, assigned ad accounts, and ads_read permission, then generate a new token.'
            : 'Meta could not verify this token. Please try again.';
    }
}
