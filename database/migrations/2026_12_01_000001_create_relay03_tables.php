<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('target_areas', function (Blueprint $table) {
            $table->foreignUlid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });

        // Who changed a Target Area's status, when, and why.
        Schema::create('target_area_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('target_area_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event');
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['target_area_id', 'created_at']);
        });

        // Homes a company must never mail (all brands, or one brand).
        Schema::create('suppressions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->nullable()->constrained()->cascadeOnDelete(); // null = every brand
            $table->foreignUlid('parcel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('address');            // as entered / the parcel's site address
            $table->string('address_key');        // StreetNormalizer::key(street) + '|' + ZIP
            $table->string('reason');
            $table->text('note')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('source')->default('manual'); // manual | csv
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'parcel_id']);
            $table->index(['tenant_id', 'address_key']);
        });

        // A send of a Target Area ({AREA}-S{n}). Created and sent in relay 04;
        // read here for the frequency cap.
        Schema::create('mailings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('target_area_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('sequence');
            $table->string('status')->default('scheduled')->index();
            $table->date('mail_date');
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
            $table->unique(['target_area_id', 'sequence']);
        });

        Schema::create('mailing_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('mailing_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete(); // denormalized for the cap lookup
            $table->foreignUlid('parcel_id')->constrained()->restrictOnDelete();
            $table->date('mail_date');                                        // denormalized from the mailing
            $table->timestamps();

            $table->unique(['mailing_id', 'parcel_id']);
            $table->index(['tenant_id', 'parcel_id', 'mail_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailing_recipients');
        Schema::dropIfExists('mailings');
        Schema::dropIfExists('suppressions');
        Schema::dropIfExists('target_area_events');
        Schema::table('target_areas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'submitted_at']);
        });
    }
};
