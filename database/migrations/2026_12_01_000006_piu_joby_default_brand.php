<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner decision 2026-12-01: all of PIU's Joby service types go to Sump Pump Gurus (for now). */
return new class extends Migration
{
    public function up(): void
    {
        $tenant = DB::table('tenants')->where('slug', 'pump-it-up-marketing')->first();
        $brand = $tenant ? DB::table('brands')->where('tenant_id', $tenant->id)->where('slug', 'sump-pump-gurus')->first() : null;
        if ($tenant && $brand && $tenant->joby_default_brand_id === null) {
            DB::table('tenants')->where('id', $tenant->id)->update(['joby_default_brand_id' => $brand->id]);
        }
    }

    public function down(): void {}
};
