<?php

use App\Enums\SeedType;
use App\Enums\TargetAreaStatus;
use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Jobs\CreateVisitorLookalikeArea;
use App\Models\Brand;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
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

it('gives an added visitor an area of look-alike neighbors, Pending approval, with no owner checks', function () {
    $e = visitorAt();

    expect($e->outcome)->toBe(SqidEvent::ADDED)->and($e->lookalike_area_id)->not->toBeNull();
    $area = neighborAreas()->sole();
    expect($area->id)->toBe($e->lookalike_area_id)
        ->and($area->status)->toBe(TargetAreaStatus::PendingApproval)
        ->and($area->seed_parcel_id)->toBe($this->home->id)
        ->and($area->criteria['radius_m'])->toBe(800)
        ->and($area->auto_steps)->toBeNull()
        ->and($area->members()->pluck('parcel_id')->sort()->values()->all())->toBe($this->near->pluck('id')->sort()->values()->all());
    // The visitor's own home stays only in the month's visitors area.
    expect(TargetArea::withoutGlobalScopes()->find($e->target_area_id)->members()->pluck('parcel_id')->all())->toBe([$this->home->id]);
    Http::assertNothingSent();
});

it('uses the company\'s radius and keeps a count of 25, 50 or 100', function () {
    $this->tenant->update(['sqid_radius_m' => 60, 'sqid_lookalikes' => 25]);
    $e = visitorAt();

    $area = neighborAreas()->sole();
    expect($area->members()->pluck('parcel_id')->all())->toBe([$this->near[0]->id])
        ->and($area->criteria['radius_m'])->toBe(60)
        ->and($e->tenant->fresh()->sqidLookalikes())->toBe(25);

    $this->tenant->update(['sqid_lookalikes' => 30, 'sqid_radius_m' => 0]);
    expect($this->tenant->fresh()->sqidLookalikes())->toBe(50)->and($this->tenant->fresh()->sqidRadiusM())->toBe(800);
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

    expect($again->outcome)->toBe(SqidEvent::ALREADY_LISTED)->and(neighborAreas()->count())->toBe(1);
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
