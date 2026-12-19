<?php

namespace Tests\Feature;

use App\Models\AdAccount;
use App\Models\Campaign;
use App\Models\Client;
use App\Models\MetricSnapshot;
use App\Models\PlatformConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuditMcpTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';

    protected function setUp(): void
    {
        parent::setUp();
        config(['audit_mcp.enabled' => true, 'audit_mcp.issuer' => 'https://sharkads.example', 'audit_mcp.client_id' => 'chatgpt-test', 'audit_mcp.client_secret' => 'test-secret', 'audit_mcp.redirect_uris' => [self::REDIRECT], 'audit_mcp.provider_reads' => false]);
        $this->travelTo(now()->setDate(2026, 12, 20));
    }

    public function test_oauth_pkce_and_tool_discovery_are_read_only_and_revocable(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', 'https://sharkads.example/mcp');
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('code_challenge_methods_supported.0', 'S256');
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $user = User::factory()->create(['role' => 'admin']);
        $token = $this->authorizeUser($user);
        $this->rpc($token, 'initialize', ['protocolVersion' => '2025-06-18'])->assertJsonPath('result.protocolVersion', '2025-06-18');
        $response = $this->rpc($token, 'tools/list')->assertOk()->assertJsonCount(6, 'result.tools');
        foreach ($response->json('result.tools') as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }
        $this->post('/mcp/oauth/revoke', ['client_id' => 'chatgpt-test', 'client_secret' => 'test-secret', 'token' => $token])->assertOk();
        $this->rpc($token, 'tools/list')->assertUnauthorized();
    }

    public function test_overview_preserves_missing_dates_and_account_scope_and_ratios(): void
    {
        $user = User::factory()->create(['role' => 'marketer', 'run_performance_audits' => true]);
        $client = Client::create(['name' => 'Acme', 'slug' => 'acme', 'objective' => 'ecommerce']);
        $other = Client::create(['name' => 'Other', 'slug' => 'other', 'objective' => 'lead_gen']);
        $user->clients()->attach($client);
        $meta = $this->account($client, 'meta', '123');
        $google = $this->account($client, 'google', '456');
        $foreign = $this->account($other, 'meta', '789');
        $campaign = Campaign::create(['ad_account_id' => $meta->id, 'external_id' => 'abc', 'name' => 'Paused winner', 'status' => 'PAUSED', 'type' => 'OUTCOME_SALES']);
        $this->snapshot($meta, '2026-12-01', 100, 10, 1);
        $this->snapshot($meta, '2026-12-02', 200, 30, 3);
        $this->snapshot($meta, '2026-12-01', 100, 10, 1, $campaign);
        $this->snapshot($google, '2026-12-01', 50, 5, 1);
        $token = $this->authorizeUser($user);
        $this->rpc($token, 'tools/call', ['name' => 'list_audit_scopes', 'arguments' => []])->assertJsonPath('result.structuredContent.total_rows', 2);
        $arguments = ['scope' => 'client', 'scope_id' => $client->id, 'start' => '2026-12-01', 'end' => '2026-12-03'];
        $overview = $this->rpc($token, 'tools/call', ['name' => 'get_audit_overview', 'arguments' => $arguments])->assertJsonPath('result.isError', false)->assertJsonCount(2, 'result.structuredContent.accounts');
        $payload = $overview->json('result.structuredContent');
        $this->assertEquals(75, $payload['accounts'][0]['current']['cpp']);
        $this->assertNull($payload['accounts'][0]['comparison']);
        $this->assertSame(['2026-12-03'], $payload['coverage'][0]['missing_dates']);
        $this->assertArrayNotHasKey('frequency', $payload['accounts'][0]['current']);
        $entities = $this->rpc($token, 'tools/call', ['name' => 'get_entity_performance', 'arguments' => $arguments + ['level' => 'campaign']]);
        $entities->assertJsonPath('result.structuredContent.rows.0.entity.status', 'PAUSED');
        $this->rpc($token, 'tools/call', ['name' => 'get_audit_overview', 'arguments' => ['scope' => 'account', 'scope_id' => $foreign->id]])->assertJsonPath('result.isError', true);
        $this->rpc($token, 'tools/call', ['name' => 'get_tracking_and_funnel', 'arguments' => $arguments])->assertJsonPath('result.structuredContent.ga4.status', 'unavailable');
        $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => ['scope' => 'account', 'scope_id' => $meta->id, 'category' => 'history']])->assertJsonPath('result.structuredContent.status', 'unavailable');
        $this->rpc($token, 'tools/call', ['name' => 'get_creative_performance', 'arguments' => $arguments])->assertJsonPath('result.structuredContent.total_rows', 0);
    }

    public function test_provider_native_reach_is_returned_without_exposing_credentials(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $client = Client::create(['name' => 'Meta', 'slug' => 'meta']);
        $account = $this->account($client, 'meta', '987');
        Http::fake(['https://graph.facebook.com/*' => Http::response(['data' => [['spend' => '100', 'reach' => '70', 'frequency' => '2.5']]])]);
        $result = app(\App\Services\AuditMcp\AuditProviderDiagnostics::class)->read($account, 'history', ['2026-12-01', '2026-12-19'], 12);
        $this->assertSame('2.5', $result['data']['rows'][0]['frequency']);
        $this->assertStringNotContainsString('fake-secret', json_encode($result));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer fake-secret') && ! str_contains($request->url(), 'fake-secret'));
    }

    public function test_pixel_diagnostics_scope_and_partial_permissions(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $client = Client::create(['name' => 'Tracking', 'slug' => 'tracking']);
        $account = $this->account($client, 'meta', '987');
        Http::fake([
            'https://graph.facebook.com/v24.0/act_987/adspixels*' => Http::response(['data' => [['id' => '1234']]]),
            'https://graph.facebook.com/v24.0/1234/stats*' => Http::response(['data' => [['aggregation' => 'event', 'data' => [['value' => 'Purchase', 'count' => 12]]]]]),
            'https://graph.facebook.com/v24.0/dataset_quality*' => Http::response(['error' => 'denied'], 403),
        ]);
        $service = app(\App\Services\AuditMcp\AuditProviderDiagnostics::class);
        $range = ['2026-12-01', '2026-12-19'];
        $this->assertSame('unavailable', $service->read($account, 'pixel_health', $range, 12, null, '9999')['status']);
        $result = $service->read($account, 'pixel_health', $range, 12, null, '1234');
        $this->assertSame(12, $result['event_volumes']['WEB_ONLY']['rows'][0]['data'][0]['count']);
        $this->assertSame('unavailable', $result['event_match_quality']['status']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/9999/stats'));
    }

    private function authorizeUser(User $user): string
    {
        $this->actingAs($user);
        $verifier = str_repeat('v', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $params = ['client_id' => 'chatgpt-test', 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'audit:read', 'state' => 'my-state', 'resource' => 'https://sharkads.example/mcp', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
        $this->get('/mcp/oauth/authorize?'.http_build_query($params))->assertRedirect('/mcp/oauth/consent');
        $this->get('/mcp/oauth/consent')->assertOk();
        $approval = $this->post('/mcp/oauth/consent', ['decision' => 'allow'])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $returned);
        $this->assertSame('my-state', $returned['state']);
        $this->assertSame('https://sharkads.example', $returned['iss']);
        $exchange = ['grant_type' => 'authorization_code', 'client_id' => 'chatgpt-test', 'client_secret' => 'test-secret', 'resource' => 'https://sharkads.example/mcp', 'redirect_uri' => self::REDIRECT, 'code' => $returned['code'], 'code_verifier' => $verifier];
        $token = $this->post('/mcp/oauth/token', $exchange)->assertOk()->json('access_token');
        $this->post('/mcp/oauth/token', $exchange)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        return $token;
    }

    private function rpc(string $token, string $method, array $params = [])
    {
        return $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
    }

    private function account(Client $client, string $platform, string $externalId): AdAccount
    {
        $connection = PlatformConnection::create(['client_id' => $client->id, 'platform' => $platform, 'name' => $platform, 'credentials' => ['access_token' => 'fake-secret'], 'status' => 'healthy']);

        return AdAccount::create(['client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => $platform, 'external_id' => $externalId, 'name' => $platform.' account', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'status' => 'active']);
    }

    private function snapshot(AdAccount $account, string $date, int $spend, int $clicks, int $purchases, ?Campaign $campaign = null): void
    {
        MetricSnapshot::create(['ad_account_id' => $account->id, 'campaign_id' => $campaign?->id, 'scope' => $campaign ? 'campaign' : 'account', 'scope_key' => $campaign ? 'campaign:'.$campaign->id : 'account:'.$account->id, 'metric_date' => $date, 'currency' => 'INR', 'spend' => $spend, 'impressions' => 1000, 'clicks' => $clicks, 'conversions' => $purchases, 'purchases' => $purchases, 'conversion_value' => $purchases * 300, 'collected_at' => now()]);
    }
}
