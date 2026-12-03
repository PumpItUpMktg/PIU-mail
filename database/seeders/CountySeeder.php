<?php

namespace Database\Seeders;

use App\Enums\CountyStatus;
use App\Models\County;
use App\Support\PaCountyList;
use Illuminate\Database\Seeder;

/** Seeds the 21 NJ counties and the PA counties we import (idempotent). */
class CountySeeder extends Seeder
{
    public function run(): void
    {
        foreach (config('piu.nj_counties') as $name => $fips) {
            County::firstOrCreate(['name' => $name], ['fips' => $fips, 'state' => 'NJ', 'status' => CountyStatus::NotLoaded]);
        }

        foreach (PaCountyList::COUNTIES as $name => $c) {
            County::firstOrCreate(['name' => $name], ['fips' => $c['fips'], 'state' => 'PA', 'status' => CountyStatus::NotLoaded,
                'mailing_enabled' => $c['mailing_enabled'], 'data_note' => $c['note']]);
        }
    }
}
