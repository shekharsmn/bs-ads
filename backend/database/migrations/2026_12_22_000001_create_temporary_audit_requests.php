<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->timestamp('temporary_audit_initialized_at')->nullable();
        });
        Schema::create('temporary_audit_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('request_key', 64);
            $table->string('scope', 16);
            $table->string('grain', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->json('filters');
            $table->boolean('initial')->default(false);
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('retry_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('error_code', 100)->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->json('rows')->nullable();
            $table->timestamps();
            $table->unique(['ad_account_id', 'request_key']);
            $table->index(['status', 'retry_at']);
        });
        $temporary = fn () => DB::table('ad_accounts')->where('temporary', true)->select('id');
        DB::table('temporary_audit_windows')->whereIn('ad_account_id', $temporary())->whereIn('status', ['pending', 'running', 'failed'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('meta_collection_windows')->whereIn('ad_account_id', $temporary())->whereIn('state', ['pending', 'queued', 'running', 'retry', 'blocked'])->update(['state' => 'cancelled', 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('temporary_audit_requests');
        Schema::table('ad_accounts', fn (Blueprint $table) => $table->dropColumn('temporary_audit_initialized_at'));
    }
};
