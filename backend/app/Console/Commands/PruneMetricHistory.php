<?php

namespace App\Console\Commands;

use App\Models\MetricSnapshot;
use App\Models\AdAccount;
use App\Services\MetaCollectionPlanner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneMetricHistory extends Command
{
    protected $signature = 'performance:prune-history {--tiered : Review tiered Meta retention for pilot accounts} {--apply : Apply tiered retention after review} {--dry-run : Count candidates without removing history}';
    protected $description = 'Prune normalized metric history in bounded batches';
    public function handle(): int
    {
        if ($this->option('tiered')) return $this->tiered();
        $query = MetricSnapshot::where('metric_date', '<', now()->subMonthsNoOverflow(24)->toDateString());
        if ($this->option('dry-run')) {
            $this->info($query->count().' expired metric rows would be deleted.');
            return self::SUCCESS;
        }
        $deleted = 0;
        $query->select('id')->chunkById(1000, function ($rows) use (&$deleted) {
            $deleted += MetricSnapshot::whereIn('id', $rows->pluck('id'))->delete();
        });
        $this->info("Deleted $deleted expired metric row(s).");
        return self::SUCCESS;
    }

    private function tiered(): int
    {
        $apply = $this->option('apply') && ! $this->option('dry-run');
        AdAccount::where('platform', 'meta')->chunkById(100, function ($accounts) use ($apply) {
            foreach ($accounts as $account) {
                if (! MetaCollectionPlanner::enabled($account)) continue;
                foreach (config('meta_collection.history') as $scope => $days) {
                    $cutoff = now($account->timezone)->subDays($days)->toDateString();
                    $table = $scope === 'video' ? 'meta_video_metrics' : 'metric_snapshots';
                    $query = DB::table($table)->where('ad_account_id', $account->id)->where('metric_date', '<', $cutoff);
                    if ($scope !== 'video') $query->where('scope', $scope);
                    $query->whereNotExists(function ($q) use ($scope, $table) {
                        $q->selectRaw('1')->from('meta_collection_coverage')->whereColumn('meta_collection_coverage.ad_account_id', $table.'.ad_account_id')->whereColumn('meta_collection_coverage.metric_date', $table.'.metric_date')->where('meta_collection_coverage.scope', $scope)->where('retain_until', '>', now());
                    })->whereNotExists(function ($q) use ($scope, $table) {
                        $q->selectRaw('1')->from('meta_collection_windows')->whereColumn('meta_collection_windows.ad_account_id', $table.'.ad_account_id')->where('meta_collection_windows.scope', $scope)->whereIn('state', ['pending', 'queued', 'running', 'retry'])->whereColumn('meta_collection_windows.start_date', '<=', $table.'.metric_date')->whereColumn('meta_collection_windows.end_date', '>=', $table.'.metric_date');
                    });
                    $count = (clone $query)->count();
                    $this->line("Account {$account->id} {$scope}: {$count} expired rows".($apply ? '' : ' (dry run)'));
                    if (! $apply) continue;
                    (clone $query)->select('id')->chunkById(1000, function ($rows) use ($account, $query) {
                        DB::transaction(function () use ($account, $query, $rows) {
                            if (AdAccount::whereKey($account->id)->lockForUpdate()->first()) (clone $query)->whereIn('id', $rows->pluck('id'))->delete();
                        });
                    });
                    DB::transaction(function () use ($account, $scope, $table, $cutoff) {
                        if (! AdAccount::whereKey($account->id)->lockForUpdate()->first()) return;
                        DB::table('meta_collection_coverage')->where('ad_account_id', $account->id)->where('scope', $scope)->where('metric_date', '<', $cutoff)->where(fn ($q) => $q->whereNull('retain_until')->orWhere('retain_until', '<=', now()))->whereNotExists(function ($q) use ($table, $scope) {
                            $q->selectRaw('1')->from($table)->whereColumn($table.'.ad_account_id', 'meta_collection_coverage.ad_account_id')->whereColumn($table.'.metric_date', 'meta_collection_coverage.metric_date');
                            if ($scope !== 'video') $q->where($table.'.scope', $scope);
                        })->delete();
                    });
                }
            }
        });
        return self::SUCCESS;
    }
}
