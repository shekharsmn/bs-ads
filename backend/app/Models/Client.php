<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    protected $fillable = ['name', 'slug', 'timezone', 'currency', 'objective', 'primary_analytics_connection_id', 'analytics_lead_event', 'goals', 'chat_visibility', 'google_chat_webhook', 'active', 'portal_enabled'];

    protected $hidden = ['google_chat_webhook'];
    protected $appends = ['google_chat_webhook_configured'];

    protected function casts(): array
    {
        return ['goals' => 'array', 'google_chat_webhook' => 'encrypted', 'active' => 'boolean', 'portal_enabled' => 'boolean'];
    }

    public function users() { return $this->belongsToMany(User::class)->withTimestamps(); }
    public function connections() { return $this->hasMany(PlatformConnection::class); }
    public function adAccounts() { return $this->hasMany(AdAccount::class); }
    public function analyticsConnections() { return $this->hasMany(AnalyticsConnection::class); }
    public function primaryAnalyticsConnection() { return $this->belongsTo(AnalyticsConnection::class, 'primary_analytics_connection_id'); }
    public function analyticsSnapshots() { return $this->hasMany(ClientAnalyticsSnapshot::class); }
    public function alertRules() { return $this->hasMany(AlertRule::class); }
    public function conversionMappings() { return $this->hasMany(ConversionMapping::class); }
    public function incidents() { return $this->hasMany(AlertIncident::class); }
    public function reportSchedules() { return $this->hasMany(ReportSchedule::class); }
    public function reportRuns() { return $this->hasMany(ReportRun::class); }
    public function adLibrarySearches() { return $this->hasMany(AdLibrarySearch::class, 'related_client_id'); }
    public function adLibraryAudits() { return $this->hasMany(AdLibraryAudit::class, 'related_client_id'); }
    public function portalAccountScopes() { return $this->hasMany(ClientPortalAccountScope::class); }
    public function getGoogleChatWebhookConfiguredAttribute(): bool { return filled($this->google_chat_webhook); }
}
