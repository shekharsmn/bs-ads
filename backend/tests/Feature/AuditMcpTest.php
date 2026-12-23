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
    private const GEMINI_REDIRECT = 'https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-test-connector';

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
        $response = $this->rpc($token, 'tools/list')->assertOk()->assertJsonCount(11, 'result.tools');
        foreach ($response->json('result.tools') as $tool) {
            $this->assertSame($tool['name'] !== 'run_gemini_creative_analysis', $tool['annotations']['readOnlyHint']);
        }
        $this->post('/mcp/oauth/revoke', ['client_id' => 'chatgpt-test', 'client_secret' => 'test-secret', 'token' => $token])->assertOk();
        $this->rpc($token, 'tools/list')->assertUnauthorized();
    }

    public function test_oauth_accepts_long_gemini_state_only_for_registered_callback(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $state = str_repeat('Ab_9-', 240);
        $params = ['client_id' => 'chatgpt-test', 'redirect_uri' => self::GEMINI_REDIRECT, 'response_type' => 'code', 'scope' => 'audit:read', 'state' => $state, 'resource' => 'https://sharkads.example/mcp', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256'];
        $this->get('/mcp/oauth/authorize?'.http_build_query($params))->assertStatus(400);

        config(['audit_mcp.redirect_uris' => [self::REDIRECT, self::GEMINI_REDIRECT]]);
        $this->get('/mcp/oauth/authorize?'.http_build_query(array_replace($params, ['redirect_uri' => self::GEMINI_REDIRECT.'-other'])))->assertStatus(400);
        $this->get('/mcp/oauth/authorize?'.http_build_query(array_replace($params, ['state' => str_repeat('a', 4097)])))->assertStatus(400);

        $token = $this->authorizeUser($user, self::GEMINI_REDIRECT, $state);
        $this->rpc($token, 'tools/list')->assertOk()->assertJsonCount(11, 'result.tools');
        $this->authorizeUser($user);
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

    public function test_google_reports_page_native_results_and_bind_cursors_to_scope(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Google', 'slug' => 'google']);
        $account = $this->account($client, 'google', '456');
        $other = $this->account($client, 'google', '789');
        $fetch = \Mockery::mock(\App\Services\GoogleFetchService::class);
        $matches = fn ($query) => str_contains($query, 'FROM asset_group_signal') && str_contains($query, 'asset_group_signal.search_theme.text') && str_contains($query, 'asset_group.id = 42');
        $fetch->shouldReceive('fetchAuditPage')->withArgs(fn ($query, $token, $offset, $limit) => $matches($query) && $token === '' && $offset === 0 && $limit === 2)->once()->andReturn(['rows' => [['theme' => 'one'], ['theme' => 'two']], 'page_rows' => 3, 'provider_next_token' => 'next-google-page']);
        $fetch->shouldReceive('fetchAuditPage')->withArgs(fn ($query, $token, $offset, $limit) => $matches($query) && $token === '' && $offset === 2 && $limit === 2)->once()->andReturn(['rows' => [['theme' => 'three']], 'page_rows' => 3, 'provider_next_token' => 'next-google-page']);
        $fetch->shouldReceive('fetchAuditPage')->withArgs(fn ($query, $token, $offset) => $matches($query) && $token === 'next-google-page' && $offset === 0)->once()->andReturn(['rows' => [['theme' => 'four']], 'page_rows' => 1, 'provider_next_token' => '']);
        $this->partialMock(\App\Services\AuditMcp\GoogleAuditReports::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()->shouldReceive('fetcher')->andReturn($fetch));
        $token = $this->authorizeUser($user);
        $args = ['scope' => 'account', 'scope_id' => $account->id, 'category' => 'google_report', 'report' => 'pmax_search_themes', 'provider_asset_group_id' => '42', 'limit' => 2];
        $call = fn ($arguments) => $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $arguments]);
        $first = $call($args)->assertJsonPath('result.structuredContent.data.rows.1.theme', 'two')->assertJsonPath('result.structuredContent.data.has_more_rows', true)->json('result.structuredContent.next_cursor');
        $call(array_replace($args, ['scope_id' => $other->id, 'diagnostic_cursor' => $first]))->assertJsonPath('result.isError', true);
        $second = $call($args + ['diagnostic_cursor' => $first])->assertJsonPath('result.structuredContent.data.rows.0.theme', 'three')->json('result.structuredContent.next_cursor');
        $call($args + ['diagnostic_cursor' => $second])->assertJsonPath('result.structuredContent.data.rows.0.theme', 'four')->assertJsonPath('result.structuredContent.next_cursor', null)->assertJsonPath('result.structuredContent.status', 'complete');
    }

    public function test_google_comprehensive_reports_continue_after_independent_report_failure(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $client = Client::create(['name' => 'PMax', 'slug' => 'pmax']);
        $account = $this->account($client, 'google', '456');
        $fetch = \Mockery::mock(\App\Services\GoogleFetchService::class);
        $fetch->shouldReceive('fetchAuditPage')->andReturnUsing(function ($query) {
            if (str_starts_with($query, 'SELECT campaign.id, campaign.advertising_channel_type FROM campaign')) {
                return ['rows' => [['campaign' => ['id' => '42', 'advertisingChannelType' => 'PERFORMANCE_MAX']]], 'page_rows' => 1, 'provider_next_token' => ''];
            }
            if (str_contains($query, 'FROM customer')) {
                throw new \RuntimeException('private provider details');
            }

            return ['rows' => [], 'page_rows' => 0, 'provider_next_token' => ''];
        });
        $service = $this->partialMock(\App\Services\AuditMcp\GoogleAuditReports::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()->shouldReceive('fetcher')->andReturn($fetch));
        $result = $service->read($account, ['2026-12-01', '2026-12-19'], 50, null, null, []);
        $this->assertSame('unavailable', $result['report_outcomes']['account_tracking']);
        $this->assertSame('empty', $result['report_outcomes']['campaign_settings']);
        $this->assertContains('pmax_search_themes', $result['report_manifest']);
        $this->assertNotContains('demand_gen_settings', $result['report_manifest']);
        $this->assertStringNotContainsString('private provider details', json_encode($result));
        $this->assertNotNull($result['next_cursor']);
    }

    public function test_pmax_signals_retry_and_resolve_only_the_returned_audience_references(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $client = Client::create(['name' => 'Imagine', 'slug' => 'imagine']);
        $account = $this->account($client, 'google', '456');
        $fetch = \Mockery::mock(\App\Services\GoogleFetchService::class);
        $signalQuery = fn ($query, $token) => str_contains($query, 'FROM asset_group_signal') && str_contains($query, 'campaign.id = 42') && str_contains($query, 'asset_group.status') && $token === '';
        $fetch->shouldReceive('fetchAuditPage')->withArgs($signalQuery)->once()->andThrow(new \Google\ApiCore\ApiException('private provider details', 14, 'UNAVAILABLE'));
        $fetch->shouldReceive('fetchAuditPage')->withArgs($signalQuery)->once()->andReturn(['rows' => [
            ['assetGroupSignal' => ['audience' => ['audience' => 'customers/456/audiences/101']]],
            ['assetGroupSignal' => ['audience' => ['audience' => 'customers/456/audiences/102']]],
        ], 'page_rows' => 2, 'provider_next_token' => '']);
        $fetch->shouldReceive('fetchAuditPage')->withArgs(fn ($query, $token) => str_contains($query, "FROM audience WHERE audience.resource_name IN ('customers/456/audiences/101', 'customers/456/audiences/102')") && $token === '')->once()->andReturn(['rows' => [
            ['audience' => ['resourceName' => 'customers/456/audiences/101', 'id' => '101', 'dimensions' => [['gender' => ['genders' => ['MALE']]]]]],
        ], 'page_rows' => 1, 'provider_next_token' => '']);
        $service = $this->partialMock(\App\Services\AuditMcp\GoogleAuditReports::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()->shouldReceive('fetcher')->andReturn($fetch));
        $result = $service->read($account, ['2026-12-01', '2026-12-19'], 50, 'pmax_audience_signals', null, ['campaign' => '42']);
        $this->assertSame('observed', $result['data']['status']);
        $this->assertSame(2, $result['data']['returned_rows']);
        $this->assertSame('101', $result['data']['audience_definitions']['rows'][0]['id']);
        $this->assertSame(['customers/456/audiences/102'], $result['data']['audience_definitions']['unresolved_resource_names']);
        $this->assertSame('partial', $result['report_outcomes']['pmax_audience_signals']);
        $this->assertStringNotContainsString('private provider details', json_encode($result));
    }

    public function test_google_audience_definition_can_be_looked_up_by_id(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Google', 'slug' => 'google']);
        $account = $this->account($client, 'google', '456');
        $fetch = \Mockery::mock(\App\Services\GoogleFetchService::class);
        $fetch->shouldReceive('fetchAuditPage')->withArgs(fn ($query, $token) => str_contains($query, 'FROM audience WHERE audience.id = 101') && $token === '')->once()->andReturn(['rows' => [['audience' => ['id' => '101']]], 'page_rows' => 1, 'provider_next_token' => '']);
        $this->partialMock(\App\Services\AuditMcp\GoogleAuditReports::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()->shouldReceive('fetcher')->andReturn($fetch));
        $token = $this->authorizeUser($user);
        $args = ['scope' => 'account', 'scope_id' => $account->id, 'category' => 'google_report', 'report' => 'audience_definitions', 'provider_audience_id' => '101'];
        $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $args])->assertJsonPath('result.structuredContent.data.rows.0.audience.id', '101')->assertJsonPath('result.structuredContent.data.applied_filters.audience', '101');
    }

    public function test_google_native_rest_page_returns_only_the_requested_slice_and_safe_error_codes(): void
    {
        $credentials = \Mockery::mock(\Google\Auth\FetchAuthTokenInterface::class);
        $credentials->shouldReceive('fetchAuthToken')->once()->andReturn(['access_token' => 'private-access-token']);
        $client = \Mockery::mock(\Google\Ads\GoogleAds\Lib\V23\GoogleAdsClient::class);
        $client->shouldReceive('getOAuth2Credential')->once()->andReturn($credentials);
        $client->shouldReceive('getDeveloperToken')->andReturn('private-developer-token');
        $client->shouldReceive('getLoginCustomerId')->andReturn(789);
        $client->shouldReceive('getLinkedCustomerId')->andReturn(null);
        $rows = array_map(fn ($id) => ['campaign' => ['id' => (string) $id], 'metrics' => ['impressions' => '1000']], range(1, 10000));
        Http::fake(['https://googleads.googleapis.com/v23/customers/456/googleAds:search' => Http::sequence()
            ->push(['results' => $rows, 'nextPageToken' => 'next-native-page'])
            ->push(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'private provider text', 'details' => [['errors' => [['errorCode' => ['queryError' => 'PROHIBITED_FIELD_COMBINATION_IN_SELECT_CLAUSE']]]]]]], 400)]);
        $fetch = new \App\Services\GoogleFetchService($client, '456');
        $query = 'SELECT campaign.id, metrics.impressions FROM campaign';
        $page = $fetch->fetchAuditPage($query, '', 9998, 2);
        $this->assertSame(10000, $page['page_rows']);
        $this->assertSame(['9999', '10000'], array_column(array_column($page['rows'], 'campaign'), 'id'));
        $this->assertSame('next-native-page', $page['provider_next_token']);
        try {
            $fetch->fetchAuditPage($query, 'next-native-page', 0, 2);
            $this->fail('Expected a safe provider exception.');
        } catch (\App\Services\AuditMcp\GoogleAuditQueryException $error) {
            $this->assertSame('INVALID_ARGUMENT', $error->getStatus());
            $this->assertSame(['PROHIBITED_FIELD_COMBINATION_IN_SELECT_CLAUSE'], $error->providerErrorCodes);
            $this->assertStringNotContainsString('private provider text', $error->getMessage());
        }
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer private-access-token') && $request->hasHeader('login-customer-id', '789') && ($request->data()['pageToken'] ?? null) === 'next-native-page');
    }

    public function test_google_batch_uses_product_fallback_and_returns_detailed_search_and_placement_rows(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Google', 'slug' => 'google']);
        $account = $this->account($client, 'google', '456');
        $fetch = \Mockery::mock(\App\Services\GoogleFetchService::class);
        $fetch->shouldReceive('fetchAuditPage')->andReturnUsing(function ($query, $token, $offset, $limit) {
            if (str_contains($query, 'FROM shopping_performance_view') && str_contains($query, 'segments.product_title')) {
                throw new \App\Services\AuditMcp\GoogleAuditQueryException(400, 'INVALID_ARGUMENT', ['PROHIBITED_FIELD_COMBINATION_IN_SELECT_CLAUSE']);
            }
            $row = match (true) {
                str_contains($query, 'FROM shopping_performance_view') => ['segments' => ['productItemId' => 'item-101'], 'metrics' => ['costMicros' => '500000']],
                str_contains($query, 'FROM search_term_view') => ['searchTermView' => ['searchTerm' => 'test search'], 'metrics' => ['clicks' => '1']],
                str_contains($query, 'FROM detail_placement_view') => ['detailPlacementView' => ['placement' => 'example.com'], 'metrics' => ['impressions' => '20']],
            };

            return ['rows' => [$row], 'page_rows' => 1, 'provider_next_token' => ''];
        });
        $this->partialMock(\App\Services\AuditMcp\GoogleAuditReports::class, fn ($mock) => $mock->shouldAllowMockingProtectedMethods()->shouldReceive('fetcher')->andReturn($fetch));
        $token = $this->authorizeUser($user);
        $args = ['scope' => 'account', 'scope_id' => $account->id, 'category' => 'batch', 'report_names' => ['shopping_products', 'search_terms', 'placements']];
        $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $args])
            ->assertJsonPath('result.structuredContent.reports.shopping_products.data.rows.0.segments.productItemId', 'item-101')
            ->assertJsonPath('result.structuredContent.reports.shopping_products.data.status', 'partial')
            ->assertJsonPath('result.structuredContent.reports.search_terms.data.rows.0.searchTermView.searchTerm', 'test search')
            ->assertJsonPath('result.structuredContent.reports.placements.data.rows.0.detailPlacementView.placement', 'example.com')
            ->assertJsonPath('result.structuredContent.remaining_report_names', []);
    }

    public function test_meta_batch_returns_multiple_read_only_diagnostics_in_one_call(): void
    {
        config(['audit_mcp.provider_reads' => true]);
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Meta', 'slug' => 'meta']);
        $account = $this->account($client, 'meta', '987');
        Http::fake(['https://graph.facebook.com/*' => Http::response(['data' => [['spend' => '100', 'impressions' => '1000']]])]);
        $token = $this->authorizeUser($user);
        $args = ['scope' => 'account', 'scope_id' => $account->id, 'category' => 'batch', 'report_names' => ['placement', 'audience']];
        $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $args])
            ->assertJsonPath('result.structuredContent.reports.placement.data.rows.0.spend', '100')
            ->assertJsonPath('result.structuredContent.reports.audience.data.rows.0.impressions', '1000')
            ->assertJsonPath('result.structuredContent.remaining_report_names', []);
        Http::assertSentCount(2);
    }

    public function test_client_comprehensive_google_audit_continues_across_google_accounts(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Mixed client', 'slug' => 'mixed']);
        $first = $this->account($client, 'google', '111');
        $this->account($client, 'meta', '222');
        $second = $this->account($client, 'google', '333');
        $this->mock(\App\Services\AuditMcp\GoogleAuditReports::class, function ($mock) use ($first, $second) {
            foreach ([$first, $second] as $account) {
                $mock->shouldReceive('read')->once()->withArgs(fn ($actual, $range, $limit, $report, $cursor, $filters) => $actual->id === $account->id && $report === null && $cursor === null && $filters === [])->andReturn(['account_id' => $account->id, 'status' => 'complete', 'reports' => [], 'next_cursor' => null]);
            }
        });
        $token = $this->authorizeUser($user);
        $args = ['scope' => 'client', 'scope_id' => $client->id, 'category' => 'comprehensive'];
        $cursor = $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $args])->assertJsonPath('result.structuredContent.account_id', $first->id)->assertJsonPath('result.structuredContent.status', 'partial')->assertJsonPath('result.structuredContent.account_ids', [$first->id, $second->id])->json('result.structuredContent.next_cursor');
        $this->assertNotNull($cursor);
        $this->rpc($token, 'tools/call', ['name' => 'get_platform_diagnostics', 'arguments' => $args + ['diagnostic_cursor' => $cursor]])->assertJsonPath('result.structuredContent.account_id', $second->id)->assertJsonPath('result.structuredContent.status', 'complete')->assertJsonPath('result.structuredContent.next_cursor', null);
    }

    public function test_temporary_account_is_discoverable_and_removal_revokes_audit_access(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $admin = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'marketer', 'run_performance_audits' => true]);
        $connection = PlatformConnection::create(['platform' => 'meta', 'scope' => 'agency', 'name' => 'Agency', 'credentials' => ['access_token' => 'fake-secret'], 'status' => 'healthy']);
        \Illuminate\Support\Facades\Cache::put('temporary-audit-discovery:'.$admin->id.':'.$connection->id, [['external_id' => 'act_1234', 'name' => 'Prospect', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata', 'selectable' => true]], 600);
        $this->actingAs($admin);
        $accountId = $this->postJson('/api/connections/'.$connection->id.'/temporary-accounts', ['external_id' => 'act_1234'])->assertCreated()->assertJsonPath('account.temporary', true)->json('account.id');
        $this->assertDatabaseCount('temporary_audit_windows', 0);
        $this->assertDatabaseCount('temporary_audit_requests', 2);
        $account = AdAccount::findOrFail($accountId);
        $this->assertNull($account->client_id);
        $this->snapshot($account, '2026-12-01', 100, 10, 1);
        $token = $this->authorizeUser($staff);
        $this->rpc($token, 'tools/call', ['name' => 'list_audit_scopes', 'arguments' => []])->assertJsonPath('result.structuredContent.rows.0.temporary', true);
        $arguments = ['scope' => 'account', 'scope_id' => $accountId];
        $this->rpc($token, 'tools/call', ['name' => 'get_audit_overview', 'arguments' => $arguments])->assertJsonPath('result.isError', false);
        $this->actingAs($admin)->deleteJson('/api/temporary-audit-accounts/'.$accountId)->assertNoContent();
        $this->assertDatabaseMissing('ad_accounts', ['id' => $accountId]);
        $this->assertDatabaseMissing('metric_snapshots', ['ad_account_id' => $accountId]);
        $this->assertDatabaseMissing('temporary_audit_windows', ['ad_account_id' => $accountId]);
        $this->assertDatabaseMissing('temporary_audit_requests', ['ad_account_id' => $accountId]);
        $this->assertDatabaseHas('platform_connections', ['id' => $connection->id]);
        $this->rpc($token, 'tools/call', ['name' => 'get_audit_overview', 'arguments' => $arguments])->assertJsonPath('result.isError', true);
    }

    public function test_gemini_estimate_does_not_infer_and_execution_requires_confirmation_once(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"hook":"Opening scene"}']]]]], 'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 100]])]);
        \Illuminate\Support\Facades\Queue::fake();
        config(['ad_library_audit.providers.gemini.api_key' => 'test-key']);
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Video', 'slug' => 'video']);
        $account = $this->account($client, 'google', '123');
        $campaign = Campaign::create(['ad_account_id' => $account->id, 'external_id' => 'c1', 'name' => 'Campaign', 'status' => 'ACTIVE']);
        $group = \App\Models\AdGroup::create(['campaign_id' => $campaign->id, 'external_id' => 'g1', 'name' => 'Group', 'status' => 'ACTIVE']);
        $ad = \App\Models\Ad::create(['ad_group_id' => $group->id, 'external_id' => 'a1', 'name' => 'Video', 'status' => 'ACTIVE', 'creative' => ['media' => [['type' => 'youtube_video', 'provider_url' => 'https://www.youtube.com/watch?v=abcdefghijk']]]]);
        \App\Models\AiModel::updateOrCreate(['provider' => 'gemini', 'model' => 'gemini-2.5-flash'], ['label' => 'Flash', 'capabilities' => ['video'], 'enabled' => true, 'is_default' => true, 'input_price' => 0.3, 'output_price' => 2.5]);
        $token = $this->authorizeUser($user);
        $estimate = $this->rpc($token, 'tools/call', ['name' => 'estimate_gemini_creative_analysis', 'arguments' => ['account_id' => $account->id, 'items' => [['ad_id' => $ad->id, 'media_index' => 0]]]])->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.requires_confirmation', true);
        $quote = $estimate->json('result.structuredContent.quote_id');
        Http::assertNothingSent();
        $this->rpc($token, 'tools/call', ['name' => 'run_gemini_creative_analysis', 'arguments' => ['quote_id' => $quote, 'confirmed' => false]])->assertJsonPath('result.isError', true);
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $run = ['name' => 'run_gemini_creative_analysis', 'arguments' => ['quote_id' => $quote, 'confirmed' => true]];
        $this->rpc($token, 'tools/call', $run)->assertJsonPath('result.structuredContent.runs.0.status', 'pending');
        $this->rpc($token, 'tools/call', $run)->assertJsonPath('result.structuredContent.runs.0.status', 'pending');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunMcpCreativeAnalysisJob::class, 1);
        $this->assertDatabaseCount('mcp_creative_runs', 1);
        Http::assertNothingSent();
        $runId = \Illuminate\Support\Facades\DB::table('mcp_creative_runs')->value('id');
        app(\App\Services\AuditMcp\GeminiCreativeAudit::class)->run($runId);
        $this->rpc($token, 'tools/call', ['name' => 'get_gemini_creative_analysis', 'arguments' => ['quote_id' => $quote]])->assertJsonPath('result.structuredContent.runs.0.status', 'complete')->assertJsonPath('result.structuredContent.runs.0.result.findings.hook', 'Opening scene');
        $this->assertDatabaseCount('mcp_creative_ai_usage', 1);
    }

    public function test_creative_media_returns_actual_images_and_enforces_account_scope(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Images', 'slug' => 'images']);
        $account = $this->account($client, 'meta', '123');
        $other = $this->account($client, 'meta', '456');
        $campaign = Campaign::create(['ad_account_id' => $account->id, 'external_id' => 'c1', 'name' => 'Campaign', 'status' => 'ACTIVE']);
        $group = \App\Models\AdGroup::create(['campaign_id' => $campaign->id, 'external_id' => 'g1', 'name' => 'Group', 'status' => 'ACTIVE']);
        $url = 'https://scontent.example.fbcdn.net/creative.png';
        $ad = \App\Models\Ad::create(['ad_group_id' => $group->id, 'external_id' => 'a1', 'name' => 'Static', 'status' => 'ACTIVE', 'creative' => ['media' => [['type' => 'image', 'source_url' => $url]]]]);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1cAAAAASUVORK5CYII=';
        $this->mock(\App\Services\AdLibraryAudit\SafePublicUrl::class)->shouldReceive('assert')->once()->with($url)->andReturn($url);
        Http::fake([$url => Http::response(base64_decode($png), 200, ['Content-Type' => 'image/png'])]);
        $token = $this->authorizeUser($user);
        $args = ['account_id' => $account->id, 'ad_id' => $ad->id, 'media_indexes' => [0]];
        $this->rpc($token, 'tools/call', ['name' => 'get_creative_media', 'arguments' => $args])->assertJsonPath('result.structuredContent.assets.0.status', 'actual_image')->assertJsonPath('result.content.2.type', 'image')->assertJsonPath('result.content.2.data', $png);
        $args['account_id'] = $other->id;
        $this->rpc($token, 'tools/call', ['name' => 'get_creative_media', 'arguments' => $args])->assertJsonPath('result.isError', true);
        Http::assertSentCount(1);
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

    private function authorizeUser(User $user, string $redirect = self::REDIRECT, string $state = 'my-state'): string
    {
        $this->actingAs($user);
        $verifier = str_repeat('v', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $params = ['client_id' => 'chatgpt-test', 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => 'audit:read', 'state' => $state, 'resource' => 'https://sharkads.example/mcp', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'];
        $this->get('/mcp/oauth/authorize?'.http_build_query($params))->assertRedirect('/mcp/oauth/consent');
        $this->get('/mcp/oauth/consent')->assertOk();
        $approval = $this->post('/mcp/oauth/consent', ['decision' => 'allow'])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $returned);
        $this->assertSame($redirect, explode('?', $approval->headers->get('Location'), 2)[0]);
        $this->assertSame($state, $returned['state']);
        $this->assertSame('https://sharkads.example', $returned['iss']);
        $exchange = ['grant_type' => 'authorization_code', 'client_id' => 'chatgpt-test', 'client_secret' => 'test-secret', 'resource' => 'https://sharkads.example/mcp', 'redirect_uri' => $redirect, 'code' => $returned['code'], 'code_verifier' => $verifier];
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
