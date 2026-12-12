<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner names wait for a person's review before they go on postcards or into
 * Joby (owner decision 2026-12-12). Names already saved start as pending too.
 * A person can correct the name and choose which phone and email go to Joby.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->string('review_status', 10)->default('pending'); // pending | approved | rejected
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            // Corrections made on the review page. A re-trace keeps them.
            $table->string('joby_phone', 20)->nullable();    // the phone chosen for the Joby lead
            $table->string('joby_email')->nullable();        // the email chosen for the Joby lead
            $table->jsonb('dropped')->nullable();            // {"phones": [...], "emails": [...]} set aside by a person
            $table->timestamp('edited_at')->nullable();
            $table->foreignUlid('edited_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['review_status', 'reviewed_at', 'joby_phone', 'joby_email', 'dropped', 'edited_at']);
        });
    }
};
