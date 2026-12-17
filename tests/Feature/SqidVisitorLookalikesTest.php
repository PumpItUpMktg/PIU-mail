<?php

use App\Enums\SeedType;
use App\Enums\TargetAreaStatus;
use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Jobs\CreateVisitorLookalikeArea;
use App\Models\Brand;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\TargetAreas\NameGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-17 17:30:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->tenant->update(['joby_default_brand_id' => $this->brand->id]);
    config([
        'piu.sqid.webhook_username' => 'sqid', 'piu.sqid.webhook_password' => 'longrandompassword',
        'piu.sqid.tenant' => 'pump-it-up-marketing', 'piu.sqid.sdk_key' => null, 'piu.sqid.brand' => null,
    ]);
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $this->home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    // About 44, 89, 133 and 178 m north of the visitor's home.
    $this->near = collect(range(1, 4))->map(fn ($i) => makeParcel(40.86 + $i * 0.0004, -74.42, ['site_address' => (12 + 2 * $i).' N MAIN ST'] + $attrs));
    DB::table('parcels')->update(['site_zip' => '07054']);
    Http::fake();
});

function visitorAt(string $id = '65a1b2c3d4e5f60718293a4b'): SqidEvent
{
    test()->call('POST', '/webhooks/sqid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('sqid:longrandompassword'),
    ], json_encode(['type' => 'visitor.identification.created', 'data' => [
        'profile' => ['id' => $id], 'location' => ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054'],
    ]]))->assertOk();

    return SqidEvent::withoutGlobalScopes()->where('visitor_id', $id)->firstOrFail();
}

function neighborAreas()
{
    return TargetArea::withoutGlobalScopes()->where('seed_type', SeedType::VisitorNeighbors);
}

it('gives an added visitor an area of look-alike neighbors with their own home, Pending approval, checks off', function () {
    $e = visitorAt();

    expect($e->outcome)->toBe(SqidEvent::ADDED)->and($e->lookalike_area_id)->not->toBeNull();
    $area = neighborAreas()->sole();
    expect($area->id)->toBe($e->lookalike_area_id)
        ->and($area->status)->toBe(TargetAreaStatus::PendingApproval)
        ->and($area->seed_parcel_id)->toBe($this->home->id)
        ->and($area->criteria['radius_m'])->toBe(800)
        ->and($area->auto_steps['source'])->toBe('website_visitor')
        ->and($area->auto_steps['home'])->toBe('12 N MAIN ST')
        ->and($area->auto_steps['homes'])->toBe(4)
        ->and($area->auto_steps['checks'])->toBe(['trace' => false, 'emails' => false, 'phones' => false])
        ->and($area->auto_steps['trace']['state'])->toBe('skipped')
        ->and($area->auto_steps['phones']['state'])->toBe('skipped')
        ->and($area->notes)->toContain('Trace owners, check emails and check phones by hand.')
        ->and($area->members()->pluck('parcel_id')->sort()->values()->all())
        ->toBe($this->near->pluck('id')->push($this->home->id)->sort()->values()->all());
    // The visitor's home moved out of the month's visitors area, which held only it.
    expect($e->target_area_id)->toBe($area->id)
        ->and(TargetArea::withoutGlobalScopes()->whereNull('deleted_at')->where('seed_type', SeedType::WebsiteVisitor)->count())->toBe(0)
        ->and(TargetArea::withoutGlobalScopes()->where('seed_type', SeedType::WebsiteVisitor)->count())->toBe(1);
    Http::assertNothingSent();
});

it('keeps the month\'s visitors area while it still holds other visitors\' homes', function () {
    $other = makeParcel(40.95, -74.30, ['site_address' => '5 ELM ST']);
    $monthly = TargetArea::withoutGlobalScopes()->create(app(NameGenerator::class)->next($this->tenant->id, 'WEBVISITORS', null, (string) $this->home->county) + [
        'tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'created_by' => User::factory()->create(['tenant_id' => $this->tenant->id])->id,
        'subdivision' => 'WEBVISITORS', 'status' => TargetAreaStatus::PendingApproval, 'seed_type' => SeedType::WebsiteVisitor,
        'seed_parcel_id' => $other->id, 'seed_point' => DB::raw('ST_SetSRID(ST_MakePoint(-74.30, 40.95), 4326)'), 'criteria' => [],
    ]);
    TargetAreaParcel::create(['target_area_id' => $monthly->id, 'parcel_id' => $other->id, 'source' => 'manual', 'included' => true]);

    $e = visitorAt();

    expect($e->lookalike_area_id)->not->toBeNull()
        ->and($monthly->refresh()->trashed())->toBeFalse()
        ->and($monthly->members()->pluck('parcel_id')->all())->toBe([$other->id]);
});

it('runs the owner checks the company turned on for visitor areas', function () {
    config(['piu.tracerfy.base_url' => 'https://mock.tracerfy.com']);
    $this->tenant->update(['area_rules' => ['visitor_trace' => true]]);
    visitorAt();

    $steps = neighborAreas()->sole()->auto_steps;
    expect($steps['checks'])->toBe(['trace' => true, 'emails' => false, 'phones' => false])
        ->and($steps['trace']['note'])->toContain('practice mode')
        ->and($steps['emails']['note'])->toContain('Turned off');
});

it('shows where a visitor area came from on the area page', function () {
    $e = visitorAt();
    $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => 'office']));

    $this->get("/target-areas/{$e->lookalike_area_id}")->assertOk()
        ->assertInertia(fn ($page) => $page->where('area.auto.source', 'website_visitor')
            ->where('area.auto.visited', 'Dec 17, 2026')
            ->where('area.auto.home', '12 N MAIN ST')
            ->where('area.auto.homes', 4)
            ->where('area.auto.trace', 'Not run: Turned off in the company\'s target area rules; run it by hand if wanted.'));
});

it('uses the company\'s target area rules for the radius and the count', function () {
    $this->tenant->update(['area_rules' => ['radius_m' => 60, 'homes_per_area' => 25]]);
    visitorAt();

    $area = neighborAreas()->sole();
    expect($area->members()->pluck('parcel_id')->sort()->values()->all())->toBe(collect([$this->near[0]->id, $this->home->id])->sort()->values()->all())
        ->and($area->criteria['radius_m'])->toBe(60);
});

it('makes no area when nothing nearby can be mailed', function () {
    DB::table('parcels')->whereIn('id', $this->near->pluck('id'))->delete();
    $e = visitorAt();
    expect($e->lookalike_area_id)->toBeNull()->and($e->lookalike_note)->toBe('No look-alike homes that can be mailed within 800 m.')
        ->and(neighborAreas()->count())->toBe(0);
});

it('makes one area per visitor home, not one per visit', function () {
    visitorAt();
    $again = visitorAt('65a1b2c3d4e5f60718293aff');

    expect($again->outcome)->toBe(SqidEvent::ALREADY_LISTED)->and(neighborAreas()->count())->toBe(1)
        ->and($again->target_area_id)->toBe(neighborAreas()->sole()->id)
        ->and(TargetArea::withoutGlobalScopes()->whereNull('deleted_at')->where('seed_type', SeedType::WebsiteVisitor)->count())->toBe(0);
});

it('has a Make look-alike area button for an added visitor without one', function () {
    Queue::fake([CreateVisitorLookalikeArea::class]);
    $e = visitorAt();
    expect($e->outcome)->toBe(SqidEvent::ADDED)->and($e->lookalike_area_id)->toBeNull();
    Queue::assertPushed(CreateVisitorLookalikeArea::class);

    $this->actingAs(User::factory()->superAdmin()->create());
    app(CurrentTenant::class)->bypass();
    Livewire\Livewire::test(ListSqidEvents::class)
        ->assertTableActionVisible('makeLookalikes', $e)
        ->callTableAction('makeLookalikes', $e)
        ->assertNotified();

    expect($e->refresh()->lookalike_area_id)->toBe(neighborAreas()->sole()->id);
    Livewire\Livewire::test(ListSqidEvents::class)->assertTableActionHidden('makeLookalikes', $e);
});
