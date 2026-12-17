<?php

use App\Enums\Role;
use App\Filament\Resources\Tenants\Pages\CreateTenant;
use App\Filament\Resources\Tenants\Pages\EditTenant;
use App\Models\Brand;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\TargetAreas\AreaRules;
use App\TargetAreas\LookalikeCriteria;
use App\TargetAreas\LookalikeFinder;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
});

it('starts every company at today\'s values and keeps saved values in range', function () {
    $rules = AreaRules::forTenant($this->tenant);
    expect($rules->jobyMinPaid())->toBe(750.0)
        ->and($rules->homesPerArea())->toBe(50)
        ->and($rules->radiusM())->toBe(800)
        ->and($rules->frequencyCapDays())->toBe(90)
        ->and($rules->weights())->toBe(LookalikeFinder::WEIGHTS)
        ->and($rules->jobyChecks())->toBe(['trace' => true, 'emails' => true, 'phones' => true])
        ->and($rules->visitorChecks())->toBe(['trace' => false, 'emails' => false, 'phones' => false])
        ->and($rules->criteria()->toArray())->toBe(LookalikeCriteria::make(['max_homes' => 50])->toArray());

    $n = AreaRules::normalize(['radius_m' => 99999, 'min_score' => -5, 'year_weight' => 400, 'lot_on' => false, 'homes_per_area' => '']);
    expect($n['radius_m'])->toBe(5000)->and($n['min_score'])->toBe(0)->and($n['year_weight'])->toBe(50)
        ->and($n['homes_per_area'])->toBe(50)
        ->and(AreaRules::fromArray($n)->weights()['lot'])->toBe(0);
});

it('scores the same as before with today\'s values, and leaves out a factor or bonus that is turned off', function () {
    $finder = app(LookalikeFinder::class);
    $s = (object) ['yr_constr' => 1990, 'calc_acre' => 0.5, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000, 'municipality' => 'X', 'style_code' => 'C', 'dwelling_type' => 'S'];
    $c = (object) ['id' => 'p', 'yr_constr' => 2000, 'calc_acre' => 0.5, 'stories' => 2, 'exterior_code' => 'B', 'net_value' => 400000, 'municipality' => 'X', 'style_code' => 'C', 'dwelling_type' => 'S', 'dist' => 400];

    // year 0 (10 yrs apart at ±5), lot 1, stories 1, exterior 0, value 1, proximity 0.5 → 55/100, +5 +3.
    expect($finder->score($s, $c, LookalikeCriteria::make())->score)->toBe(63.0)
        ->and($finder->score($s, $c, AreaRules::forTenant(null)->criteria())->score)->toBe(63.0);

    $noYearNoExterior = AreaRules::fromArray(['year_on' => false, 'exterior_on' => false, 'style_bonus' => false, 'dwelling_bonus' => false])->criteria();
    // lot 20 + stories 15 + value 15 + proximity 5 = 55 of 60 in use.
    expect($finder->score($s, $c, $noYearNoExterior)->score)->toBe(round(100 * 55 / 60, 2));

    $heavyYear = AreaRules::fromArray(['year_weight' => 50, 'year_tolerance' => 20])->criteria();
    // year 0.75 at 10 apart with ±20.
    expect($finder->score($s, $c, $heavyYear)->score)->toBe(round(100 * (37.5 + 20 + 15 + 15 + 5) / 120 + 8, 2));
});

it('makes hand-made areas from the company\'s rules and keeps the frequency cap on the area', function () {
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $near = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    $far = makeParcel(40.8640, -74.42, ['site_address' => '30 N MAIN ST'] + $attrs); // about 440 m
    $this->tenant->update(['area_rules' => ['radius_m' => 200, 'frequency_cap_days' => 45, 'stories_on' => false]]);

    $this->actingAs($this->office)->get('/new')->assertInertia(fn ($page) => $page
        ->where('defaults.radius_m', 200)->where('defaults.max_homes', 50)->where('defaults.weights.stories', 0));

    $area = app(TargetAreaBuilder::class)->create($this->office, $this->brand, app(SeedResolver::class)->fromParcel($home->id));
    expect($area->members()->pluck('parcel_id')->all())->toBe([$near->id])
        ->and($area->frequency_cap_days)->toBe(45)
        ->and($area->criteria['weights']['stories'])->toBe(0)
        ->and($area->criteria['radius_m'])->toBe(200);

    // A change later leaves the area as it was made.
    $this->tenant->update(['area_rules' => ['radius_m' => 900, 'frequency_cap_days' => 30]]);
    expect($area->fresh()->frequencyCapDays())->toBe(45)->and($area->fresh()->criteria['radius_m'])->toBe(200);
    expect($far->id)->not->toBeIn($area->members()->pluck('parcel_id')->all());
});

it('admin: a super admin edits the rules, which start at today\'s values, and must keep one way of comparing homes', function () {
    $this->actingAs(User::factory()->superAdmin()->create());
    app(CurrentTenant::class)->bypass();

    Livewire\Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
        ->assertSchemaStateSet(['area_rules.joby_min_paid' => 750.0, 'area_rules.radius_m' => 800, 'area_rules.year_weight' => 30, 'area_rules.joby_phones' => true])
        ->fillForm(['area_rules.joby_min_paid' => 1000, 'area_rules.homes_per_area' => 25, 'area_rules.radius_m' => 1200, 'area_rules.exterior_on' => false, 'area_rules.joby_phones' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $rules = AreaRules::forTenant($this->tenant->fresh());
    expect($rules->jobyMinPaid())->toBe(1000.0)->and($rules->homesPerArea())->toBe(25)->and($rules->radiusM())->toBe(1200)
        ->and($rules->weights()['exterior'])->toBe(0)->and($rules->jobyChecks()['phones'])->toBeFalse();

    $off = collect(AreaRules::FACTORS)->mapWithKeys(fn ($f) => ["area_rules.{$f}_on" => false])->all();
    Livewire\Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
        ->fillForm($off)->call('save')->assertHasFormErrors(['area_rules.year_on']);

    Livewire\Livewire::test(CreateTenant::class)
        ->assertSchemaStateSet(['area_rules.homes_per_area' => 50, 'area_rules.proximity_on' => true])
        ->fillForm(['name' => 'New Co', 'slug' => 'new-co'])->call('create')->assertHasNoFormErrors();
    expect(AreaRules::forTenant(Tenant::where('slug', 'new-co')->sole())->toArray())->toBe(AreaRules::defaults());
});
