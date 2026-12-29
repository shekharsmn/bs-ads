<?php

namespace Tests\MySql;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ShopifyMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! app()->environment('testing') || config('database.default') !== 'mysql' || config('database.connections.mysql.database') !== 'bs_ads_shopify_test' || config('database.connections.mysql.username') !== 'bs_ads_test' || config('database.connections.mysql.host') !== '127.0.0.1' || (int) config('database.connections.mysql.port') !== 43316) {
            throw new \RuntimeException('Refusing migration test on a non-disposable database.');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_full_chain_constraints_and_repeated_up_are_valid_on_mysql(): void
    {
        foreach (glob(database_path('migrations/2026_11_04_*.php')) as $file) {
            (require $file)->up();
        }
        foreach (['shop_apps', 'shop_stores', 'shop_installs', 'shop_links', 'shop_sync_runs', 'shop_orders', 'shop_sales', 'shop_hooks', 'shop_privacy'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']));
            }
            foreach (Schema::getForeignKeys($table) as $key) {
                $this->assertLessThanOrEqual(48, strlen($key['name']));
            }
        }
        $this->assertCount(2, Schema::getForeignKeys('performance_pulse_destination'));
    }

    public function test_link_codes_serialize_concurrent_confirmation_and_regeneration(): void
    {
        $client = \App\Models\Client::create(['name' => 'Link fixture', 'slug' => 'link-fixture', 'objective' => 'ecommerce']);
        $user = \App\Models\User::factory()->create(['role' => 'admin']);
        $app = \App\Shopify\Models\AppRegistration::create(['slug' => 'link-fixture', 'name' => 'Link fixture',
            'client_key' => 'synthetic-client-key', 'secret' => 'synthetic-secret', 'distribution' => 'public']);
        $store = \App\Shopify\Models\Store::create(['gid' => 'gid://shopify/Shop/1', 'domain' => 'link-fixture.myshopify.com',
            'name' => 'Link fixture', 'timezone' => 'UTC', 'currency' => 'INR']);
        $install = \App\Shopify\Models\Installation::create(['app_id' => $app->id, 'store_id' => $store->id, 'status' => 'active']);
        $environment = [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_CONNECTION' => 'mysql',
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => '43316', 'DB_DATABASE' => 'bs_ads_shopify_test',
            'DB_USERNAME' => 'bs_ads_test', 'DB_PASSWORD' => config('database.connections.mysql.password'),
            'DB_URL' => false, 'DB_SOCKET' => '', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ];
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo "ready\n";
try {
    $links = app(App\Shopify\LinkService::class);
    if ($argv[1] === 'regenerate') {
        $token = $links->create(App\Models\Client::findOrFail($argv[2]), App\Models\User::findOrFail($argv[3]), false);
        echo json_encode(['token' => $token]);
    } else {
        $links->confirm(App\Shopify\Models\Installation::findOrFail($argv[4]), $argv[5]);
        echo json_encode(['result' => 'linked']);
    }
} catch (App\Shopify\ShopifyException $error) {
    echo json_encode(['result' => $error->errorCode]);
}
PHP;
        foreach ([['confirm', 'confirm'], ['confirm', 'regenerate'], ['regenerate', 'regenerate']] as $actions) {
            $token = app(\App\Shopify\LinkService::class)->create($client, $user, false);
            $processes = [];
            DB::beginTransaction();
            try {
                \App\Models\Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
                foreach ($actions as $action) {
                    $process = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', $code, $action,
                        (string) $client->id, (string) $user->id, (string) $install->id, $token], base_path(), $environment, timeout: 20);
                    $processes[] = $process;
                    $process->start();
                    $process->waitUntil(fn () => str_contains($process->getOutput(), "ready\n"));
                }
            } finally {
                DB::commit();
            }
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $results[] = json_decode(substr($process->getOutput(), strlen("ready\n")), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($actions === ['confirm', 'confirm']) {
                $this->assertEqualsCanonicalizing(['linked', 'link_expired'], array_column($results, 'result'));
                $this->assertSame(0, \App\Shopify\Models\LinkIntent::whereNull('used_at')->count());
            } else {
                $pending = \App\Shopify\Models\LinkIntent::whereNull('used_at')->sole();
                $this->assertContains($pending->token_hash, array_map(fn ($result) => hash('sha256', $result['token'] ?? ''), $results));
            }
        }
        $this->assertSame($client->id, $store->fresh()->client_id);
    }

    public function test_partial_constraint_failure_is_repaired_without_losing_rows(): void
    {
        Schema::table('shop_installs', fn ($t) => $t->dropForeign('shop_inst_app_fk'));
        (require database_path('migrations/2026_11_04_010000_create_shop_connections.php'))->up();
        $this->assertCount(2, Schema::getForeignKeys('shop_installs'));
        Schema::table('performance_pulse_destination', fn ($t) => $t->dropForeign('pulse_dest_notif_fk'));
        (require database_path('migrations/2026_11_04_000000_repair_pulse_destination_key.php'))->up();
        $this->assertCount(2, Schema::getForeignKeys('performance_pulse_destination'));
    }

    public function test_deadlines_work_with_legacy_timestamp_defaults_and_forward_repair(): void
    {
        $original = (int) DB::selectOne('SELECT @@SESSION.explicit_defaults_for_timestamp AS enabled')->enabled;
        try {
            DB::statement('SET SESSION explicit_defaults_for_timestamp = OFF');
            $migration = require database_path('migrations/2026_11_04_020000_create_shop_sync_data.php');
            $migration->down();
            $migration->up();
            $this->assertSame('datetime', Schema::getColumnType('shop_sync_runs', 'until_at'));

            Schema::table('shop_links', fn ($t) => $t->timestamp('expires_at')->useCurrent()->change());
            (require database_path('migrations/2026_11_04_040000_normalize_shop_deadlines.php'))->up();
            $this->assertSame('datetime', Schema::getColumnType('shop_links', 'expires_at'));
            $column = collect(Schema::getColumns('shop_links'))->firstWhere('name', 'expires_at');
            $this->assertNull($column['default']);
        } finally {
            DB::statement('SET SESSION explicit_defaults_for_timestamp = '.$original);
        }
    }

    public function test_shopify_migrations_can_roll_back_and_reapply_on_disposable_mysql(): void
    {
        $files = glob(database_path('migrations/2026_11_04_0[123]0000_*.php'));
        foreach (array_reverse($files) as $file) {
            (require $file)->down();
        }
        foreach ($files as $file) {
            (require $file)->up();
        }
        $this->assertTrue(Schema::hasTable('shop_sales'));
    }

    public function test_each_schema_phase_resumes_after_a_committed_create_is_interrupted(): void
    {
        $files = glob(database_path('migrations/2026_11_04_0[123]0000_*.php'));
        foreach ($files as $phase => $target) {
            foreach (array_reverse($files) as $file) {
                (require $file)->down();
            }
            foreach (array_slice($files, 0, $phase) as $file) {
                (require $file)->up();
            }
            $dispatcher = DB::getEventDispatcher();
            DB::setEventDispatcher(clone $dispatcher);
            DB::listen(function ($event) {
                if (str_starts_with(strtolower($event->sql), 'create table `shop_')) {
                    throw new \RuntimeException('injected_after_committed_create');
                }
            });
            try {
                (require $target)->up();
                $this->fail('The DDL fault was not injected.');
            } catch (\RuntimeException $e) {
                $this->assertSame('injected_after_committed_create', $e->getMessage());
            } finally {
                DB::setEventDispatcher($dispatcher);
            }
            foreach ($files as $file) {
                (require $file)->up();
            }
            $this->assertTrue(Schema::hasTable('shop_privacy'));
            $this->assertCount(2, Schema::getForeignKeys('shop_installs'));
        }
    }
}
