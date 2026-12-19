<?php

namespace Tests\MySql;

use App\Models\AdLibrarySearch;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdLibraryConcurrencyTest extends TestCase
{
    public function test_two_processes_cannot_scrape_the_same_run(): void
    {
        $database = DB::connection()->getConfig();
        if (! app()->environment('testing') || $database['driver'] !== 'mysql' ||
            $database['host'] !== '127.0.0.1' || (int) $database['port'] !== 43316 ||
            $database['database'] !== 'bs_ads_shopify_test' || $database['username'] !== 'bs_ads_test' ||
            ! empty($database['unix_socket'])) {
            throw new \RuntimeException('Refusing concurrency test outside the disposable database.');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
        $search = AdLibrarySearch::create(['company_name' => 'Fixture', 'company_type' => 'competitor', 'name' => 'Fixture', 'search_mode' => 'keyword', 'query' => 'shoes']);
        $run = $search->runs()->create(['status' => 'pending']);
        $calls = tempnam(sys_get_temp_dir(), 'ad-library-calls-');
        $release = $calls.'.release';
        $code = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$provider = new class($argv[2], $argv[3]) implements App\Services\AdLibrary\AdLibraryProvider {
    public function __construct(private string $calls, private string $release) {}
    public function scrape(App\Models\AdLibraryRun $run): array {
        file_put_contents($this->calls, "called\n", FILE_APPEND | LOCK_EX);
        $deadline = microtime(true) + 10;
        while (! file_exists($this->release) && microtime(true) < $deadline) { usleep(10000); }
        return ['status' => 'complete', 'ads' => [['ad_id' => 'one']]];
    }
};
(new App\Jobs\RunAdLibraryScrapeJob((int) $argv[1]))->handle($provider);
PHP;
        $environment = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '43316',
            'DB_DATABASE' => 'bs_ads_shopify_test', 'DB_USERNAME' => 'bs_ads_test', 'DB_PASSWORD' => $database['password'],
            'DB_URL' => false, 'DB_SOCKET' => '', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database'];
        $first = new Process([PHP_BINARY, '-r', $code, (string) $run->id, $calls, $release], base_path(), $environment, timeout: 15);
        $second = new Process([PHP_BINARY, '-r', $code, (string) $run->id, $calls, $release], base_path(), $environment, timeout: 5);
        try {
            $first->start();
            $deadline = microtime(true) + 5;
            while (file_get_contents($calls) === '' && microtime(true) < $deadline && $first->isRunning()) {
                usleep(10000);
            }
            $this->assertSame("called\n", file_get_contents($calls), $first->getErrorOutput());
            $this->assertSame(0, $second->run(), $second->getErrorOutput());
            touch($release);
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame("called\n", file_get_contents($calls));
            $this->assertSame(1, $run->fresh()->result_count);
        } finally {
            touch($release);
            $first->stop();
            $second->stop();
            @unlink($calls);
            @unlink($release);
        }
    }
}
