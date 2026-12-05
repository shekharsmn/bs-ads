<?php

namespace App\Http\Controllers\Api;

use App\Enums\ReportingObjective;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\ClientAccess;
use App\Services\GoogleChatNotifier;
use App\Services\WorkloadQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class ClientController extends Controller
{
    public function index(Request $request)
    {
        return ClientAccess::clientsFor($request->user())->with('adAccounts:id,client_id,platform,name,external_id,currency,timezone,status')->withCount(['adAccounts', 'incidents' => fn ($q) => $q->whereNot('status', 'resolved')])->orderBy('name')->get();
    }

    public function show(Request $request, Client $client)
    {
        ClientAccess::authorize($request->user(), $client);

        return $client->load(['users:id,name,email,role', 'adAccounts.connection:id,name,status', 'analyticsConnections:id,client_id,name,property_id,property_name,status,last_synced_at', 'primaryAnalyticsConnection:id,client_id,name,property_id,property_name,status,last_synced_at', 'reportSchedules.adAccount:id,name,platform'])
            ->loadCount(['incidents' => fn ($query) => $query->whereNot('status', 'resolved'), 'adLibrarySearches', 'adLibraryAudits', 'reportRuns']);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $this->validated($request);
        $data['slug'] = $data['slug'] ?? Str::slug($data['name']).'-'.Str::lower(Str::random(5));

        return response()->json(Client::create($data), 201);
    }

    public function update(Request $request, Client $client)
    {
        ClientAccess::authorize($request->user(), $client, true);
        $oldObjective = (string) $client->objective;
        $oldPrimary = $client->primary_analytics_connection_id;
        $data = $this->validated($request, $client);
        if (array_key_exists('primary_analytics_connection_id', $data) && $data['primary_analytics_connection_id'] !== null) {
            abort_unless($client->analyticsConnections()->whereKey($data['primary_analytics_connection_id'])->exists(), 422, 'The primary Analytics property must belong to this client.');
        }
        $client->update($data);
        if ($oldObjective !== (string) $client->objective) {
            $client->adAccounts()->whereNull('reporting_objective')->get()->each(function ($account): void {
                $end = CarbonImmutable::now($account->timezone)->subDay();
                app(WorkloadQueue::class)->collection($account->id, $end->subDays(29)->toDateString(), $end->toDateString(), (string) Str::uuid(), rerunIfActive: true);
            });
        }
        if ($oldPrimary !== $client->primary_analytics_connection_id || array_key_exists('analytics_lead_event', $data)) {
            $end = CarbonImmutable::now($client->timezone)->subDay();
            app(WorkloadQueue::class)->clientAnalytics($client->id, $end->subDays(29)->toDateString(), $end->toDateString(), (string) Str::uuid());
        }

        return $client->fresh();
    }

    public function destroy(Request $request, Client $client)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $client->delete();

        return response()->noContent();
    }

    public function assign(Request $request, Client $client)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['user_ids' => 'required|array', 'user_ids.*' => 'integer|exists:users,id']);
        $client->users()->sync($data['user_ids']);

        return $client->load('users:id,name,email,role');
    }

    public function users(Request $request)
    {
        abort_unless($request->user()->isAdmin(), 403);

        return User::query()->orderBy('name')->get(['id', 'name', 'email', 'role', 'last_login_at']);
    }

    public function updateUser(Request $request, User $user)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['role' => 'required|in:admin,marketer,viewer']);
        abort_if($request->user()->is($user) && $data['role'] !== 'admin', 422, 'You cannot remove your own admin access.');
        $user->update($data);

        return $user;
    }

    public function testChat(Request $request, Client $client, GoogleChatNotifier $notifier)
    {
        ClientAccess::authorize($request->user(), $client, true);
        $notifier->test($client);

        return ['message' => 'Test message sent.'];
    }

    private function validated(Request $request, ?Client $client = null): array
    {
        return $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'slug' => ['nullable', 'string', 'max:100', Rule::unique('clients')->ignore($client)],
            'timezone' => 'sometimes|required|timezone', 'currency' => 'sometimes|required|string|size:3',
            'objective' => ['sometimes', 'required', new Enum(ReportingObjective::class)], 'goals' => 'nullable|array',
            'primary_analytics_connection_id' => 'sometimes|nullable|integer|exists:analytics_connections,id',
            'analytics_lead_event' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_]+$/'],
            'chat_visibility' => 'sometimes|required|in:internal,client', 'google_chat_webhook' => 'nullable|url|starts_with:https://chat.googleapis.com/',
            'active' => 'sometimes|boolean',
        ]);
    }
}
