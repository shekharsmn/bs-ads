<?php

namespace App\Services;

use App\Jobs\CollectAccountMetricsJob;
use App\Jobs\CollectClientAnalyticsJob;
use App\Jobs\QueueHeartbeatJob;
use App\Models\AdAccount;
use App\Models\Client;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class WorkloadQueue
{
    public function clientAnalytics(int $client, ?string $start = null, ?string $end = null, ?string $refresh = null, bool $sync = false): bool
    {
        if (! Client::query()->whereKey($client)->whereNotNull('primary_analytics_connection_id')->exists()) return false;
        $job = new CollectClientAnalyticsJob($client, $start, $end, $refresh);
        if ($sync) {
            CollectClientAnalyticsJob::dispatchSync($client, $start, $end, $refresh);
        } else {
            dispatch($job);
        }
        return true;
    }

    public function collection(int $account, ?string $start = null, ?string $end = null, ?string $refresh = null, bool $sync = false, bool $rerunIfActive = false): bool
    {
        $model = AdAccount::find($account);
        if ($model && MetaCollectionPlanner::enabled($model)) {
            if ($refresh !== null && $start === null) {
                $last = \Carbon\CarbonImmutable::now($model->timezone)->subDay();
                $end = $last->toDateString();
                $start = $last->subDays(max(1, (int) config('meta_collection.daily_refresh_days')) - 1)->toDateString();
            }
            $planner = app(MetaCollectionPlanner::class);
            $count = $planner->plan($model, $start, $end, $refresh !== null || $rerunIfActive);
            do {
                $dispatched = $planner->dispatchReady($account, $sync);
            } while ($sync && $dispatched);
            return $count > 0;
        }
        $job = new CollectAccountMetricsJob($account, $start, $end, $refresh);
        $jobs = $this->jobs();
        if ($jobs === null && ! $sync) {
            dispatch($job);

            return true;
        }

        // This also excludes synchronous CLI collection while an account has queued work.
        $lock = Cache::lock('operations:collection-admission:'.$account, $sync ? 1800 : 15);
        if (! $lock->get()) {
            return false;
        }

        try {
            $enqueue = function () use ($job, $jobs, $account, $start, $end, $sync, $rerunIfActive) {
                if (! AdAccount::query()->whereKey($account)->lockForUpdate()->first(['id'])) {
                    return false;
                }
                if ($jobs !== null) {
                    foreach ($jobs->where('queue', $job->queue)->where('payload->displayName', CollectAccountMetricsJob::class)->select('payload', 'reserved_at')->cursor() as $row) {
                        $fields = self::fields($row->payload, CollectAccountMetricsJob::class);
                        if (($fields['adAccountId'] ?? null) === $account &&
                            ($sync || ($fields['startDate'] === $start && $fields['endDate'] === $end))) {
                            $retryAfter = (int) config('queue.connections.'.config('queue.default').'.retry_after');
                            $activelyReserved = $row->reserved_at !== null && (int) $row->reserved_at > now()->timestamp - $retryAfter;
                            if ($rerunIfActive && ! $sync && $activelyReserved) {
                                continue;
                            }

                            return false;
                        }
                    }
                }
                if (! $sync) {
                    // Insert on the same database connection while the account row is locked.
                    Queue::push($job->beforeCommit(), queue: $job->queue);
                }

                return true;
            };
            $accepted = DB::transaction($enqueue, 3);
            if ($accepted && $sync) {
                CollectAccountMetricsJob::dispatchSync($account, $start, $end, $refresh);
            }

            return $accepted;
        } finally {
            $lock->release();
        }
    }

    public function heartbeat(string $workload, string $queue): void
    {
        $jobs = $this->jobs();
        if ($jobs !== null) {
            foreach ($jobs->where('queue', $queue)->where('payload->displayName', QueueHeartbeatJob::class)->select('payload')->cursor() as $row) {
                if ((self::fields($row->payload, QueueHeartbeatJob::class)['workload'] ?? null) === $workload) {
                    return;
                }
            }
        }
        QueueHeartbeatJob::dispatch($workload, $queue);
    }

    public function jobs(): ?Builder
    {
        $connection = config('queue.default');
        $settings = config('queue.connections.'.$connection);
        if (($settings['driver'] ?? null) !== 'database') {
            return null;
        }
        if (DB::connection($settings['connection'] ?? null) !== DB::connection()) {
            throw new \LogicException('Workload admission requires the queue and application to share a database connection.');
        }

        return DB::table($settings['table']);
    }

    public static function fields(string $payload, string $class): ?array
    {
        $data = json_decode($payload, true);
        if (($data['displayName'] ?? null) !== $class || ! is_string($data['data']['command'] ?? null)) {
            return null;
        }
        // Inspect only known payloads without instantiating any serialized classes.
        $fields = (array) @unserialize($data['data']['command'], ['allowed_classes' => false, 'max_depth' => 8]);
        if (($fields['__PHP_Incomplete_Class_Name'] ?? null) !== $class) {
            return null;
        }
        if ($class === QueueHeartbeatJob::class && ! is_string($fields['workload'] ?? null)) {
            return null;
        }
        if ($class === CollectAccountMetricsJob::class &&
            (! is_int($fields['adAccountId'] ?? null) || ! array_key_exists('startDate', $fields) || ! array_key_exists('endDate', $fields) ||
                ($fields['startDate'] !== null && ! is_string($fields['startDate'])) ||
                ($fields['endDate'] !== null && ! is_string($fields['endDate'])))) {
            return null;
        }
        if ($class === CollectClientAnalyticsJob::class &&
            (! is_int($fields['clientId'] ?? null) || ! array_key_exists('startDate', $fields) || ! array_key_exists('endDate', $fields))) {
            return null;
        }

        return $fields;
    }
}
