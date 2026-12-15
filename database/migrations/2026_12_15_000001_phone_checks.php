<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Check phones" (owner decision 2026-12-15): each company's Twilio key, per
 * owner the result for each phone (Tracerfy DNC, Twilio line type and line
 * status, each with when it was checked), and per Target Area the state of the
 * last run (kept in the database so a paid DNC list is never lost or resent).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->text('twilio_api_key')->nullable();
            $table->text('twilio_api_secret')->nullable();
        });
        Schema::table('home_owners', function (Blueprint $table) {
            $table->jsonb('phone_checks')->nullable(); // {number: {dnc: {...}, line: {...}, status: {...}}}
        });
        Schema::table('target_areas', function (Blueprint $table) {
            $table->jsonb('phone_check')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('target_areas', fn (Blueprint $table) => $table->dropColumn('phone_check'));
        Schema::table('home_owners', fn (Blueprint $table) => $table->dropColumn('phone_checks'));
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['twilio_api_key', 'twilio_api_secret']);
        });
    }
};
