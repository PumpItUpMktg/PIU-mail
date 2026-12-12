<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Auto Target Areas (owner decision 2026-12-12): a finished Joby job with more
 * than piu.auto_areas.min_paid paid gets a Target Area by itself. Only jobs
 * finished after this migration runs (tenants.auto_areas_since) qualify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('joby_jobs', function (Blueprint $table) {
            $table->timestamp('money_checked_at')->nullable();
            $table->timestamp('auto_area_queued_at')->nullable();
            $table->string('auto_area_note', 300)->nullable();
        });
        Schema::table('target_areas', function (Blueprint $table) {
            $table->jsonb('auto_steps')->nullable();
        });
        Schema::table('tenants', function (Blueprint $table) {
            $table->timestamp('auto_areas_since')->nullable();
        });
        DB::table('tenants')->update(['auto_areas_since' => now()]);
    }

    public function down(): void
    {
        Schema::table('joby_jobs', fn (Blueprint $table) => $table->dropColumn(['money_checked_at', 'auto_area_queued_at', 'auto_area_note']));
        Schema::table('target_areas', fn (Blueprint $table) => $table->dropColumn('auto_steps'));
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('auto_areas_since'));
    }
};
