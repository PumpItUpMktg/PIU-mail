<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Twilio's Reassigned Number lookup needs Twilio to approve the account first
 * (owner decision 2026-12-15), so each company turns it on in admin once
 * Twilio has said yes. Caller name needs no switch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->boolean('twilio_reassigned')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('twilio_reassigned'));
    }
};
