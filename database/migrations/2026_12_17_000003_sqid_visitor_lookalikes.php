<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Look-alike neighbors around each website visitor's home: how many and
        // how far (admin > Tenants), and the area made for each visitor.
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedSmallInteger('sqid_lookalikes')->default(50);
            $table->unsignedInteger('sqid_radius_m')->default(800);
        });
        Schema::table('sqid_events', function (Blueprint $table) {
            $table->foreignUlid('lookalike_area_id')->nullable()->constrained('target_areas')->nullOnDelete();
            $table->string('lookalike_note', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sqid_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lookalike_area_id');
            $table->dropColumn('lookalike_note');
        });
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['sqid_lookalikes', 'sqid_radius_m']);
        });
    }
};
