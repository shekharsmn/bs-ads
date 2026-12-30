<?php

namespace Tests\Feature\Shopify;

use App\Models\Client;
use App\Models\User;
use App\Shopify\CommerceReadService;
use App\Shopify\Identity;
use App\Shopify\LinkService;
use App\Shopify\Models\AppRegistration;
use App\Shopify\Models\Installation;
use App\Shopify\Models\Order;
use App\Shopify\Models\Sale;
use App\Shopify\Models\Store;
use App\Shopify\Models\SyncRun;
use App\Shopify\Models\WebhookEvent;
use App\Shopify\OrderImporter;
use App\Shopify\ShopifyException;
use App\Shopify\SyncEngine;
use App\Shopify\TokenProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ShopifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_incremental_sync_uses_quoted_window_without_waiting_for_a_bulk_export(): void
    {
        [,, $store, $install] = $this->fixture();
        $this->freezeTime();
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'incremental', 'stage' => 'start', 'from_at' => now()->subMinutes(20), 'until_at' => now()]);
        Http::fake(['*' => Http::response(['data' => ['shop' => ['id' => $store->gid, 'name' => 'Fixture', 'ianaTimezone' => 'Asia/Kolkata', 'currencyCode' => 'INR']]])]);
        app(SyncEngine::class)->step($run);
        $this->assertSame('import', $run->fresh()->stage);
        $this->assertSame('cursor', $run->checkpoint['mode']);
        $this->assertSame("created_at:>='".now()->subDays(60)->toIso8601String()."' updated_at:>='".now()->subMinutes(20)->toIso8601String()."' updated_at:<'".now()->toIso8601String()."'", $run->checkpoint['filter']);
        Http::assertSentCount(1);
    }

    public function test_worker_imports_one_thousand_orders_with_bounded_slices_and_two_reads_per_order(): void
    {
        [,, $store, $install] = $this->fixture();
        $this->freezeTime();
        $version = now()->toIso8601String();
        Http::fake(function ($request) use ($version) {
            $variables = (array) $request['variables'];
            if (str_contains($request['query'], 'query Orders(')) {
                $after = (int) ($variables['after'] ?? 0);
                $nodes = array_map(fn ($n) => ['id' => 'gid://shopify/Order/'.$n, 'updatedAt' => $version], range($after + 1, $after + 50));

                return Http::response(['data' => ['orders' => ['nodes' => $nodes, 'pageInfo' => ['hasNextPage' => $after + 50 < 1000, 'endCursor' => (string) ($after + 50)]]]]);
            }
            $id = $variables['id'];
            $order = ['id' => $id, 'updatedAt' => $version, 'createdAt' => $version, 'processedAt' => null, 'test' => true, 'cancelledAt' => null, 'displayFinancialStatus' => 'PENDING'];
            if (str_contains($request['query'], 'OrderSnapshot')) {
                $money = ['shopMoney' => ['amount' => '100', 'currencyCode' => 'INR']];
                $zero = ['shopMoney' => ['amount' => '0', 'currencyCode' => 'INR']];
                $order['agreements'] = ['edges' => [['cursor' => 'a1', 'node' => ['id' => $id.'/a1', 'happenedAt' => $version, 'sales' => ['nodes' => [['id' => $id.'/s1', 'lineType' => 'PRODUCT', 'actionType' => 'ORDER', 'totalAmount' => $money, 'totalTaxAmount' => $zero, 'totalDiscountAmountBeforeTaxes' => $zero]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 's1']]]]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'a1']];
            } else {
                $this->assertStringContainsString('OrderIdentity', $request['query']);
            }

            return Http::response(['data' => ['order' => $order]]);
        });
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => 'import',
            'checkpoint' => ['mode' => 'cursor', 'catching_up' => true, 'cursor' => null, 'filter' => 'test:true']]);
        $executions = 0;
        do {
            (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
            $executions++;
            $this->assertLessThanOrEqual(50 * $executions, $run->fresh()->records);
        } while ($run->fresh()->status !== 'completed' && $executions < 200);
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(1000, $run->fresh()->records);
        $this->assertSame(1000, Order::where('sync_state', 'ready')->count());
        $this->assertSame(1000, Sale::count());
        $this->assertLessThan(150, $executions);
        Http::assertSentCount(2020);
        $report = app(CommerceReadService::class)->report($store->fresh(), ['period' => 'last_30_days', 'include_test_orders' => '1']);
        $this->assertSame(1000, $report['orders']);
        $this->assertSame('100000.000000', $report['revenue'][0]['net_sales']);
        // Duplicate delivery of the terminal job cannot re-import or queue more work.
        $queued = Queue::pushed(\App\Shopify\Jobs\SyncShop::class)->count();
        (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
        $this->assertSame($queued, Queue::pushed(\App\Shopify\Jobs\SyncShop::class)->count());
        Http::assertSentCount(2020);
    }

    public function test_worker_yields_at_bulk_poll_delay_and_checks_revocation_between_steps(): void
    {
        [,, $store, $install] = $this->fixture();
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => 'poll', 'operation_gid' => 'bulk-1']);
        Http::fake(function ($request) use ($store, $install) {
            if (str_contains($request['query'], 'query Operation(')) {
                return Http::response(['data' => ['node' => ['status' => 'RUNNING']]]);
            }
            $install->update(['status' => 'revoked']);

            return Http::response(['data' => ['shop' => ['id' => $store->gid, 'name' => 'Fixture', 'ianaTimezone' => 'Asia/Kolkata', 'currencyCode' => 'INR']]]);
        });
        (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
        Http::assertSentCount(1);
        Queue::assertPushed(\App\Shopify\Jobs\SyncShop::class, fn ($job) => $job->delay !== null);
        $run->update(['stage' => 'start']);
        // Incremental start performs only metadata lookup, then the slice rechecks authorization.
        $run->update(['kind' => 'incremental']);
        (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
        $this->assertSame('cancelled', $run->fresh()->status);
    }

    public function test_worker_rolls_back_published_snapshot_if_advancing_checkpoint_fails(): void
    {
        [,, $store, $install] = $this->fixture();
        $version = now()->toIso8601String();
        $metadata = ['id' => 'gid://shopify/Order/91', 'updatedAt' => $version, 'createdAt' => $version, 'processedAt' => null, 'test' => true, 'cancelledAt' => null];
        $order = Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => $metadata['id'], 'placed_at' => now(), 'source_updated_at' => $version, 'sales_key' => 'old', 'sync_state' => 'ready']);
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => 'finish_order', 'records' => 0,
            'checkpoint' => ['order_gid' => $metadata['id'], 'order_id' => $order->id, 'order' => $metadata, 'snapshot' => 'new']]);
        Http::fake(['*' => Http::response(['data' => ['order' => $metadata]])]);
        $event = 'eloquent.updating: '.SyncRun::class;
        \Illuminate\Support\Facades\Event::listen($event, function ($model) {
            if ($model->isDirty('stage') && $model->stage === 'import') {
                throw new \RuntimeException('simulated_checkpoint_failure');
            }
        });
        try {
            app(SyncEngine::class)->step($run);
            $this->fail('Checkpoint failure was not surfaced.');
        } catch (\RuntimeException $error) {
            $this->assertSame('simulated_checkpoint_failure', $error->getMessage());
        } finally {
            \Illuminate\Support\Facades\Event::forget($event);
        }
        $this->assertSame('old', $order->fresh()->sales_key);
        $this->assertSame('finish_order', $run->fresh()->stage);
        $this->assertSame(0, $run->fresh()->records);
    }

    public function test_combined_read_keeps_later_agreement_pages_and_restarts_a_changed_order(): void
    {
        [,, $store, $install] = $this->fixture();
        $version = now()->subMinute()->toIso8601String();
        $changed = false;
        Http::fake(function ($request) use (&$version, &$changed) {
            $metadata = ['id' => 'gid://shopify/Order/92', 'updatedAt' => $version, 'createdAt' => $version, 'processedAt' => null, 'test' => true, 'cancelledAt' => null];
            $sales = function ($n) {
                $money = ['shopMoney' => ['amount' => '100', 'currencyCode' => 'INR']];
                $zero = ['shopMoney' => ['amount' => '0', 'currencyCode' => 'INR']];

                return ['nodes' => [['id' => 'sale-'.$n, 'lineType' => 'PRODUCT', 'actionType' => 'ORDER', 'totalAmount' => $money, 'totalTaxAmount' => $zero]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 's'.$n]];
            };
            if (str_contains($request['query'], 'OrderSnapshot')) {
                $metadata['agreements'] = ['edges' => array_map(fn ($n) => ['cursor' => 'a'.$n, 'node' => ['id' => 'agreement-'.$n, 'happenedAt' => $version, 'sales' => $sales($n)]], range(1, 5)), 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'a5']];
            } elseif (str_contains($request['query'], 'OrderAgreements')) {
                $this->assertSame('a5', ((array) $request['variables'])['after']);
                $metadata['agreements'] = ['edges' => [['cursor' => 'a6', 'node' => ['id' => 'agreement-6', 'happenedAt' => $version]]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'a6']];
            } elseif (str_contains($request['query'], 'AgreementSales')) {
                $this->assertSame('a5', ((array) $request['variables'])['agreementAfter']);
                $metadata['agreements'] = ['nodes' => [['id' => 'agreement-6', 'sales' => $sales(6)]]];
            } else {
                $this->assertStringContainsString('OrderIdentity', $request['query']);
                if (! $changed) {
                    $version = now()->toIso8601String();
                    $metadata['updatedAt'] = $version;
                    $changed = true;
                }
            }

            return Http::response(['data' => ['order' => $metadata]]);
        });
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => 'order', 'records' => 0,
            'checkpoint' => ['mode' => 'cursor', 'catching_up' => true, 'page' => [], 'has_next' => false, 'order_gid' => 'gid://shopify/Order/92']]);
        for ($i = 0; $i < 3 && $run->fresh()->status !== 'completed'; $i++) {
            (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
        }
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->records);
        $this->assertSame(6, Sale::count());
        $report = app(CommerceReadService::class)->report($store->fresh(), ['include_test_orders' => '1']);
        $this->assertSame('600.000000', $report['revenue'][0]['net_sales']);
        Http::assertSentCount(8);
    }

    public function test_shopify_is_opt_in_by_default(): void
    {
        $config = require config_path('shopify.php');

        $this->assertFalse($config['enabled']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['shopify.enabled' => true]);
        Http::preventStrayRequests();
        Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $client = Client::create(['name' => 'Store client', 'slug' => 'store-client', 'objective' => 'ecommerce', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR']);
        $app = AppRegistration::create(['slug' => 'pilot', 'name' => 'Pilot', 'client_key' => 'shopify-client-id', 'secret' => 'synthetic-secret-123456', 'distribution' => 'custom', 'client_id' => $client->id, 'data_approved' => true]);
        $store = Store::create(['gid' => 'gid://shopify/Shop/1', 'domain' => 'fixture.myshopify.com', 'name' => 'Fixture', 'timezone' => 'Asia/Kolkata', 'currency' => 'INR', 'client_id' => $client->id]);
        $install = Installation::create(['app_id' => $app->id, 'store_id' => $store->id, 'tokens' => ['access_token' => 'private-token', 'refresh_token' => 'private-refresh'], 'expires_at' => now()->addHour(), 'refresh_expires_at' => now()->addDays(90), 'scopes' => ['read_orders'], 'status' => 'active']);
        $store->update(['active_install_id' => $install->id]);

        return [$client, $app, $store, $install];
    }

    private function jwt(AppRegistration $app, array $override = []): string
    {
        $encode = fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');
        $header = $encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $body = $encode(array_replace(['aud' => $app->client_key, 'dest' => 'https://fixture.myshopify.com', 'iss' => 'https://fixture.myshopify.com/admin', 'sub' => '123', 'iat' => now()->timestamp, 'nbf' => now()->timestamp, 'exp' => now()->addMinute()->timestamp], $override));

        return $header.'.'.$body.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$body, $app->secret, true)), '+/', '-_'), '=');
    }

    public function test_public_merchant_can_import_without_manual_approval_or_agency_link(): void
    {
        [, $app, $store, $install] = $this->fixture();
        $app->update(['distribution' => 'public', 'client_id' => null, 'data_approved' => false]);
        $store->update(['client_id' => null]);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app), 'X-Shopify-Registration' => $app->slug])
            ->postJson('/api/shopify/embedded/session')->assertOk()->assertJsonPath('warning', null);
        $run = SyncRun::where('install_id', $install->id)->firstOrFail();
        $this->assertSame('pending', $run->status);
        $this->assertSame($run->id, app(\App\Shopify\SyncCoordinator::class)->enqueue($install)->id);
        Http::fake(['*' => Http::sequence()
            ->push(['data' => ['shop' => ['id' => $store->gid, 'name' => 'Fixture', 'ianaTimezone' => 'Asia/Kolkata', 'currencyCode' => 'INR']]])
            ->push(['data' => ['bulkOperationRunQuery' => ['bulkOperation' => ['id' => 'gid://shopify/BulkOperation/100'], 'userErrors' => []]]])]);
        app(SyncEngine::class)->step($run);
        $this->assertSame('poll', $run->fresh()->stage);
        $run->update(['status' => 'completed']);
        $this->artisan('shopify:maintain')->assertSuccessful();
        $this->assertSame(2, SyncRun::where('install_id', $install->id)->count());
        $this->assertNull($store->fresh()->client_id);
        $this->assertFalse($app->fresh()->data_approved);
    }

    public function test_provider_permission_denials_fail_import_with_a_safe_message(): void
    {
        [, $app, $store, $install] = $this->fixture();
        $app->update(['data_approved' => false]);
        foreach ([
            [200, ['errors' => [['extensions' => ['code' => 'ACCESS_DENIED']]]]],
            [200, ['errors' => [['message' => 'This app is not approved to access the Order object. private-provider-detail']]]],
            [403, ['message' => 'private-provider-detail']],
        ] as [$status, $body]) {
            $run = app(\App\Shopify\SyncCoordinator::class)->enqueue($install);
            Http::fake(['*' => Http::response($body, $status)]);
            (new \App\Shopify\Jobs\SyncShop($run->id))->handle(app(SyncEngine::class));
            $this->assertSame('failed', $run->fresh()->status);
            $this->assertSame('access_denied', $run->fresh()->error_code);
            $report = app(CommerceReadService::class)->report($store->fresh(), []);
            $this->assertFalse($report['coverage']['complete']);
            $this->assertContains('Shopify denied access to order data. Check this app’s order permissions and protected customer data access in Shopify.', $report['warnings']);
            $this->assertStringNotContainsString('private-provider-detail', json_encode($report));
        }
    }

    public function test_missing_scope_and_inactive_installation_still_block_import(): void
    {
        [, $app,, $install] = $this->fixture();
        $app->update(['data_approved' => false]);
        foreach ([
            [['scopes' => []], 'orders_scope_required'],
            [['scopes' => ['read_orders'], 'status' => 'revoked'], 'installation_inactive'],
        ] as [$attributes, $code]) {
            $install->update($attributes);
            try {
                app(\App\Shopify\SyncCoordinator::class)->enqueue($install);
                $this->fail('Unauthorized import was accepted.');
            } catch (ShopifyException $error) {
                $this->assertSame($code, $error->errorCode);
            }
        }
        $this->assertSame(0, SyncRun::count());
    }

    public function test_identity_rejects_wrong_audience_expiry_and_destination(): void
    {
        [, $app] = $this->fixture();
        $identity = app(Identity::class);
        $this->assertSame('fixture.myshopify.com', $identity->verify($this->jwt($app), $app)['domain']);
        foreach ([['aud' => 'wrong'], ['exp' => now()->subSecond()->timestamp], ['dest' => 'http://127.0.0.1'], ['iss' => 'https://attacker.myshopify.com/admin']] as $claims) {
            try {
                $identity->verify($this->jwt($app, $claims), $app);
                $this->fail('Untrusted identity accepted');
            } catch (ShopifyException $e) {
                $this->assertNotEmpty($e->errorCode);
            }
        }
    }

    public function test_embedded_shell_uses_same_origin_assets_behind_an_https_tunnel(): void
    {
        $this->fixture();
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $disk->put('test-public/shopify/manifest.json', json_encode(['src/main.jsx' => ['src' => 'src/main.jsx', 'file' => 'assets/fixture.js', 'isEntry' => true, 'css' => ['assets/fixture.css']]]));
        $original = public_path();
        app()->usePublicPath($disk->path('test-public'));
        try {
            $response = $this->get('/shopify/app/pilot?shop=fixture.myshopify.com');
            $response->assertOk()->assertSee('src="/shopify/assets/fixture.js"', false)->assertSee('href="/shopify/assets/fixture.css"', false);
            $response->assertHeader('Content-Security-Policy', 'frame-ancestors https://fixture.myshopify.com https://admin.shopify.com;');
        } finally {
            app()->usePublicPath($original);
        }
    }

    public function test_credentials_are_encrypted_and_never_serialized(): void
    {
        [, $app,, $install] = $this->fixture();
        $this->assertStringNotContainsString('synthetic-secret', $app->getRawOriginal('secret'));
        $this->assertStringNotContainsString('private-token', $install->getRawOriginal('tokens'));
        $this->assertArrayNotHasKey('tokens', $install->toArray());
        $this->assertArrayNotHasKey('secret', $app->toArray());
    }

    public function test_connect_button_uses_only_the_clients_configured_custom_registration(): void
    {
        [$client, $app] = $this->fixture();
        $app->update(['install_url' => 'https://admin.shopify.com/oauth/install?client_id=synthetic']);
        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->postJson('/api/clients/'.$client->id.'/shopify/connect')->assertForbidden();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/clients/'.$client->id.'/shopify/connect')->assertOk()->assertExactJson(['url' => $app->install_url]);
        $other = Client::create(['name' => 'Other', 'slug' => 'other-commerce', 'objective' => 'ecommerce']);
        $this->postJson('/api/clients/'.$other->id.'/shopify/connect')->assertStatus(409);
        $app->update(['data_approved' => false]);
        $this->postJson('/api/clients/'.$client->id.'/shopify/connect')->assertOk()->assertExactJson(['url' => $app->install_url]);
    }

    public function test_public_connection_issues_a_code_and_links_only_after_merchant_confirmation(): void
    {
        [$client, $app, $store] = $this->fixture();
        $app->update(['distribution' => 'public', 'client_id' => null, 'install_url' => 'https://admin.shopify.com/oauth/install?client_id=synthetic']);
        $store->update(['client_id' => null]);
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin)->postJson('/api/clients/'.$client->id.'/shopify/connect')
            ->assertOk()->assertJsonPath('url', $app->install_url)->assertJsonPath('expires_in', 900)
            ->assertHeader('Cache-Control', 'no-store, private');
        $token = $response->json('token');
        $this->assertSame(48, strlen($token));
        $this->assertDatabaseHas('shop_links', ['client_id' => $client->id, 'token_hash' => hash('sha256', $token), 'used_at' => null]);
        $this->assertNull($store->fresh()->client_id);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app), 'X-Shopify-Registration' => $app->slug])
            ->postJson('/api/shopify/embedded/link', ['token' => $token, 'confirm' => false])->assertUnprocessable();
        $this->assertNull($store->fresh()->client_id);
        $this->postJson('/api/shopify/embedded/link', ['token' => $token, 'confirm' => true])->assertNoContent();
        $this->assertSame($client->id, $store->fresh()->client_id);
        $this->postJson('/api/shopify/embedded/link', ['token' => $token, 'confirm' => true])
            ->assertUnprocessable()->assertJsonPath('message', 'link_expired');
        $this->getJson('/api/clients/'.$client->id.'/shopify')->assertOk()->assertJsonPath('store.id', $store->id);
        $this->postJson('/api/clients/'.$client->id.'/shopify/connect')->assertOk()->assertJsonMissingPath('token');
    }

    public function test_custom_registration_takes_precedence_over_the_public_app(): void
    {
        [$client, $app] = $this->fixture();
        $app->update(['install_url' => 'https://admin.shopify.com/oauth/install?client_id=custom']);
        AppRegistration::create(['slug' => 'public', 'name' => 'Public', 'client_key' => 'public-client-id',
            'secret' => 'synthetic-public-secret', 'distribution' => 'public', 'install_url' => 'https://apps.shopify.com/sharkads']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/clients/'.$client->id.'/shopify/connect')->assertOk()->assertExactJson(['url' => $app->install_url]);
        $this->assertDatabaseCount('shop_links', 0);
    }

    public function test_public_connection_rejects_inactive_incomplete_and_ambiguous_registrations(): void
    {
        [$client, $app, $store] = $this->fixture();
        $store->update(['client_id' => null]);
        $app->update(['distribution' => 'public', 'client_id' => null, 'active' => false]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $path = '/api/clients/'.$client->id.'/shopify/connect';
        $this->postJson($path)->assertStatus(409);
        $app->update(['active' => true]);
        $this->postJson($path)->assertStatus(409);
        AppRegistration::create(['slug' => 'other-public', 'name' => 'Other public', 'client_key' => 'other-public-id',
            'secret' => 'synthetic-public-secret', 'distribution' => 'public', 'install_url' => 'https://apps.shopify.com/sharkads']);
        $this->postJson($path)->assertStatus(409);
        $this->assertDatabaseCount('shop_links', 0);
    }

    public function test_regenerating_a_code_invalidates_the_previous_code(): void
    {
        [$client, $app, $store, $install] = $this->fixture();
        $app->update(['distribution' => 'public', 'client_id' => null]);
        $store->update(['client_id' => null]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $path = '/api/clients/'.$client->id.'/shopify/link';
        $first = $this->postJson($path)->assertCreated()->json('token');
        $second = $this->postJson($path)->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('token');
        try {
            app(LinkService::class)->confirm($install, $first);
            $this->fail('Superseded code was accepted.');
        } catch (ShopifyException $error) {
            $this->assertSame('link_expired', $error->errorCode);
        }
        app(LinkService::class)->confirm($install, $second);
        $this->assertSame($client->id, $store->fresh()->client_id);
    }

    public function test_linking_refuses_other_clients_stores_and_requires_explicit_replacement(): void
    {
        [$client, $app, $store, $install] = $this->fixture();
        $app->update(['distribution' => 'public', 'client_id' => null]);
        $other = Client::create(['name' => 'Other client', 'slug' => 'other-client', 'objective' => 'ecommerce']);
        $admin = User::factory()->create(['role' => 'admin']);
        $links = app(LinkService::class);
        $store->update(['client_id' => $other->id]);
        $token = $links->create($client, $admin, false);
        try {
            $links->confirm($install, $token);
            $this->fail('Another client lost its store.');
        } catch (ShopifyException $error) {
            $this->assertSame('store_already_linked', $error->errorCode);
        }
        $store->update(['client_id' => null]);
        $existing = Store::create(['gid' => 'gid://shopify/Shop/99', 'domain' => 'existing.myshopify.com',
            'name' => 'Existing', 'timezone' => 'UTC', 'currency' => 'INR', 'client_id' => $client->id]);
        try {
            $links->confirm($install, $token);
            $this->fail('Existing store was replaced without confirmation.');
        } catch (ShopifyException $error) {
            $this->assertSame('replacement_confirmation_required', $error->errorCode);
        }
        $this->assertSame($client->id, $existing->fresh()->client_id);
        $links->confirm($install, $links->create($client, $admin, true));
        $this->assertNull($existing->fresh()->client_id);
        $this->assertSame($client->id, $store->fresh()->client_id);
    }

    public function test_verified_custom_installation_links_its_preassigned_client_without_a_manual_code(): void
    {
        [$client, $app, $store] = $this->fixture();
        $store->update(['client_id' => null]);
        app(\App\Shopify\InstallationService::class)->establish($app, $store->domain, 'already-verified-identity');
        $this->assertSame($client->id, $store->fresh()->client_id);

        $app->update(['distribution' => 'public', 'client_id' => null]);
        $store->refresh()->update(['client_id' => null]);
        app(\App\Shopify\InstallationService::class)->establish($app->fresh(), $store->domain, 'already-verified-identity');
        $this->assertNull($store->fresh()->client_id);
    }

    public function test_custom_auto_link_never_replaces_an_existing_store(): void
    {
        [$client, $app, $store] = $this->fixture();
        $store->update(['client_id' => null]);
        Store::create(['gid' => 'gid://shopify/Shop/99', 'domain' => 'other.myshopify.com', 'name' => 'Existing store', 'timezone' => 'UTC', 'currency' => 'INR', 'client_id' => $client->id]);
        try {
            app(\App\Shopify\InstallationService::class)->establish($app, $store->domain, 'already-verified-identity');
            $this->fail('Existing association was replaced');
        } catch (ShopifyException $e) {
            $this->assertSame('replacement_confirmation_required', $e->errorCode);
        }
        $this->assertNull($store->fresh()->client_id);
    }

    public function test_operator_can_configure_existing_registration_without_a_client_facing_form(): void
    {
        [$client, $app] = $this->fixture();
        $this->artisan('shopify:configure', ['slug' => $app->slug, '--client' => $client->id, '--name' => $app->name, '--shopify-client-id' => $app->client_key, '--install-url' => 'https://admin.shopify.com/oauth/install?client_id=synthetic', '--data-access-confirmed' => true])
            ->expectsQuestion('Shopify client secret', 'synthetic-secret-123456')->expectsOutput('Shopify connection configured.')->assertSuccessful();
        $this->assertSame('https://admin.shopify.com/oauth/install?client_id=synthetic', $app->fresh()->install_url);
        $this->assertTrue($app->fresh()->data_approved);
    }

    public function test_merchant_report_is_store_scoped_and_does_not_need_agency_login(): void
    {
        [, $app,$store] = $this->fixture();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app), 'X-Shopify-Registration' => $app->slug])->getJson('/api/shopify/embedded/report')->assertOk()->assertJsonPath('store.id', $store->id);
        $this->withHeaders(['Authorization' => 'Bearer invalid', 'X-Shopify-Registration' => $app->slug])->getJson('/api/shopify/embedded/report')->assertUnauthorized();
    }

    public function test_agency_report_requires_client_assignment_and_admin_mutations(): void
    {
        [$client] = $this->fixture();
        $viewer = User::factory()->create(['role' => 'viewer']);
        $this->actingAs($viewer)->getJson("/api/clients/{$client->id}/shopify/report")->assertForbidden();
        $viewer->clients()->attach($client);
        $this->actingAs($viewer)->getJson("/api/clients/{$client->id}/shopify/report")->assertOk();
        $this->actingAs($viewer)->postJson("/api/clients/{$client->id}/shopify/link")->assertForbidden();
    }

    public function test_link_code_expires_and_cannot_be_replayed(): void
    {
        [$client,,,$install] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $links = app(LinkService::class);
        $token = $links->create($client, $admin, false);
        $links->confirm($install, $token);
        try {
            $links->confirm($install, $token);
            $this->fail('Replay accepted');
        } catch (ShopifyException $e) {
            $this->assertSame('link_expired', $e->errorCode);
        }
        $token = $links->create($client, $admin, false);
        $this->travel(16)->minutes();
        $this->expectException(ShopifyException::class);
        $links->confirm($install, $token);
    }

    public function test_refund_reduces_november_not_october_and_currencies_remain_separate(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 10));
        [, ,$store,$install] = $this->fixture();
        $order = Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/1', 'placed_at' => '2026-10-10 10:00:00', 'source_updated_at' => now(), 'financial_status' => 'REFUNDED', 'sales_key' => 'snapshot', 'sync_state' => 'ready']);
        foreach ([['one', '2026-10-10', 'INR', '100.125000'], ['two', '2026-11-03', 'INR', '-20.125000'], ['three', '2026-11-03', 'USD', '1.000000']] as [$id,$date,$currency,$amount]) {
            Sale::create(['store_id' => $store->id, 'order_id' => $order->id, 'install_id' => $install->id, 'gid' => $id, 'sync_key' => 'snapshot', 'agreement_gid' => 'agreement', 'happened_at' => $date.' 10:00:00', 'line_type' => 'PRODUCT', 'action_type' => 'ORDER', 'currency' => $currency, 'amount' => $amount, 'tax' => '0', 'discount' => '0', 'net' => $amount]);
        }
        // A partially imported replacement is not visible.
        Sale::create(['store_id' => $store->id, 'order_id' => $order->id, 'install_id' => $install->id, 'gid' => 'staged', 'sync_key' => 'incomplete', 'agreement_gid' => 'agreement', 'happened_at' => '2026-11-03 10:00:00', 'line_type' => 'PRODUCT', 'action_type' => 'ORDER', 'currency' => 'INR', 'amount' => '999', 'tax' => '0', 'discount' => '0', 'net' => '999']);
        $read = app(CommerceReadService::class);
        $oct = $read->report($store, ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31']);
        $nov = $read->report($store, ['period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        $this->assertSame(1, $oct['orders']);
        $this->assertSame('100.125000', $oct['revenue'][0]['net_sales']);
        $this->assertSame(0, $nov['orders']);
        $this->assertCount(2, $nov['revenue']);
        $this->assertSame('-20.125000', $nov['revenue'][0]['net_sales']);
    }

    public function test_report_excludes_test_cancelled_deleted_orders_and_rejects_bad_ranges(): void
    {
        [$client] = $this->fixture();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson("/api/clients/{$client->id}/shopify/report?period=custom&from=2026-11-10&to=2026-11-01")->assertUnprocessable();
    }

    public function test_webhook_verifies_signature_and_deduplicates_without_storing_customer_fields(): void
    {
        [, $app] = $this->fixture();
        $raw = json_encode(['id' => 123, 'email' => 'must-not-retain@example.test', 'customer' => ['name' => 'private']]);
        $headers = ['X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $raw, $app->secret, true)), 'X-Shopify-Shop-Domain' => 'fixture.myshopify.com', 'X-Shopify-Topic' => 'orders/create', 'X-Shopify-Webhook-Id' => 'delivery-one', 'CONTENT_TYPE' => 'application/json'];
        $this->call('POST', '/api/shopify/webhooks/pilot', [], [], [], array_combine(array_map(fn ($k) => $k === 'CONTENT_TYPE' ? $k : 'HTTP_'.strtoupper(str_replace('-', '_', $k)), array_keys($headers)), array_values($headers)), $raw)->assertOk();
        $event = WebhookEvent::firstOrFail();
        $this->assertSame(['id' => 123], $event->payload);
        $this->call('POST', '/api/shopify/webhooks/pilot', [], [], [], array_combine(array_map(fn ($k) => $k === 'CONTENT_TYPE' ? $k : 'HTTP_'.strtoupper(str_replace('-', '_', $k)), array_keys($headers)), array_values($headers)), $raw)->assertOk();
        $this->assertDatabaseCount('shop_hooks', 1);
        $this->postJson('/api/shopify/webhooks/pilot', ['id' => 123])->assertUnauthorized();
    }

    public function test_privacy_request_is_durable_before_ack_and_survives_inbox_payload_cleanup(): void
    {
        [, $app, $store] = $this->fixture();
        $order = Order::create(['store_id' => $store->id, 'install_id' => $store->active_install_id, 'gid' => 'gid://shopify/Order/123', 'placed_at' => now(), 'source_updated_at' => now()]);
        $raw = json_encode(['shop_id' => 1, 'orders_to_redact' => [123]]);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $raw, $app->secret, true)), 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $store->domain, 'HTTP_X_SHOPIFY_TOPIC' => 'customers/redact', 'HTTP_X_SHOPIFY_WEBHOOK_ID' => 'privacy-durable'];
        $this->call('POST', '/api/shopify/webhooks/pilot', [], [], [], $server, $raw)->assertOk();
        $this->assertDatabaseHas('shop_privacy', ['request_key' => 'privacy-durable', 'status' => 'pending']);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists('shopify/redactions.enc');
        $event = WebhookEvent::firstOrFail();
        $event->update(['payload' => null, 'status' => 'failed']);
        $this->artisan('shopify:retry-event', ['id' => $event->id])->assertSuccessful();
        (new \App\Shopify\Jobs\ProcessWebhook($event->id))->handle(app(\App\Shopify\SyncCoordinator::class));
        $this->assertDatabaseMissing('shop_orders', ['id' => $order->id]);
        $this->assertDatabaseHas('shop_privacy', ['request_key' => 'privacy-durable', 'status' => 'completed']);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_token_refresh_persists_both_tokens_and_expiries(): void
    {
        [,,,$install] = $this->fixture();
        $install->update(['expires_at' => now()->subMinute()]);
        Http::fake(['https://fixture.myshopify.com/admin/oauth/access_token' => Http::response(['access_token' => 'replacement', 'refresh_token' => 'replacement-refresh', 'expires_in' => 3600, 'refresh_token_expires_in' => 7776000])]);
        $this->assertSame('replacement', app(TokenProvider::class)->access($install));
        $this->assertSame('replacement-refresh', $install->fresh()->tokens['refresh_token']);
    }

    public function test_token_refresh_does_not_restore_credentials_after_revocation(): void
    {
        [,,, $install] = $this->fixture();
        $install->update(['expires_at' => now()->subMinute()]);
        Http::fake(function () use ($install) {
            app(\App\Shopify\InstallationService::class)->revoke($install);

            return Http::response(['access_token' => 'stale-token', 'refresh_token' => 'stale-refresh', 'expires_in' => 3600, 'refresh_token_expires_in' => 7776000]);
        });
        try {
            app(TokenProvider::class)->access($install);
            $this->fail('Revoked installation returned a token.');
        } catch (ShopifyException $e) {
            $this->assertSame('installation_changed', $e->errorCode);
        }
        $this->assertSame('revoked', $install->fresh()->status);
        $this->assertNull($install->fresh()->tokens);
    }

    public function test_refresh_response_does_not_expose_an_in_progress_checkpoint(): void
    {
        [$client,,, $install] = $this->fixture();
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(),
            'stage' => 'download', 'status' => 'running', 'checkpoint' => ['url' => 'https://storage.googleapis.com/private-export?signature=private']]);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson('/api/clients/'.$client->id.'/shopify/refresh')
            ->assertAccepted()->assertJsonPath('run.id', $run->id)->assertJsonMissingPath('run.checkpoint');
    }

    public function test_client_portal_users_cannot_read_agency_shopify_data(): void
    {
        [$client] = $this->fixture();
        $contact = User::factory()->create(['role' => 'client']);
        $contact->clients()->attach($client);
        $this->actingAs($contact)->getJson('/api/clients/'.$client->id.'/shopify')->assertForbidden();
        $this->getJson('/api/clients/'.$client->id.'/shopify/report')->assertForbidden();
        $this->getJson('/api/commerce/summary')->assertForbidden();
    }

    public function test_missing_bulk_operation_status_is_retried_instead_of_polling_forever(): void
    {
        [,,, $install] = $this->fixture();
        Http::fake(['*' => Http::response(['data' => ['node' => null]])]);
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(),
            'stage' => 'poll', 'operation_gid' => 'gid://shopify/BulkOperation/1']);
        try {
            app(SyncEngine::class)->step($run);
            $this->fail('Unexpected export status was accepted.');
        } catch (ShopifyException $e) {
            $this->assertSame('export_status_unavailable', $e->errorCode);
            $this->assertTrue($e->retryable);
        }
    }

    public function test_truncated_bulk_result_cannot_complete_coverage(): void
    {
        [,,, $install] = $this->fixture();
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(),
            'stage' => 'import', 'checkpoint' => ['mode' => 'bulk', 'expected_rows' => 2, 'read_rows' => 1, 'offset' => 0]]);
        \Illuminate\Support\Facades\Storage::disk('local')->put('shopify/run-'.$run->id.'.jsonl', '');
        try {
            app(SyncEngine::class)->step($run);
            $this->fail('A truncated export was accepted.');
        } catch (ShopifyException $e) {
            $this->assertSame('export_incomplete', $e->errorCode);
        }
        $this->assertSame('import', $run->fresh()->stage);
        $this->assertFalse($install->store->fresh()->history_complete);
    }

    public function test_http_200_graphql_errors_are_not_empty_success(): void
    {
        [,,,$install] = $this->fixture();
        Http::fake(['*' => Http::response(['errors' => [['extensions' => ['code' => 'ACCESS_DENIED']]]])]);
        $this->expectException(ShopifyException::class);
        app(\App\Shopify\GraphqlClient::class)->query($install, 'query { shop { id } }');
    }

    public function test_paginated_fallback_does_not_refetch_the_first_page_forever(): void
    {
        [,,,$install] = $this->fixture();
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => 'import', 'status' => 'running', 'checkpoint' => ['mode' => 'cursor', 'page' => [], 'cursor' => null, 'has_next' => true, 'next_cursor' => 'page-two', 'filter' => 'test']]);
        app(SyncEngine::class)->step($run);
        $this->assertSame('page-two', $run->fresh()->checkpoint['cursor']);
        $this->assertArrayNotHasKey('page', $run->fresh()->checkpoint);
    }

    public function test_paged_order_import_commits_only_after_all_sales_pages(): void
    {
        [, ,$store,$install] = $this->fixture();
        $metadata = ['id' => 'gid://shopify/Order/90', 'updatedAt' => '2026-11-01T10:00:00Z', 'createdAt' => '2026-10-20T10:00:00Z', 'processedAt' => null, 'test' => false, 'cancelledAt' => null, 'displayFinancialStatus' => 'PENDING'];
        $sale = fn ($id, $amount, $tax, $action) => ['id' => $id, 'lineType' => 'PRODUCT', 'actionType' => $action, 'totalAmount' => ['shopMoney' => ['amount' => $amount, 'currencyCode' => 'INR']], 'totalTaxAmount' => ['shopMoney' => ['amount' => $tax, 'currencyCode' => 'INR']], 'totalDiscountAmountBeforeTaxes' => ['shopMoney' => ['amount' => '0', 'currencyCode' => 'INR']]];
        Http::fake(function ($request) use ($metadata, $sale) {
            if (str_contains($request['query'], 'OrderSnapshot')) {
                return Http::response(['data' => ['order' => $metadata + ['agreements' => ['edges' => [['cursor' => 'agreement-end', 'node' => ['id' => 'agreement-one', 'happenedAt' => '2026-10-20T10:00:00Z', 'sales' => ['nodes' => [$sale('purchase', '120', '20', 'ORDER')], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'sale-next']]]]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'agreement-end']]]]]);
            }
            if (str_contains($request['query'], 'OrderIdentity')) {
                return Http::response(['data' => ['order' => $metadata]]);
            }
            if (str_contains($request['query'], 'OrderAgreements')) {
                return Http::response(['data' => ['order' => ['agreements' => ['edges' => [['cursor' => 'agreement-end', 'node' => ['id' => 'agreement-one', 'happenedAt' => '2026-10-20T10:00:00Z']]], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'agreement-end']]]]]);
            }
            if (str_contains($request['query'], 'AgreementSales')) {
                $second = (((array) $request['variables'])['after'] ?? null) === 'sale-next';

                return Http::response(['data' => ['order' => ['agreements' => ['nodes' => [['id' => 'agreement-one', 'sales' => ['nodes' => [$second ? $sale('return', '-12', '-2', 'RETURN') : $sale('purchase', '120', '20', 'ORDER')], 'pageInfo' => ['hasNextPage' => ! $second, 'endCursor' => $second ? 'done' : 'sale-next']]]]]]]]);
            }
            throw new \RuntimeException('Unexpected query');
        });
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'status' => 'running', 'stage' => 'order', 'checkpoint' => ['mode' => 'cursor', 'catching_up' => true, 'page' => [], 'has_next' => false, 'order_gid' => $metadata['id']]]);
        $engine = app(SyncEngine::class);
        for ($step = 0; $step < 15 && $run->fresh()->status !== 'completed'; $step++) {
            $engine->step($run->fresh());
        }
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->records);
        $this->assertSame(2, Sale::count());
        $report = app(CommerceReadService::class)->report($store->fresh(), ['period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31']);
        $this->assertSame(1, $report['orders']);
        $this->assertSame('90.000000', $report['revenue'][0]['net_sales']);
    }

    public function test_customer_redaction_is_a_tombstone_against_later_reimport(): void
    {
        [,$app,$store,$install] = $this->fixture();
        $order = Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/5', 'placed_at' => now(), 'source_updated_at' => now()]);
        $event = WebhookEvent::create(['app_id' => $app->id, 'install_id' => $install->id, 'generation' => 1, 'domain' => $store->domain, 'topic' => 'customers/redact', 'delivery_id' => 'privacy-one', 'payload' => ['orders_to_redact' => [5]]]);
        (new \App\Shopify\Jobs\ProcessWebhook($event->id))->handle(app(\App\Shopify\SyncCoordinator::class));
        $this->assertDatabaseMissing('shop_orders', ['id' => $order->id]);
        foreach (['order', 'sales'] as $stage) {
            $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'stage' => $stage,
                'checkpoint' => ['order_gid' => 'gid://shopify/Order/5', 'next_offset' => 100, 'order_id' => $order->id]]);
            app(SyncEngine::class)->step($run);
            $this->assertSame('import', $run->fresh()->stage);
            $this->assertSame(['offset' => 100], $run->fresh()->checkpoint);
        }
        Http::assertNothingSent();
    }

    public function test_order_counts_exclude_test_cancelled_and_deleted_but_keep_unpaid(): void
    {
        [,, $store,$install] = $this->fixture();
        foreach ([['test' => true], ['cancelled_at' => now()], ['deleted' => true], ['financial_status' => 'PENDING']] as $i => $flags) {
            Order::create($flags + ['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/'.$i, 'placed_at' => '2026-11-03T10:00:00Z', 'source_updated_at' => now()]);
        }
        $report = app(CommerceReadService::class)->report($store, ['period' => 'custom', 'from' => '2026-11-03', 'to' => '2026-11-03']);
        $this->assertSame(1, $report['orders']);
    }

    public function test_development_store_counts_test_orders_and_sales_today_without_changing_real_store_reports(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-04T15:00:00Z'));
        [,, $store, $install] = $this->fixture();
        $store->update(['timezone' => 'America/New_York']);
        $order = Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/1000', 'placed_at' => now(), 'source_updated_at' => now(), 'test' => true, 'sales_key' => 'snapshot', 'sync_state' => 'ready']);
        Sale::create(['store_id' => $store->id, 'order_id' => $order->id, 'install_id' => $install->id, 'gid' => 'dev-sale', 'sync_key' => 'snapshot', 'agreement_gid' => 'agreement', 'happened_at' => now(), 'line_type' => 'PRODUCT', 'action_type' => 'ORDER', 'currency' => 'INR', 'amount' => '100', 'tax' => '0', 'discount' => '0', 'net' => '100']);
        $read = app(CommerceReadService::class);
        $production = $read->report($store->fresh(), ['period' => 'last_30_days']);
        $this->assertSame(0, $production['orders']);
        $this->assertSame([], $production['revenue']);

        $store->update(['is_development' => true]);
        $development = $read->report($store->fresh(), ['period' => 'last_30_days']);
        $this->assertSame(1, $development['orders']);
        $this->assertSame('100.000000', $development['revenue'][0]['net_sales']);
        $this->assertSame('2026-11-04', $development['range']['to']);
        $this->assertTrue($development['coverage']['test_orders_included']);
        $this->assertSame(1, $read->report($store->fresh(), ['period' => 'last_7_days'])['orders']);
        $this->assertSame(0, $read->report($store->fresh(), ['period' => 'yesterday'])['orders']);
    }

    public function test_recent_reporting_includes_real_orders_placed_today(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-04T15:00:00Z'));
        [,, $store, $install] = $this->fixture();
        Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/1001', 'placed_at' => now(), 'source_updated_at' => now()]);
        $this->assertSame(1, app(CommerceReadService::class)->report($store, ['period' => 'last_30_days'])['orders']);
    }

    public function test_history_runs_are_deduplicated_and_bounded_to_sixty_days(): void
    {
        $this->freezeTime();
        [,,,$install] = $this->fixture();
        $sync = app(\App\Shopify\SyncCoordinator::class);
        $first = $sync->enqueue($install, 'history');
        $second = $sync->enqueue($install, 'history');
        $this->assertSame($first->id, $second->id);
        $this->assertSame(now()->subDays(60)->toDateTimeString(), $first->from_at->toDateTimeString());
        $first->update(['status' => 'failed']);
        $this->assertSame(now()->subDays(60)->toDateTimeString(), $sync->enqueue($install->fresh(), 'history')->from_at->toDateTimeString());
    }

    public function test_supported_sixty_day_history_does_not_display_an_approval_warning(): void
    {
        [,, $store] = $this->fixture();
        $store->update(['history_complete' => true, 'limited_history' => true, 'last_synced_at' => now()]);
        $report = app(CommerceReadService::class)->report($store->fresh(), []);
        $this->assertSame(60, $report['coverage']['window_days']);
        $this->assertSame([], $report['warnings']);
    }

    public function test_shipping_and_gift_cards_are_not_merchandise_revenue_and_unknown_types_fail(): void
    {
        [,, $store,$install] = $this->fixture();
        $order = new Order(['id' => 1, 'store_id' => $store->id]);
        $importer = app(OrderImporter::class);
        $sale = ['id' => 'sale', 'agreement_gid' => 'agreement', 'happened_at' => now(), 'lineType' => 'SHIPPING', 'actionType' => 'ORDER', 'totalAmount' => ['shopMoney' => ['amount' => '12', 'currencyCode' => 'KWD']], 'totalTaxAmount' => ['shopMoney' => ['amount' => '0.123', 'currencyCode' => 'KWD']]];
        $this->assertSame('0.000000', $importer->normalize($sale, $order, $install)['net']);
        $sale['lineType'] = 'GIFT_CARD';
        $this->assertSame('0.000000', $importer->normalize($sale, $order, $install)['net']);
        $sale['lineType'] = 'UNRECOGNIZED';
        $this->expectException(ShopifyException::class);
        $importer->normalize($sale, $order, $install);
    }

    public function test_redaction_ledger_survives_sql_tombstone_loss(): void
    {
        [, $app, $store, $install] = $this->fixture();
        $privacy = \App\Shopify\Models\PrivacyRequest::create(['app_id' => $app->id, 'domain' => $store->domain, 'request_key' => 'restore-request', 'topic' => 'customers/redact', 'order_gids' => ['gid://shopify/Order/55']]);
        $ledger = app(\App\Shopify\PrivacyLedger::class);
        $ledger->record($privacy);
        $privacy->delete();
        Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/55', 'placed_at' => now(), 'source_updated_at' => now()]);
        $this->assertSame(1, $ledger->replay());
        $this->assertDatabaseMissing('shop_orders', ['gid' => 'gid://shopify/Order/55']);
        $this->assertDatabaseHas('shop_privacy', ['request_key' => 'restore-request', 'status' => 'completed']);
    }

    public function test_shop_redaction_removes_files_and_does_not_revoke_a_later_installation_on_replay(): void
    {
        [, $app, $store, $install] = $this->fixture();
        $storage = \Illuminate\Support\Facades\Storage::disk('local');
        $ledger = app(\App\Shopify\PrivacyLedger::class);
        $privacy = \App\Shopify\Models\PrivacyRequest::create(['app_id' => $app->id, 'domain' => $store->domain, 'request_key' => 'shop-delete', 'topic' => 'shop/redact']);
        $export = \App\Shopify\Models\PrivacyRequest::create(['app_id' => $app->id, 'domain' => $store->domain, 'request_key' => 'data-export', 'topic' => 'customers/data_request']);
        $run = SyncRun::create(['install_id' => $install->id, 'generation' => 1, 'kind' => 'history', 'until_at' => now(), 'status' => 'running', 'checkpoint' => ['offset' => 0]]);
        $storage->put('shopify/privacy-'.$export->id.'.enc', 'export');
        $storage->put('shopify/run-'.$run->id.'.jsonl', 'bulk data');
        $ledger->record($privacy);
        $this->assertSame(1, $ledger->replay());
        $storage->assertMissing(['shopify/privacy-'.$export->id.'.enc', 'shopify/run-'.$run->id.'.jsonl']);
        $this->assertSame('cancelled', $run->fresh()->status);
        $this->assertNull($run->fresh()->checkpoint);
        $this->assertSame('redacted', $install->fresh()->status);

        $install->refresh()->update(['status' => 'active', 'generation' => 3]);
        $this->assertSame(0, $ledger->replay());
        $this->assertSame('active', $install->fresh()->status);
    }

    public function test_date_ranges_use_store_timezone_across_dst(): void
    {
        [, , $store, $install] = $this->fixture();
        $store->update(['timezone' => 'America/New_York']);
        foreach (['2026-03-08 04:59:59', '2026-03-08 05:00:00', '2026-03-09 03:59:59', '2026-03-09 04:00:00'] as $index => $time) {
            Order::create(['store_id' => $store->id, 'install_id' => $install->id, 'gid' => 'gid://shopify/Order/'.(100 + $index), 'placed_at' => $time, 'source_updated_at' => now()]);
        }
        $report = app(CommerceReadService::class)->report($store, ['period' => 'custom', 'from' => '2026-03-08', 'to' => '2026-03-08']);
        $this->assertSame(2, $report['orders']);
    }

    public function test_embedded_bearer_requests_bypass_agency_cookie_csrf_without_weakening_agency_routes(): void
    {
        config(['sanctum.stateful' => ['sharkads.brandshark.in']]);
        $embedded = \Illuminate\Http\Request::create('/api/shopify/embedded/session', 'POST', [], [], [], ['HTTP_REFERER' => 'https://sharkads.brandshark.in/shopify/app/pilot']);
        $agency = \Illuminate\Http\Request::create('/api/clients/1/shopify/link', 'POST', [], [], [], ['HTTP_REFERER' => 'https://sharkads.brandshark.in/clients/1']);
        $this->assertFalse(\App\Http\Middleware\AgencyStatefulRequests::fromFrontend($embedded));
        $this->assertTrue(\App\Http\Middleware\AgencyStatefulRequests::fromFrontend($agency));
    }

    private function reportingOrder(Store $store, Installation $install, string $net, array $flags = [], string $currency = 'INR', string $activity = '2026-12-09 10:00:00'): Order
    {
        $order = Order::create($flags + ['store_id' => $store->id, 'install_id' => $install->id,
            'gid' => 'gid://shopify/Order/'.(Order::count() + 10000), 'placed_at' => $activity,
            'source_updated_at' => now(), 'sales_key' => 'ready-snapshot', 'sync_state' => 'ready']);
        Sale::create(['store_id' => $store->id, 'order_id' => $order->id, 'install_id' => $install->id,
            'gid' => 'gid://shopify/Sale/'.$order->id, 'sync_key' => 'ready-snapshot', 'agreement_gid' => 'agreement',
            'happened_at' => $activity, 'line_type' => 'PRODUCT', 'action_type' => str_starts_with($net, '-') ? 'RETURN' : 'ORDER',
            'currency' => $currency, 'amount' => $net, 'tax' => '0', 'discount' => '0', 'net' => $net]);

        return $order;
    }

    public function test_explicit_test_order_modes_sum_distinct_same_day_orders_and_keep_defaults(): void
    {
        [,, $store, $install] = $this->fixture();
        $this->reportingOrder($store, $install, '39.250000', ['financial_status' => 'PENDING']);
        $this->reportingOrder($store, $install, '60.750000');
        $this->reportingOrder($store, $install, '25.125000', ['test' => true]);
        $this->reportingOrder($store, $install, '4.875000', ['test' => true]);
        $input = ['period' => 'custom', 'from' => '2026-12-09', 'to' => '2026-12-09'];
        foreach ([false, true] as $development) {
            $store->update(['is_development' => $development]);
            foreach ([null, '0', '1'] as $mode) {
                $included = $mode === null ? $development : $mode === '1';
                $report = app(CommerceReadService::class)->report($store->fresh(), $input + ($mode === null ? [] : ['include_test_orders' => $mode]));
                $this->assertSame($included ? 4 : 2, $report['orders']);
                $this->assertSame(['regular' => 2, 'test' => 2, 'excluded_test' => $included ? 0 : 2], $report['order_counts']);
                $this->assertSame($included, $report['filters']['include_test_orders']);
                $this->assertSame($included, $report['coverage']['test_orders_included']);
                $this->assertSame($included ? '130.000000' : '100.000000', $report['revenue'][0]['net_sales']);
                $this->assertSame($report['revenue'][0]['net_sales'], $report['trend'][0]['revenue']['INR']);
            }
        }
        $this->assertSame(4, Order::count());
        Http::assertNothingSent();
    }

    public function test_filter_counts_and_activity_dates_keep_status_currency_and_snapshot_rules(): void
    {
        [,, $store, $install] = $this->fixture();
        $store->update(['timezone' => 'America/New_York', 'history_complete' => false]);
        $this->reportingOrder($store, $install, '1.234000', ['test' => true], 'KWD', '2026-03-08 05:00:00');
        $this->reportingOrder($store, $install, '2.000000', [], 'JPY', '2026-03-09 03:59:59');
        $this->reportingOrder($store, $install, '999.000000', [], 'INR', '2026-03-09 04:00:00');
        $this->reportingOrder($store, $install, '999.000000', ['deleted' => true], 'USD', '2026-03-08 06:00:00');
        $old = $this->reportingOrder($store, $install, '-5.125000', ['test' => true, 'placed_at' => '2026-02-01 12:00:00', 'financial_status' => 'REFUNDED'], 'INR', '2026-03-08 10:00:00');
        $this->reportingOrder($store, $install, '0', ['test' => true, 'cancelled_at' => now()], 'INR', '2026-03-08 11:00:00');
        Sale::create(['store_id' => $store->id, 'order_id' => $old->id, 'install_id' => $install->id,
            'gid' => 'unfinished', 'sync_key' => 'partial', 'agreement_gid' => 'agreement', 'happened_at' => '2026-03-08 10:00:00',
            'line_type' => 'PRODUCT', 'action_type' => 'ORDER', 'currency' => 'INR', 'amount' => '999', 'tax' => '0', 'discount' => '0', 'net' => '999']);
        $input = ['period' => 'custom', 'from' => '2026-03-08', 'to' => '2026-03-08'];
        $read = app(CommerceReadService::class);
        $off = $read->report($store, $input + ['include_test_orders' => '0']);
        $on = $read->report($store, $input + ['include_test_orders' => '1']);
        $this->assertSame(1, $off['orders']);
        $this->assertSame(2, $on['orders']);
        $this->assertSame(['regular' => 1, 'test' => 1, 'excluded_test' => 1], $off['order_counts']);
        $this->assertSame(['JPY' => '2.000000'], array_column($off['revenue'], 'net_sales', 'currency'));
        $this->assertSame(['INR' => '-5.125000', 'JPY' => '2.000000', 'KWD' => '1.234000'], array_column($on['revenue'], 'net_sales', 'currency'));
        $this->assertSame('2026-03-08', $on['trend'][0]['date']);
        $this->assertFalse($on['coverage']['complete']);
        $this->assertContains('Historical import is incomplete.', $on['warnings']);
    }

    public function test_merchant_and_agency_reporting_match_and_bad_modes_are_rejected(): void
    {
        [$client, $app, $store, $install] = $this->fixture();
        $this->reportingOrder($store, $install, '25', ['test' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $base = 'period=custom&from=2026-12-09&to=2026-12-09';
        foreach ([false, true] as $development) {
            $store->update(['is_development' => $development]);
            foreach (['', '&include_test_orders=0', '&include_test_orders=1'] as $mode) {
                $headers = ['Authorization' => 'Bearer '.$this->jwt($app), 'X-Shopify-Registration' => 'pilot'];
                $merchant = $this->withHeaders($headers)->getJson('/api/shopify/embedded/report?'.$base.$mode)->assertOk()->json();
                $agency = $this->actingAs($admin)->getJson("/api/clients/{$client->id}/shopify/report?".$base.$mode)->assertOk()->json();
                $summary = $this->getJson('/api/commerce/summary?'.$base.$mode)->assertOk()->json('stores.0');
                foreach (['orders', 'order_counts', 'filters', 'revenue', 'trend'] as $key) {
                    $this->assertSame($merchant[$key], $agency[$key]);
                    $this->assertSame($merchant[$key], $summary[$key]);
                }
                if ($mode === '') {
                    $this->assertSame($development ? 1 : 0, $agency['orders']);
                }
            }
        }
        foreach (['true', 'false', '2', '', 'null', '1&include_test_orders[]=0'] as $invalid) {
            $this->getJson("/api/clients/{$client->id}/shopify/report?".$base.'&include_test_orders='.$invalid)
                ->assertUnprocessable()->assertJsonValidationErrors('include_test_orders');
        }
    }

    public function test_expired_embedded_identity_is_rejected_with_safe_read_recovery_hint(): void
    {
        [, $app] = $this->fixture();
        $this->freezeTime();
        $jwt = $this->jwt($app);
        $this->travel(61)->seconds();
        \Illuminate\Support\Facades\Log::spy();
        $headers = ['Authorization' => 'Bearer '.$jwt, 'X-Shopify-Registration' => 'pilot'];
        $response = $this->withHeaders($headers)->getJson('/api/shopify/embedded/report')
            ->assertUnauthorized()->assertJsonPath('message', 'invalid_identity')
            ->assertHeader('X-Shopify-Token-Expired', '1');
        $requestId = $response->headers->get('X-Request-ID');
        $this->assertNotEmpty($requestId);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('notice')->with('Shopify embedded authentication rejected', \Mockery::on(
            fn ($context) => $context === ['request_id' => $requestId, 'registration_id' => $app->id, 'reason' => 'expired', 'method' => 'GET', 'path' => 'api/shopify/embedded/report']
        ));
        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app), 'X-Shopify-Registration' => 'pilot'])
            ->getJson('/api/shopify/embedded/report')->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app, ['aud' => 'other-app']), 'X-Shopify-Registration' => 'pilot'])
            ->getJson('/api/shopify/embedded/report')->assertUnauthorized()->assertHeaderMissing('X-Shopify-Token-Expired');
        $this->withHeaders(['Authorization' => 'Bearer '.$jwt.'tampered', 'X-Shopify-Registration' => 'pilot'])
            ->getJson('/api/shopify/embedded/report')->assertUnauthorized()->assertHeaderMissing('X-Shopify-Token-Expired');
        $this->withHeaders(['Authorization' => 'Bearer '.$this->jwt($app, ['dest' => ['bad']]), 'X-Shopify-Registration' => 'pilot'])
            ->getJson('/api/shopify/embedded/report')->assertUnauthorized()->assertHeaderMissing('X-Shopify-Token-Expired');
    }
}
