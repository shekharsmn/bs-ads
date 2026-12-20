<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->unsignedBigInteger('client_id')->nullable()->change();
            $table->boolean('temporary')->default(false)->index();
        });
        Schema::create('temporary_audit_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 24)->default('pending');
            $table->timestamps();
            $table->unique(['ad_account_id', 'start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('ad_accounts')->whereNull('client_id')->exists()) {
            throw new \RuntimeException('Remove temporary audit accounts before rolling back this migration.');
        }
        Schema::dropIfExists('temporary_audit_windows');
        Schema::table('ad_accounts', function (Blueprint $table) {
            $table->dropColumn('temporary');
            $table->unsignedBigInteger('client_id')->nullable(false)->change();
        });
    }
};
