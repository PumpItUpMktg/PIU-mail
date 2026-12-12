<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner names wait for a person's review before they go on postcards or into
 * Joby (owner decision 2026-12-12). Names already saved start as pending too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->string('review_status', 10)->default('pending'); // pending | approved | rejected
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['review_status', 'reviewed_at']);
        });
    }
};
