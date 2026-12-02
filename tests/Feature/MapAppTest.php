<?php

use App\Enums\Role;
use App\Models\Brand;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-30 15:00:00');
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id, 'password' => 'correct-horse-battery']);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);

    $this->seedHome = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST',
        'yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000]);
    $this->twin = makeParcel(40.8605, -74.42, ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000]);
    $this->other = makeParcel(40.8610, -74.42, ['yr_constr' => 1990, 'calc_acre' => 0.36, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 410000]);
});

function createArea(User $user, array $extra = []): TargetArea
{
    test()->actingAs($user)->post('/target-areas', $extra + [
        'brand_id' => test()->brand->id, 'parcel_id' => test()->seedHome->id, 'subdivision' => 'Heritage Hills',
    ])->assertRedirect();

    return TargetArea::withoutGlobalScopes()->latest()->firstOrFail();
}

test('guests are sent to the login page; the login works and is rate-limited', function () {
    $this->get('/')->assertRedirect('/login');
    $this->get('/login')->assertInertia(fn (Assert $p) => $p->component('Auth/Login'));

    $this->post('/login', ['email' => $this->tech->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    $this->post('/login', ['email' => strtoupper($this->tech->email), 'password' => 'correct-horse-battery'])->assertRedirect('/');
    $this->assertAuthenticatedAs($this->tech);

    $this->post('/logout')->assertRedirect('/login');
    foreach (range(1, 5) as $i) {
        $this->post('/login', ['email' => $this->tech->email, 'password' => 'wrong']);
    }
    $this->post('/login', ['email' => $this->tech->email, 'password' => 'correct-horse-battery'])
        ->assertSessionHasErrors(['email' => 'Too many attempts. Try again in 60 seconds.']);
});

test('the map page lists only the user\'s own brands', function () {
    app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create()); // another company

    $this->actingAs($this->tech)->get('/new')->assertInertia(fn (Assert $p) => $p->component('Map')
        ->where('brands', [['id' => $this->brand->id, 'name' => $this->brand->name]])
        ->where('defaults.radius_m', 800)
        ->where('canCreate', true)
        ->has('basemaps'));
});

test('parcels come back as GeoJSON for the viewport, residential only, no owner data', function () {
    makeParcel(40.8601, -74.4201, ['prop_class' => '4A']);

    $json = $this->actingAs($this->tech)->getJson('/api/parcels?bbox=-74.43,40.85,-74.41,40.87')->assertOk()->json();

    expect($json['type'])->toBe('FeatureCollection')
        ->and(collect($json['features'])->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->seedHome->id, $this->twin->id, $this->other->id])->sort()->values()->all())
        ->and($json['features'][0]['geometry']['type'])->toBe('MultiPolygon')
        ->and($json['zoom_in'])->toBeFalse()
        ->and(json_encode($json))->not->toContain('owner_name')->not->toContain('source_attributes');
});

test('a viewport that is too large asks the user to zoom in', function () {
    $this->actingAs($this->tech)->getJson('/api/parcels?bbox=-74.6,40.7,-74.3,41.0')
        ->assertOk()->assertJson(['features' => [], 'zoom_in' => true]);
    $this->actingAs($this->tech)->getJson('/api/parcels?bbox=nonsense')->assertStatus(422);
});

test('a map click and an address search find the seed home', function () {
    $this->actingAs($this->tech)->getJson('/api/parcels/at?lat=40.86&lng=-74.42')
        ->assertOk()->assertJsonPath('feature.id', $this->seedHome->id)->assertJsonPath('residential', true);
    $this->actingAs($this->tech)->getJson('/api/parcels/at?lat=40.0&lng=-74.0')->assertNotFound();
    $this->actingAs($this->tech)->getJson('/api/parcels/at?lat=34&lng=-118')->assertStatus(422); // not NJ

    DB::table('parcels')->where('id', $this->seedHome->id)->update(['site_zip' => '07054']); // trigger sets it from ZCTAs on insert
    $this->actingAs($this->tech)->getJson('/api/parcels/search?street=12+North+Main+Street&zip=07054')
        ->assertOk()->assertJsonPath('results.0.feature.id', $this->seedHome->id);
    $this->actingAs($this->tech)->getJson('/api/parcels/search?street=12+Main+St')->assertStatus(422);
});

test('the lookalike preview scores homes and previews the name without saving', function () {
    $json = $this->actingAs($this->tech)->getJson('/api/lookalikes?'.http_build_query([
        'parcel_id' => $this->seedHome->id, 'brand_id' => $this->brand->id, 'subdivision' => 'Heritage Hills', 'radius_m' => 400,
    ]))->assertOk()->json();

    expect($json['name'])->toBe('HERITAGEHILLS-MORRIS-2611-01')
        ->and($json['criteria']['radius_m'])->toBe(400)
        ->and($json['seed']['id'])->toBe($this->seedHome->id)
        ->and(collect($json['homes']['features'])->pluck('id')->all())->toContain($this->twin->id, $this->other->id)
        ->and($json['homes']['features'][0]['properties']['score'])->toBeGreaterThan(80)
        ->and(TargetArea::withoutGlobalScopes()->count())->toBe(0);
});

test('a tech saves a Target Area with exclusions and added homes', function () {
    $extra = makeParcel(40.8700, -74.42); // ~1.1 km away: not suggested

    $area = createArea($this->tech, ['radius_m' => 500, 'notes' => 'Wet basement job', 'excluded' => [$this->other->id], 'added' => [$extra->id]]);

    $members = TargetAreaParcel::where('target_area_id', $area->id)->get()->keyBy('parcel_id');
    expect($area->name)->toBe('HERITAGEHILLS-MORRIS-2611-01')
        ->and($area->created_by)->toBe($this->tech->id)
        ->and($area->criteria['radius_m'])->toBe(500)
        ->and($area->notes)->toBe('Wet basement job')
        ->and($members[$this->twin->id]->included)->toBeTrue()
        ->and($members[$this->other->id]->included)->toBeFalse()
        ->and($members[$extra->id]->source)->toBe('manual');
});

test('another company\'s brand cannot be used', function () {
    $foreign = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create());

    $this->actingAs($this->tech)->post('/target-areas', ['brand_id' => $foreign->id, 'parcel_id' => $this->seedHome->id])
        ->assertSessionHasErrors('brand_id');
    expect(TargetArea::withoutGlobalScopes()->count())->toBe(0);
});

test('list and detail pages show the area; other companies get a 404', function () {
    $area = createArea($this->tech);

    $this->actingAs($this->tech)->get('/target-areas')->assertInertia(fn (Assert $p) => $p->component('TargetAreas/Index')
        ->where('areas.0.name', 'HERITAGEHILLS-MORRIS-2611-01')->where('areas.0.homes', 2));
    $this->actingAs($this->tech)->get("/target-areas/{$area->id}")->assertInertia(fn (Assert $p) => $p->component('TargetAreas/Show')
        ->where('area.name', $area->name)->has('homes.features', 2)->where('seed.id', $this->seedHome->id)
        ->where('can.update', true)->where('can.editSubdivision', false)->where('can.delete', false));

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
    $this->actingAs($outsider)->get("/target-areas/{$area->id}")->assertNotFound();
    $this->actingAs($outsider)->get("/target-areas/{$area->id}/export")->assertNotFound();
});

test('tech can exclude a home and edit notes but not rename; office renames and deletes', function () {
    $area = createArea($this->tech);

    $this->actingAs($this->tech)->post("/target-areas/{$area->id}/homes", ['parcel_id' => $this->twin->id, 'included' => false])->assertRedirect();
    $this->actingAs($this->tech)->patch("/target-areas/{$area->id}", ['notes' => 'Updated'])->assertRedirect();
    $this->actingAs($this->tech)->patch("/target-areas/{$area->id}", ['subdivision' => 'Oak Ridge'])->assertForbidden();
    $this->actingAs($this->tech)->delete("/target-areas/{$area->id}")->assertForbidden();

    $this->actingAs($this->office)->patch("/target-areas/{$area->id}", ['subdivision' => 'Oak Ridge'])->assertRedirect();
    $area->refresh();
    expect($area->name)->toBe('OAKRIDGE-MORRIS-2611-01')->and($area->notes)->toBe('Updated')
        ->and(TargetAreaParcel::where('parcel_id', $this->twin->id)->value('included'))->toBeFalse();

    $this->actingAs($this->office)->delete("/target-areas/{$area->id}")->assertRedirect('/target-areas');
    expect(TargetArea::withoutGlobalScopes()->withTrashed()->find($area->id)->trashed())->toBeTrue();
});

test('CSV export lists included homes as Current Resident + address only', function () {
    $area = createArea($this->tech, ['excluded' => [$this->other->id]]);

    $csv = $this->actingAs($this->tech)->get("/target-areas/{$area->id}/export")->assertOk()->streamedContent();
    $lines = array_values(array_filter(explode("\n", $csv)));

    expect($lines[0])->toBe('addressee,address,municipality,zip,county,score,source,status,status_detail')
        ->and($lines)->toHaveCount(2)
        ->and($lines[1])->toStartWith('"Current Resident",')->toEndWith(',eligible,');
});

test('select all / none for a match group sets many homes at once; only homes in the area; other companies 404', function () {
    $area = createArea($this->tech);
    $ids = TargetAreaParcel::where('target_area_id', $area->id)->pluck('parcel_id')->all();
    $stranger = (object) ['id' => (string) Str::ulid()]; // not in the area

    $this->actingAs($this->tech)->post("/target-areas/{$area->id}/homes", ['parcel_ids' => [...$ids, $stranger->id], 'included' => false])->assertRedirect();
    expect(TargetAreaParcel::where('target_area_id', $area->id)->where('included', true)->count())->toBe(0)
        ->and(TargetAreaParcel::where('target_area_id', $area->id)->count())->toBe(count($ids)); // nothing added

    $this->actingAs($this->tech)->post("/target-areas/{$area->id}/homes", ['parcel_ids' => $ids, 'included' => true])->assertRedirect();
    expect(TargetAreaParcel::where('target_area_id', $area->id)->where('included', true)->count())->toBe(count($ids));

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
    $this->actingAs($outsider)->post("/target-areas/{$area->id}/homes", ['parcel_ids' => $ids, 'included' => false])->assertNotFound();
});
