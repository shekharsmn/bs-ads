<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetricSnapshot extends Model
{
    protected $fillable = ['ad_account_id', 'campaign_id', 'ad_group_id', 'ad_id', 'scope', 'scope_key', 'metric_date', 'currency', 'spend', 'impressions', 'reach', 'clicks', 'link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases', 'conversions', 'leads', 'purchases', 'installs', 'conversion_value', 'funnel_source', 'funnel_diagnostics', 'mapping_version', 'collected_at'];

    protected function casts(): array
    {
        return ['metric_date' => 'date', 'collected_at' => 'datetime', 'spend' => 'decimal:6', 'link_clicks' => 'decimal:6', 'page_visits' => 'decimal:6', 'add_to_carts' => 'decimal:6', 'checkouts' => 'decimal:6', 'funnel_leads' => 'decimal:6', 'funnel_purchases' => 'decimal:6', 'conversions' => 'decimal:6', 'leads' => 'decimal:6', 'purchases' => 'decimal:6', 'installs' => 'decimal:6', 'conversion_value' => 'decimal:6', 'funnel_diagnostics' => 'array'];
    }

    public function setMetricDateAttribute($value): void
    {
        $this->attributes['metric_date'] = $value === null ? null : \Carbon\CarbonImmutable::parse($value)->toDateString();
    }

    public function adAccount()
    {
        return $this->belongsTo(AdAccount::class);
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    public function adGroup()
    {
        return $this->belongsTo(AdGroup::class);
    }

    public function ad()
    {
        return $this->belongsTo(Ad::class);
    }
}
