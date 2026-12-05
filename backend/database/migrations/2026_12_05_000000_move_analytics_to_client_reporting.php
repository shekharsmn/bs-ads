<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->foreignId('primary_analytics_connection_id')->nullable()->after('objective')->constrained('analytics_connections')->nullOnDelete();
            $table->string('analytics_lead_event', 100)->default('generate_lead')->after('primary_analytics_connection_id');
        });
        Schema::create('client_analytics_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analytics_connection_id')->constrained('analytics_connections')->cascadeOnDelete();
            $table->date('metric_date');
            $table->string('channel_group', 100)->default('Unassigned');
            foreach (['sessions', 'add_to_carts', 'checkouts', 'purchases', 'leads'] as $column) {
                $table->decimal($column, 20, 6)->default(0);
            }
            $table->timestamp('collected_at')->nullable();
            $table->timestamps();
            $table->unique(['analytics_connection_id', 'metric_date', 'channel_group'], 'client_analytics_daily_channel_unique');
            $table->index(['client_id', 'metric_date']);
        });
        DB::table('analytics_connections')->orderBy('id')->get()->groupBy('client_id')->each(function ($connections, $clientId): void {
            $primary = $connections->first();
            $leadEvents = json_decode((string) ($primary->lead_events ?? ''), true);
            DB::table('clients')->where('id', $clientId)->update([
                'primary_analytics_connection_id' => $primary->id,
                'analytics_lead_event' => is_array($leadEvents) && filled($leadEvents[0] ?? null) ? $leadEvents[0] : 'generate_lead',
            ]);
        });
        DB::table('metric_snapshots')->where('funnel_source', 'ga4')->update([
            'page_visits' => null, 'add_to_carts' => null, 'checkouts' => null,
            'funnel_leads' => DB::raw('leads'), 'funnel_purchases' => DB::raw('purchases'),
            'funnel_source' => 'google_ads', 'funnel_diagnostics' => null,
        ]);
        Schema::table('ad_accounts', fn (Blueprint $table) => $table->dropConstrainedForeignId('analytics_connection_id'));
    }

    public function down(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->foreignId('analytics_connection_id')->nullable()->after('platform_connection_id')->constrained('analytics_connections')->nullOnDelete();
        });
        Schema::dropIfExists('client_analytics_snapshots');
        Schema::table('clients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_analytics_connection_id');
            $table->dropColumn('analytics_lead_event');
        });
    }
};
