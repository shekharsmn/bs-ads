<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientAnalyticsSnapshot extends Model
{
    protected $fillable = ['client_id', 'analytics_connection_id', 'metric_date', 'channel_group', 'sessions', 'add_to_carts', 'checkouts', 'purchases', 'leads', 'collected_at'];

    protected function casts(): array
    {
        return ['metric_date' => 'date', 'sessions' => 'float', 'add_to_carts' => 'float', 'checkouts' => 'float', 'purchases' => 'float', 'leads' => 'float', 'collected_at' => 'datetime'];
    }

    public function client() { return $this->belongsTo(Client::class); }
    public function analyticsConnection() { return $this->belongsTo(AnalyticsConnection::class); }
}
