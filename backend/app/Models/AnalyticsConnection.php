<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnalyticsConnection extends Model
{
    protected $fillable = [
        'client_id', 'name', 'property_id', 'property_name', 'timezone', 'currency', 'credentials',
        'lead_events', 'status', 'last_synced_at', 'last_healthy_at', 'last_error',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'lead_events' => 'array',
            'last_synced_at' => 'datetime',
            'last_healthy_at' => 'datetime',
        ];
    }

    public function client() { return $this->belongsTo(Client::class); }
    public function snapshots() { return $this->hasMany(ClientAnalyticsSnapshot::class); }
}
