<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZeroBounce email checks (owner decision 2026-12-12): each company's key,
 * and per owner the result for each email (status, recent use, when checked).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->text('zerobounce_api_key')->nullable();
        });
        Schema::table('home_owners', function (Blueprint $table) {
            $table->jsonb('email_checks')->nullable(); // {email: {status, sub_status, active_in_days, checked_at}}
        });
    }

    public function down(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->dropColumn('email_checks');
        });
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('zerobounce_api_key');
        });
    }
};
