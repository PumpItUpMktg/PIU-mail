<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tech logins see only their own Joby jobs (owner decision 2026-12-02):
 *  - joby_jobs.field_workers: every Joby field worker assigned to the job,
 *    primary first, as [{id, first}] (Joby's worker id + FIRST name only);
 *  - users.joby_field_worker_id links a login to one Joby field worker;
 *  - users.deactivated_at: Office can switch a tech's login off (no deletes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('joby_jobs', function (Blueprint $table) {
            $table->jsonb('field_workers')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('joby_field_worker_id', 64)->nullable()->index();
            $table->timestamp('deactivated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('joby_jobs', fn (Blueprint $table) => $table->dropColumn('field_workers'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['joby_field_worker_id', 'deactivated_at']));
    }
};
