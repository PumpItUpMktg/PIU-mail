<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailing_recipients', function (Blueprint $table) {
            // Latest USPS tracking milestone from Lob (mailed, in_transit, ...).
            $table->string('tracking_status')->nullable()->index();
            $table->timestamp('tracking_at')->nullable();
        });

        // Every Lob webhook event received once (dedupe by Lob's event id).
        Schema::create('lob_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->string('lob_id')->nullable()->index();   // psc_...
            $table->timestamp('occurred_at')->nullable();
            $table->boolean('matched')->default(false);       // a postcard of ours
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lob_events');
        Schema::table('mailing_recipients', function (Blueprint $table) {
            $table->dropColumn(['tracking_status', 'tracking_at']);
        });
    }
};
