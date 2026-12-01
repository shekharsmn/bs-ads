<?php
// Disposable integration test only. Never load application .env credentials.
require __DIR__.'/../backend/vendor/autoload.php';

$capsule = new Illuminate\Database\Capsule\Manager;
$capsule->addConnection([
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 43327,
    'database' => 'bs_ads_proxy_test', 'username' => 'bs_ads_proxy_test',
    'password' => 'disposable-proxy-fixture', 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
    'options' => [PDO::ATTR_TIMEOUT => 2],
]);
$connection = $capsule->getConnection();
$connection->selectOne('select 1');
$connection->getSchemaBuilder()->create('jobs', function (Illuminate\Database\Schema\Blueprint $table) {
    $table->bigIncrements('id');
    $table->string('queue');
    $table->longText('payload');
    $table->unsignedTinyInteger('attempts');
    $table->unsignedInteger('reserved_at')->nullable();
    $table->unsignedInteger('available_at');
    $table->unsignedInteger('created_at');
});
$queue = new Illuminate\Queue\DatabaseQueue($connection, 'jobs');
$queue->setContainer($capsule->getContainer());
$queue->pushRaw('{"fixture":1}');
$queue->pop()->delete();
$queue->pushRaw('{"fixture":2}');
echo "CONNECTED\n";
flush();
// The coordinator restarts only its disposable MySQL container before continuing.
fgets(STDIN);
try {
    $connection->selectOne('select 1');
    $job = $queue->pop();
    if (!$job || $job->attempts() !== 1) throw new RuntimeException('Queued fixture missing or duplicated');
    $job->delete();
    if ($queue->size() !== 0) throw new RuntimeException('Unexpected remaining jobs');
    echo "RECOVERED\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Long-lived Laravel connection did not recover.\n");
    exit(1);
}
