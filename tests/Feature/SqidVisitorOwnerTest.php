<?php

use App\Enums\Role;
use App\Enums\SeedType;
use App\Enums\SuppressionReason;
use App\Enums\TargetAreaStatus;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use App\Sqid\VisitorBackfill;
use App\Sqid\VisitorOwner;
use App\Support\CurrentTenant;
use App\Suppression\SuppressionList;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-18 15:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->tenant->update(['joby_default_brand_id' => $this->brand->id]);
    config([
        'piu.sqid.webhook_username' => 'sqid', 'piu.sqid.webhook_password' => 'longrandompassword',
        'piu.sqid.tenant' => 'pump-it-up-marketing', 'piu.sqid.sdk_key' => null, 'piu.sqid.brand' => null,
    ]);
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $this->home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->near = collect(range(1, 4))->map(fn ($i) => makeParcel(40.86 + $i * 0.0004, -74.42, ['site_address' => (12 + 2 * $i).' N MAIN ST'] + $attrs));
    DB::table('parcels')->update(['site_zip' => '07054', 'state' => 'NJ']);
    $this->home->refresh();
    Http::fake();
});

/** @param  array<string, mixed>  $traits */
function namedVisitor(array $traits = [], string $id = '65a1b2c3d4e5f60718293a4b'): SqidEvent
{
    test()->call('POST', '/webhooks/sqid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('sqid:longrandompassword'),
    ], json_encode(['type' => 'visitor.identification.created', 'data' => [
        'profile' => ['id' => $id],
        'traits' => $traits + ['first_name' => 'Pat', 'last_name' => 'Doe', 'email' => 'pat@acme-corp.com', 'personal_emails' => ['Pat.Doe@Gmail.com'], 'mobile_phone' => '+1 (973) 555-0100'],
        'location' => ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054'],
    ]]))->assertOk();

    return SqidEvent::withoutGlobalScopes()->where('visitor_id', $id)->firstOrFail();
}

function visitorOwnerOf(string $parcelId): ?HomeOwner
{
    return HomeOwner::withoutGlobalScopes()->where('parcel_id', $parcelId)->first();
}

it('puts the visitor\'s name, emails and mobile on their home\'s owner record, waiting for review', function () {
    $e = namedVisitor();

    expect($e->outcome)->toBe(SqidEvent::ADDED);
    $o = visitorOwnerOf($this->home->id);
    expect($o)->not->toBeNull()
        ->and($o->source)->toBe('sqid')
        ->and($o->tenant_id)->toBe($this->tenant->id)
        ->and($o->fullName())->toBe('Pat Doe')
        ->and($o->emails)->toBe(['pat.doe@gmail.com', 'pat@acme-corp.com'])
        ->and($o->phones)->toEqual([['number' => '9735550100', 'type' => 'mobile']])
        ->and($o->primary_phone)->toBe('9735550100')
        ->and($o->mail_address)->toBe('12 N MAIN ST')
        ->and($o->review_status)->toBe(HomeOwner::PENDING)
        ->and($o->jobyEmail())->toBe('pat.doe@gmail.com')
        ->and($o->jobyPhone())->toBe('9735550100');

    // Not on a postcard until a person approves the name; then "Pat Doe or Current Resident".
    expect(HomeOwner::addresseeFor($o, $this->home))->toBe('Current Resident');
    $o->update(['review_status' => HomeOwner::APPROVED]);
    expect(HomeOwner::addresseeFor($o->fresh(), $this->home))->toBe('Pat Doe or Current Resident');
    Http::assertNothingSent();
});

it('keeps a traced owner\'s name and adds only the visitor\'s new phone and email', function () {
    HomeOwner::withoutGlobalScopes()->create([
        'tenant_id' => $this->tenant->id, 'parcel_id' => $this->home->id, 'first_name' => 'JOHN', 'last_name' => 'SMITH',
        'mail_address' => '12 N MAIN ST', 'mail_zip' => '07054', 'phones' => [['number' => '9735550199', 'type' => 'landline']],
        'primary_phone' => '9735550199', 'emails' => ['pat@acme-corp.com'], 'traced_at' => now(), 'review_status' => HomeOwner::APPROVED,
    ]);

    namedVisitor();

    $o = visitorOwnerOf($this->home->id);
    expect($o->fullName())->toBe('John Smith')
        ->and($o->source)->toBe('tracerfy')
        ->and($o->review_status)->toBe(HomeOwner::APPROVED)
        ->and($o->primary_phone)->toBe('9735550199')
        ->and(array_column($o->phones, 'number'))->toBe(['9735550199', '9735550100'])
        ->and($o->emails)->toBe(['pat@acme-corp.com', 'pat.doe@gmail.com']);
});

it('keeps nothing for a home under a Daniel\'s Law notice', function () {
    $e = namedVisitor();
    HomeOwner::withoutGlobalScopes()->delete();
    $office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    app(SuppressionList::class)->addParcel($office, $this->tenant->id, $this->home, SuppressionReason::DanielsLaw);

    expect(app(VisitorOwner::class)->save($e))->toBeNull()
        ->and(HomeOwner::withoutGlobalScopes()->count())->toBe(0);
});

it('updates visitors from before the change: owner info and the home in its Pending look-alike area', function () {
    $e = namedVisitor();
    $area = TargetArea::withoutGlobalScopes()->findOrFail($e->lookalike_area_id);
    $monthly = TargetArea::withoutGlobalScopes()->withTrashed()->where('seed_type', SeedType::WebsiteVisitor)->sole();
    // Put things back the way the older code left them.
    HomeOwner::withoutGlobalScopes()->delete();
    TargetAreaParcel::query()->where('target_area_id', $area->id)->where('parcel_id', $this->home->id)->delete();
    $monthly->restore();
    TargetAreaParcel::query()->create(['target_area_id' => $monthly->id, 'parcel_id' => $this->home->id, 'source' => 'manual', 'included' => true]);
    $area->forceFill(['auto_steps' => null])->save();
    $e->forceFill(['target_area_id' => $monthly->id])->save();

    expect(app(VisitorBackfill::class)->run())->toBe(['owners' => 1, 'areas' => 1]);

    $area->refresh();
    expect($area->members()->where('included', true)->pluck('parcel_id')->contains($this->home->id))->toBeTrue()
        ->and($area->auto_steps['source'])->toBe('website_visitor')
        ->and($area->auto_steps['homes'])->toBe(4)
        ->and($area->auto_steps['trace']['state'])->toBe('skipped')
        ->and($area->auto_steps['trace']['note'])->toBe(VisitorBackfill::BY_HAND)
        ->and($area->notes)->toContain("The visitor's own home was added to this area on Dec 18, 2026.")
        ->and($e->fresh()->target_area_id)->toBe($area->id)
        ->and(TargetArea::withoutGlobalScopes()->whereKey($monthly->id)->whereNull('deleted_at')->exists())->toBeFalse()
        ->and(visitorOwnerOf($this->home->id)?->fullName())->toBe('Pat Doe');

    // Twice is the same as once, and nothing was bought.
    expect(app(VisitorBackfill::class)->run())->toBe(['owners' => 1, 'areas' => 0]);
    expect(HomeOwner::withoutGlobalScopes()->count())->toBe(1);
    Http::assertNothingSent();
});

it('leaves an approved look-alike area\'s homes as they are', function () {
    $e = namedVisitor();
    $area = TargetArea::withoutGlobalScopes()->findOrFail($e->lookalike_area_id);
    TargetAreaParcel::query()->where('target_area_id', $area->id)->where('parcel_id', $this->home->id)->delete();
    $area->forceFill(['auto_steps' => null, 'status' => TargetAreaStatus::Approved])->save();

    expect(app(VisitorBackfill::class)->run()['areas'])->toBe(0)
        ->and($area->members()->pluck('parcel_id')->contains($this->home->id))->toBeFalse()
        ->and($area->fresh()->auto_steps)->toBeNull();
});
