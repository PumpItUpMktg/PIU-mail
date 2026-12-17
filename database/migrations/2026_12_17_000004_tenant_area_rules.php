<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One set of Target Area rules per company (admin > Tenants > Target
        // area rules), shared by Joby, website visitor and hand-made areas.
        // Empty = today's values (App\TargetAreas\AreaRules). It replaces the
        // visitor-only count and radius added earlier the same day.
        Schema::table('tenants', function (Blueprint $table) {
            $table->jsonb('area_rules')->nullable();
            $table->dropColumn(['sqid_lookalikes', 'sqid_radius_m']);
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('area_rules');
            $table->unsignedSmallInteger('sqid_lookalikes')->default(50);
            $table->unsignedInteger('sqid_radius_m')->default(800);
        });
    }
};
