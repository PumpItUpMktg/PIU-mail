<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('postcard_designs', function (Blueprint $table) {
            // artwork = Lob template IDs / PDF URLs; starter = built-in layout from the fields in `starter`
            $table->string('kind', 16)->default('artwork');
            $table->jsonb('starter')->nullable();
            $table->string('front', 500)->nullable()->change();
            $table->string('back', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('postcard_designs', function (Blueprint $table) {
            $table->dropColumn(['kind', 'starter']);
        });
    }
};
