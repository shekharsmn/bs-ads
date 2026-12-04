<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('property_id');
            $table->string('property_name')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('currency', 8)->nullable();
            $table->text('credentials');
            $table->json('lead_events')->nullable();
            $table->string('status', 24)->default('pending')->index();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamp('last_healthy_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'property_id']);
        });

        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->foreignId('analytics_connection_id')->nullable()->after('platform_connection_id')
                ->constrained('analytics_connections')->nullOnDelete();
        });

        Schema::table('metric_snapshots', function (Blueprint $table) {
            $table->decimal('link_clicks', 20, 6)->nullable()->after('clicks');
            $table->decimal('page_visits', 20, 6)->nullable()->after('link_clicks');
            $table->decimal('add_to_carts', 20, 6)->nullable()->after('page_visits');
            $table->decimal('checkouts', 20, 6)->nullable()->after('add_to_carts');
            $table->decimal('funnel_leads', 20, 6)->nullable()->after('checkouts');
            $table->decimal('funnel_purchases', 20, 6)->nullable()->after('funnel_leads');
            $table->string('funnel_source', 32)->nullable()->after('conversion_value');
            $table->json('funnel_diagnostics')->nullable()->after('funnel_source');
        });
    }

    public function down(): void
    {
        Schema::table('metric_snapshots', function (Blueprint $table) {
            $table->dropColumn(['link_clicks', 'page_visits', 'add_to_carts', 'checkouts', 'funnel_leads', 'funnel_purchases', 'funnel_source', 'funnel_diagnostics']);
        });
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('analytics_connection_id');
        });
        Schema::dropIfExists('analytics_connections');
    }
};
