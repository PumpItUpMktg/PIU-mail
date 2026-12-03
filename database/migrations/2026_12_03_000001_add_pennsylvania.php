<?php

use App\Support\PaCountyList;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pennsylvania (owner decision 2026-12-03: "Pike county south, Harrisburg
 * east", free county data first; Bucks + Montgomery limited on our side).
 *
 * - counties.state / parcels.state: 'NJ' for everything that exists today.
 *   Adding a NOT NULL column with a constant default is metadata-only in
 *   Postgres 11+, so the 3M NJ parcel rows are not rewritten.
 * - Pennsylvania county keys carry the state ("CUMBERLAND PA"), because
 *   Cumberland exists in both states and the county name is the import key.
 * - counties.mailing_enabled: a county whose data we may not mail from yet
 *   (licence unclear / data still being "sweetened"). Homes there show on the
 *   map and can be put in Target Areas, but are never booked into a mailing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('counties', function (Blueprint $table) {
            $table->char('state', 2)->default('NJ')->index();
            $table->boolean('mailing_enabled')->default(true);
            $table->string('data_note', 500)->nullable();
        });

        DB::statement("ALTER TABLE parcels ADD COLUMN state char(2) NOT NULL DEFAULT 'NJ'");

        foreach (PaCountyList::COUNTIES as $name => $c) {
            if (DB::table('counties')->where('name', $name)->exists()) {
                continue;
            }
            DB::table('counties')->insert([
                'id' => strtolower((string) Str::ulid()),
                'name' => $name,
                'fips' => $c['fips'],
                'state' => 'PA',
                'status' => 'not_loaded',
                'row_count' => 0,
                'mailing_enabled' => $c['mailing_enabled'],
                'data_note' => $c['note'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('counties')->where('state', 'PA')->delete();
        DB::statement('ALTER TABLE parcels DROP COLUMN state');
        Schema::table('counties', fn (Blueprint $table) => $table->dropColumn(['state', 'mailing_enabled', 'data_note']));
    }
};
