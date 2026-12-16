<?php

namespace Tests\MySql;

use Illuminate\Support\Facades\DB;

// Run the actual API regressions on MySQL as well as SQLite. Guard before
// RefreshDatabase can migrate anything, even if invoked with the wrong config.
class AdLibraryApiMySqlTest extends \Tests\Feature\AdLibraryApiTest
{
    public function refreshDatabase(): void
    {
        $config = DB::connection()->getConfig();
        if ($config['driver'] !== 'mysql' || $config['host'] !== '127.0.0.1' ||
            (int) $config['port'] !== 43316 || $config['database'] !== 'bs_ads_shopify_test' ||
            $config['username'] !== 'bs_ads_test' || ! empty($config['unix_socket'])) {
            throw new \RuntimeException('Refusing Ad Library MySQL tests outside the disposable database.');
        }
        parent::refreshDatabase();
    }
}
