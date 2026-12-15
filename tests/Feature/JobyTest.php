<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\SeedType;
use App\Filament\Resources\Tenants\Pages\EditTenant;
use App\Filament\Resources\UnmatchedJobyJobs\Pages\ListUnmatchedJobyJobs;
use App\Jobs\CreateAutoTargetArea;
use App\Joby\JobyClient;
use App\Joby\JobySync;
use App\Models\Brand;
use App\Models\JobyJob;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'acme-co']);
    [$this->spg, $this->mold] = app(CurrentTenant::class)->withoutScope(fn () => [
        Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']),
        Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Trusted Mold Testing']),
    ]);
    $this->tenant->update(['joby_api_key' => 'joby_live_SECRET', 'joby_default_brand_id' => $this->spg->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);

    $this->home = makeParcel(40.86, -74.42, ['site_address' => '14 N MAIN ST']);
    DB::table('parcels')->update(['site_zip' => '07054']);
});

/** A Joby lead as the API sends it: WITH a name, phone and email (which we must drop). */
function jobyLead(array $over = []): array
{
    return $over + [
        'id' => 'lead_'.Str::random(6), 'lead_number' => '1001', 'first_name' => 'SENTINELFIRST', 'last_name' => 'SENTINELLAST',
        'phone' => '973-555-9999', 'second_phone' => '973-555-8888', 'email' => 'sentinel@example.com', 'company' => 'SENTINELCO',
        'lead_notes' => 'SENTINELNOTE', 'notes_internal' => 'SENTINELINTERNAL', 'custom_fields' => ['x' => 'SENTINELCUSTOM'],
        'address' => '14 North Main Street', 'unit' => null, 'city' => 'Parsippany', 'state' => 'NJ', 'postal_code' => '07054',
        'status' => 'Done', 'job_type' => 'Sump Pump Install', 'ad_source' => 'Google', 'job_source' => null,
        'lead_datetime' => '2026-11-20T14:00:00Z', 'created_at' => '2026-11-10T12:00:00Z', 'updated_at' => '2026-11-28T09:00:00Z',
        'status_changed_at' => '2026-11-28T09:00:00Z', 'client_id' => 'cli_1',
        'primary_field_worker_name' => 'Mike SENTINELTECHLAST', 'field_workers' => [['name' => 'Mike SENTINELTECHLAST', 'phone' => '973-555-7777']],
    ];
}

/** @param  list<array>  $pages  each page's leads; invoices per lead id */
function fakeJoby(array $pages, array $invoices = []): void
{
    Http::fake(function (Request $r) use ($pages, $invoices) {
        if (str_contains($r->url(), '/v1/leads')) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $i = (int) ($q['cursor'] ?? 0);

            return Http::response(['data' => $pages[$i] ?? [], 'next_cursor' => isset($pages[$i + 1]) ? (string) ($i + 1) : null]);
        }
        if (str_contains($r->url(), '/v1/invoices')) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return Http::response(['data' => $invoices[$q['lead_id']] ?? []]);
        }
        if (str_contains($r->url(), '/v1/lead_statuses')) {
            return Http::response(['data' => collect(['Created', 'Done', 'Canceled'])->map(fn ($n) => ['name' => $n])->all()]);
        }

        return Http::response([], 404);
    });
}

function mailedHome(string $parcelId, string $mailDate, ?string $tenantId = null): Mailing
{
    $t = test();
    $tenantId ??= $t->tenant->id;

    return app(CurrentTenant::class)->withoutScope(function () use ($parcelId, $mailDate, $tenantId) {
        $brand = Brand::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();
        $area = TargetArea::withoutGlobalScopes()->where('tenant_id', $tenantId)->first()
            ?? app(TargetAreaBuilder::class)->create(User::factory()->create(['tenant_id' => $tenantId]), $brand, app(SeedResolver::class)->seed(makeParcel(40.87, -74.42)));
        $m = Mailing::create(['tenant_id' => $tenantId, 'brand_id' => $brand->id, 'target_area_id' => $area->id, 'name' => $area->name.'-S'.Str::random(3),
            'sequence' => random_int(1, 9999), 'status' => MailingStatus::Sent, 'mail_date' => $mailDate, 'estimated_cost' => 10.30]);
        MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $tenantId, 'parcel_id' => $parcelId, 'mail_date' => $mailDate, 'status' => 'submitted']);

        return $m;
    });
}

test('PRIVACY: names, phones, emails, notes and custom fields from Joby are never stored', function () {
    fakeJoby([[jobyLead()]]);

    app(JobySync::class)->sync($this->tenant->fresh());

    $everything = json_encode(DB::table('joby_jobs')->get()).json_encode(DB::table('tenants')->get());
    foreach (['SENTINELFIRST', 'SENTINELLAST', '973-555-9999', '973-555-8888', 'sentinel@example.com', 'SENTINELCO', 'SENTINELNOTE', 'SENTINELINTERNAL', 'SENTINELCUSTOM', 'SENTINELTECHLAST', '973-555-7777'] as $secret) {
        expect($everything)->not->toContain($secret);
    }
    expect(array_keys(JobyClient::safeLead(jobyLead())))->not->toContain('first_name', 'last_name', 'phone', 'email', 'company', 'lead_notes', 'custom_fields', 'client_id', 'primary_field_worker_name', 'field_workers');
});

test('sync: pages through changed leads, keeps a Done NJ job matched to our home, brand by default, then resumes from the high-water mark', function () {
    fakeJoby([[jobyLead(['id' => 'lead_a'])], [jobyLead(['id' => 'lead_b', 'state' => 'NY', 'status' => 'Created', 'updated_at' => '2026-11-29T10:00:00Z'])]]);

    $stats = app(JobySync::class)->sync($this->tenant->fresh());

    expect($stats)->toMatchArray(['seen' => 2, 'new' => 2, 'done' => 1]);
    $a = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_a')->first();
    expect($a->parcel_id)->toBe($this->home->id)
        ->and($a->brand_id)->toBe($this->spg->id)
        ->and($a->done_at)->not->toBeNull()
        ->and(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_b')->value('parcel_id'))->toBeNull() // NY: outside our area
        ->and($this->tenant->fresh()->joby_synced_until->toIso8601String())->toStartWith('2026-11-29T10:00:00');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'updated_since=2026-06-04') && $r->header('Authorization')[0] === 'Bearer joby_live_SECRET');

    app(JobySync::class)->sync($this->tenant->fresh());
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'updated_since=2026-11-29T09%3A50%3A00Z')); // 10-minute overlap
    expect(JobyJob::withoutGlobalScopes()->count())->toBe(2);                                                  // upsert, no duplicates
});

test('a service-type rule sends that service to another brand', function () {
    $this->tenant->update(['joby_brand_map' => ['Mold Testing' => $this->mold->id]]);
    fakeJoby([[jobyLead(['id' => 'lead_m', 'job_type' => 'Mold Testing']), jobyLead(['id' => 'lead_s'])]]);

    app(JobySync::class)->sync($this->tenant->fresh());

    expect(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_m')->value('brand_id'))->toBe($this->mold->id)
        ->and(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_s')->value('brand_id'))->toBe($this->spg->id);
});

test('attribution: a new lead at a home mailed within 180 days is credited to that mailing, with its paid revenue', function () {
    $m = mailedHome($this->home->id, '2026-10-15');
    fakeJoby([[jobyLead(['id' => 'lead_new', 'status' => 'Created', 'created_at' => '2026-11-20T12:00:00Z'])]],
        ['lead_new' => [['total_price' => 1200, 'remaining_balance' => 200], ['total_price' => 300, 'remaining_balance' => 300]]]);

    $stats = app(JobySync::class)->sync($this->tenant->fresh());

    $job = JobyJob::withoutGlobalScopes()->firstOrFail();
    expect($stats['attributed'])->toBe(1)
        ->and($job->mailing_id)->toBe($m->id)
        ->and($job->attribution)->toBe('address')
        ->and($job->invoiced)->toBe(1500.0)
        ->and($job->revenue)->toBe(1000.0);
});

test('attribution: no credit for a lead created before the mailing, outside 180 days, or at a home only another company mailed', function () {
    mailedHome($this->home->id, '2026-11-25');                     // after the lead
    $other = Tenant::factory()->create();
    app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $other->id]));
    mailedHome($this->home->id, '2026-11-01', $other->id);         // another company
    mailedHome($this->home->id, '2026-04-01');                     // > 180 days before

    fakeJoby([[jobyLead(['id' => 'lead_x', 'created_at' => '2026-11-20T12:00:00Z'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());

    expect(JobyJob::withoutGlobalScopes()->first()->attribution)->toBeNull();
});

test('attribution: the ad source saying "postcard" counts even without an address match', function () {
    fakeJoby([[jobyLead(['id' => 'lead_ad', 'address' => '99 Elsewhere Rd', 'ad_source' => 'Postcard'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());

    $job = JobyJob::withoutGlobalScopes()->first();
    expect($job->attribution)->toBe('ad_source')->and($job->mailing_id)->toBeNull();
});

test('the Joby key is encrypted at rest; the env fallback works for the named company only', function () {
    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('joby_api_key'))->not->toContain('joby_live_SECRET')
        ->and($this->tenant->fresh()->jobyKey())->toBe('joby_live_SECRET')
        ->and($this->tenant->fresh()->toArray())->not->toHaveKey('joby_api_key');

    config(['piu.joby.key' => 'joby_live_ENV', 'piu.joby.fallback_tenant' => 'pump-it-up-marketing']);
    $piu = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    $other = Tenant::factory()->create(['slug' => 'someone-else']);
    expect($piu->jobyKey())->toBe('joby_live_ENV')->and($other->jobyKey())->toBeNull();
});

test('a failed sync records the error and keeps the old high-water mark', function () {
    Http::fake(['api.joby.io/*' => Http::response(['error' => ['message' => 'Invalid API key joby_live_SECRET']], 401)]);

    expect(fn () => app(JobySync::class)->sync($this->tenant->fresh()))->toThrow(RuntimeException::class);
    $t = $this->tenant->fresh();
    expect($t->joby_last_error)->toContain('Joby HTTP 401')->not->toContain('joby_live_SECRET')
        ->and($t->joby_synced_until)->toBeNull();
});

test('Joby jobs page: the inbox lists finished NJ jobs; one click opens the map with the home picked; saving links the area', function () {
    fakeJoby([[jobyLead(['id' => 'lead_a'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $job = JobyJob::withoutGlobalScopes()->firstOrFail();

    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->component('Joby/Index')
        ->where('inbox.0.id', $job->id)->where('inbox.0.matched', true)->where('inbox.0.job_type', 'Sump Pump Install'));

    $this->actingAs($this->office)->get("/new?joby={$job->id}")->assertInertia(fn (Assert $p) => $p->component('Map')
        ->where('start.feature.id', $this->home->id)->where('start.brand_id', $this->spg->id)->where('start.joby_job_id', $job->id));

    $this->actingAs($this->office)->post('/target-areas', ['brand_id' => $this->spg->id, 'parcel_id' => $this->home->id, 'joby_job_id' => $job->id])->assertRedirect();
    $area = TargetArea::withoutGlobalScopes()->latest()->firstOrFail();
    expect($area->seed_type)->toBe(SeedType::Joby)->and($area->joby_job_id)->toBe('lead_a')
        ->and($job->fresh()->target_area_id)->toBe($area->id);

    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->has('inbox', 0)); // used: gone from the inbox
});

test('hide removes a job from the inbox; other companies never see it', function () {
    fakeJoby([[jobyLead(['id' => 'lead_a'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $job = JobyJob::withoutGlobalScopes()->firstOrFail();

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->get('/joby')->assertInertia(fn (Assert $p) => $p->has('inbox', 0));
    $this->actingAs($outsider)->post("/joby/{$job->id}/dismiss")->assertNotFound();

    $this->actingAs($this->office)->post("/joby/{$job->id}/dismiss")->assertRedirect();
    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->has('inbox', 0));
});

test('the mailing page and the postcards tab show leads and revenue from a mailing', function () {
    $m = mailedHome($this->home->id, '2026-10-15');
    fakeJoby([[jobyLead(['id' => 'lead_new', 'created_at' => '2026-11-20T12:00:00Z'])]], ['lead_new' => [['total_price' => 1500, 'remaining_balance' => 0]]]);
    app(JobySync::class)->sync($this->tenant->fresh());

    $this->actingAs($this->office)->get("/mailings/{$m->id}")->assertInertia(fn (Assert $p) => $p
        ->where('results.leads', 1)->where('results.done', 1)->where('results.revenue', 1500));
    $this->actingAs($this->office)->get('/joby?tab=postcards')->assertInertia(fn (Assert $p) => $p
        ->where('totals.leads', 1)->where('postcards.0.how', 'Mailed this home')->where('postcards.0.mailing.id', $m->id));
});

test('piu:sync-joby and piu:check-joby report per company; no key is ever printed', function () {
    fakeJoby([[jobyLead()]]);

    $this->artisan('piu:sync-joby')->expectsOutputToContain('1 changed, 1 new, 1 finished')->assertSuccessful();
    $this->artisan('piu:check-joby')->expectsOutputToContain('"Done" found')->doesntExpectOutputToContain('joby_live_SECRET')->assertSuccessful();
    $this->artisan('piu:status')->expectsOutputToContain('Joby           '.$this->tenant->name.': last sync');
});

test('admin: a super admin saves the Joby key (encrypted, never shown back), the default brand and a service-type rule', function () {
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);
    app(CurrentTenant::class)->bypass();

    Livewire\Livewire::test(EditTenant::class, ['record' => $this->tenant->getRouteKey()])
        ->assertFormFieldExists('joby_api_key')
        ->assertSchemaStateSet(['joby_api_key' => null]) // the saved key is never sent to the browser
        ->fillForm([
            'joby_api_key' => 'joby_live_NEWKEY',
            'joby_default_brand_id' => $this->mold->id,
            'joby_brand_rules' => [['job_type' => 'Sump Pump Install', 'brand_id' => $this->spg->id]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $t = $this->tenant->fresh();
    expect($t->jobyKey())->toBe('joby_live_NEWKEY')
        ->and($t->joby_default_brand_id)->toBe($this->mold->id)
        ->and($t->joby_brand_map)->toBe(['Sump Pump Install' => $this->spg->id]);

    // Saving again with the key left blank keeps it.
    Livewire\Livewire::test(EditTenant::class, ['record' => $t->getRouteKey()])
        ->fillForm(['name' => 'Acme Renamed'])->call('save')->assertHasNoFormErrors();
    expect($t->fresh()->jobyKey())->toBe('joby_live_NEWKEY');
});

test('the state may come as NJ, N.J. or New Jersey', function () {
    expect(JobySync::state('NJ'))->toBe('NJ')
        ->and(JobySync::state('N.J.'))->toBe('NJ')
        ->and(JobySync::state(' new jersey '))->toBe('NJ')
        ->and(JobySync::state('PA'))->toBe('PA')
        ->and(JobySync::state('Pennsylvania'))->toBe('PA')
        ->and(JobySync::state('Penn.'))->toBe('PA')
        ->and(JobySync::state(null))->toBeNull();
});

test('All jobs tab: every synced job, searchable and filterable by status; hidden jobs can be brought back', function () {
    fakeJoby([[
        jobyLead(['id' => 'lead_done']),
        jobyLead(['id' => 'lead_est', 'lead_number' => '2002', 'status' => 'Estimate', 'address' => '7 Oak Rd', 'city' => 'Morristown', 'postal_code' => '07960']),
        jobyLead(['id' => 'lead_ny', 'lead_number' => '3003', 'state' => 'NY', 'address' => '1 Broadway', 'postal_code' => '10004']),
    ]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $done = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_done')->first();
    $this->actingAs($this->office)->post("/joby/{$done->id}/dismiss");

    $this->actingAs($this->office)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p
        ->where('tab', 'all')->where('counts.all', 3)->has('all.data', 3)->where('statuses', ['Done', 'Estimate']));
    $this->actingAs($this->office)->get('/joby?tab=all&q=oak')->assertInertia(fn (Assert $p) => $p
        ->has('all.data', 1)->where('all.data.0.number', '2002')->where('all.data.0.can_target', false));
    $this->actingAs($this->office)->get('/joby?tab=all&status=Done')->assertInertia(fn (Assert $p) => $p->has('all.data', 2));
    $this->actingAs($this->office)->get('/joby?tab=all&q=3003')->assertInertia(fn (Assert $p) => $p->where('all.data.0.in_area', false)->where('all.data.0.can_target', false));

    $this->actingAs($this->office)->post("/joby/{$done->id}/unhide")->assertRedirect();
    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->where('inbox.0.id', $done->id));

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p->where('counts.all', 0)->has('all.data', 0));
    $this->actingAs($outsider)->post("/joby/{$done->id}/unhide")->assertNotFound();
});

test('the field tech FIRST name only is kept (owner-approved exception) and shown on every tab and the map label', function () {
    fakeJoby([[jobyLead(['id' => 'lead_a']), jobyLead(['id' => 'lead_b', 'status' => 'Created', 'primary_field_worker_name' => null])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $a = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_a')->first();

    expect($a->tech_first_name)->toBe('Mike')
        ->and(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_b')->value('tech_first_name'))->toBeNull()
        ->and(json_encode(DB::table('joby_jobs')->get()))->not->toContain('SENTINELTECHLAST')
        ->and(JobyClient::firstName("  O'Brien-Smith Jr. "))->toBe("O'Brien-Smith")
        ->and(JobyClient::firstName(''))->toBeNull();

    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->where('inbox.0.tech', 'Mike'));
    $this->actingAs($this->office)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p->where('all.data', fn ($rows) => collect($rows)->pluck('tech')->sort()->values()->all() === [null, 'Mike']));
    $this->actingAs($this->office)->get("/new?joby={$a->id}")->assertInertia(fn (Assert $p) => $p->where('start.label', fn ($l) => str_contains($l, 'tech Mike')));
});

test('piu:sync-joby --full re-reads the whole window (fills new fields on old jobs)', function () {
    fakeJoby([[jobyLead(['id' => 'lead_a'])]]);
    $this->tenant->forceFill(['joby_synced_until' => now()->subHour()])->save();
    $this->artisan('piu:sync-joby', ['--full' => true])->assertSuccessful();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'updated_since='.urlencode(now()->subDays(180)->format('Y-m-d'))) || str_contains(urldecode($r->url()), 'updated_since='.now()->subDays(180)->format('Y-m-d')));
});

const MIKE = '11111111-1111-4111-8111-111111111111';
const ANA = '22222222-2222-4222-8222-222222222222';

test('techs see only the Joby jobs assigned to them (primary or helper); unlinked techs see none', function () {
    fakeJoby([[
        jobyLead(['id' => 'lead_mike', 'primary_field_worker_id' => MIKE, 'field_workers' => [['id' => MIKE, 'name' => 'Mike SENTINELTECHLAST', 'is_primary' => true]]]),
        jobyLead(['id' => 'lead_both', 'primary_field_worker_id' => ANA, 'primary_field_worker_name' => 'Ana Lopez',
            'field_workers' => [['id' => ANA, 'name' => 'Ana Lopez', 'is_primary' => true], ['id' => MIKE, 'name' => 'Mike SENTINELTECHLAST', 'is_primary' => false]]]),
        jobyLead(['id' => 'lead_ana', 'primary_field_worker_id' => ANA, 'primary_field_worker_name' => 'Ana Lopez', 'field_workers' => [['id' => ANA, 'name' => 'Ana Lopez']]]),
    ]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    expect(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_both')->first()->field_workers)
        ->toBe([['id' => ANA, 'first' => 'Ana'], ['id' => MIKE, 'first' => 'Mike']])
        ->and(json_encode(DB::table('joby_jobs')->get()))->not->toContain('SENTINELTECHLAST')->not->toContain('Lopez');

    $mike = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Tech, 'joby_field_worker_id' => MIKE]);
    $this->actingAs($mike)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p->where('counts.all', 2)->where('techUnlinked', false)
        ->where('all.data', fn ($rows) => collect($rows)->pluck('number')->count() === 2));
    $this->actingAs($this->office)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p->where('counts.all', 3));

    $anaOnly = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_ana')->first();
    $this->actingAs($mike)->post("/joby/{$anaOnly->id}/dismiss")->assertNotFound();
    $this->actingAs($mike)->get("/new?joby={$anaOnly->id}")->assertInertia(fn (Assert $p) => $p->where('start', null));

    $unlinked = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Tech]);
    $this->actingAs($unlinked)->get('/joby?tab=all')->assertInertia(fn (Assert $p) => $p->where('counts.all', 0)->where('techUnlinked', true));
});

test('Team page: Office adds a tech linked to a Joby field worker, edits, switches the login off; techs and other companies cannot', function () {
    fakeJoby([[jobyLead(['id' => 'lead_mike', 'primary_field_worker_id' => MIKE, 'field_workers' => [['id' => MIKE, 'name' => 'Mike Smith']]])]]);
    app(JobySync::class)->sync($this->tenant->fresh());

    $this->actingAs($this->office)->get('/team')->assertInertia(fn (Assert $p) => $p->component('Team/Index')
        ->where('workers', [['id' => MIKE, 'label' => 'Mike (11111111)']])->has('techs', 0));

    $this->actingAs($this->office)->post('/team', ['name' => 'Mike', 'email' => 'Mike@Example.com', 'password' => 'long-enough-pass', 'joby_field_worker_id' => 'not-a-worker'])
        ->assertSessionHasErrors('joby_field_worker_id');
    $this->actingAs($this->office)->post('/team', ['name' => 'Mike', 'email' => 'Mike@Example.com', 'password' => 'long-enough-pass', 'joby_field_worker_id' => MIKE])->assertRedirect();
    $tech = User::where('email', 'mike@example.com')->firstOrFail();
    expect($tech->role)->toBe(Role::Tech)->and($tech->tenant_id)->toBe($this->tenant->id)->and($tech->joby_field_worker_id)->toBe(MIKE);

    // the tech signs in and sees their job; can't open the Team page
    auth()->logout();
    $this->post('/login', ['email' => 'mike@example.com', 'password' => 'long-enough-pass'])->assertRedirect('/');
    $this->get('/joby')->assertInertia(fn (Assert $p) => $p->has('inbox', 1)->where('auth.isTech', true)->where('auth.canManageTeam', false));
    $this->get('/team')->assertForbidden();
    $this->post('/team', ['name' => 'X', 'email' => 'x@example.com', 'password' => 'long-enough-pass'])->assertForbidden();

    // Office switches the login off: signed out on the next request, can't sign back in
    $this->actingAs($this->office)->patch("/team/{$tech->id}", ['active' => false])->assertRedirect();
    expect($tech->fresh()->isActive())->toBeFalse();
    $this->actingAs($tech->fresh())->get('/joby')->assertRedirect('/login');
    auth()->logout();
    $this->post('/login', ['email' => 'mike@example.com', 'password' => 'long-enough-pass'])->assertSessionHasErrors('email');

    $this->actingAs($this->office)->patch("/team/{$tech->id}", ['active' => true, 'password' => 'another-long-pass'])->assertRedirect();
    $this->post('/login', ['email' => 'mike@example.com', 'password' => 'another-long-pass'])->assertRedirect('/');

    // only techs of your own company; never an Office login
    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->patch("/team/{$tech->id}", ['active' => false])->assertNotFound();
    $this->actingAs($this->office)->patch("/team/{$this->office->id}", ['active' => false])->assertNotFound();
});

test('dashboard: everyone lands on it after login; Office sees approvals, techs only their own; super admins get the Administration link', function () {
    fakeJoby([[jobyLead(['id' => 'lead_mike', 'primary_field_worker_id' => MIKE, 'field_workers' => [['id' => MIKE, 'name' => 'Mike Smith']]]), jobyLead(['id' => 'lead_other'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $mike = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Tech, 'joby_field_worker_id' => MIKE, 'name' => 'Mike Smith', 'password' => 'long-enough-pass']);

    $this->post('/login', ['email' => $mike->email, 'password' => 'long-enough-pass'])->assertRedirect('/');
    $this->get('/')->assertInertia(fn (Assert $p) => $p->component('Dashboard')->where('isTech', true)->where('firstName', 'Mike')
        ->where('stats.jobs', 1)->has('jobs', 1)->where('stats.upcoming', null)->has('mailings', 0)->where('auth.isSuperAdmin', false));

    $this->actingAs($this->office)->get('/')->assertInertia(fn (Assert $p) => $p->component('Dashboard')->where('isTech', false)->where('stats.jobs', 2));

    // a tech's own area shows for them; Office sees it once submitted; Office sending it back shows the reason to the tech
    $job = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_mike')->first();
    $this->actingAs($mike)->post('/target-areas', ['brand_id' => $this->spg->id, 'parcel_id' => $this->home->id, 'joby_job_id' => $job->id])->assertRedirect();
    $area = TargetArea::withoutGlobalScopes()->latest()->firstOrFail();
    $this->actingAs($mike)->get('/')->assertInertia(fn (Assert $p) => $p->where('stats.drafts', 1)->where('areas.0.id', $area->id)->where('stats.jobs', 0));
    $this->actingAs($this->office)->get('/')->assertInertia(fn (Assert $p) => $p->has('areas', 0));
    $this->actingAs($mike)->post("/target-areas/{$area->id}/homes", ['parcel_id' => makeParcel(40.8601, -74.4201)->id, 'included' => true])->assertRedirect();
    $this->actingAs($mike)->post("/target-areas/{$area->id}/submit")->assertSessionHasNoErrors();
    $this->actingAs($this->office)->get('/')->assertInertia(fn (Assert $p) => $p->where('stats.pending', 1)->where('areas.0.id', $area->id));
    $this->actingAs($this->office)->post("/target-areas/{$area->id}/send-back", ['note' => 'Drop the condos'])->assertRedirect();
    $this->actingAs($mike)->get('/')->assertInertia(fn (Assert $p) => $p->where('sentBack.0.reason', 'Drop the condos'));

    // old "/?joby=" links still open the map
    $this->actingAs($this->office)->get('/?joby=abc')->assertRedirect('/new?joby=abc');

    $admin = User::factory()->create(['tenant_id' => null, 'role' => Role::SuperAdmin]);
    $this->actingAs($admin)->get('/')->assertInertia(fn (Assert $p) => $p->component('Dashboard')->where('auth.isSuperAdmin', true));
});

test('brands: an archived brand leaves every picker; with one active brand the app hides brands; a Joby rule to it falls back to the default', function () {
    $this->actingAs($this->office)->get('/new')->assertInertia(fn (Assert $p) => $p->has('brands', 2)->where('auth.showBrands', true));

    $this->mold->update(['archived_at' => now()]);
    $this->actingAs($this->office)->get('/new')->assertInertia(fn (Assert $p) => $p->has('brands', 1)->where('brands.0.id', $this->spg->id)->where('auth.showBrands', false));
    $this->actingAs($this->office)->get('/designs')->assertInertia(fn (Assert $p) => $p->has('brands', 1));
    $this->actingAs($this->office)->get('/suppressions')->assertInertia(fn (Assert $p) => $p->has('brands', 1));
    $this->actingAs($this->office)->post('/target-areas', ['brand_id' => $this->mold->id, 'parcel_id' => $this->home->id])->assertSessionHasErrors('brand_id');

    $this->tenant->update(['joby_brand_map' => ['Mold Testing' => $this->mold->id]]);
    fakeJoby([[jobyLead(['id' => 'lead_m', 'job_type' => 'Mold Testing'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    expect(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_m')->value('brand_id'))->toBe($this->spg->id);

    // a super admin sees brands only when some company has several active ones
    $admin = User::factory()->create(['tenant_id' => null, 'role' => Role::SuperAdmin]);
    $this->actingAs($admin)->get('/')->assertInertia(fn (Assert $p) => $p->where('auth.showBrands', false));
});

test('a job with no home is tagged with why, and stays out of the inbox, the dashboard and automatic Target Areas', function () {
    Queue::fake();
    $this->tenant->forceFill(['auto_areas_since' => now()->subDays(10)])->save();
    fakeJoby([[
        jobyLead(['id' => 'lead_ok']),
        jobyLead(['id' => 'lead_street', 'address' => '14 South Main Street']),          // 14 is there, on another street
        jobyLead(['id' => 'lead_number', 'address' => '99 North Main Street']),          // no 99 in that ZIP
        jobyLead(['id' => 'lead_zip', 'address' => '7 Oak Rd', 'postal_code' => '07960']), // no homes loaded there
        jobyLead(['id' => 'lead_ny', 'state' => 'NY', 'address' => '1 Broadway', 'postal_code' => '10004']),
        jobyLead(['id' => 'lead_blank', 'address' => '']),
    ]], ['lead_ok' => [['total_price' => 5000, 'remaining_balance' => 0]], 'lead_street' => [['total_price' => 5000, 'remaining_balance' => 0]]]);

    app(JobySync::class)->sync($this->tenant->fresh());

    $reason = fn (string $id) => JobyJob::withoutGlobalScopes()->where('joby_lead_id', $id)->first();
    expect($reason('lead_ok')->parcel_id)->toBe($this->home->id)
        ->and($reason('lead_ok')->unmatched_reason)->toBeNull()
        ->and($reason('lead_street')->unmatched_reason)->toBe(JobyJob::STREET_DIFFERS)
        ->and($reason('lead_number')->unmatched_reason)->toBe(JobyJob::NUMBER_NOT_FOUND)
        ->and($reason('lead_zip')->unmatched_reason)->toBe(JobyJob::NO_HOMES_IN_ZIP)
        ->and($reason('lead_ny')->unmatched_reason)->toBe(JobyJob::OUT_OF_AREA)
        ->and($reason('lead_blank')->unmatched_reason)->toBe(JobyJob::NO_ADDRESS)
        ->and($reason('lead_street')->match_checked_at)->not->toBeNull();

    $this->actingAs($this->office)->get('/joby')->assertInertia(fn (Assert $p) => $p->has('inbox', 1)->where('inbox.0.id', $reason('lead_ok')->id));
    $this->actingAs($this->office)->get('/')->assertInertia(fn (Assert $p) => $p->where('stats.jobs', 1)->has('jobs', 1));
    $this->actingAs($this->office)->get('/joby?tab=all&q=South')->assertInertia(fn (Assert $p) => $p
        ->where('all.data.0.unmatched', 'Street name differs from the county data')->where('all.data.0.can_target', false));

    Queue::assertPushed(CreateAutoTargetArea::class, 1);
    Queue::assertPushed(CreateAutoTargetArea::class, fn ($job) => $job->jobyJobId === $reason('lead_ok')->id);
});

test('jobs with no home are checked again a few per sync, and match once their county is loaded', function () {
    config(['piu.joby.match_recheck.per_run' => 1]);
    fakeJoby([[jobyLead(['id' => 'lead_zip', 'address' => '7 Oak Rd', 'postal_code' => '07960'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $job = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_zip')->first();
    expect($job->unmatched_reason)->toBe(JobyJob::NO_HOMES_IN_ZIP);

    $oak = makeParcel(40.80, -74.48, ['site_address' => '7 OAK RD']);
    DB::table('parcels')->where('id', $oak->id)->update(['site_zip' => '07960']);

    // Checked just now: left alone until recheck days pass.
    expect(app(JobySync::class)->recheckUnmatched($this->tenant))->toBe(0)
        ->and(DB::table('joby_jobs')->where('id', $job->id)->value('parcel_id'))->toBeNull();

    // A job from before this change (never checked) is picked up on the next run.
    DB::table('joby_jobs')->where('id', $job->id)->update(['match_checked_at' => null, 'unmatched_reason' => null]);
    $before = DB::table('joby_jobs')->where('id', $job->id)->value('updated_at');
    expect(app(JobySync::class)->recheckUnmatched($this->tenant))->toBe(1);
    $row = DB::table('joby_jobs')->where('id', $job->id)->first();
    expect($row->parcel_id)->toBe($oak->id)->and($row->unmatched_reason)->toBeNull()->and($row->updated_at)->toBe($before);
});

test('Administration lists unmatched Joby jobs with the reason; Check again finds the home once it is loaded', function () {
    fakeJoby([[jobyLead(['id' => 'lead_ok']), jobyLead(['id' => 'lead_zip', 'lead_number' => '7007', 'address' => '7 Oak Rd', 'postal_code' => '07960'])]]);
    app(JobySync::class)->sync($this->tenant->fresh());
    $missing = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_zip')->first();
    $matched = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_ok')->first();

    $this->actingAs($this->office)->get('/admin/unmatched-joby-jobs')->assertForbidden();

    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin)->get('/admin/unmatched-joby-jobs')->assertOk()
        ->assertSee('7 Oak Rd')->assertSee('No homes loaded for this ZIP');

    app(CurrentTenant::class)->bypass();
    $oak = makeParcel(40.80, -74.48, ['site_address' => '7 OAK RD']);
    DB::table('parcels')->where('id', $oak->id)->update(['site_zip' => '07960']);

    Livewire\Livewire::test(ListUnmatchedJobyJobs::class)
        ->assertCanSeeTableRecords([$missing])
        ->assertCanNotSeeTableRecords([$matched])
        ->callTableAction('checkAgain', $missing);

    expect(DB::table('joby_jobs')->where('id', $missing->id)->value('parcel_id'))->toBe($oak->id);
});
