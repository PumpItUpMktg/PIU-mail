<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Text-in opt-in (owner decision 2026-12-15): a neighbor texts the keyword
 * printed on the postcard (PUMP) to the company's toll-free Twilio number.
 * Every text that comes in is kept as proof (sms_messages); one row per phone
 * holds whether that phone may get texts now (sms_consents).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('sms_number', 20)->nullable()->unique();   // +18885550123, the number printed on the card
            $table->string('sms_sender', 60)->nullable();            // name at the start of every reply, e.g. Sump Pump Gurus
            $table->string('sms_keywords', 120)->nullable();         // comma list; blank = PUMP
            $table->string('sms_forward_email')->nullable();         // replies that aren't keywords are emailed here
            $table->text('twilio_auth_token')->nullable();           // encrypted; checks Twilio's signature on each text
        });

        Schema::create('sms_consents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 10);                              // 10 digits, US
            $table->string('status', 12);                             // opted_in | opted_out
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->foreignUlid('home_owner_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('parcel_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('target_area_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('mailing_id')->nullable()->constrained()->nullOnDelete();
            $table->string('joby_lead_id')->nullable();
            $table->timestamp('joby_synced_at')->nullable();
            $table->string('joby_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'phone']);
        });

        Schema::create('sms_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('sms_consent_id')->nullable()->constrained()->nullOnDelete();
            $table->string('message_sid', 64)->unique();             // Twilio's id; a resent webhook is ignored
            $table->string('from_number', 20);
            $table->string('to_number', 20);
            $table->text('body');                                     // exactly as texted (the consent proof)
            $table->string('kind', 12);                               // opt_in | opt_out | help | reply
            $table->text('reply_body')->nullable();                   // what we answered, word for word
            $table->timestamp('received_at');
            $table->timestamp('forwarded_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('sms_consents');
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['sms_number']);
            $table->dropColumn(['sms_number', 'sms_sender', 'sms_keywords', 'sms_forward_email', 'twilio_auth_token']);
        });
    }
};
