<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SQID website visitor identification, part 1 (owner decision 2026-12-16):
 * every webhook delivery is kept whole. SQID does not
 * publish the field names of its v2 record (home address, phones), so part 2
 * maps visitors to homes only after real deliveries show the shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sqid_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('type', 80);                 // e.g. visitor.identification.created.v2
            $table->boolean('sandbox')->default(false); // SQID's test deliveries carry "sandbox": true
            $table->jsonb('payload');                   // the whole delivery (jsonb: key order not kept)
            $table->string('payload_hash', 64);         // sha256 of the raw body: a resent delivery is kept once
            $table->timestamp('received_at');
            $table->timestamps();

            $table->unique(['tenant_id', 'payload_hash']);
            $table->index(['tenant_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sqid_events');
    }
};
