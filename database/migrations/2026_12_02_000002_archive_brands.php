<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner decision 2026-12-02: "eliminate the brands for now and just use Sump
 * Pump Gurus". Brands stay in the model (Target Areas, mailings and designs
 * carry a brand_id), but a brand can be archived: it leaves every picker, and a
 * company with one active brand never sees brands in the app at all.
 * Pump It Up Marketing's other two brands are archived (restorable in /admin).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
        });

        $piu = DB::table('tenants')->where('slug', 'pump-it-up-marketing')->value('id');
        if ($piu !== null) {
            DB::table('brands')->where('tenant_id', $piu)->whereIn('slug', ['trusted-mold-testing', 'clearscale-water'])
                ->update(['archived_at' => now()]);
            DB::table('tenants')->where('id', $piu)->update(['joby_brand_map' => null]);
        }
    }

    public function down(): void
    {
        Schema::table('brands', fn (Blueprint $table) => $table->dropColumn('archived_at'));
    }
};
