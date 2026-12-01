<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->text('joby_api_key')->nullable();                // encrypted cast
            $table->foreignUlid('joby_default_brand_id')->nullable()->constrained('brands')->nullOnDelete();
            $table->jsonb('joby_brand_map')->nullable();             // {"Sump Pump Install": "<brand id>"}
            $table->timestamp('joby_synced_until')->nullable();      // high-water mark of Joby updated_at
            $table->timestamp('joby_last_sync_at')->nullable();
            $table->text('joby_last_error')->nullable();
        });

        // One Joby lead (job). NEVER names, phones or emails: only address, status,
        // service type, dates, sources, ids and invoice money.
        Schema::create('joby_jobs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('joby_lead_id');
            $table->string('lead_number')->nullable();
            $table->string('status')->nullable();
            $table->string('job_type')->nullable();
            $table->string('ad_source')->nullable();
            $table->string('job_source')->nullable();
            $table->string('address')->nullable();
            $table->string('unit')->nullable();
            $table->string('city')->nullable();
            $table->string('state', 8)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('address_key')->nullable()->index();      // StreetNormalizer::key + '|' + ZIP
            $table->foreignUlid('parcel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('lead_at')->nullable();                // scheduled start
            $table->timestamp('joby_created_at')->nullable();
            $table->timestamp('joby_updated_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamp('done_at')->nullable();                // first seen as Done
            // Seeds
            $table->foreignUlid('target_area_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('dismissed_at')->nullable();
            // Attribution
            $table->foreignUlid('mailing_id')->nullable()->constrained()->nullOnDelete();
            $table->string('attribution')->nullable();               // address | ad_source
            $table->timestamp('attributed_at')->nullable();
            $table->decimal('revenue', 12, 2)->nullable();           // paid on its invoices
            $table->decimal('invoiced', 12, 2)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'joby_lead_id']);
            $table->index(['tenant_id', 'status', 'done_at']);
            $table->index(['tenant_id', 'mailing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('joby_jobs');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('joby_default_brand_id');
            $table->dropColumn(['joby_api_key', 'joby_brand_map', 'joby_synced_until', 'joby_last_sync_at', 'joby_last_error']);
        });
    }
};
