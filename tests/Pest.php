<?php

use App\Models\Parcel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/** Sentinel owner values planted in the fixture; must never be persisted. */
function ownerSentinels(): array
{
    return ['SENTINEL OWNER NAME', 'SENTINELVILLE', '07999-1234', 'PO BOX 999', '1 CORPORATE PLAZA'];
}

function fixturePath(string $name): string
{
    return __DIR__.'/Fixtures/'.$name;
}

/**
 * A parcel with a small square outline (about 20 m) centred on lat/lng. The
 * parcels_set_derived trigger fills centroid.
 *
 * @param  array<string, mixed>  $attrs
 */
function makeParcel(float $lat, float $lng, array $attrs = []): Parcel
{
    $h = 0.0001;

    return Parcel::create($attrs + [
        'county' => 'MORRIS',
        'municipality' => 'PARSIPPANY-TROY HILLS TWP',
        'site_address' => fake()->unique()->numberBetween(1, 9999).' TEST ST',
        'prop_class' => '2',
        'dwell_units' => 1,
        'source_attributes' => [],
        'geom' => DB::raw(sprintf(
            'ST_Multi(ST_MakeEnvelope(%.7F, %.7F, %.7F, %.7F, 4326))', $lng - $h, $lat - $h, $lng + $h, $lat + $h,
        )),
    ]);
}
