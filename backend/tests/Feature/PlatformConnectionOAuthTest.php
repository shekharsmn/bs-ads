<?php

namespace Tests\Feature;

use App\Models\AnalyticsConnection;
use App\Models\Client;
use App\Models\PlatformConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlatformConnectionOAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_google_oauth_creates_an_encrypted_operational_connection(): void
    {
        config()->set('google_ads.developer_token', 'developer-token');
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        config()->set('google_ads.oauth_redirect_uri', 'http://frontend.test/api/oauth/google/callback');
        config()->set('services.google_workspace.frontend_url', 'http://frontend.test');
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['refresh_token' => 'refresh-secret']),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);

        $redirect = $this->actingAs($admin)->get('/api/connections/google/redirect?scope=agency&name=Agency%20MCC')->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->get('/api/oauth/google/callback?state='.$query['state'].'&code=oauth-code')
            ->assertRedirectContains('http://frontend.test/connections?connected=google&connection_id=');

        $connection = PlatformConnection::firstOrFail();
        $this->assertSame('Agency MCC', $connection->name);
        $this->assertSame('refresh-secret', $connection->credentials['refresh_token']);
        $this->assertStringNotContainsString('refresh-secret', $connection->getRawOriginal('credentials'));
    }

    public function test_non_admin_cannot_start_an_operational_google_connection(): void
    {
        $viewer = User::factory()->create(['role' => 'viewer']);

        $this->actingAs($viewer)->get('/api/connections/google/redirect?scope=agency')->assertForbidden();
    }

    public function test_google_oauth_reconnect_updates_the_existing_connection(): void
    {
        config()->set('google_ads.developer_token', 'developer-token');
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        config()->set('google_ads.oauth_redirect_uri', 'http://frontend.test/api/oauth/google/callback');
        config()->set('services.google_workspace.frontend_url', 'http://frontend.test');
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['refresh_token' => 'new-refresh-secret'])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $connection = PlatformConnection::create([
            'platform' => 'google', 'name' => 'Agency MCC', 'scope' => 'agency',
            'credentials' => ['refresh_token' => 'old-refresh-secret'], 'status' => 'error', 'last_error' => 'Expired',
        ]);

        $redirect = $this->actingAs($admin)->get('/api/connections/google/redirect?scope=agency&connection_id='.$connection->id)->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->get('/api/oauth/google/callback?state='.$query['state'].'&code=oauth-code')
            ->assertRedirectContains('connection_id='.$connection->id);

        $this->assertSame(1, PlatformConnection::count());
        $connection->refresh();
        $this->assertSame('new-refresh-secret', $connection->credentials['refresh_token']);
        $this->assertSame('pending', $connection->status->value);
        $this->assertNull($connection->last_error);
    }

    public function test_google_oauth_failure_redirect_does_not_expose_provider_response_content(): void
    {
        config()->set('google_ads.developer_token', 'developer-token');
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        config()->set('google_ads.oauth_redirect_uri', 'http://frontend.test/api/oauth/google/callback');
        config()->set('services.google_workspace.frontend_url', 'http://frontend.test');
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response('provider-secret-detail', 500)]);
        $admin = User::factory()->create(['role' => 'admin']);
        $redirect = $this->actingAs($admin)->get('/api/connections/google/redirect?scope=agency')->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);

        $response = $this->get('/api/oauth/google/callback?state='.$query['state'].'&code=oauth-code')->assertRedirect();
        $location = (string) $response->headers->get('Location');

        $this->assertStringContainsString('Reference%3A', $location);
        $this->assertStringNotContainsString('provider-secret-detail', $location);
    }

    public function test_analytics_oauth_explains_when_the_admin_api_is_disabled(): void
    {
        config()->set('google_ads.developer_token', 'developer-token');
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        config()->set('google_ads.oauth_redirect_uri', 'http://frontend.test/api/oauth/google/callback');
        config()->set('services.google_workspace.frontend_url', 'http://frontend.test');
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response([
                'refresh_token' => 'refresh-secret', 'access_token' => 'access-secret',
            ]),
            'https://analyticsadmin.googleapis.com/*' => Http::response(['error' => [
                'code' => 403,
                'status' => 'PERMISSION_DENIED',
                'message' => 'Google Analytics Admin API has not been used in project 123 before or it is disabled.',
                'details' => [['reason' => 'SERVICE_DISABLED']],
            ]], 403),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Acme', 'slug' => 'acme-analytics-oauth']);

        $redirect = $this->actingAs($admin)->get('/api/analytics-connections/google/redirect?client_id='.$client->id)->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('https://www.googleapis.com/auth/analytics.readonly', $query['scope']);

        $response = $this->get('/api/oauth/google/callback?state='.$query['state'].'&code=oauth-code')->assertRedirect();
        $location = urldecode((string) $response->headers->get('Location'));

        $this->assertStringContainsString('Enable the Google Analytics Admin API', $location);
        $this->assertStringContainsString('Reference:', $location);
        $this->assertStringNotContainsString('project 123', $location);
    }

    public function test_existing_analytics_authorization_discovers_more_properties_without_oauth(): void
    {
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'access-secret']),
            'https://analyticsadmin.googleapis.com/*' => Http::response(['accountSummaries' => [[
                'displayName' => 'Acme Analytics',
                'propertySummaries' => [
                    ['property' => 'properties/1001', 'displayName' => 'Main Store'],
                    ['property' => 'properties/1002', 'displayName' => 'Outlet Store'],
                ],
            ]]]),
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Acme', 'slug' => 'acme-existing-analytics']);
        AnalyticsConnection::create([
            'client_id' => $client->id, 'name' => 'Main Store GA4', 'property_id' => '1001',
            'credentials' => ['refresh_token' => 'saved-refresh-secret'], 'status' => 'healthy',
        ]);

        $this->actingAs($admin)->postJson('/api/analytics-connections/property-setup', ['client_id' => $client->id])
            ->assertOk()
            ->assertJsonPath('properties.1.property_id', '1002');

        Http::assertSentCount(2);
    }

    public function test_analytics_reconnect_refreshes_every_property_for_the_client(): void
    {
        config()->set('google_ads.developer_token', 'developer-token');
        config()->set('google_ads.client_id', 'client-id');
        config()->set('google_ads.client_secret', 'client-secret');
        config()->set('google_ads.oauth_redirect_uri', 'http://frontend.test/api/oauth/google/callback');
        config()->set('services.google_workspace.frontend_url', 'http://frontend.test');
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'refresh_token' => 'replacement-refresh-secret', 'access_token' => 'access-secret',
        ])]);
        $admin = User::factory()->create(['role' => 'admin']);
        $client = Client::create(['name' => 'Acme', 'slug' => 'acme-analytics-reconnect']);
        $first = AnalyticsConnection::create([
            'client_id' => $client->id, 'name' => 'Main', 'property_id' => '1001',
            'credentials' => ['refresh_token' => 'old-secret'], 'status' => 'error',
        ]);
        $second = AnalyticsConnection::create([
            'client_id' => $client->id, 'name' => 'Outlet', 'property_id' => '1002',
            'credentials' => ['refresh_token' => 'old-secret'], 'status' => 'healthy',
        ]);

        $redirect = $this->actingAs($admin)->get('/api/analytics-connections/google/redirect?client_id='.$client->id.'&connection_id='.$first->id)->assertRedirect();
        parse_str((string) parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get('/api/oauth/google/callback?state='.$query['state'].'&code=oauth-code')
            ->assertRedirectContains('connected=analytics_reconnected');

        $this->assertSame('replacement-refresh-secret', $first->fresh()->credentials['refresh_token']);
        $this->assertSame('replacement-refresh-secret', $second->fresh()->credentials['refresh_token']);
    }
}
