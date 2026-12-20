<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_creative_quotes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('model');
            $table->decimal('input_price', 12, 6);
            $table->decimal('output_price', 12, 6);
            $table->decimal('estimated_cost', 14, 8);
            $table->json('items');
            $table->timestamp('expires_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mcp_creative_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('quote_id')->constrained('mcp_creative_quotes')->cascadeOnDelete();
            $table->unsignedInteger('item_index');
            $table->string('status')->default('pending');
            $table->json('result')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->unique(['quote_id', 'item_index']);
        });
        Schema::create('mcp_creative_ai_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->string('model');
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->decimal('estimated_cost', 14, 8)->nullable();
            $table->unsignedInteger('latency_ms')->default(0);
            $table->string('status');
            $table->timestamps();
        });
        Schema::create('mcp_gemini_file_cleanup', function (Blueprint $table) {
            $table->string('name')->primary();
            $table->timestamp('created_at');
        });
        // Existing verified Gemini 2.5 models support video input.
        foreach (DB::table('ai_models')->where('provider', 'gemini')->whereIn('model', ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'])->get() as $model) {
            $capabilities = json_decode($model->capabilities, true) ?: [];
            DB::table('ai_models')->where('id', $model->id)->update(['capabilities' => json_encode(array_values(array_unique([...$capabilities, 'video']))) ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_gemini_file_cleanup');
        Schema::dropIfExists('mcp_creative_ai_usage');
        Schema::dropIfExists('mcp_creative_runs');
        Schema::dropIfExists('mcp_creative_quotes');
    }
};
