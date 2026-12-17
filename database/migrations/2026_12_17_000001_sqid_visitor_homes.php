<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Part 2 of SQID: each delivery's visitor, home and outcome.
        Schema::table('sqid_events', function (Blueprint $table) {
            $table->string('visitor_id', 64)->nullable();
            $table->jsonb('identity')->nullable();          // SQID's identity lookup, as returned
            $table->string('street_address')->nullable();
            $table->string('state', 40)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('mobile_phone', 32)->nullable();
            $table->string('outcome', 40)->nullable()->index();
            $table->string('outcome_note', 300)->nullable();
            $table->foreignUlid('parcel_id')->nullable()->constrained('parcels')->nullOnDelete();
            $table->foreignUlid('target_area_id')->nullable()->constrained('target_areas')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sqid_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parcel_id');
            $table->dropConstrainedForeignId('target_area_id');
            $table->dropColumn(['visitor_id', 'identity', 'street_address', 'state', 'postal_code', 'mobile_phone', 'outcome', 'outcome_note', 'processed_at']);
        });
    }
};
