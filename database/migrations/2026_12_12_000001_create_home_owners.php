<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner names (owner decision 2026-12-12, reverses "no names are ever stored"):
 * names, phones and emails a company bought from Tracerfy for its homes. Kept
 * per company, never on `parcels` (parcels stay global and name-free).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_owners', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('parcel_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('target_area_id')->nullable()->constrained()->nullOnDelete(); // area it was uploaded for
            $table->string('first_name', 80)->nullable();
            $table->string('last_name', 80)->nullable();
            $table->string('mail_address')->nullable();   // the owner's mailing address per Tracerfy
            $table->string('mail_city', 80)->nullable();
            $table->string('mail_state', 8)->nullable();
            $table->string('mail_zip', 10)->nullable();
            $table->string('primary_phone', 20)->nullable();
            $table->string('primary_phone_type', 20)->nullable();
            $table->jsonb('phones')->nullable();           // [{number, type}] primary first
            $table->jsonb('emails')->nullable();           // ["a@b.com", ...]
            $table->string('source', 20)->default('tracerfy');
            $table->timestamp('traced_at');
            $table->string('joby_lead_id')->nullable();    // lead PIU-mail created in Joby for this home
            $table->timestamp('joby_pushed_at')->nullable();
            $table->string('joby_push_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'parcel_id']);
            $table->index(['tenant_id', 'joby_lead_id']);
        });

        Schema::table('joby_jobs', function (Blueprint $table) {
            // Joby client's name vs the owner on file: match | last_name | different | no_owner (the Joby name itself is never stored).
            $table->string('name_check', 20)->nullable();
            $table->timestamp('name_checked_at')->nullable();
            // A lead PIU-mail itself created for a mailed neighbor (not a response to the postcard).
            $table->boolean('neighbor_lead')->default(false);
        });

        Schema::table('mailing_recipients', function (Blueprint $table) {
            $table->string('addressee', 80)->nullable();   // the name line Lob printed
        });

        Schema::table('mailings', function (Blueprint $table) {
            $table->timestamp('joby_push_started_at')->nullable();
            $table->timestamp('joby_pushed_at')->nullable();
            $table->jsonb('joby_push_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mailings', fn (Blueprint $t) => $t->dropColumn(['joby_push_started_at', 'joby_pushed_at', 'joby_push_summary']));
        Schema::table('mailing_recipients', fn (Blueprint $t) => $t->dropColumn('addressee'));
        Schema::table('joby_jobs', fn (Blueprint $t) => $t->dropColumn(['name_check', 'name_checked_at', 'neighbor_lead']));
        Schema::dropIfExists('home_owners');
    }
};
