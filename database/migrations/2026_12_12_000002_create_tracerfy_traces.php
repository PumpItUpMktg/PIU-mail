<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracerfy API runs (owner decision 2026-12-12): one row per "Trace owners"
 * press on a Target Area, plus each company's own Tracerfy key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->text('tracerfy_api_key')->nullable(); // encrypted cast
        });

        Schema::create('tracerfy_traces', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('target_area_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete(); // who pressed Confirm
            $table->string('status', 20);           // sending, waiting, done, failed
            $table->string('trace_type', 20);
            $table->boolean('practice')->default(false); // mock server: fake data, nothing saved
            $table->unsignedInteger('homes');
            $table->unsignedInteger('credits_estimate');
            $table->jsonb('rows');                  // what was sent: piu_parcel_id, address, city, state, zip
            $table->string('queue_id', 40)->nullable();
            $table->unsignedInteger('credits_deducted')->nullable();
            $table->jsonb('result')->nullable();    // saved / no_name / blocked / not_in_area / rows
            $table->string('error', 500)->nullable();
            $table->unsignedInteger('polls')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['target_area_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracerfy_traces');
        Schema::table('tenants', fn (Blueprint $t) => $t->dropColumn('tracerfy_api_key'));
    }
};
