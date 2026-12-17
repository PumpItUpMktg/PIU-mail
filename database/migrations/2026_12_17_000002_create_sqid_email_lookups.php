<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tracerfy email-to-home lookups on website visitors (owner decision
        // 2026-12-17: manual "Find home" button, one email per press).
        Schema::create('sqid_email_lookups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sqid_event_id')->constrained('sqid_events')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email', 254);
            $table->string('status', 20);                       // found, not_found, failed
            $table->string('error', 300)->nullable();
            $table->unsignedInteger('credits_deducted')->nullable();
            $table->string('full_name')->nullable();
            $table->string('street')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 40)->nullable();
            $table->string('zip', 10)->nullable();
            $table->jsonb('response')->nullable();               // Tracerfy's answer, as returned
            $table->timestamps();

            $table->index(['sqid_event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sqid_email_lookups');
    }
};
