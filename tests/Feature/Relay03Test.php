<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\SuppressionReason;
use App\Enums\TargetAreaStatus;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Suppression\SuppressionList;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    $this->tenant = Tenant::factory()->create();
    [$this->spg, $this->other] = app(CurrentTenant::class)->withoutScope(fn () => [
        Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']),
        Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'ClearScale Water']),
    ]);
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);

    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $this->seedHome = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->a = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    $this->b = makeParcel(40.8608, -74.42, ['site_address' => '16 N MAIN ST'] + $attrs);
    $this->c = makeParcel(40.8612, -74.42, ['site_address' => '18 N MAIN ST'] + $attrs);
    DB::table('parcels')->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->update(['site_zip' => '07054']);

    $this->area = app(TargetAreaBuilder::class)->create($this->tech, $this->spg, app(SeedResolver::class)->seed($this->seedHome), 'Heritage Hills');
});

function mailed(Parcel $parcel, string $date, ?Brand $brand = null, MailingStatus $status = MailingStatus::Sent, ?string $tenantId = null): void
{
    $t = test();
    $tenantId ??= $t->tenant->id;
    $brand ??= $t->other;
    app(CurrentTenant::class)->withoutScope(function () use ($parcel, $date, $brand, $status, $tenantId, $t) {
        $area = $tenantId === $t->tenant->id ? $t->area : TargetArea::withoutGlobalScopes()->firstWhere('tenant_id', $tenantId);
        $n = Mailing::withoutGlobalScopes()->where('target_area_id', $area->id)->count() + 1;
        $m = Mailing::create(['tenant_id' => $tenantId, 'brand_id' => $brand->id, 'target_area_id' => $area->id,
            'name' => $area->name.'-S'.$n.'-'.uniqid(), 'sequence' => $n, 'status' => $status, 'mail_date' => $date]);
        MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $tenantId, 'parcel_id' => $parcel->id, 'mail_date' => $date]);
    });
}

test('approval: tech submits, office sends back with a reason, then approves; every step is logged', function () {
    $approval = app(Approval::class);

    $approval->submit($this->tech, $this->area);
    expect($this->area->fresh()->status)->toBe(TargetAreaStatus::PendingApproval);

    // A tech can't approve, even their own area; nor edit it while pending.
    expect(fn () => $approval->approve($this->tech, $this->area))->toThrow(AuthorizationException::class)
        ->and($this->tech->can('update', $this->area->fresh()))->toBeFalse()
        ->and($this->office->can('update', $this->area->fresh()))->toBeTrue();

    $approval->sendBack($this->office, $this->area->fresh(), 'Drop the corner lot');
    expect($this->area->fresh()->status)->toBe(TargetAreaStatus::Draft)
        ->and($this->tech->can('update', $this->area->fresh()))->toBeTrue();

    $approval->submit($this->tech, $this->area->fresh());
    $approval->approve($this->office, $this->area->fresh(), 'Looks good');
    $area = $this->area->fresh();

    expect($area->status)->toBe(TargetAreaStatus::Approved)
        ->and($area->approved_by)->toBe($this->office->id)
        ->and($this->office->can('update', $area))->toBeFalse()   // frozen
        ->and($this->office->can('editSubdivision', $area))->toBeFalse()
        ->and($area->history->map(fn ($h) => $h->event->value)->all())
        ->toBe(['created', 'submitted', 'sent_back', 'submitted', 'approved'])
        ->and($area->history[2]->note)->toBe('Drop the corner lot');

    $approval->archive($this->office, $area);
    expect($area->fresh()->status)->toBe(TargetAreaStatus::Archived);
});

test('office can approve a draft directly; sending back needs a reason; empty areas cannot be approved', function () {
    $approval = app(Approval::class);
    expect(fn () => $approval->sendBack($this->office, $this->area, 'x'))->toThrow(AuthorizationException::class); // not pending

    $this->area->members()->update(['included' => false]);
    expect(fn () => $approval->approve($this->office, $this->area))->toThrow(InvalidArgumentException::class, 'no homes');

    $this->area->members()->update(['included' => true]);
    $approval->approve($this->office, $this->area);
    expect($this->area->fresh()->status)->toBe(TargetAreaStatus::Approved);
});

test('frequency cap: a home mailed by ANY brand of the company within 90 days is blocked', function () {
    mailed($this->a, '2026-10-01');                       // other brand, 61 days ago -> blocked
    mailed($this->b, '2026-08-01');                       // 122 days ago -> eligible
    mailed($this->c, '2026-11-15', status: MailingStatus::Cancelled); // cancelled -> eligible

    $r = app(Eligibility::class)->forArea($this->area);

    expect($r[$this->a->id]['status'])->toBe(Eligibility::RECENTLY_MAILED)
        ->and($r[$this->a->id]['detail'])->toContain('Oct 1, 2026')
        ->and($r[$this->b->id]['status'])->toBe(Eligibility::ELIGIBLE)
        ->and($r[$this->c->id]['status'])->toBe(Eligibility::ELIGIBLE);
});

test('frequency cap: scheduled future mailings count, the area override applies, other companies do not count', function () {
    mailed($this->a, '2027-01-15', status: MailingStatus::Scheduled); // 45 days ahead -> blocked
    $otherCo = Tenant::factory()->create();
    $otherBrand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $otherCo->id]));
    app(TargetAreaBuilder::class)->create(User::factory()->create(['tenant_id' => $otherCo->id]), $otherBrand, app(SeedResolver::class)->seed($this->seedHome));
    mailed($this->b, '2026-11-20', $otherBrand, tenantId: $otherCo->id);  // another company -> ignored

    $r = app(Eligibility::class)->forArea($this->area);
    expect($r[$this->a->id]['status'])->toBe(Eligibility::RECENTLY_MAILED)
        ->and($r[$this->b->id]['status'])->toBe(Eligibility::ELIGIBLE);

    $this->area->update(['frequency_cap_days' => 30]);
    expect(app(Eligibility::class)->forArea($this->area->fresh())[$this->a->id]['status'])->toBe(Eligibility::ELIGIBLE);
});

test('suppression: by parcel, by typed street + ZIP, brand-limited, expired, and removed entries', function () {
    $list = app(SuppressionList::class);
    $list->addParcel($this->tech, $this->tenant->id, $this->a, SuppressionReason::DoNotMail, note: 'Told the tech at the door');
    $list->addAddress($this->office, $this->tenant->id, '16 North Main Street', '07054', SuppressionReason::ExistingCustomer);
    $list->addParcel($this->office, $this->tenant->id, $this->c, SuppressionReason::Complaint, brand: $this->other); // other brand only

    $r = app(Eligibility::class)->forArea($this->area);
    expect($r[$this->a->id])->toBe(['status' => 'suppressed', 'detail' => 'Asked not to be mailed: Told the tech at the door'])
        ->and($r[$this->b->id]['status'])->toBe('suppressed')     // typed address matched
        ->and($r[$this->c->id]['status'])->toBe('eligible');      // suppressed for ClearScale only

    Suppression::withoutGlobalScopes()->where('parcel_id', $this->a->id)->update(['expires_on' => '2026-11-30']);
    Suppression::withoutGlobalScopes()->where('address_key', '16 N MAIN ST|07054')->first()->delete();
    $r = app(Eligibility::class)->forArea($this->area);
    expect($r[$this->a->id]['status'])->toBe('eligible')->and($r[$this->b->id]['status'])->toBe('eligible');
});

test('suppression beats recently-mailed when both apply', function () {
    mailed($this->a, '2026-11-01');
    app(SuppressionList::class)->addParcel($this->tech, $this->tenant->id, $this->a, SuppressionReason::ReturnedMail);

    expect(app(Eligibility::class)->forArea($this->area)[$this->a->id]['status'])->toBe('suppressed');
});

test('detail page shows status, the mailing check, history and the allowed actions', function () {
    mailed($this->a, '2026-11-01');
    app(SuppressionList::class)->addParcel($this->tech, $this->tenant->id, $this->b, SuppressionReason::DoNotMail);

    $this->actingAs($this->tech)->get("/target-areas/{$this->area->id}")->assertInertia(fn (Assert $p) => $p
        ->where('check.eligible', 1)->where('check.suppressed', 1)->where('check.recently_mailed', 1)
        ->where('history.0.event', 'Created')
        ->where('can.submit', true)->where('can.approve', false));

    $this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->assertInertia(fn (Assert $p) => $p
        ->where('can.approve', true)->where('can.sendBack', false));
});

test('transition routes: tech submits, cannot approve; office sends back (reason required) and approves', function () {
    $this->actingAs($this->tech)->post("/target-areas/{$this->area->id}/submit")->assertRedirect()->assertSessionHas('success');
    $this->actingAs($this->tech)->post("/target-areas/{$this->area->id}/approve")->assertForbidden();
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/send-back")->assertSessionHasErrors('note');
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/send-back", ['note' => 'Fix it'])->assertSessionHas('success');
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/approve")->assertSessionHas('success');

    expect($this->area->fresh()->status)->toBe(TargetAreaStatus::Approved);

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->post("/target-areas/{$this->area->id}/archive")->assertNotFound();
});

test('lookalike preview flags blocked homes', function () {
    app(SuppressionList::class)->addParcel($this->tech, $this->tenant->id, $this->a, SuppressionReason::DoNotMail);
    mailed($this->b, '2026-11-01');

    $json = $this->actingAs($this->tech)->getJson('/api/lookalikes?'.http_build_query(['parcel_id' => $this->seedHome->id, 'brand_id' => $this->spg->id]))->json();
    $by = collect($json['homes']['features'])->keyBy('id');

    expect($by[$this->a->id]['properties']['eligibility'])->toBe('suppressed')
        ->and($by[$this->b->id]['properties']['eligibility'])->toBe('recently_mailed')
        ->and($json['blocked'])->toBe(['eligible' => 1, 'suppressed' => 1, 'recently_mailed' => 1, 'county_off' => 0]);
});

test('suppression page: tech adds by address, CSV import, office removes; companies are isolated', function () {
    $this->actingAs($this->tech)->post('/suppressions', ['street' => '18 N Main St', 'zip' => '07054', 'reason' => 'do_not_mail'])
        ->assertSessionHas('success');
    $s = Suppression::withoutGlobalScopes()->firstOrFail();
    expect($s->parcel_id)->toBe($this->c->id)->and($s->tenant_id)->toBe($this->tenant->id)->and($s->created_by)->toBe($this->tech->id);

    $csv = "address,zip,reason,note\n14 N Main St,07054,existing_customer,Since 2024\nbad row,,,\n99 Nowhere Rd,07054,,\n";
    $this->actingAs($this->office)->post('/suppressions/import', ['file' => UploadedFile::fake()->createWithContent('dnm.csv', $csv)])
        ->assertSessionHas('success', 'Imported 2 addresses. Skipped 1: Line 3: needs an address and a 5-digit ZIP');
    expect(Suppression::withoutGlobalScopes()->count())->toBe(3)
        ->and(Suppression::withoutGlobalScopes()->where('address', 'like', '99 NOWHERE%')->value('parcel_id'))->toBeNull();

    $this->actingAs($this->tech)->delete("/suppressions/{$s->id}")->assertForbidden();
    $this->actingAs($this->office)->delete("/suppressions/{$s->id}")->assertSessionHas('success');

    $this->actingAs($this->office)->get('/suppressions')->assertInertia(fn (Assert $p) => $p->component('Suppressions/Index')->has('rows.data', 2));
    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->get('/suppressions')->assertInertia(fn (Assert $p) => $p->has('rows.data', 0));

    $foreignBrand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create());
    $this->actingAs($this->tech)->post('/suppressions', ['street' => '18 N Main St', 'zip' => '07054', 'reason' => 'do_not_mail', 'brand_id' => $foreignBrand->id])
        ->assertStatus(422);
});

test('a typed postal ZIP that differs from the parcel\'s ZCTA still finds the home nearby', function () {
    // ZCTA 07058 covers the street, but the parcels carry 07054.
    DB::statement("INSERT INTO zctas (zcta5, geom, created_at, updated_at) VALUES ('07058', ST_Multi(ST_MakeEnvelope(-74.43, 40.855, -74.41, 40.865, 4326)), now(), now())");

    $s = app(SuppressionList::class)->addAddress($this->tech, $this->tenant->id, '14 North Main Street', '07058', SuppressionReason::DoNotMail);

    expect($s->parcel_id)->toBe($this->a->id)
        ->and(app(Eligibility::class)->forArea($this->area)[$this->a->id]['status'])->toBe('suppressed')
        ->and(app(SeedResolver::class)->searchAddress('14 N Main St', zip: '07060'))->toBeEmpty(); // unknown ZIP: no guess
});
