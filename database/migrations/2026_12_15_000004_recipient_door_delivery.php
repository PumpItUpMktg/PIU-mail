<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // What Lob/USPS said about how mail reaches each home: a PO Box-only ZIP or
    // PO Box delivery means a postcard would sit at the post office, not reach the door.
    public function up(): void
    {
        Schema::table('mailing_recipients', function (Blueprint $table) {
            $table->string('zip_code_type', 20)->nullable();
            $table->string('record_type', 20)->nullable();
            $table->string('carrier_route_type', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mailing_recipients', function (Blueprint $table) {
            $table->dropColumn(['zip_code_type', 'record_type', 'carrier_route_type']);
        });
    }
};
