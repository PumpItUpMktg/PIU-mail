<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Joby jobs stored before PA support kept "PENNSYLVANIA" as "PENNSYLV" (the
 * free-text state cut to 8 letters). Normalise them to PA so they show in the
 * inbox; `piu:sync-joby --full` then matches them to PA parcels.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('joby_jobs')->whereIn('state', ['PENNSYLV', 'PENN', 'PENNA'])->update(['state' => 'PA']);
    }

    public function down(): void
    {
        // Not reversible (and nothing depends on the old spelling).
    }
};
