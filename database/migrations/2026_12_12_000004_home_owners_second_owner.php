<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second owner typed on the review page (usually a spouse; Tracerfy returns
 * one name per home), and the second phone for the Joby lead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->string('second_first_name', 80)->nullable();
            $table->string('second_last_name', 80)->nullable();
            $table->string('joby_phone_2', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('home_owners', function (Blueprint $table) {
            $table->dropColumn(['second_first_name', 'second_last_name', 'joby_phone_2']);
        });
    }
};
