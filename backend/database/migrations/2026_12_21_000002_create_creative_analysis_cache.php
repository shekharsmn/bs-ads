<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('meta_creative_manifests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('manifest_hash', 64);
            $table->string('provider_creative_id')->nullable();
            $table->json('metadata');
            $table->timestamps();
            $table->unique(['ad_account_id', 'manifest_hash']);
        });
        Schema::create('meta_ad_creative_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->foreignId('manifest_id')->constrained('meta_creative_manifests')->cascadeOnDelete();
            $table->timestamp('first_observed_at');
            $table->timestamp('last_observed_at');
            $table->unique(['ad_id', 'manifest_id']);
        });
        Schema::create('mcp_creative_analysis_cache', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('content_hash', 64);
            $table->string('model', 100);
            $table->string('model_revision', 64);
            $table->unsignedInteger('schema_version');
            $table->string('state', 16);
            $table->unsignedBigInteger('owner_run_id')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['ad_account_id', 'content_hash', 'model', 'model_revision', 'schema_version'], 'mcp_creative_cache_identity');
        });
        Schema::table('mcp_creative_runs', function (Blueprint $table) {
            $table->decimal('reserved_cost', 14, 8)->default(0);
            $table->foreignId('analysis_cache_id')->nullable()->constrained('mcp_creative_analysis_cache')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_creative_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('analysis_cache_id');
            $table->dropColumn('reserved_cost');
        });
        Schema::dropIfExists('mcp_creative_analysis_cache');
        Schema::dropIfExists('meta_ad_creative_versions');
        Schema::dropIfExists('meta_creative_manifests');
    }
};
