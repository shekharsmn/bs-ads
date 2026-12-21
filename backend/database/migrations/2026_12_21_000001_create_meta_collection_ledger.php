<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->json('meta_collection_policy')->nullable();
            $table->timestamp('meta_coverage_seeded_at')->nullable();
        });
        Schema::create('meta_collection_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('mapping_version');
            $table->unsignedTinyInteger('priority');
            $table->string('state', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('page_count')->default(0);
            $table->unsignedBigInteger('response_bytes')->default(0);
            $table->string('error_code', 100)->nullable();
            $table->boolean('use_async')->default(false);
            $table->string('provider_report_id', 64)->nullable();
            $table->timestamp('provider_report_started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('retain_until')->nullable();
            $table->timestamps();
            $table->index(['state', 'priority', 'retry_at']);
            $table->index(['ad_account_id', 'scope', 'start_date', 'end_date'], 'meta_collection_account_range');
        });
        Schema::create('meta_collection_coverage', function (Blueprint $table) {
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 16);
            $table->date('metric_date');
            $table->unsignedInteger('mapping_version');
            $table->unsignedInteger('row_count');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('retain_until')->nullable();
            $table->primary(['ad_account_id', 'scope', 'metric_date', 'mapping_version'], 'meta_collection_coverage_pk');
        });
        Schema::create('meta_collection_staging', function (Blueprint $table) {
            $table->id();
            $table->foreignId('window_id')->constrained('meta_collection_windows')->cascadeOnDelete();
            $table->uuid('lease_token');
            $table->date('metric_date');
            $table->string('entity_id', 64);
            $table->unsignedBigInteger('published_entity_id')->nullable();
            $table->json('payload');
            $table->unique(['window_id', 'lease_token', 'metric_date', 'entity_id'], 'meta_collection_staging_entity');
            $table->index(['window_id', 'lease_token', 'metric_date', 'published_entity_id'], 'meta_collection_staging_publish');
        });
        Schema::create('meta_video_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->date('metric_date');
            foreach (['plays', 'three_second_plays', 'thruplays', 'p25', 'p50', 'p75', 'p95', 'p100'] as $field) {
                $table->decimal($field, 20, 6)->nullable();
            }
            $table->timestamp('collected_at');
            $table->unique(['ad_account_id', 'ad_id', 'metric_date'], 'meta_video_metrics_unique');
            $table->index(['ad_account_id', 'metric_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_video_metrics');
        Schema::dropIfExists('meta_collection_staging');
        Schema::dropIfExists('meta_collection_coverage');
        Schema::dropIfExists('meta_collection_windows');
        Schema::table('ad_accounts', fn (Blueprint $table) => $table->dropColumn(['meta_collection_policy', 'meta_coverage_seeded_at']));
    }
};
