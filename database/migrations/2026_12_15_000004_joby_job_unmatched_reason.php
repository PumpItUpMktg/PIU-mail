<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Joby jobs that match no home (owner decision 2026-12-15): tag each with the
 * reason, keep them out of the inbox and automatic Target Areas, and list them
 * in Administration. Existing jobs are tagged by the Joby sync, a few per run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('joby_jobs', function (Blueprint $table) {
            $table->string('unmatched_reason', 30)->nullable();
            $table->timestamp('match_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('joby_jobs', fn (Blueprint $table) => $table->dropColumn(['unmatched_reason', 'match_checked_at']));
    }
};
