<?php

return [
    // Enable for pilot accounts after legacy collection jobs have drained.
    'enabled' => env('META_WINDOW_COLLECTION_ENABLED', false),
    'pilot_accounts' => array_values(array_filter(array_map('intval', explode(',', (string) env('META_WINDOW_COLLECTION_ACCOUNTS', ''))))),
    'history' => ['account' => 365, 'campaign' => 180, 'ad_group' => 90, 'ad' => 90, 'video' => 60],
    'daily_refresh_days' => (int) env('META_DAILY_REFRESH_DAYS', 7),
    'weekly_refresh_days' => (int) env('META_WEEKLY_REFRESH_DAYS', 28),
    'window_days' => (int) env('META_COLLECTION_WINDOW_DAYS', 7),
    'max_window_rows' => (int) env('META_COLLECTION_MAX_WINDOW_ROWS', 10000),
    'max_window_bytes' => (int) env('META_COLLECTION_MAX_WINDOW_BYTES', 32000000),
    'target_window_seconds' => (int) env('META_COLLECTION_TARGET_WINDOW_SECONDS', 120),
    'max_attempts' => (int) env('META_COLLECTION_MAX_ATTEMPTS', 5),
    'lease_seconds' => 420,
    'queued_lease_seconds' => 1800,
    'metadata_refresh_hours' => (int) env('META_COLLECTION_METADATA_REFRESH_HOURS', 24),
    'max_parallel_per_connection' => (int) env('META_COLLECTION_CONNECTION_CONCURRENCY', 2),
    'max_parallel_total' => (int) env('META_COLLECTION_CONCURRENCY', 4),
    'async_enabled' => env('META_COLLECTION_ASYNC_ENABLED', false),
    'async_min_rows' => (int) env('META_COLLECTION_ASYNC_MIN_ROWS', 5000),
    'on_demand_retention_days' => (int) env('META_COLLECTION_ON_DEMAND_RETENTION_DAYS', 30),
    'legacy_snapshot_audit' => env('META_LEGACY_SNAPSHOT_AUDIT_ENABLED', false),
    // Currency scales used only for Meta budget metadata; unknown currencies retain native diagnostics.
    'budget_currency_minor_units' => ['INR' => 2, 'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'AUD' => 2, 'CAD' => 2, 'SGD' => 2, 'AED' => 2, 'SAR' => 2, 'JPY' => 0, 'KRW' => 0],
];
