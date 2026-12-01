<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A postcard design for one brand and size. front/back are Lob template
        // IDs (tmpl_...) or https URLs to a PDF/PNG.
        Schema::create('postcard_designs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('size', 8);             // 4x6 | 6x9 | 6x11
            $table->string('front', 500);
            $table->string('back', 500);
            $table->boolean('active')->default(true);
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('mailings', function (Blueprint $table) {
            $table->foreignUlid('postcard_design_id')->nullable()->constrained()->nullOnDelete();
            $table->string('size', 8)->nullable();
            $table->string('mail_type')->default('usps_first_class');
            $table->boolean('test_mode')->default(true);
            $table->decimal('estimated_cost', 10, 2)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignUlid('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::table('mailing_recipients', function (Blueprint $table) {
            // pending | submitted | undeliverable | failed | cancelled
            $table->string('status')->default('pending')->index();
            $table->string('deliverability')->nullable();
            $table->string('postal_city')->nullable();
            $table->string('zip_plus4', 4)->nullable();
            $table->string('lob_postcard_id')->nullable()->unique();
            $table->date('expected_delivery_date')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('mailing_recipients', function (Blueprint $table) {
            $table->dropColumn(['status', 'deliverability', 'postal_city', 'zip_plus4', 'lob_postcard_id', 'expected_delivery_date', 'error', 'attempts']);
        });
        Schema::table('mailings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('postcard_design_id');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['size', 'mail_type', 'test_mode', 'estimated_cost', 'dispatched_at', 'completed_at', 'cancelled_at']);
        });
        Schema::dropIfExists('postcard_designs');
    }
};
