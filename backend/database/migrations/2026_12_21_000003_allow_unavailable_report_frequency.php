<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('report_ads', fn (Blueprint $table) => $table->decimal('frequency', 8, 2)->nullable()->default(null)->change());
    }

    public function down(): void
    {
        DB::table('report_ads')->whereNull('frequency')->update(['frequency' => 0]);
        Schema::table('report_ads', fn (Blueprint $table) => $table->decimal('frequency', 8, 2)->default(0)->nullable(false)->change());
    }
};
