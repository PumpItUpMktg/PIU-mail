<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A named group of lookalike homes around a seed. Tenant-owned; carries a brand.
        Schema::create('target_areas', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('brand_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();

            // {SUBDIVISION}-{COUNTY}-{YYMM}-{SEQ}, e.g. HERITAGEHILLS-MORRIS-2611-01
            $table->string('name');
            $table->string('subdivision')->nullable();   // as entered (tech / office)
            $table->string('name_key');                   // SUBDIVISION segment actually used
            $table->string('county');
            $table->char('yymm', 4);
            $table->unsignedSmallInteger('seq');

            $table->string('status')->default('draft')->index();
            $table->string('seed_type');
            $table->string('seed_address')->nullable();
            $table->foreignUlid('seed_parcel_id')->nullable()->constrained('parcels')->nullOnDelete();
            $table->string('joby_job_id')->nullable();

            $table->jsonb('criteria');                    // lookalike settings used
            $table->unsignedSmallInteger('frequency_cap_days')->nullable(); // null = tenant default
            $table->text('notes')->nullable();            // tech field notes
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'name']);
            $table->index(['tenant_id', 'name_key', 'county', 'yymm']);
        });
        DB::statement('ALTER TABLE target_areas ADD COLUMN seed_point geometry(Point, 4326) NOT NULL');
        DB::statement('CREATE INDEX target_areas_seed_point_gist ON target_areas USING GIST (seed_point)');

        Schema::create('target_area_parcels', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('target_area_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('parcel_id')->constrained()->restrictOnDelete();
            $table->decimal('score', 5, 2)->nullable();   // 0-100 lookalike score (null for manual adds)
            $table->unsignedInteger('distance_m')->nullable();
            $table->string('source');                     // suggested | manual
            $table->boolean('included')->default(true);   // a user can exclude a suggestion
            $table->timestamps();

            $table->unique(['target_area_id', 'parcel_id']);
            $table->index('parcel_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_area_parcels');
        Schema::dropIfExists('target_areas');
    }
};
