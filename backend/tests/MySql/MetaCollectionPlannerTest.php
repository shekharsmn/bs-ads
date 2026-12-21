<?php

namespace Tests\MySql;

use App\Jobs\CollectMetaWindowJob;
use App\Models\AdAccount;
use App\Models\Client;
use App\Models\PlatformConnection;
use App\Services\MetaCollectionPlanner;
use App\Services\MetaWindowCollector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MetaCollectionPlannerTest extends TestCase
{
    public function test_concurrent_overlapping_requests_and_expired_lease_are_fenced(): void
    {
        $database = DB::connection()->getConfig();
        if (! app()->environment('testing') || $database['driver'] !== 'mysql' || $database['host'] !== '127.0.0.1' || (int) $database['port'] !== 43316 || $database['database'] !== 'bs_ads_shopify_test' || $database['username'] !== 'bs_ads_test' || ! empty($database['unix_socket'])) {
            throw new \RuntimeException('Refusing collection test on a non-disposable database.');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
        config(['queue.default' => 'database', 'cache.default' => 'database', 'meta_collection.enabled' => true]);
        $client = Client::create(['name' => 'Meta test', 'slug' => 'meta-test', 'objective' => 'lead_gen', 'currency' => 'INR']);
        $connection = PlatformConnection::create(['platform' => 'meta', 'name' => 'Meta test', 'scope' => 'agency', 'credentials' => ['access_token' => 'test-token'], 'status' => 'healthy']);
        $account = AdAccount::create(['client_id' => $client->id, 'platform_connection_id' => $connection->id, 'platform' => 'meta', 'external_id' => 'test-123', 'name' => 'Meta test', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata']);
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['meta_collection.enabled' => true, 'meta_collection.pilot_accounts' => []]);
$account = App\Models\AdAccount::findOrFail((int) $argv[1]);
$planner = app(App\Services\MetaCollectionPlanner::class);
$planner->plan($account, $argv[2], $argv[3]);
$planner->dispatchReady($account->id);
PHP;
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '43316', 'DB_DATABASE' => 'bs_ads_shopify_test', 'DB_USERNAME' => 'bs_ads_test', 'DB_PASSWORD' => $database['password'], 'DB_URL' => false, 'DB_SOCKET' => '', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database'];
        $end = now($account->timezone)->subDay();
        $first = new Process([PHP_BINARY, '-r', $code, (string) $account->id, $end->copy()->subDays(8)->toDateString(), $end->copy()->subDays(2)->toDateString()], base_path(), $env, timeout: 25);
        $second = new Process([PHP_BINARY, '-r', $code, (string) $account->id, $end->copy()->subDays(5)->toDateString(), $end->toDateString()], base_path(), $env, timeout: 25);
        $first->start();
        $second->start();
        foreach ([$first, $second] as $process) $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $windows = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->get();
        foreach ($windows->groupBy('scope') as $scope) {
            $covered = [];
            foreach ($scope as $window) {
                for ($date = \Carbon\CarbonImmutable::parse($window->start_date); $date->lte(\Carbon\CarbonImmutable::parse($window->end_date)); $date = $date->addDay()) {
                    $this->assertArrayNotHasKey($date->toDateString(), $covered);
                    $covered[$date->toDateString()] = true;
                }
            }
            $this->assertCount(9, $covered);
        }
        $this->assertSame(1, $windows->where('state', 'queued')->count());
        $expired = $windows->firstWhere('state', 'queued');
        DB::table('meta_collection_windows')->where('id', $expired->id)->update(['lease_until' => now()->subMinute()]);
        $planner = app(MetaCollectionPlanner::class);
        $this->assertSame(1, $planner->dispatchReady($account->id));
        Http::fake();
        (new CollectMetaWindowJob($expired->id, $expired->lease_token))->handle(app(MetaWindowCollector::class), $planner);
        Http::assertNothingSent();
        $this->assertSame(1, DB::table('meta_collection_windows')->where('state', 'queued')->where('lease_until', '>=', now())->count());
    }
}
