<?php

use App\Enums\Role;
use App\Enums\TargetAreaStatus;
use App\Jobs\CheckOwnerEmails;
use App\Jobs\CheckOwnerPhones;
use App\Jobs\CreateAutoTargetArea;
use App\Jobs\PrepareAutoTargetArea;
use App\Jobs\SubmitTracerfyTrace;
use App\Joby\JobySync;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\TracerfyTrace;
use App\Models\User;
use App\Owners\EmailChecks;
use App\Owners\PhoneChecks;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use App\TargetAreas\AutoTargetAreas;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-12 15:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'acme-co']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']));
    $this->tenant->update(['joby_api_key' => 'joby_live_SECRET', 'joby_default_brand_id' => $this->brand->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);

    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $this->seedHome = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->near = collect(range(1, 4))->map(fn ($i) => makeParcel(40.86 + $i * 0.0004, -74.42, ['site_address' => (12 + 2 * $i).' N MAIN ST'] + $attrs));
    DB::table('parcels')->update(['site_zip' => '07054']);

    // Brought back to the tenant's creation time (now): jobs finished before it don't count.
    expect($this->tenant->fresh()->auto_areas_since?->toDateTimeString())->toBe('2026-12-12 15:00:00');
    CarbonImmutable::setTestNow('2026-12-12 18:00:00');
});

/** A finished Joby job at the seed home, finished at $doneAt (UTC). */
function autoLead(array $over = []): array
{
    return $over + [
        'id' => 'lead_'.Str::random(6), 'lead_number' => '2001', 'first_name' => 'SENTINELFIRST', 'last_name' => 'SENTINELLAST',
        'address' => '12 North Main Street', 'unit' => null, 'city' => 'Parsippany', 'state' => 'NJ', 'postal_code' => '07054',
        'status' => 'Done', 'job_type' => 'Sump Pump Install', 'ad_source' => 'Google', 'job_source' => null,
        'lead_datetime' => '2026-12-12T14:00:00Z', 'created_at' => '2026-12-10T12:00:00Z', 'updated_at' => '2026-12-12T17:00:00Z',
        'status_changed_at' => '2026-12-12T17:00:00Z', 'client_id' => 'cli_1',
        'primary_field_worker_id' => 'fw_9', 'primary_field_worker_name' => 'Mike SENTINELTECHLAST', 'field_workers' => [['id' => 'fw_9', 'name' => 'Mike SENTINELTECHLAST']],
    ];
}

/** Joby: one page of leads; each lead's invoices as [total, still owed]. Call again to change the answers. */
function autoJobyFake(array $leads, array $invoices = []): void
{
    $t = test();
    $t->jobyLeads = $leads;
    $t->jobyInvoices = $invoices;
    if (isset($t->jobyFaked)) {
        return;
    }
    $t->jobyFaked = true;
    Http::fake(function (Request $r) use ($t) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        if (str_contains($r->url(), '/v1/leads')) {
            return Http::response(['data' => $t->jobyLeads, 'next_cursor' => null]);
        }
        if (str_contains($r->url(), '/v1/invoices')) {
            return Http::response(['data' => collect($t->jobyInvoices[$q['lead_id']] ?? [])
                ->map(fn ($i) => ['total_price' => $i[0], 'remaining_balance' => $i[1]])->all()]);
        }
        if (str_contains($r->url(), '/v1/lead_statuses')) {
            return Http::response(['data' => [['name' => 'Done']]]);
        }

        return Http::response([], 404);
    });
}

function invoiceCalls(): int
{
    return Http::recorded(fn (Request $r) => str_contains($r->url(), '/v1/invoices'))->count();
}

test('the sync checks the paid total of jobs finished after launch and queues an automatic area only when paid is over $750', function () {
    Queue::fake();
    $big = autoLead(['id' => 'lead_big', 'lead_number' => '2001']);
    $small = autoLead(['id' => 'lead_small', 'lead_number' => '2002', 'address' => '14 North Main Street']);
    $unpaid = autoLead(['id' => 'lead_unpaid', 'lead_number' => '2003', 'address' => '16 North Main Street']);
    $old = autoLead(['id' => 'lead_old', 'lead_number' => '2004', 'address' => '18 North Main Street', 'status_changed_at' => '2026-12-11T17:00:00Z']);
    $open = autoLead(['id' => 'lead_open', 'lead_number' => '2005', 'address' => '20 North Main Street', 'status' => 'Created']);
    autoJobyFake([$big, $small, $unpaid, $old, $open], [
        'lead_big' => [[1200, 0]],          // $1,200 paid
        'lead_small' => [[700, 0]],         // $700 paid: under the line
        'lead_unpaid' => [[2000, 2000]],    // invoiced, nothing paid yet
        'lead_old' => [[5000, 0]],
    ]);

    $stats = app(JobySync::class)->sync($this->tenant->fresh());

    expect($stats['auto_areas'])->toBe(1);
    Queue::assertPushed(CreateAutoTargetArea::class, 1);
    $job = fn (string $id) => JobyJob::withoutGlobalScopes()->where('joby_lead_id', $id)->first();
    Queue::assertPushed(CreateAutoTargetArea::class, fn ($j) => $j->jobyJobId === $job('lead_big')->id);
    expect((float) $job('lead_big')->revenue)->toBe(1200.0)
        ->and($job('lead_big')->auto_area_queued_at)->not->toBeNull()
        ->and($job('lead_small')->auto_area_queued_at)->toBeNull()
        ->and($job('lead_small')->money_checked_at)->not->toBeNull()
        ->and($job('lead_old')->money_checked_at)->toBeNull(); // finished before launch: not even looked at
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'lead_id=lead_old') || str_contains($r->url(), 'lead_id=lead_open'))->count())->toBe(0);

    // The next sync right away looks at nobody again; 6 hours on, the unpaid jobs are looked at once more.
    $before = invoiceCalls();
    app(JobySync::class)->sync($this->tenant->fresh());
    expect(invoiceCalls())->toBe($before);

    CarbonImmutable::setTestNow(now()->addHours(7));
    autoJobyFake([], ['lead_unpaid' => [[2000, 0]], 'lead_small' => [[700, 0]]]);
    $before = invoiceCalls();
    $stats = app(JobySync::class)->sync($this->tenant->fresh());
    expect($stats['auto_areas'])->toBe(1)
        ->and(invoiceCalls() - $before)->toBe(2) // small and unpaid; big is already queued
        ->and($job('lead_unpaid')->auto_area_queued_at)->not->toBeNull();
    Queue::assertPushed(CreateAutoTargetArea::class, 2);

    // After 30 days a job still under the line is no longer looked at.
    CarbonImmutable::setTestNow('2027-01-12 18:00:00');
    autoJobyFake([]);
    $before = invoiceCalls();
    app(JobySync::class)->sync($this->tenant->fresh());
    expect(invoiceCalls())->toBe($before);
});

test('no automatic area for a hidden job, a job that already has an area, or a company with it switched off', function () {
    Queue::fake();
    autoJobyFake([autoLead(['id' => 'lead_a'])], ['lead_a' => [[1200, 0]]]);
    app(JobySync::class)->sync($this->tenant->fresh()); // first sync: queued
    Queue::assertPushed(CreateAutoTargetArea::class, 1);

    $job = JobyJob::withoutGlobalScopes()->sole();
    $job->forceFill(['auto_area_queued_at' => null, 'money_checked_at' => null, 'dismissed_at' => now()])->save();
    app(JobySync::class)->sync($this->tenant->fresh());
    Queue::assertPushed(CreateAutoTargetArea::class, 1);

    $job->forceFill(['dismissed_at' => null])->save();
    $this->tenant->forceFill(['auto_areas_since' => null])->save();
    app(JobySync::class)->sync($this->tenant->fresh());
    Queue::assertPushed(CreateAutoTargetArea::class, 1);
});

/** A finished job at the seed home, paid $1,200, as the sync leaves it. */
function paidJob(array $over = []): JobyJob
{
    $t = test();

    return JobyJob::withoutGlobalScopes()->create($over + [
        'tenant_id' => $t->tenant->id, 'joby_lead_id' => 'lead_'.Str::random(6), 'lead_number' => '2001', 'status' => 'Done',
        'job_type' => 'Sump Pump Install', 'address' => '12 North Main Street', 'city' => 'Parsippany', 'state' => 'NJ', 'postal_code' => '07054',
        'parcel_id' => $t->seedHome->id, 'brand_id' => $t->brand->id, 'done_at' => now(), 'revenue' => 1200, 'invoiced' => 1200,
        'field_workers' => [['id' => 'fw_9', 'first' => 'Mike']], 'auto_area_queued_at' => now(),
    ]);
}

test('the automatic area: Pending approval, the best look-alikes up to the max, the job linked, and only once', function () {
    Queue::fake();
    config(['piu.auto_areas.max_homes' => 3]);
    $job = paidJob();

    (new CreateAutoTargetArea($job->id))->handle(app(AutoTargetAreas::class), app(CurrentTenant::class));

    $area = TargetArea::withoutGlobalScopes()->sole();
    expect($area->status)->toBe(TargetAreaStatus::PendingApproval)
        ->and($area->submitted_at)->not->toBeNull()
        ->and($area->notes)->toBe('Made automatically from Joby job #2001 (Sump Pump Install, $1,200.00 paid).')
        ->and($area->auto_steps)->toMatchArray(['job' => '2001', 'paid' => 1200, 'homes' => 3])
        ->and($job->fresh()->target_area_id)->toBe($area->id);

    // Kept: the 3 best (here the nearest, all else equal); the 4th is gone.
    $members = TargetAreaParcel::where('target_area_id', $area->id)->pluck('parcel_id')->all();
    expect($members)->toHaveCount(3)->not->toContain($this->near[3]->id);
    Queue::assertPushed(PrepareAutoTargetArea::class, fn ($j) => $j->areaId === $area->id);

    // The creator is the switched-off "Auto" login (no tech is linked to Joby worker fw_9).
    $creator = User::withoutGlobalScopes()->find($area->created_by);
    expect($creator->name)->toBe('Auto')->and($creator->deactivated_at)->not->toBeNull()->and($creator->role)->toBe(Role::Tech);

    // A second run for the same job makes nothing new.
    expect(app(AutoTargetAreas::class)->create($job->id))->toBeNull();
    expect(TargetArea::withoutGlobalScopes()->count())->toBe(1);

    // A job whose tech's login is linked to Joby: that tech made it.
    $this->tech->update(['joby_field_worker_id' => 'fw_9']);
    $other = paidJob(['lead_number' => '2002']);
    $area2 = app(AutoTargetAreas::class)->create($other->id);
    expect($area2->created_by)->toBe($this->tech->id);
});

test('no automatic area without an active brand; the reason is kept on the job', function () {
    Queue::fake();
    $job = paidJob(['brand_id' => null]);
    expect(app(AutoTargetAreas::class)->create($job->id))->toBeNull()
        ->and($job->fresh()->auto_area_note)->toBe('No active brand for this job type.')
        ->and(TargetArea::withoutGlobalScopes()->count())->toBe(0);
});

/** Makes the auto area (queue faked) and returns it. */
function autoArea(): TargetArea
{
    Queue::fake();
    $area = app(AutoTargetAreas::class)->create(paidJob()->id);

    return $area->fresh();
}

function prepare(TargetArea $area): void
{
    (new PrepareAutoTargetArea($area->id))->handle(app(TracerfyTraces::class), app(EmailChecks::class), app(PhoneChecks::class), app(CurrentTenant::class));
}

test('preparing: no Tracerfy or ZeroBounce key means both steps are skipped with a note, and nothing is sent', function () {
    $area = autoArea();
    Http::fake();
    prepare($area);

    expect($area->fresh()->auto_steps['trace'])->toMatchArray(['state' => 'skipped', 'note' => 'No Tracerfy API key is saved for this company (admin > Tenants).'])
        ->and($area->fresh()->auto_steps['emails'])->toMatchArray(['state' => 'skipped', 'note' => 'The traced owners have no emails to check.'])
        ->and($area->fresh()->auto_steps['phones'])->toMatchArray(['state' => 'skipped', 'note' => 'The traced owners have no phones to check.']);
    Http::assertNothingSent();
    Queue::assertNotPushed(SubmitTracerfyTrace::class);
});

test('preparing: starts the owner trace once, waits for it, then starts the email check', function () {
    $area = autoArea();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET', 'zerobounce_api_key' => 'zb_SECRET']);
    Http::fake();

    prepare($area);
    expect($area->fresh()->auto_steps['trace']['note'] ?? null)->toBeNull();
    $trace = TracerfyTrace::withoutGlobalScopes()->sole();
    expect($trace->target_area_id)->toBe($area->id)->and($trace->user_id)->toBeNull()
        ->and($area->fresh()->auto_steps['trace'])->toMatchArray(['state' => 'started', 'trace_id' => $trace->id, 'homes' => $trace->homes]);
    Queue::assertPushed(SubmitTracerfyTrace::class, 1);
    Queue::assertPushed(PrepareAutoTargetArea::class, 2); // made + "look again later"

    // Still running: look again later, start nothing new.
    prepare($area);
    expect(TracerfyTrace::withoutGlobalScopes()->count())->toBe(1);
    Queue::assertPushed(SubmitTracerfyTrace::class, 1);

    // Done, and an owner came back with an email: the email check starts.
    $trace->forceFill(['status' => TracerfyTrace::DONE])->save();
    HomeOwner::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'parcel_id' => $this->near[0]->id,
        'first_name' => 'JANE', 'last_name' => 'DOE', 'emails' => ['jane@example.com'], 'phones' => [], 'traced_at' => now()]);
    prepare($area);
    expect($area->fresh()->auto_steps['trace']['state'])->toBe('done')
        ->and($area->fresh()->auto_steps['emails'])->toMatchArray(['state' => 'started', 'count' => 1]);
    Queue::assertPushed(CheckOwnerEmails::class, 1);
    Http::assertNothingSent();

    // While the email check runs, the phone check waits (both save to the same owners).
    prepare($area);
    Queue::assertPushed(CheckOwnerEmails::class, 1);
    expect($area->fresh()->auto_steps)->not->toHaveKey('phones');

    // Email check done; the owner has a phone and Twilio is set up: the phone check starts, once.
    Cache::put("zerobounce:area:{$area->id}", ['state' => 'done']);
    HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->near[0]->id)->update(['phones' => json_encode([['number' => '9735550101', 'type' => 'Mobile']])]);
    $this->tenant->update(['twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET']);
    prepare($area);
    expect($area->fresh()->auto_steps['emails']['state'])->toBe('done')
        ->and($area->fresh()->auto_steps['phones'])->toMatchArray(['state' => 'started', 'count' => 1]);
    Queue::assertPushed(CheckOwnerPhones::class, 1);
    Http::assertNothingSent();

    prepare($area);
    Queue::assertPushed(CheckOwnerPhones::class, 1);
    $props = $this->actingAs($this->office)->get("/target-areas/{$area->id}")->viewData('page')['props'];
    expect($props['area']['auto']['phones'])->toContain('Checking 1 phones');
});

test('preparing: waits while another area is being traced, and gives up after 12 hours', function () {
    $area = autoArea();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET']);
    TracerfyTrace::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'target_area_id' => $area->id, 'status' => TracerfyTrace::WAITING, 'trace_type' => 'advanced', 'homes' => 3, 'credits_estimate' => 6, 'rows' => []]);

    prepare($area);
    expect($area->fresh()->auto_steps)->not->toHaveKey('trace');

    CarbonImmutable::setTestNow(now()->addHours(13));
    prepare($area);
    expect($area->fresh()->auto_steps['trace'])->toMatchArray(['state' => 'skipped', 'note' => 'Another owner trace was still running; trace owners by hand.']);
});

test('Office can trace and review owners on an automatic area before approving it; not on other pending areas; techs never', function () {
    $auto = autoArea();
    $manual = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, app(SeedResolver::class)->seed($this->near[3]), 'By hand');
    $manual->forceFill(['status' => TargetAreaStatus::PendingApproval])->save();

    $canReview = fn (User $u, TargetArea $a) => $this->actingAs($u)->get("/target-areas/{$a->id}/owners")->assertOk()->viewData('page')['props']['canReview'];
    expect($canReview($this->office, $auto))->toBeTrue()
        ->and($canReview($this->office, $manual))->toBeFalse()
        ->and($canReview($this->tech, $auto))->toBeFalse();
    $this->actingAs($this->office)->get("/target-areas/{$auto->id}/tracerfy")->assertOk();
    $this->actingAs($this->office)->get("/target-areas/{$manual->id}/tracerfy")->assertForbidden();
    $this->actingAs($this->tech)->get("/target-areas/{$auto->id}/tracerfy")->assertForbidden();

    // Approve and send stay as they were: an automatic area is never mailed by itself.
    $this->actingAs($this->office)->get("/target-areas/{$auto->id}")->assertInertia(fn (Assert $page) => $page
        ->where('can.owners', true)->where('can.mail', false)
        ->where('area.auto.job', '2001')->where('area.auto.homes', 4)
        ->where('area.auto.trace', 'Waiting to start.'));
    $this->actingAs($this->office)->get("/target-areas/{$manual->id}")->assertInertia(fn (Assert $page) => $page
        ->where('area.auto', null)->where('can.owners', false));
});

test('the company\'s target area rules set the paid amount, the homes kept and which owner checks run', function () {
    Queue::fake();
    $this->tenant->update(['area_rules' => ['joby_min_paid' => 1500, 'homes_per_area' => 2, 'frequency_cap_days' => 60, 'joby_trace' => false]]);
    autoJobyFake([autoLead(['id' => 'lead_a']), autoLead(['id' => 'lead_b', 'lead_number' => '2002', 'address' => '14 North Main Street'])],
        ['lead_a' => [[1200, 0]], 'lead_b' => [[1600, 0]]]);

    app(JobySync::class)->sync($this->tenant->fresh());
    $b = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_b')->sole();
    Queue::assertPushed(CreateAutoTargetArea::class, 1);
    Queue::assertPushed(CreateAutoTargetArea::class, fn ($j) => $j->jobyJobId === $b->id);

    $area = app(AutoTargetAreas::class)->create(paidJob()->id);
    expect(TargetAreaParcel::where('target_area_id', $area->id)->count())->toBe(2)
        ->and($area->fresh()->frequency_cap_days)->toBe(60)
        ->and($area->fresh()->auto_steps['checks'])->toBe(['trace' => false, 'emails' => true, 'phones' => true]);

    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET']);
    Http::fake();
    prepare($area->fresh());
    expect($area->fresh()->auto_steps['trace'])->toMatchArray(['state' => 'skipped', 'note' => 'Turned off in the company\'s target area rules; run it by hand if wanted.']);
    Queue::assertNotPushed(SubmitTracerfyTrace::class);
    Http::assertNothingSent();
});
