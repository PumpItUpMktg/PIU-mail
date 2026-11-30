<?php

use App\Enums\Role;
use App\Enums\SeedType;
use App\Enums\TargetAreaStatus;
use App\Models\Brand;
use App\Models\Parcel;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\TargetAreas\LookalikeCriteria;
use App\TargetAreas\LookalikeFinder;
use App\TargetAreas\Seed;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

const LAT = 40.8600;
const LNG = -74.4200;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-30 15:00:00');
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);

    $this->seedParcel = makeParcel(LAT, LNG, [
        'site_address' => '12 N MAIN ST', 'yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2,
        'exterior_code' => 'F', 'style_code' => 'CL', 'dwelling_type' => 'single_family', 'net_value' => 400000,
    ]);
});

function homeLike(float $dLat, array $attrs = []): Parcel
{
    return makeParcel(LAT + $dLat, LNG, $attrs + [
        'yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000,
    ]);
}

function seed(): Seed
{
    return app(SeedResolver::class)->seed(test()->seedParcel);
}

test('a twin next door scores high; a different house scores low; far homes are out', function () {
    $twin = homeLike(0.0005);                                                     // ~55 m
    $different = homeLike(0.0010, ['yr_constr' => 1955, 'calc_acre' => 1.5, 'stories' => 1, 'exterior_code' => 'B']);
    $far = homeLike(0.0200);                                                      // ~2.2 km
    $commercial = homeLike(0.0006, ['prop_class' => '4A']);
    $duplex = homeLike(0.0007, ['dwell_units' => 2]);

    $found = app(LookalikeFinder::class)->find(seed(), LookalikeCriteria::make(['min_score' => 0]))->keyBy('parcelId');

    expect($found->keys()->all())->toContain($twin->id, $different->id)
        ->not->toContain($far->id, $commercial->id, $duplex->id, test()->seedParcel->id)
        ->and($found[$twin->id]->score)->toBeGreaterThan(90)
        ->and($found[$different->id]->score)->toBeLessThan(25)
        ->and($found[$twin->id]->distanceM)->toBeBetween(45, 65);
});

test('style is only a booster: a twin without a decoded style still qualifies', function () {
    $noStyle = homeLike(0.0005);
    $sameStyle = homeLike(0.0005, ['style_code' => 'CL']);

    $found = app(LookalikeFinder::class)->find(seed(), LookalikeCriteria::make())->keyBy('parcelId');

    expect($found)->toHaveKey($noStyle->id)
        ->and($found[$sameStyle->id]->score - $found[$noStyle->id]->score)->toBeGreaterThan(0);
});

test('assessed value only counts within the same municipality', function () {
    $otherTown = homeLike(0.0005, ['municipality' => 'MORRIS PLAINS BORO', 'net_value' => 150000]);
    $sameTownCheap = homeLike(0.0005, ['net_value' => 150000]);

    $found = app(LookalikeFinder::class)->find(seed(), LookalikeCriteria::make(['min_score' => 0]))->keyBy('parcelId');

    expect($found[$otherTown->id]->parts)->not->toHaveKey('value')
        ->and($found[$sameTownCheap->id]->parts['value'])->toBe(0.0)
        ->and($found[$otherTown->id]->score)->toBeGreaterThan($found[$sameTownCheap->id]->score);
});

test('a home we know nothing about cannot score high on proximity alone', function () {
    $unknown = makeParcel(LAT + 0.0002, LNG);

    $l = app(LookalikeFinder::class)->find(seed(), LookalikeCriteria::make(['min_score' => 0]))->firstWhere('parcelId', $unknown->id);

    expect($l->score)->toBeLessThan(20);
});

test('owner-occupied only and max homes are honoured', function () {
    homeLike(0.0003, ['owner_occupied' => false]);
    $occupied = homeLike(0.0004, ['owner_occupied' => true]);
    homeLike(0.0005, ['owner_occupied' => true]);

    $found = app(LookalikeFinder::class)->find(seed(), LookalikeCriteria::make(['owner_occupied_only' => true, 'max_homes' => 1]));

    expect($found)->toHaveCount(1)->and($found[0]->parcelId)->toBe($occupied->id); // nearest wins a tie
});

test('seed resolves from a click on the home, a click just off it, and a typed address', function () {
    $resolver = app(SeedResolver::class);
    DB::table('parcels')->where('id', test()->seedParcel->id)->update(['site_zip' => '07054']);

    expect($resolver->fromPoint(LAT, LNG)?->parcel->id)->toBe(test()->seedParcel->id)
        ->and($resolver->fromPoint(LAT + 0.0002, LNG)?->parcel->id)->toBe(test()->seedParcel->id) // ~22 m away
        ->and($resolver->fromPoint(LAT + 0.0010, LNG))->toBeNull()                                // ~110 m away
        ->and($resolver->searchAddress('12 North Main Street', zip: '07054')->pluck('id')->all())->toBe([test()->seedParcel->id])
        ->and($resolver->searchAddress('12 North Main Street'))->toBeEmpty(); // needs a ZIP or town
});

test('creating a Target Area names it, stores the seed and the suggested homes', function () {
    $twin = homeLike(0.0005);
    app(CurrentTenant::class)->set($this->tenant->id);

    $area = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, seed(), 'Heritage Hills', notes: 'Sump job');

    expect($area->name)->toBe('HERITAGEHILLS-MORRIS-2611-01')
        ->and($area->status)->toBe(TargetAreaStatus::Draft)
        ->and($area->seed_type)->toBe(SeedType::FieldFind)
        ->and($area->brand_id)->toBe($this->brand->id)
        ->and($area->criteria['radius_m'])->toBe(800)
        ->and($area->frequencyCapDays())->toBe(90)
        ->and($area->members()->pluck('parcel_id')->all())->toBe([$twin->id])
        ->and(DB::selectOne('SELECT ST_AsText(seed_point) AS p FROM target_areas')->p)->toStartWith('POINT(-74.42');
});

test('SEQ only increments for the same subdivision, county and month in the same company', function () {
    $b = app(TargetAreaBuilder::class);
    $names = fn () => TargetArea::withoutGlobalScopes()->withTrashed()->pluck('name')->sort()->values()->all();

    $first = $b->create($this->tech, $this->brand, seed());              // no subdivision -> MAIN
    $b->create($this->tech, $this->brand, seed());
    $first->delete();                                                    // deleted names are never reused
    $b->create($this->tech, $this->brand, seed());
    $b->create($this->tech, $this->brand, seed(), 'Heritage Hills');

    $other = Tenant::factory()->create();
    $otherBrand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $other->id]));
    $b->create(User::factory()->create(['tenant_id' => $other->id]), $otherBrand, seed());

    CarbonImmutable::setTestNow('2026-12-02 15:00:00');
    $b->create($this->tech, $this->brand, seed());

    // Two MAIN-...-2611-01: one per company.
    expect($names())->toBe([
        'HERITAGEHILLS-MORRIS-2611-01',
        'MAIN-MORRIS-2611-01', 'MAIN-MORRIS-2611-01', 'MAIN-MORRIS-2611-02', 'MAIN-MORRIS-2611-03',
        'MAIN-MORRIS-2612-01',
    ]);
});

test('frequency cap can be overridden per Target Area', function () {
    $area = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, seed());
    $area->update(['frequency_cap_days' => 60]);

    expect($area->frequencyCapDays())->toBe(60);
});

test('renaming the subdivision moves the area to the next free SEQ', function () {
    $b = app(TargetAreaBuilder::class);
    $b->create($this->tech, $this->brand, seed(), 'Heritage Hills');
    $area = $b->create($this->tech, $this->brand, seed());

    $b->rename($area, 'heritage hills');

    expect($area->fresh()->name)->toBe('HERITAGEHILLS-MORRIS-2611-02')
        ->and($area->fresh()->subdivision)->toBe('heritage hills');
});

test('a user cannot build with another company\'s brand', function () {
    $otherBrand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create());

    app(TargetAreaBuilder::class)->create($this->tech, $otherBrand, seed());
})->throws(InvalidArgumentException::class);

test('Target Areas are tenant-scoped', function () {
    app(TargetAreaBuilder::class)->create($this->tech, $this->brand, seed());

    app(CurrentTenant::class)->set(Tenant::factory()->create()->id);
    expect(TargetArea::count())->toBe(0);

    app(CurrentTenant::class)->set($this->tenant->id);
    expect(TargetArea::count())->toBe(1);
});

test('homes can be added by hand and excluded', function () {
    $twin = homeLike(0.0005);
    $extra = makeParcel(LAT + 0.0050, LNG);
    $b = app(TargetAreaBuilder::class);
    $area = $b->create($this->tech, $this->brand, seed());

    $b->addParcel($area, $extra);
    $b->setIncluded($area, $twin->id, false);

    $members = TargetAreaParcel::where('target_area_id', $area->id)->get()->keyBy('parcel_id');
    expect($members[$extra->id]->source)->toBe('manual')
        ->and($members[$twin->id]->included)->toBeFalse()
        ->and($members[$twin->id]->source)->toBe('suggested');
});

test('policy: tech edits own drafts only, office edits the subdivision, nobody crosses companies', function () {
    $area = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, seed());
    $otherTech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $outsider = User::factory()->create();
    $super = User::factory()->superAdmin()->create();

    expect($this->tech->can('update', $area))->toBeTrue()
        ->and($otherTech->can('update', $area))->toBeFalse()
        ->and($this->tech->can('editSubdivision', $area))->toBeFalse()
        ->and($this->tech->can('approve', $area))->toBeFalse()
        ->and($this->office->can('editSubdivision', $area))->toBeTrue()
        ->and($this->office->can('approve', $area))->toBeTrue()
        ->and($outsider->can('view', $area))->toBeFalse()
        ->and($super->can('delete', $area))->toBeTrue();

    $area->update(['status' => TargetAreaStatus::Approved]);
    expect($this->tech->can('update', $area))->toBeFalse()
        ->and($this->office->can('update', $area))->toBeFalse();
});
