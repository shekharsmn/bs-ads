<?php

namespace App\Services;

use App\Enums\Platform;
use App\Jobs\CollectMetaWindowJob;
use App\Models\AdAccount;
use App\Models\ConversionMapping;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class MetaCollectionPlanner
{
    public static function enabled(AdAccount $account): bool
    {
        $accounts = config('meta_collection.pilot_accounts', []);
        return $account->platform === Platform::Meta && config('meta_collection.enabled') && (! $accounts || in_array($account->id, $accounts, true));
    }

    public static function mappingVersion(AdAccount $account): int
    {
        return (int) (ConversionMapping::where('client_id', $account->client_id)->where('platform', 'meta')->max('version') ?? 1);
    }

    public function plan(AdAccount $account, ?string $start = null, ?string $end = null, bool $refresh = false, bool $tiered = false): int
    {
        if ($account->temporary) return 0;
        return DB::transaction(function () use ($account, $start, $end, $refresh, $tiered) {
            $account = AdAccount::query()->where('status', 'active')->where(fn ($q) => $q->where('temporary', true)->orWhereHas('client', fn ($client) => $client->where('active', true)))->lockForUpdate()->find($account->id);
            if (! $account) return 0;
            $today = CarbonImmutable::now($account->timezone)->startOfDay();
            $anchor = $today->subDay();
            $last = $end ? CarbonImmutable::parse($end, $account->timezone)->min($anchor) : $anchor;
            $version = self::mappingVersion($account);
            $this->seedObservedCoverage($account, $anchor, $version);
            $dailyDays = max(1, (int) ($account->meta_collection_policy['daily_refresh_days'] ?? config('meta_collection.daily_refresh_days')));
            $weeklyDays = max($dailyDays, (int) ($account->meta_collection_policy['weekly_refresh_days'] ?? config('meta_collection.weekly_refresh_days')));
            $count = 0;
            foreach (config('meta_collection.history') as $scope => $days) {
                $first = $start ? CarbonImmutable::parse($start, $account->timezone) : $anchor->subDays($days - 1);
                if ($tiered) $first = $first->max($anchor->subDays($days - 1));
                if ($first->gt($last)) continue;
                $range = [$first->toDateString(), $last->toDateString()];
                if ($tiered && $account->temporary) {
                    // Supersede unstarted out-of-policy history and retry failed in-policy windows.
                    DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->where('scope', $scope)
                        ->where(fn ($q) => $q->whereIn('state', ['pending', 'retry', 'blocked'])->where('end_date', '<', $anchor->subDays($days - 1)->toDateString())
                            ->orWhere(fn ($q) => $q->where('state', 'blocked')->where('start_date', '>=', $range[0])->where('end_date', '<=', $range[1])))
                        ->update(['state' => 'split', 'error_code' => null, 'updated_at' => now()]);
                }
                $retainUntil = $start !== null ? now()->addDays(max(1, (int) config('meta_collection.on_demand_retention_days'))) : null;
                if ($retainUntil) DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->whereBetween('metric_date', $range)->where(fn ($q) => $q->whereNull('retain_until')->orWhere('retain_until', '<', $retainUntil))->update(['retain_until' => $retainUntil]);
                if ($retainUntil) DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->where('scope', $scope)->where('start_date', '<=', $range[1])->where('end_date', '>=', $range[0])->whereIn('state', ['pending', 'queued', 'running', 'retry'])->where(fn ($q) => $q->whereNull('retain_until')->orWhere('retain_until', '<', $retainUntil))->update(['retain_until' => $retainUntil]);
                $coverage = DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->where('mapping_version', $version)->whereBetween('metric_date', $range)->get()->keyBy('metric_date');
                $windows = DB::table('meta_collection_windows')->where('ad_account_id', $account->id)->where('scope', $scope)->where('start_date', '<=', $range[1])->where('end_date', '>=', $range[0])->whereIn('state', ['pending', 'queued', 'running', 'retry', 'blocked'])->get();
                $claimed = [];
                foreach ($windows as $window) {
                    if ($window->state === 'blocked' && ($refresh || $start !== null || (int) $window->mapping_version !== $version)) continue;
                    for ($day = CarbonImmutable::parse($window->start_date); $day->lte(CarbonImmutable::parse($window->end_date)); $day = $day->addDay()) $claimed[$day->toDateString()] = true;
                }
                // Preserve previously collected historical rows; verify those days on demand.
                $legacy = DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->whereBetween('metric_date', $range)->where(fn ($q) => $q->whereNull('verified_at')->orWhere('mapping_version', '!=', $version))->distinct()->pluck('metric_date')->flip();
                $needed = [];
                for ($day = $last; $day->gte($first); $day = $day->subDay()) {
                    $date = $day->toDateString();
                    if (isset($claimed[$date])) continue;
                    $age = (int) $day->diffInDays($anchor, true);
                    $verified = $coverage->get($date);
                    if (! $refresh && $verified?->verified_at) {
                        if ($start !== null) continue;
                        $verifiedAt = CarbonImmutable::parse($verified->verified_at)->setTimezone($account->timezone);
                        $daily = $age < $dailyDays && $verifiedAt->lt($today);
                        $weekly = $age >= $dailyDays && $age < $weeklyDays && $verifiedAt->lt($today->subDays(6));
                        if (! $daily && ! $weekly) continue;
                    }
                    if (! $refresh && $start === null && $age >= 60 && $legacy->has($date)) continue;
                    $priority = match (true) { $age < 7 => 0, $age < 30 => 1, $age < 60 => 2, $age < 90 => 3, default => 4 };
                    if ($scope === 'video') $priority = max(3, $priority);
                    $needed[$priority][] = $date;
                }
                $size = $this->windowSize($account->id, $scope);
                foreach ($needed as $priority => $dates) {
                    $batch = [];
                    foreach ($dates as $date) {
                        if ($batch && (count($batch) >= $size || CarbonImmutable::parse(end($batch))->subDay()->toDateString() !== $date)) {
                            $this->insert($account->id, $scope, $batch, $version, $priority, $retainUntil);
                            $count++;
                            $batch = [];
                        }
                        $batch[] = $date;
                    }
                    if ($batch) {
                        $this->insert($account->id, $scope, $batch, $version, $priority, $retainUntil);
                        $count++;
                    }
                }
            }
            return $count;
        }, 3);
    }

    private function seedObservedCoverage(AdAccount $account, CarbonImmutable $anchor, int $version): void
    {
        if ($account->meta_coverage_seeded_at) return;
        foreach (config('meta_collection.history') as $scope => $days) {
            if ($scope === 'video') continue;
            $observations = DB::table('metric_snapshots')->where('ad_account_id', $account->id)->where('scope', $scope)->where('metric_date', '>=', $anchor->subDays($days - 1)->toDateString())->where('metric_date', '<', $anchor->addDay()->toDateString())
                ->selectRaw('metric_date, COUNT(*) AS row_count')->groupBy('metric_date')->get()->map(fn ($row) => ['ad_account_id' => $account->id, 'scope' => $scope, 'metric_date' => substr((string) $row->metric_date, 0, 10), 'mapping_version' => $version, 'row_count' => $row->row_count, 'verified_at' => null])->all();
            foreach (array_chunk($observations, 100) as $chunk) DB::table('meta_collection_coverage')->insertOrIgnore($chunk);
        }
        $account->forceFill(['meta_coverage_seeded_at' => now()])->save();
    }

    private function windowSize(int $accountId, string $scope): int
    {
        $max = max(1, min(14, (int) config('meta_collection.window_days')));
        $recent = DB::table('meta_collection_windows')->where('ad_account_id', $accountId)->where('scope', $scope)->where('state', 'complete')->latest('completed_at')->first();
        if (! $recent || ! $recent->row_count) return $scope === 'ad' || $scope === 'video' ? min(2, $max) : $max;
        $days = CarbonImmutable::parse($recent->start_date)->diffInDays(CarbonImmutable::parse($recent->end_date)) + 1;
        $density = $recent->row_count / $days;
        $limits = [$max, (int) floor(config('meta_collection.max_window_rows') / $density)];
        if ($recent->response_bytes) $limits[] = (int) floor(config('meta_collection.max_window_bytes') / ($recent->response_bytes / $days));
        if ($recent->started_at && $recent->completed_at) {
            $seconds = CarbonImmutable::parse($recent->started_at)->diffInSeconds(CarbonImmutable::parse($recent->completed_at), true);
            if ($seconds > 0) $limits[] = (int) floor(config('meta_collection.target_window_seconds') / ($seconds / $days));
        }
        return max(1, min($limits));
    }

    private function insert(int $account, string $scope, array $dates, int $version, int $priority, $retainUntil = null): void
    {
        $async = false;
        if (config('meta_collection.async_enabled') && in_array($scope, ['ad', 'video'], true)) {
            $recent = DB::table('meta_collection_windows')->where('ad_account_id', $account)->where('scope', $scope)->where('state', 'complete')->latest('completed_at')->first();
            if ($recent && $recent->row_count) {
                $density = $recent->row_count / (CarbonImmutable::parse($recent->start_date)->diffInDays(CarbonImmutable::parse($recent->end_date), true) + 1);
                $estimated = $density * (CarbonImmutable::parse(min($dates))->diffInDays(CarbonImmutable::parse(max($dates)), true) + 1);
                $async = $estimated >= config('meta_collection.async_min_rows');
            }
        }
        DB::table('meta_collection_windows')->insert(['ad_account_id' => $account, 'scope' => $scope, 'start_date' => min($dates), 'end_date' => max($dates), 'mapping_version' => $version, 'priority' => $priority, 'state' => 'pending', 'use_async' => $async, 'retain_until' => $retainUntil, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function dispatchReady(?int $accountId = null, bool $sync = false): int
    {
        $query = DB::table('meta_collection_windows')->where(function ($q) {
            $q->whereIn('state', ['pending', 'retry'])->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))
                ->orWhere(fn ($q) => $q->whereIn('state', ['queued', 'running'])->where('lease_until', '<', now()));
        });
        $query->whereIn('ad_account_id', AdAccount::query()->where('status', 'active')->where('platform', 'meta')->where(fn ($q) => $q->where('temporary', true)->orWhereHas('client', fn ($client) => $client->where('active', true)))->select('id'));
        if ($pilotAccounts = config('meta_collection.pilot_accounts', [])) $query->whereIn('ad_account_id', $pilotAccounts);
        if ($accountId !== null) $query->where('ad_account_id', $accountId);
        $accounts = (clone $query)->select('ad_account_id')->selectRaw('MIN(priority) AS best_priority, MIN(created_at) AS oldest')->groupBy('ad_account_id')->orderBy('best_priority')
            ->orderByRaw('(SELECT MAX(completed_at) FROM meta_collection_windows AS previous WHERE previous.ad_account_id = meta_collection_windows.ad_account_id) ASC')
            ->orderBy('oldest')->orderBy('ad_account_id')->limit(100)->get();
        $dispatched = 0;
        foreach ($accounts as $candidate) {
            $lock = Cache::lock('meta-collection:admission', 15);
            if (! $lock->get()) continue;
            try { $claim = $this->claim($candidate->ad_account_id); } finally { $lock->release(); }
            if (! $claim) continue;
            if ($sync) CollectMetaWindowJob::dispatchSync($claim['id'], $claim['token'], $claim['historical']);
            else {
                try {
                    CollectMetaWindowJob::dispatch($claim['id'], $claim['token'], $claim['historical']);
                } catch (\Throwable $error) {
                    DB::table('meta_collection_windows')->where('id', $claim['id'])->where('lease_token', $claim['token'])->where('state', 'queued')->update(['state' => 'retry', 'retry_at' => now()->addMinute(), 'lease_token' => null, 'lease_until' => null, 'error_code' => 'queue_dispatch_failed']);
                    continue;
                }
            }
            $dispatched++;
        }
        return $dispatched;
    }

    private function claim(int $accountId): ?array
    {
        return DB::transaction(function () use ($accountId) {
            $account = AdAccount::where('status', 'active')->where(fn ($q) => $q->where('temporary', true)->orWhereHas('client', fn ($client) => $client->where('active', true)))->lockForUpdate()->find($accountId);
            if (! $account || ! self::enabled($account)) return null;
            if (Cache::has('meta-collection:cooldown:'.$account->platform_connection_id)) return null;
            $windows = DB::table('meta_collection_windows')->where('ad_account_id', $accountId);
            if ((clone $windows)->whereIn('state', ['queued', 'running'])->where('lease_until', '>=', now())->exists()) return null;
            DB::table('platform_connections')->where('id', $account->platform_connection_id)->lockForUpdate()->first(['id']);
            $active = DB::table('meta_collection_windows')->whereIn('state', ['queued', 'running'])->where('lease_until', '>=', now());
            if ((clone $active)->count() >= max(1, (int) config('meta_collection.max_parallel_total'))) return null;
            if ((clone $active)->join('ad_accounts', 'ad_accounts.id', '=', 'meta_collection_windows.ad_account_id')->where('ad_accounts.platform_connection_id', $account->platform_connection_id)->count() >= max(1, (int) config('meta_collection.max_parallel_per_connection'))) return null;
            $expired = (clone $windows)->whereIn('state', ['queued', 'running'])->where('lease_until', '<', now());
            DB::table('meta_collection_staging')->whereIn('window_id', (clone $expired)->select('id'))->delete();
            $expired->update(['state' => 'retry', 'lease_token' => null, 'lease_until' => null, 'retry_at' => now(), 'error_code' => 'lease_expired']);
            (clone $windows)->where('state', 'retry')->where('attempts', '>=', config('meta_collection.max_attempts'))->update(['state' => 'blocked']);
            $window = (clone $windows)->whereIn('state', ['pending', 'retry'])->where(fn ($q) => $q->whereNull('retry_at')->orWhere('retry_at', '<=', now()))->orderBy('priority')->orderByDesc('end_date')->orderBy('id')->first();
            if (! $window) return null;
            if ($window->state === 'pending') {
                $first = CarbonImmutable::parse($window->start_date);
                $last = CarbonImmutable::parse($window->end_date);
                $size = $this->windowSize($accountId, $window->scope);
                if ($first->diffInDays($last, true) + 1 > $size) {
                    for ($day = $last; $day->gte($first); $day = $day->subDays($size)) {
                        $this->insert($accountId, $window->scope, [$day->subDays($size - 1)->max($first)->toDateString(), $day->toDateString()], $window->mapping_version, $window->priority, $window->retain_until);
                    }
                    DB::table('meta_collection_windows')->where('id', $window->id)->update(['state' => 'split', 'error_code' => null, 'updated_at' => now()]);
                    $window = (clone $windows)->where('state', 'pending')->where('scope', $window->scope)->where('priority', $window->priority)->where('end_date', $window->end_date)->orderByDesc('id')->first();
                    if (! $window) return null;
                }
            }
            if ($window->priority >= 3 && (clone $active)->where('priority', '>=', 3)->count() >= max(1, (int) config('meta_collection.max_parallel_total') - 1)) return null;
            $token = (string) Str::uuid();
            DB::table('meta_collection_windows')->where('id', $window->id)->update(['state' => 'queued', 'lease_token' => $token, 'lease_until' => now()->addSeconds(config('meta_collection.queued_lease_seconds')), 'updated_at' => now()]);
            return ['id' => $window->id, 'token' => $token, 'historical' => $window->priority >= 3];
        }, 3);
    }

    public function fail(object $window, string $token, MetaCollectionException $error): void
    {
        DB::transaction(function () use ($window, $token, $error) {
            if (! AdAccount::whereKey($window->ad_account_id)->lockForUpdate()->first()) return;
            $current = DB::table('meta_collection_windows')->where('id', $window->id)->where('lease_token', $token)->where('state', 'running')->first();
            if (! $current) return;
            $first = CarbonImmutable::parse($current->start_date);
            $last = CarbonImmutable::parse($current->end_date);
            $state = 'blocked';
            $updates = [];
            if ($error->reason === 'async_report_pending') {
                $state = 'retry';
                $updates['attempts'] = max(0, (int) $current->attempts - 1);
            } elseif ($error->split && $first->lt($last)) {
                $middle = $first->addDays((int) floor($first->diffInDays($last) / 2));
                $this->insert($current->ad_account_id, $current->scope, [$first->toDateString(), $middle->toDateString()], $current->mapping_version, $current->priority, $current->retain_until);
                $this->insert($current->ad_account_id, $current->scope, [$middle->addDay()->toDateString(), $last->toDateString()], $current->mapping_version, $current->priority, $current->retain_until);
                $state = 'split';
            } elseif ($error->retryable && $current->attempts < config('meta_collection.max_attempts')) {
                $state = 'retry';
                if ($error->split && config('meta_collection.async_enabled')) {
                    $updates['use_async'] = true;
                    $updates['provider_report_id'] = null;
                    $updates['provider_report_started_at'] = null;
                }
            }
            $delay = max($error->retryAfter, min(3600, 30 * (2 ** min(7, $current->attempts))) + random_int(0, 30));
            DB::table('meta_collection_windows')->where('id', $current->id)->update($updates + ['state' => $state, 'error_code' => $error->reason, 'retry_at' => $state === 'retry' ? now()->addSeconds($delay) : null, 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
            if ($state === 'blocked' && preg_match('/^meta_\d+_(190|10|200)_/', $error->reason, $matches)) {
                $account = AdAccount::find($current->ad_account_id);
                $account?->update(['last_error' => $error->reason]);
                if ($matches[1] === '190') $account?->connection?->update(['status' => 'error', 'last_error' => $error->reason]);
            }
            DB::table('meta_collection_staging')->where('window_id', $current->id)->where('lease_token', $token)->delete();
        }, 3);
    }
}
