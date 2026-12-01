<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-approved exception (2026-12-01): the assigned field tech's FIRST name
 * only (our own staff, never a customer). Full names are never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('joby_jobs', function (Blueprint $table) {
            $table->string('tech_first_name', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('joby_jobs', function (Blueprint $table) {
            $table->dropColumn('tech_first_name');
        });
    }
};
