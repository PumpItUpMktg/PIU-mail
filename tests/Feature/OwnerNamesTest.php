<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\SuppressionReason;
use App\Jobs\CheckJobyNames;
use App\Jobs\CheckOwnerEmails;
use App\Jobs\CheckOwnerPhones;
use App\Jobs\PollTracerfyTrace;
use App\Jobs\PushNeighborsToJoby;
use App\Jobs\SendPostcard;
use App\Jobs\SubmitTracerfyTrace;
use App\Joby\JobySync;
use App\Joby\NeighborPush;
use App\Lob\LobClient;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\PostcardDesign;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\TracerfyTrace;
use App\Models\User;
use App\Owners\EmailChecks;
use App\Owners\NameCheck;
use App\Owners\PhoneChecks;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use App\Suppression\SuppressionList;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    config(['piu.lob.key' => 'live_secret_key_123']);
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']));
    $this->tenant->update(['joby_api_key' => 'joby_live_SECRET', 'joby_default_brand_id' => $this->brand->id]);
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);

    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000, 'municipality' => 'PARSIPPANY-TROY HILLS TWP'];
    $this->seedHome = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->a = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    $this->b = makeParcel(40.8608, -74.42, ['site_address' => '16 N MAIN ST'] + $attrs);
    $this->c = makeParcel(40.8612, -74.42, ['site_address' => '18 N MAIN ST'] + $attrs);
    $this->stranger = makeParcel(40.90, -74.50, ['site_address' => '99 FAR AWAY RD'] + $attrs);
    DB::table('parcels')->update(['site_zip' => '07054']);

    $this->area = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, app(SeedResolver::class)->seed($this->seedHome), 'Heritage Hills');
    app(Approval::class)->approve($this->office, $this->area);
    $this->area->refresh();
});

/** @param  array<string, mixed>  $over */
function ownerOf(Parcel $p, array $over = []): HomeOwner
{
    $p->refresh();

    return HomeOwner::withoutGlobalScopes()->create($over + [
        'tenant_id' => test()->tenant->id, 'parcel_id' => $p->id, 'first_name' => 'JANE', 'last_name' => 'DOE',
        'mail_address' => $p->site_address, 'mail_city' => 'Parsippany', 'mail_state' => 'NJ', 'mail_zip' => '07054',
        'primary_phone' => '9735550101', 'phones' => [['number' => '9735550101', 'type' => 'Mobile']], 'emails' => ['jane@example.com'],
        'traced_at' => now(), 'review_status' => HomeOwner::APPROVED,
    ]);
}

/** @param  list<Parcel>  $homes */
function sentMailing(array $homes, bool $testMode = false): Mailing
{
    $t = test();

    return app(CurrentTenant::class)->withoutScope(function () use ($t, $homes, $testMode) {
        $seq = Mailing::withoutGlobalScopes()->where('target_area_id', $t->area->id)->count() + 1;
        $m = Mailing::create(['tenant_id' => $t->tenant->id, 'brand_id' => $t->brand->id, 'target_area_id' => $t->area->id, 'name' => $t->area->name.'-S'.$seq,
            'sequence' => $seq, 'status' => MailingStatus::Sent, 'mail_date' => '2026-12-01', 'estimated_cost' => 4.12, 'test_mode' => $testMode]);
        foreach ($homes as $h) {
            MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $t->tenant->id, 'parcel_id' => $h->id, 'mail_date' => '2026-12-01',
                'status' => 'submitted', 'postal_city' => 'PARSIPPANY']);
        }

        return $m;
    });
}

function tracerfyResult(array $rows): UploadedFile
{
    $head = 'piu_parcel_id,address,city,state,zip,first_name,last_name,mail_address,mail_city,mail_state,mailing_zip,primary_phone,primary_phone_type,Email-1,Email-2,Mobile-1,Landline-1';
    $lines = array_map(fn ($r) => implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $r)), $rows);

    return UploadedFile::fake()->createWithContent('result.csv', "\xEF\xBB\xBF".$head."\n".implode("\n", $lines)."\n");
}

test('Tracerfy download: the area homes plus the Joby client home, never do-not-mail homes; Office only', function () {
    app(SuppressionList::class)->addParcel($this->office, $this->tenant->id, $this->c, SuppressionReason::DoNotMail);

    $csv = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/tracerfy")->assertOk()->streamedContent();
    $lines = array_values(array_filter(explode("\n", trim($csv))));

    expect($lines[0])->toBe('piu_parcel_id,address,city,state,zip')
        ->and(collect(array_slice($lines, 1))->map(fn ($l) => str_getcsv($l)[0])->sort()->values()->all())
        ->toBe(collect([$this->seedHome->id, $this->a->id, $this->b->id])->sort()->values()->all())
        ->and($csv)->not->toContain('18 N MAIN ST')
        ->and($lines[1])->toContain('PARSIPPANY-TROY HILLS'); // a town name, not the county's code

    $this->actingAs($this->tech)->get("/target-areas/{$this->area->id}/tracerfy")->assertForbidden();
});

test('Tracerfy upload: matches by piu_parcel_id, keeps names, phones and emails, ignores other homes; a miss keeps what we had', function () {
    Queue::fake();
    ownerOf($this->b, ['first_name' => 'OLD', 'last_name' => 'NAME']);

    $file = tracerfyResult([
        [$this->a->id, '14 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'JANE', 'DOE', '14 N Main St', 'Parsippany', 'NJ', '07054', '(973) 555-0101', 'Mobile', 'Jane@Example.com', 'bad-email', '973-555-0101', '+1 973 555 0202'],
        [$this->b->id, '16 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', '', '', '', '', '', '', '', '', '', '', '', ''],
        [$this->seedHome->id, '12 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'PAT', 'ORIGIN', '12 N Main St', 'Parsippany', 'NJ', '07054', '', '', '', '', '', ''],
        [$this->stranger->id, '99 FAR AWAY RD', 'PARSIPPANY', 'NJ', '07054', 'NOT', 'OURS', '', '', '', '', '9735559999', '', '', '', '', ''],
    ]);

    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => $file])
        ->assertRedirect()->assertSessionHas('success', 'Owner names saved for 2 of 4 homes (1 had no name, 1 not in this area). Review them before they go on postcards or into Joby.');

    $a = HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    expect($a->first_name)->toBe('JANE')
        ->and($a->primary_phone)->toBe('9735550101')
        ->and(collect($a->phones)->pluck('number')->all())->toBe(['9735550101', '9735550202'])
        ->and($a->emails)->toBe(['jane@example.com'])
        ->and($a->target_area_id)->toBe($this->area->id)
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->b->id)->value('first_name'))->toBe('OLD')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->seedHome->id)->exists())->toBeTrue()
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->stranger->id)->exists())->toBeFalse();
    Queue::assertPushed(CheckJobyNames::class);

    $this->actingAs($this->tech)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => tracerfyResult([])])->assertForbidden();
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => UploadedFile::fake()->createWithContent('x.csv', "address,zip\n1 A ST,07054\n")])
        ->assertSessionHasErrors('tracerfy');
});

test('postcard name line: "Name or Current Resident" only for a fresh trace of an owner who lives there, and short enough', function () {
    $this->a->refresh();
    $owner = ownerOf($this->a, ['mail_address' => '14 North Main Street']);
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Jane Doe or Current Resident')
        ->and(HomeOwner::addresseeFor(null, $this->a))->toBe('Current Resident');

    $owner->mail_address = 'PO BOX 12';
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Current Resident'); // absentee owner

    $owner->mail_address = '14 N Main St';
    $owner->traced_at = now()->subDays(400);
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Current Resident'); // stale

    $owner->traced_at = now();
    $owner->last_name = 'WOLFESCHLEGELSTEINHAUSENBERGERDORFF';
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Current Resident'); // over Lob's 40 characters

    // Tracerfy's postal forms still count as the same home.
    $merry = new Parcel(['site_address' => '102 MERRYMET FARM DR', 'site_zip' => '19348']);
    $o = new HomeOwner(['mail_address' => '102 Merry Met Dr', 'mail_zip' => '19348-1234']);
    expect($o->livesAt($merry))->toBeTrue()
        ->and((new HomeOwner(['mail_address' => '104 Merry Met Dr', 'mail_zip' => '19348']))->livesAt($merry))->toBeFalse();
});

test('a postcard goes to the owner by name and the mailing keeps the name line it used', function () {
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response([
            'deliverability' => 'deliverable', 'primary_line' => '14 N MAIN ST', 'secondary_line' => '',
            'components' => ['city' => 'PARSIPPANY', 'state' => 'NJ', 'zip_code' => '07054', 'zip_code_plus_4' => '1234'],
        ]),
        'api.lob.com/v1/postcards' => fn () => Http::response(['id' => 'psc_'.Str::random(12), 'expected_delivery_date' => '2026-12-05']),
    ]);
    ownerOf($this->a);
    $design = PostcardDesign::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'name' => 'Wet basement', 'size' => '6x9',
        'front' => 'tmpl_front12345678', 'back' => 'tmpl_back123456789']);
    $m = app(CurrentTenant::class)->withoutScope(fn () => Mailing::create(['tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'target_area_id' => $this->area->id,
        'name' => 'X-S1', 'sequence' => 1, 'status' => MailingStatus::Sending, 'mail_date' => '2026-12-01', 'size' => '6x9', 'postcard_design_id' => $design->id]));
    $ra = MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $this->tenant->id, 'parcel_id' => $this->a->id, 'mail_date' => '2026-12-01', 'status' => 'pending']);
    $rb = MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $this->tenant->id, 'parcel_id' => $this->b->id, 'mail_date' => '2026-12-01', 'status' => 'pending']);

    (new SendPostcard($ra->id))->withFakeQueueInteractions()->handle(app(LobClient::class));
    (new SendPostcard($rb->id))->withFakeQueueInteractions()->handle(app(LobClient::class));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/postcards') && $r['to']['name'] === 'Jane Doe or Current Resident' && $r['to']['address_line1'] === '14 N MAIN ST');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/postcards') && $r['to']['name'] === 'Current Resident');
    expect($ra->fresh()->addressee)->toBe('Jane Doe or Current Resident')
        ->and($rb->fresh()->addressee)->toBe('Current Resident');
});

test('name check: owner, same last name, not the owner, no owner on file', function () {
    $o = new HomeOwner(['first_name' => 'ROBERT', 'last_name' => 'SMITH-JONES']);

    expect(NameCheck::compare('Rob', 'Smith', $o))->toBe(NameCheck::MATCH)
        ->and(NameCheck::compare('Robert', 'Jones Jr.', $o))->toBe(NameCheck::MATCH)
        ->and(NameCheck::compare('Mary', 'Smith', $o))->toBe(NameCheck::LAST_NAME)
        ->and(NameCheck::compare('Mary', 'Brown', $o))->toBe(NameCheck::DIFFERENT)
        ->and(NameCheck::compare('Mary', 'Brown', null))->toBe(NameCheck::NO_OWNER)
        ->and(NameCheck::compare(null, null, $o))->toBeNull();
});

/** One Joby page with this lead; anything else 404 (or [] for statuses/invoices). Calling again swaps the lead. */
function ownerJobyFake(array $lead): void
{
    $t = test();
    $first = ! isset($t->fakeLead);
    $t->fakeLead = $lead;
    if (! $first) {
        return; // Http::fake stacks callbacks; the first one reads the current lead
    }
    Http::fake(function (Request $r) use ($t) {
        $lead = $t->fakeLead;
        if (str_contains($r->url(), '/v1/leads/')) {
            return Http::response(['data' => $lead]);
        }
        if (str_contains($r->url(), '/v1/leads')) {
            return Http::response(['data' => [$lead], 'next_cursor' => null]);
        }
        if (str_contains($r->url(), '/v1/lead_statuses')) {
            return Http::response(['data' => [['name' => 'Done']]]);
        }
        if (str_contains($r->url(), '/v1/invoices')) {
            return Http::response(['data' => []]);
        }

        return Http::response([], 404);
    });
}

function ownerTestLead(array $over = []): array
{
    return $over + [
        'id' => 'lead_n1', 'lead_number' => '2001', 'first_name' => 'SENTINELFIRST', 'last_name' => 'Doe', 'phone' => '973-555-9999', 'email' => 'sentinel@example.com',
        'address' => '14 North Main Street', 'city' => 'Parsippany', 'state' => 'NJ', 'postal_code' => '07054',
        'status' => 'Done', 'job_type' => 'Sump Pump Install', 'ad_source' => 'Google', 'created_at' => '2026-11-10T12:00:00Z', 'updated_at' => '2026-11-28T09:00:00Z',
        'status_changed_at' => '2026-11-28T09:00:00Z', 'primary_field_worker_name' => 'Mike Tech',
    ];
}

test('Joby sync flags whether the client is the owner, and still stores no Joby names', function () {
    ownerOf($this->a, ['first_name' => 'JANE', 'last_name' => 'DOE']);
    ownerJobyFake(ownerTestLead());

    app(JobySync::class)->sync($this->tenant->fresh());

    $job = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_n1')->first();
    expect($job->parcel_id)->toBe($this->a->id)
        ->and($job->name_check)->toBe(NameCheck::LAST_NAME) // SENTINELFIRST Doe vs Jane Doe
        ->and($job->neighbor_lead)->toBeFalse();
    $stored = json_encode(DB::table('joby_jobs')->get());
    foreach (['SENTINELFIRST', '973-555-9999', 'sentinel@example.com'] as $secret) {
        expect($stored)->not->toContain($secret);
    }

    // A lead PIU-mail added for a mailed neighbor is marked, so it doesn't count as a postcard response.
    HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->update(['joby_lead_id' => 'lead_n2']);
    ownerJobyFake(ownerTestLead(['id' => 'lead_n2', 'first_name' => 'Jane', 'updated_at' => '2026-11-29T09:00:00Z']));
    app(JobySync::class)->sync($this->tenant->fresh(), full: true);
    $n2 = JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_n2')->first();
    expect($n2->neighbor_lead)->toBeTrue()->and($n2->name_check)->toBe(NameCheck::MATCH);
});

test('after a new upload, the Joby jobs at those homes get their name check', function () {
    ownerJobyFake(ownerTestLead(['first_name' => 'Mary', 'last_name' => 'Brown']));
    JobyJob::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'joby_lead_id' => 'lead_n1', 'parcel_id' => $this->a->id, 'status' => 'Done']);
    ownerOf($this->a);

    (new CheckJobyNames($this->tenant->id, [$this->a->id]))->handle();

    expect(JobyJob::withoutGlobalScopes()->where('joby_lead_id', 'lead_n1')->value('name_check'))->toBe(NameCheck::DIFFERENT);
});

function neighborJobyFake(int $createStatus = 200): void
{
    Http::fake(function (Request $r) use ($createStatus) {
        if ($r->method() === 'GET' && str_contains($r->url(), '/v1/leads/lead_orig')) {
            return Http::response(['data' => ['id' => 'lead_orig', 'lead_number' => '1001', 'first_name' => 'Pat', 'last_name' => 'Origin', 'address' => '12 N Main St', 'job_type' => 'Sump Pump Install', 'primary_field_worker_name' => 'Mike Tech']]);
        }
        if ($r->method() === 'POST' && str_ends_with($r->url(), '/v1/leads')) {
            return $createStatus === 200
                ? Http::response(['data' => ['id' => 'lead_new_'.Str::random(4), 'custom_fields' => $r['custom_fields'] ?? []]])
                : Http::response(['error' => ['message' => 'Key joby_live_SECRET lacks leads:create']], $createStatus);
        }

        return Http::response([], 404);
    });
}

test('Add to Joby: mailed neighbors with a name and a phone or email become leads, tagged with technician, customer and mail date', function () {
    $orig = JobyJob::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'joby_lead_id' => 'lead_orig', 'lead_number' => '1001', 'parcel_id' => $this->seedHome->id, 'status' => 'Done']);
    $this->area->forceFill(['joby_job_id' => $orig->id])->save();
    ownerOf($this->a);
    ownerOf($this->b, ['primary_phone' => null, 'phones' => [], 'emails' => []]);
    ownerOf($this->seedHome);
    // A Joby customer at 18 N Main whose job never matched a parcel: caught by address, not by name.
    JobyJob::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'joby_lead_id' => 'lead_c', 'status' => 'Done', 'address' => '18 North Main Street',
        'postal_code' => '07054', 'address_key' => Suppression::keyFor('18 North Main Street', '07054')]);
    $d = makeParcel(40.8616, -74.42, ['site_address' => '20 N MAIN ST', 'site_zip' => '07054']);
    neighborJobyFake();
    $mailing = sentMailing([$this->a, $this->b, $this->c, $this->seedHome, $d]);

    $s = app(NeighborPush::class)->run($mailing);

    expect($s)->toMatchArray(['added' => 1, 'customer' => 2, 'no_name' => 1, 'no_contact' => 1, 'failed' => 0, 'custom_fields_kept' => true, 'error' => null]);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/leads')
        && $r['first_name'] === 'Jane' && $r['last_name'] === 'Doe' && $r['phone'] === '9735550101' && $r['email'] === 'jane@example.com'
        && $r['address'] === '14 N MAIN ST' && $r['city'] === 'PARSIPPANY' && $r['postal_code'] === '07054' && $r['ad_source'] === 'Neighbor mailer'
        && str_contains($r['notes_internal'], 'Original customer: Pat Origin, 12 N Main St, Job 1001. Product: Sump Pump Install.')
        && $r['custom_fields'] === [
            'lead_mailer_neighbor' => $mailing->name, 'lead_mailer_tech' => 'Mike Tech', 'lead_mailer_customer' => 'Pat Origin, 12 N Main St, Job 1001',
            'lead_mailer_date' => '2026-12-01', 'lead_mailer_product' => 'Sump Pump Install',
        ]);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/clients'));
    Http::assertSentCount(2); // one read of the original job, one lead with its fields
    expect(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->value('joby_lead_id'))->toStartWith('lead_new_')
        ->and($mailing->fresh()->joby_push_summary['added'])->toBe(1);

    // Never twice.
    expect(app(NeighborPush::class)->run($mailing)['already'])->toBe(1);
});

test('Add to Joby stops at once on a key that cannot create leads, and never shows the key', function () {
    ownerOf($this->a);
    ownerOf($this->b);
    neighborJobyFake(403);

    $s = app(NeighborPush::class)->run(sentMailing([$this->a, $this->b]));

    expect($s['error'])->toContain('HTTP 403')->not->toContain('joby_live_SECRET')
        ->and($s['added'])->toBe(0);
    Http::assertSentCount(1);
    expect(HomeOwner::withoutGlobalScopes()->whereNotNull('joby_lead_id')->exists())->toBeFalse();
});

test('Add to Joby button: Office only, once, never for test mode', function () {
    Queue::fake();
    $mailing = sentMailing([$this->a]);

    $this->actingAs($this->tech)->post("/mailings/{$mailing->id}/joby")->assertForbidden();
    $this->actingAs($this->office)->post("/mailings/{$mailing->id}/joby")->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->office)->post("/mailings/{$mailing->id}/joby")->assertSessionHasErrors('joby');
    Queue::assertPushed(PushNeighborsToJoby::class, 1);

    $test = sentMailing([$this->b], testMode: true);
    $this->actingAs($this->office)->post("/mailings/{$test->id}/joby")->assertSessionHasErrors('joby');
    expect(fn () => app(NeighborPush::class)->run($test))->toThrow(InvalidArgumentException::class, 'Test-mode');
    Queue::assertPushed(PushNeighborsToJoby::class, 1);
});

test('Daniel\'s Law notice: owner data for the home is deleted, it is never mailed again, and a new upload skips it', function () {
    Queue::fake();
    ownerOf($this->a);

    $s = app(SuppressionList::class)->addParcel($this->office, $this->tenant->id, $this->a, SuppressionReason::DanielsLaw, $this->brand, null, CarbonImmutable::parse('2027-01-01'));

    expect(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->exists())->toBeFalse()
        ->and($s->brand_id)->toBeNull() // every brand
        ->and($s->expires_on)->toBeNull(); // forever

    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => tracerfyResult([
        [$this->a->id, '14 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'JANE', 'DOE', '14 N Main St', 'Parsippany', 'NJ', '07054', '9735550101', 'Mobile', '', '', '', ''],
    ])])->assertSessionHas('success', 'Owner names saved for 0 of 1 homes (1 skipped (Daniel\'s Law notice)).');
    expect(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->exists())->toBeFalse()
        ->and(Suppression::withoutGlobalScopes()->where('reason', SuppressionReason::DanielsLaw)->count())->toBe(1);
});

test('Add to Joby: when Joby drops the mailer fields the leads still go in, and the mailing says the fields were not kept', function () {
    ownerOf($this->a);
    ownerOf($this->b);
    Http::fake(fn (Request $r) => $r->method() === 'POST'
        ? Http::response(['data' => ['id' => 'lead_'.Str::random(5), 'custom_fields' => []]])
        : Http::response([], 404));

    $s = app(NeighborPush::class)->run(sentMailing([$this->a, $this->b]));

    expect($s['added'])->toBe(2)
        ->and($s['error'])->toBeNull()
        ->and($s['custom_fields_kept'])->toBeFalse();
    Http::assertSent(fn (Request $r) => $r['custom_fields']['lead_mailer_neighbor'] !== '' && str_contains($r['notes_internal'], 'Neighbor mailer'));
    Http::assertSentCount(2); // two leads, nothing else
});

const TRACERFY_KEY = 'tf_SECRET_token_abcdefghijklmnopqrstuvwxyz';

/** Tracerfy's API: queue 456 is pending for the first $pendingPolls looks, then done; its results file drops our piu_parcel_id column. */
function tracerfyApiFake(int $traceStatus = 200, int $pendingPolls = 1): void
{
    $t = test();
    $t->queueLooks = 0;
    Http::fake(function (Request $r) use ($t, $traceStatus, $pendingPolls) {
        if ($r->method() === 'POST' && str_ends_with($r->url(), '/v1/api/trace/')) {
            return $traceStatus === 200
                ? Http::response(['message' => 'Queue created', 'queue_id' => 456, 'status' => 'pending', 'rows_uploaded' => 3, 'trace_type' => 'advanced'])
                : Http::response(['detail' => 'Insufficient credits'], $traceStatus);
        }
        if ($r->method() === 'GET' && str_contains($r->url(), '/v1/api/queues/')) {
            $done = ++$t->queueLooks > $pendingPolls;

            return Http::response([
                ['id' => 455, 'pending' => false, 'download_url' => 'https://cdn.example.com/old.csv'],
                ['id' => 456, 'pending' => ! $done, 'download_url' => $done ? 'https://cdn.example.com/q456.csv' : null, 'credits_deducted' => $done ? 6 : null],
            ]);
        }
        if ($r->method() === 'GET' && str_contains($r->url(), '/v1/api/analytics/')) {
            return Http::response(['balance' => 1234, 'total_queues' => 3]);
        }
        if ($r->method() === 'GET' && $r->url() === 'https://cdn.example.com/q456.csv') {
            return Http::response("address,city,state,zip,first_name,last_name,mail_address,mail_city,mail_state,primary_phone,primary_phone_type,email_1\n"
                ."14 N MAIN ST,PARSIPPANY-TROY HILLS,NJ,07054,JANE,DOE,14 N Main St,Parsippany,NJ,9735550101,Mobile,jane@example.com\n"
                ."16 N MAIN ST,PARSIPPANY-TROY HILLS,NJ,07054,,,,,,,,\n"
                ."12 N MAIN ST,PARSIPPANY-TROY HILLS,NJ,07054,PAT,ORIGIN,12 N Main St,Parsippany,NJ,,,\n");
        }

        return Http::response([], 404);
    });
}

test('Trace owners: the confirm press sends only homes without a fresh name, never do-not-mail homes, and calls nothing until the job runs', function () {
    Queue::fake();
    Http::fake();
    app(SuppressionList::class)->addParcel($this->office, $this->tenant->id, $this->c, SuppressionReason::DoNotMail);
    ownerOf($this->b); // named today: left out
    ownerOf($this->seedHome, ['traced_at' => now()->subDays(400)]); // too old: traced again
    $url = "/target-areas/{$this->area->id}/tracerfy/trace";

    // No key yet.
    $this->actingAs($this->office)->post($url, ['homes' => 2])->assertSessionHasErrors(['trace' => 'No Tracerfy API key is saved for this company (admin > Tenants).']);
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);

    $owners = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->assertOk()->viewData('page')['props']['owners']['trace'];
    expect($owners)->toMatchArray(['homes' => 2, 'skipped_named' => 1, 'credits' => 4, 'trace_type' => 'advanced', 'has_key' => true, 'busy' => false, 'last' => null]);

    // The count on the confirm screen must still be true.
    $this->actingAs($this->office)->post($url, ['homes' => 3])->assertSessionHasErrors('trace');
    $this->actingAs($this->tech)->post($url, ['homes' => 2])->assertForbidden();
    $this->actingAs($this->office)->post($url, ['homes' => 2])->assertSessionHas('success', 'Sent 2 homes to Tracerfy. Results usually take a few minutes; this page updates when they are in.');

    $trace = TracerfyTrace::withoutGlobalScopes()->sole();
    expect($trace->status)->toBe(TracerfyTrace::SENDING)
        ->and(collect($trace->rows)->pluck('piu_parcel_id')->sort()->values()->all())->toBe(collect([$this->a->id, $this->seedHome->id])->sort()->values()->all())
        ->and($trace->credits_estimate)->toBe(4)
        ->and($trace->user_id)->toBe($this->office->id);
    Queue::assertPushed(SubmitTracerfyTrace::class, 1);
    Http::assertNothingSent();

    // One at a time per company.
    $this->actingAs($this->office)->post($url, ['homes' => 2])->assertSessionHasErrors(['trace' => 'A Tracerfy trace is already running for this company. Wait for it to finish.']);
    expect(TracerfyTrace::withoutGlobalScopes()->count())->toBe(1);
});

test('Trace owners: Tracerfy gets the homes, the results come back by address, names are saved and misses counted', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);
    app(SuppressionList::class)->addParcel($this->office, $this->tenant->id, $this->c, SuppressionReason::DoNotMail);
    tracerfyApiFake();
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy/trace", ['homes' => 3])->assertSessionHas('success');
    $trace = TracerfyTrace::withoutGlobalScopes()->sole();

    (new SubmitTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));
    expect($trace->fresh()->status)->toBe(TracerfyTrace::WAITING)->and($trace->fresh()->queue_id)->toBe('456');
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/api/trace/') && $r->hasHeader('Authorization', 'Bearer '.TRACERFY_KEY)
        && $r->isMultipart() && collect($r->data())->firstWhere('name', 'trace_type')['contents'] === 'advanced'
        && str_contains(collect($r->data())->firstWhere('name', 'csv_file')['contents'], '14 N MAIN ST')
        && ! str_contains(collect($r->data())->firstWhere('name', 'csv_file')['contents'], '18 N MAIN ST'));
    // Every value sits under its own column (rows come back from jsonb with their keys re-sorted),
    // and the file carries the Target Area's name.
    Http::assertSent(function (Request $r) {
        if (! str_ends_with($r->url(), '/v1/api/trace/')) {
            return false;
        }
        $file = collect($r->data())->firstWhere('name', 'csv_file');
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", $file['contents'])));
        $header = array_shift($lines);
        $sent = array_map(fn ($l) => array_combine($header, $l), $lines);
        $a = collect($sent)->firstWhere('piu_parcel_id', $this->a->id);

        return $file['filename'] === $this->area->name.'.csv'
            && $header === ['piu_parcel_id', 'address', 'city', 'state', 'zip']
            && $a['address'] === '14 N MAIN ST' && $a['state'] === 'NJ' && preg_match('/^\d{5}/', $a['zip']) === 1
            && collect($r->data())->firstWhere('name', 'address_column')['contents'] === 'address';
    });
    Queue::assertPushed(PollTracerfyTrace::class, 1);

    // Still pending: the job asks again later.
    (new PollTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));
    expect($trace->fresh()->status)->toBe(TracerfyTrace::WAITING);
    Queue::assertPushed(PollTracerfyTrace::class, 2);

    (new PollTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));
    $trace->refresh();
    expect($trace->status)->toBe(TracerfyTrace::DONE)
        ->and($trace->credits_deducted)->toBe(6)
        ->and($trace->result)->toMatchArray(['saved' => 2, 'no_name' => 1, 'not_in_area' => 0, 'rows' => 3])
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->value('first_name'))->toBe('JANE')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->seedHome->id)->value('last_name'))->toBe('ORIGIN')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->b->id)->exists())->toBeFalse();
    Queue::assertPushed(PollTracerfyTrace::class, 2); // done: no more checks
    Queue::assertPushed(CheckJobyNames::class);
    // The results link is Tracerfy's CDN: the key never goes there.
    Http::assertSent(fn (Request $r) => $r->url() === 'https://cdn.example.com/q456.csv' && ! $r->hasHeader('Authorization'));
    Http::assertSentCount(4); // one trace, two looks at the queue list, one download

    $last = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->viewData('page')['props']['owners']['trace']['last'];
    expect($last)->toMatchArray(['status' => 'done', 'homes' => 3, 'credits_deducted' => 6, 'error' => null]);
});

test('Trace owners: no credits stops the run with a plain message, is never retried and never shows the key', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);
    tracerfyApiFake(402);
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy/trace", ['homes' => 4])->assertSessionHas('success');
    $trace = TracerfyTrace::withoutGlobalScopes()->sole();

    (new SubmitTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));
    $trace->refresh();
    expect($trace->status)->toBe(TracerfyTrace::FAILED)
        ->and($trace->error)->toContain('Not enough Tracerfy credits.')->toContain('HTTP 402')->not->toContain(TRACERFY_KEY);
    Http::assertSentCount(1);
    Queue::assertNotPushed(PollTracerfyTrace::class);

    // A failed run frees the button.
    expect($this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->viewData('page')['props']['owners']['trace']['busy'])->toBeFalse();
});

test('Trace owners balance: read for the confirm box, never spends', function () {
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);
    tracerfyApiFake();
    $this->actingAs($this->office)->getJson("/target-areas/{$this->area->id}/tracerfy/balance")->assertOk()->assertExactJson(['balance' => 1234, 'error' => null]);
    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    $this->actingAs($this->tech)->getJson("/target-areas/{$this->area->id}/tracerfy/balance")->assertForbidden();
});

test('Trace owners practice mode: Tracerfy\'s test server, results counted, nothing saved as a name', function () {
    Queue::fake();
    config(['piu.tracerfy.base_url' => 'https://mock.tracerfy.com']);
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);
    tracerfyApiFake(pendingPolls: 0);
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy/trace", ['homes' => 4])->assertSessionHas('success', 'Practice trace started. Results usually take a few minutes; this page updates when they are in.');
    $trace = TracerfyTrace::withoutGlobalScopes()->sole();

    (new SubmitTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));
    (new PollTracerfyTrace($trace->id))->handle(app(TracerfyTraces::class), app(CurrentTenant::class));

    expect($trace->fresh()->status)->toBe(TracerfyTrace::DONE)
        ->and($trace->fresh()->practice)->toBeTrue()
        ->and($trace->fresh()->result['saved'])->toBe(2)
        ->and(HomeOwner::withoutGlobalScopes()->count())->toBe(0);
    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://mock.tracerfy.com/v1/api/trace/'));
    Queue::assertNotPushed(CheckJobyNames::class);
});

test('Tracerfy key: per company, encrypted, never serialized; the env key serves only the fallback company', function () {
    $this->tenant->update(['tracerfy_api_key' => TRACERFY_KEY]);
    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('tracerfy_api_key'))->not->toContain('tf_SECRET')
        ->and($this->tenant->fresh()->toArray())->not->toHaveKey('tracerfy_api_key')
        ->and($this->tenant->fresh()->tracerfyKey())->toBe(TRACERFY_KEY);

    config(['piu.tracerfy.key' => 'env_key', 'piu.tracerfy.fallback_tenant' => 'someone-else']);
    $this->tenant->update(['tracerfy_api_key' => null]);
    expect($this->tenant->fresh()->tracerfyKey())->toBeNull();
    config(['piu.tracerfy.fallback_tenant' => $this->tenant->slug]);
    expect($this->tenant->fresh()->tracerfyKey())->toBe('env_key');
});

test('owner name review: new and re-traced names wait for review, and only approved names go on postcards and into Joby', function () {
    Queue::fake();
    $this->a->refresh();
    ownerOf($this->a); // approved earlier
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => tracerfyResult([
        [$this->a->id, '14 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'JANE', 'DOE', '14 N Main St', 'Parsippany', 'NJ', '07054', '9735550101', 'Mobile', 'jane@example.com', '', '', ''],
    ])])->assertSessionHas('success');

    $owner = HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    expect($owner->review_status)->toBe(HomeOwner::PENDING) // re-traced: back to review
        ->and($owner->reviewed_at)->toBeNull()
        ->and(HomeOwner::addresseeFor($owner, $this->a))->toBe('Current Resident');

    $owner->review_status = HomeOwner::REJECTED;
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Current Resident');
    $owner->review_status = HomeOwner::APPROVED;
    expect(HomeOwner::addresseeFor($owner, $this->a))->toBe('Jane Doe or Current Resident');

    // Add to Joby skips a name nobody approved.
    $owner->forceFill(['review_status' => HomeOwner::PENDING])->save();
    neighborJobyFake();
    $s = app(NeighborPush::class)->run(sentMailing([$this->a]));
    expect($s)->toMatchArray(['added' => 0, 'not_approved' => 1, 'no_name' => 0]);
});

test('owner name review page: every home with its owner, owner-occupied and contacts; saving approves the ticked and sets the rest aside', function () {
    $this->a->refresh();
    $this->b->refresh();
    ownerOf($this->a, ['review_status' => HomeOwner::PENDING]);
    ownerOf($this->b, ['review_status' => HomeOwner::PENDING, 'first_name' => 'LAND', 'last_name' => 'LORD', 'mail_address' => 'PO BOX 9', 'emails' => []]);
    ownerOf($this->stranger, ['review_status' => HomeOwner::PENDING]); // another area's home

    $page = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->assertOk()->viewData('page');
    expect($page['component'])->toBe('TargetAreas/Owners')->and($page['props']['canReview'])->toBeTrue();
    $homes = collect($page['props']['homes'])->keyBy('parcel_id');
    expect($homes[$this->a->id])->toMatchArray(['name' => 'Jane Doe', 'owner_occupied' => true, 'phones' => 1, 'emails' => 1, 'status' => 'pending'])
        ->and($homes[$this->b->id])->toMatchArray(['name' => 'Land Lord', 'owner_occupied' => false, 'emails' => 0, 'status' => 'pending'])
        ->and($homes[$this->b->id]['mail_address'])->toContain('PO BOX 9')
        ->and($homes[$this->seedHome->id]['status'])->toBe('not_found')
        ->and($homes->has($this->stranger->id))->toBeFalse();

    // Ticking a home from another area changes nothing there.
    $this->actingAs($this->office)->put("/target-areas/{$this->area->id}/owners", ['approved' => [$this->a->id, $this->stranger->id]])
        ->assertRedirect("/target-areas/{$this->area->id}")
        ->assertSessionHas('success', 'Owner names approved for 1 homes, 1 set aside (they mail as Current Resident).');
    $status = fn ($p) => HomeOwner::withoutGlobalScopes()->where('parcel_id', $p->id)->value('review_status');
    expect($status($this->a))->toBe(HomeOwner::APPROVED)
        ->and($status($this->b))->toBe(HomeOwner::REJECTED)
        ->and($status($this->stranger))->toBe(HomeOwner::PENDING)
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->value('reviewed_by'))->toBe($this->office->id);

    $panel = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->viewData('page')['props']['owners'];
    expect($panel)->toMatchArray(['named' => 2, 'approved' => 1, 'pending' => 0]);

    // A tech can look but not approve.
    $this->actingAs($this->tech)->get("/target-areas/{$this->area->id}/owners")->assertOk();
    $this->actingAs($this->tech)->put("/target-areas/{$this->area->id}/owners", ['approved' => [$this->b->id]])->assertForbidden();
    expect($status($this->b))->toBe(HomeOwner::REJECTED);
});

test('owner edit: fix the name, keep or drop phones and emails, choose the ones for Joby; a re-trace keeps it all; Joby gets the choices', function () {
    Queue::fake();
    $this->a->refresh();
    ownerOf($this->a, ['primary_phone' => '9735550101', 'phones' => [
        ['number' => '9735550101', 'type' => 'landline'], ['number' => '9735550202', 'type' => 'mobile'], ['number' => '9735550303', 'type' => 'mobile'],
    ], 'emails' => ['old@example.com', 'jane@example.com']]);
    $owner = fn () => HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    // Before any edit: the first mobile, and the first email.
    expect($owner()->jobyPhone())->toBe('9735550202')->and($owner()->jobyEmail())->toBe('old@example.com');

    $url = "/target-areas/{$this->area->id}/owners/{$this->a->id}";
    $this->actingAs($this->office)->patch($url, [
        'first_name' => 'Janet', 'last_name' => 'Doe-Smith',
        'phones' => [
            ['number' => '9735550101', 'type' => 'landline', 'keep' => true],
            ['number' => '9735550202', 'type' => 'mobile', 'keep' => false],
            ['number' => '9735550303', 'type' => 'mobile', 'keep' => true],
            ['number' => '(973) 555-0404', 'type' => 'added', 'keep' => true],
        ],
        'emails' => [['email' => 'old@example.com', 'keep' => false], ['email' => 'Jane@Example.com', 'keep' => true]],
        'joby_phone' => '9735550404', 'joby_email' => 'jane@example.com',
    ])->assertSessionHas('success', 'Saved the owner of 14 N MAIN ST.');

    $o = $owner();
    expect($o->fullName())->toBe('Janet Doe-Smith')
        ->and(array_column($o->keptPhones(), 'number'))->toBe(['9735550101', '9735550303', '9735550404'])
        ->and($o->keptEmails())->toBe(['jane@example.com'])
        ->and($o->jobyPhone())->toBe('9735550404')->and($o->jobyEmail())->toBe('jane@example.com')
        ->and($o->edited_by)->toBe($this->office->id);
    Queue::assertPushed(CheckJobyNames::class);

    // A re-trace keeps the corrections; a new number comes in, not chosen for Joby; dropped ones stay dropped.
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => tracerfyResult([
        [$this->a->id, '14 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'JANE', 'DOE', '14 N Main St', 'Parsippany', 'NJ', '07054', '9735550202', 'Mobile', 'old@example.com', 'new@example.com', '9735550505', ''],
    ])])->assertSessionHas('success');
    $o = $owner();
    expect($o->fullName())->toBe('Janet Doe-Smith')
        ->and(array_column($o->keptPhones(), 'number'))->toBe(['9735550101', '9735550303', '9735550404', '9735550505'])
        ->and($o->keptEmails())->toBe(['jane@example.com', 'new@example.com'])
        ->and($o->jobyPhone())->toBe('9735550404')->and($o->jobyEmail())->toBe('jane@example.com')
        ->and($o->review_status)->toBe(HomeOwner::PENDING);

    // Joby gets the chosen phone and email, the next kept mobile as its second phone; the other kept ones go in the note.
    $o->forceFill(['review_status' => HomeOwner::APPROVED])->save();
    neighborJobyFake();
    expect(app(NeighborPush::class)->run(sentMailing([$this->a])))->toMatchArray(['added' => 1]);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/leads')
        && $r['first_name'] === 'Janet' && $r['last_name'] === 'Doe-Smith' && $r['phone'] === '9735550404' && $r['email'] === 'jane@example.com'
        && $r['second_phone'] === '9735550303'
        && str_contains($r['notes_internal'], 'Other phones: 9735550101, 9735550505.')
        && str_contains($r['notes_internal'], 'Other emails: new@example.com.')
        && ! str_contains($r['notes_internal'], '9735550202') && ! str_contains($r['notes_internal'], 'old@example.com'));

    // Checks: a bad phone, no name, a home outside the area, a tech.
    $body = ['first_name' => 'X', 'last_name' => '', 'phones' => [['number' => '555-1234', 'keep' => true]], 'emails' => []];
    $this->actingAs($this->office)->patch($url, $body)->assertSessionHasErrors(['owner' => '555-1234 is not a 10-digit phone number.']);
    $this->actingAs($this->office)->patch($url, ['first_name' => ' ', 'last_name' => '', 'phones' => [], 'emails' => []])
        ->assertSessionHasErrors(['owner' => 'Give the owner a first or last name.']);
    ownerOf($this->stranger);
    $this->actingAs($this->office)->patch("/target-areas/{$this->area->id}/owners/{$this->stranger->id}", ['first_name' => 'X', 'phones' => [], 'emails' => []])->assertNotFound();
    $this->actingAs($this->tech)->patch($url, ['first_name' => 'X', 'phones' => [], 'emails' => []])->assertForbidden();
    expect($owner()->fullName())->toBe('Janet Doe-Smith');
});

test('second owner: typed on Edit, both go on the postcard when they fit and into Joby as one name, with the chosen second phone', function () {
    Queue::fake();
    $this->a->refresh();
    ownerOf($this->a, ['first_name' => 'JOHN', 'last_name' => 'SMITH', 'phones' => [
        ['number' => '9735550101', 'type' => 'landline'], ['number' => '9735550202', 'type' => 'mobile'], ['number' => '9735550303', 'type' => 'mobile'],
    ], 'emails' => ['john@example.com']]);
    $owner = fn () => HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    $url = "/target-areas/{$this->area->id}/owners/{$this->a->id}";
    $phones = [['number' => '9735550101', 'type' => 'landline', 'keep' => true], ['number' => '9735550202', 'type' => 'mobile', 'keep' => true],
        ['number' => '9735550303', 'type' => 'mobile', 'keep' => true]];
    $save = fn (array $over) => $this->actingAs($this->office)->patch($url, $over + ['first_name' => 'JOHN', 'last_name' => 'SMITH', 'phones' => $phones,
        'emails' => [['email' => 'john@example.com', 'keep' => true]], 'joby_phone' => '9735550202', 'joby_email' => 'john@example.com']);

    // Same last name: "John & Jane Smith".
    $save(['second_first_name' => 'jane', 'second_last_name' => '', 'joby_phone_2' => '9735550101'])->assertSessionHas('success');
    $o = $owner();
    expect($o->displayName())->toBe('John & Jane Smith')->and($o->nameParts())->toBe(['John & Jane', 'Smith'])
        ->and($o->jobyPhone2())->toBe('9735550101')
        ->and(HomeOwner::addresseeFor($o, $this->a))->toBe('John & Jane Smith or Current Resident');
    $home = collect($this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props']['homes'])
        ->firstWhere('parcel_id', $this->a->id);
    expect($home['name'])->toBe('John & Jane Smith')->and($home['detail']['second_first_name'])->toBe('jane')
        ->and($home['detail']['joby_phone_2'])->toBe('9735550101');

    // Joby gets both names as on the postcard, and the two chosen phones.
    neighborJobyFake();
    expect(app(NeighborPush::class)->run(sentMailing([$this->a])))->toMatchArray(['added' => 1]);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/leads')
        && $r['first_name'] === 'John & Jane' && $r['last_name'] === 'Smith' && $r['phone'] === '9735550202' && $r['second_phone'] === '9735550101'
        && str_contains($r['notes_internal'], 'Other phones: 9735550303.'));

    // Different last names: "John Smith & Jane Doe"; Joby's last name is the second owner's.
    $save(['second_first_name' => 'Jane', 'second_last_name' => 'Doe'])->assertSessionHas('success');
    $o = $owner();
    expect($o->displayName())->toBe('John Smith & Jane Doe')->and($o->nameParts())->toBe(['John Smith & Jane', 'Doe'])
        // 41 characters with "or Current Resident": the first owner alone.
        ->and(HomeOwner::addresseeFor($o, $this->a))->toBe('John Smith or Current Resident')
        // No second phone chosen: the next kept mobile.
        ->and($o->jobyPhone2())->toBe('9735550303');
    $o->forceFill(['second_last_name' => 'Do'])->save();
    expect(HomeOwner::addresseeFor($owner(), $this->a))->toBe('John Smith & Jane Do or Current Resident');

    // The second phone can't be the first one; a second last name needs a first name.
    $save(['second_first_name' => 'Jane', 'joby_phone_2' => '9735550202'])->assertSessionHas('success');
    expect($owner()->joby_phone_2)->toBeNull()->and($owner()->jobyPhone2())->toBe('9735550303');
    $save(['second_first_name' => '', 'second_last_name' => 'Doe'])
        ->assertSessionHasErrors(['owner' => 'Give the second owner a first name, or leave both boxes empty.']);

    // A re-trace keeps the second owner.
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/tracerfy", ['file' => tracerfyResult([
        [$this->a->id, '14 N MAIN ST', 'PARSIPPANY', 'NJ', '07054', 'JOHN', 'SMITH', '14 N Main St', 'Parsippany', 'NJ', '07054', '9735550202', 'Mobile', 'john@example.com', '', '', ''],
    ])])->assertSessionHas('success');
    expect($owner()->displayName())->toBe('John & Jane Smith');

    // Name check: a Joby client named for the second owner is the owner.
    expect(NameCheck::compare('Jane', 'Smith', $owner()))->toBe(NameCheck::MATCH)
        ->and(NameCheck::compare('Bob', 'Smith', $owner()))->toBe(NameCheck::LAST_NAME)
        ->and(NameCheck::compare('Bob', 'Jones', $owner()))->toBe(NameCheck::DIFFERENT);
});

/** ZeroBounce answers: each address => [status, active_in_days]. */
function zeroBounceFake(array $answers, int $credits = 500): void
{
    Http::fake([
        'api.zerobounce.net/v2/getcredits*' => Http::response(['Credits' => (string) $credits]),
        'api.zerobounce.net/v2/validatebatch' => function (Request $r) use ($answers) {
            return Http::response(['email_batch' => collect($r['email_batch'])->map(fn ($e) => [
                'address' => $e['email_address'], 'status' => $answers[$e['email_address']][0] ?? 'unknown', 'sub_status' => '',
                'active_in_days' => $answers[$e['email_address']][1] ?? null,
            ])->all(), 'errors' => []]);
        },
    ]);
}

test('Check emails: the confirm press sends only kept, unchecked emails; bad ones are set aside; Joby gets the valid one used most recently', function () {
    Queue::fake();
    $this->tenant->update(['zerobounce_api_key' => 'zb_SECRET_KEY']);
    ownerOf($this->a, ['emails' => ['old@example.com', 'new@example.com', 'bad@example.com', 'trap@example.com', 'gone@example.com'],
        'dropped' => ['phones' => [], 'emails' => ['gone@example.com']]]);
    ownerOf($this->b, ['emails' => ['b@example.com'], 'email_checks' => ['b@example.com' => ['status' => 'valid', 'sub_status' => null,
        'active_in_days' => '30', 'checked_at' => now()->subDays(10)->toIso8601String()]]]);
    $owner = fn () => HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    expect($owner()->jobyEmail())->toBe('old@example.com');

    // The page offers the 4 kept, unchecked emails; b's was checked 10 days ago and the dropped one is left out.
    $props = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props'];
    expect($props['emailCheck'])->toMatchArray(['to_check' => 4, 'has_key' => true, 'recheck_days' => 90]);

    // A count that no longer matches is refused; the right one queues the job and calls nothing yet.
    zeroBounceFake(['old@example.com' => ['valid', '365+'], 'new@example.com' => ['valid', '60'], 'bad@example.com' => ['invalid'],
        'trap@example.com' => ['spamtrap']]);
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-emails", ['emails' => 5])->assertSessionHasErrors('check');
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-emails", ['emails' => 4])->assertSessionHas('success');
    Queue::assertPushed(CheckOwnerEmails::class, 1);
    Http::assertNothingSent();
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-emails", ['emails' => 4])->assertSessionHasErrors('check');

    (new CheckOwnerEmails($this->area->id))->handle(app(EmailChecks::class), app(CurrentTenant::class));
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/validatebatch') && $r['activity_data'] === true
        && collect($r['email_batch'])->pluck('email_address')->sort()->values()->all() === ['bad@example.com', 'new@example.com', 'old@example.com', 'trap@example.com']);

    $o = $owner();
    expect($o->keptEmails())->toBe(['old@example.com', 'new@example.com'])
        ->and($o->dropped['emails'])->toBe(['gone@example.com', 'bad@example.com', 'trap@example.com'])
        ->and($o->emailCheck('new@example.com'))->toMatchArray(['status' => 'valid', 'active_in_days' => '60'])
        ->and($o->jobyEmail())->toBe('new@example.com')
        ->and(EmailChecks::status($this->area))->toMatchArray(['state' => 'done', 'checked' => 4, 'set_aside' => 2, 'error' => null]);

    // The page tags each email; nothing is left to check.
    $props = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props'];
    $emails = collect(collect($props['homes'])->firstWhere('parcel_id', $this->a->id)['detail']['emails'])->keyBy('email');
    expect($emails['new@example.com']['check'])->toMatchArray(['label' => 'Valid · used in the last 60 days', 'tone' => 'good'])
        ->and($emails['bad@example.com'])->toMatchArray(['keep' => false])->and($emails['bad@example.com']['check']['tone'])->toBe('bad')
        ->and($emails['gone@example.com']['check'])->toBeNull()
        ->and($props['emailCheck']['to_check'])->toBe(0)
        ->and(collect($props['homes'])->firstWhere('parcel_id', $this->a->id)['detail']['joby_email'])->toBe('new@example.com');

    // Saving Edit with the suggested email is not a pick; choosing another is, and it wins over the ranking.
    $url = "/target-areas/{$this->area->id}/owners/{$this->a->id}";
    $save = fn (string $joby, bool $bad = false) => $this->actingAs($this->office)->patch($url, ['first_name' => 'JANE', 'last_name' => 'DOE',
        'phones' => [['number' => '9735550101', 'type' => 'mobile', 'keep' => true]],
        'emails' => [['email' => 'old@example.com', 'keep' => true], ['email' => 'new@example.com', 'keep' => true],
            ['email' => 'bad@example.com', 'keep' => $bad], ['email' => 'trap@example.com', 'keep' => false], ['email' => 'gone@example.com', 'keep' => false]],
        'joby_phone' => '9735550101', 'joby_email' => $joby]);
    $save('new@example.com')->assertSessionHas('success');
    expect($owner()->joby_email)->toBeNull()->and($owner()->jobyEmail())->toBe('new@example.com')
        ->and($owner()->emailCheck('new@example.com'))->not->toBeNull();
    // A bad email ticked back on Edit stays kept, and a pick wins.
    $save('old@example.com', bad: true)->assertSessionHas('success');
    expect($owner()->jobyEmail())->toBe('old@example.com')->and($owner()->keptEmails())->toContain('bad@example.com');
});

test('Check emails: catch-all and unknown are only tagged; valid outranks catch-all, which outranks unknown and unchecked', function () {
    $o = ownerOf($this->a, ['emails' => ['u@example.com', 'n@example.com', 'c@example.com', 'v@example.com'], 'email_checks' => [
        'u@example.com' => ['status' => 'unknown'], 'c@example.com' => ['status' => 'catch-all'], 'v@example.com' => ['status' => 'valid', 'active_in_days' => null],
    ]]);
    expect($o->jobyEmail())->toBe('v@example.com')->and($o->keptEmails())->toHaveCount(4);
    $o->forceFill(['email_checks' => ['u@example.com' => ['status' => 'unknown'], 'c@example.com' => ['status' => 'catch-all']]]);
    expect($o->jobyEmail())->toBe('c@example.com');
    $o->forceFill(['email_checks' => ['u@example.com' => ['status' => 'abuse']]]);
    expect($o->jobyEmail())->toBe('n@example.com');
});

test('Check emails: a ZeroBounce error stops the run with a plain message, saves nothing, is never retried and never shows the key', function () {
    $this->tenant->update(['zerobounce_api_key' => 'zb_SECRET_KEY']);
    ownerOf($this->a, ['emails' => ['a@example.com']]);
    Http::fake(['api.zerobounce.net/*' => Http::response(['error' => 'Insufficient credits for api_key zb_SECRET_KEY'], 400)]);
    $job = new CheckOwnerEmails($this->area->id);
    expect($job->tries)->toBe(1);
    $job->handle(app(EmailChecks::class), app(CurrentTenant::class));
    $status = EmailChecks::status($this->area);
    expect($status['error'])->toContain('Not enough ZeroBounce credits')->not->toContain('zb_SECRET_KEY')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first()->email_checks)->toBeNull();
    Http::assertSentCount(1);
});

test('Check emails balance: read for the confirm box, never spends; no key gives a plain message; a tech is refused', function () {
    zeroBounceFake([], credits: 1234);
    $url = "/target-areas/{$this->area->id}/owners/zerobounce/balance";
    $this->actingAs($this->office)->getJson($url)->assertJson(['balance' => null, 'error' => 'No ZeroBounce API key is saved for this company.']);
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-emails", ['emails' => 1])->assertSessionHasErrors('check');
    $this->tenant->update(['zerobounce_api_key' => 'zb_SECRET_KEY']);
    $this->actingAs($this->office)->getJson($url)->assertJson(['balance' => 1234, 'error' => null]);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'validate'));
    $this->actingAs($this->tech)->getJson($url)->assertForbidden();
    $this->actingAs($this->tech)->post("/target-areas/{$this->area->id}/owners/check-emails", ['emails' => 1])->assertForbidden();
});

test('ZeroBounce key: per company, encrypted, never serialized; the env key serves only the fallback company', function () {
    $this->tenant->update(['zerobounce_api_key' => 'zb_SECRET_KEY']);
    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('zerobounce_api_key'))->not->toContain('zb_SECRET_KEY')
        ->and($this->tenant->fresh()->zerobounceKey())->toBe('zb_SECRET_KEY')
        ->and(json_encode($this->tenant->fresh()->toArray()))->not->toContain('zb_SECRET');
    config(['piu.zerobounce.key' => 'zb_ENV', 'piu.zerobounce.fallback_tenant' => 'someone-else']);
    $this->tenant->update(['zerobounce_api_key' => null]);
    expect($this->tenant->fresh()->zerobounceKey())->toBeNull();
    config(['piu.zerobounce.fallback_tenant' => $this->tenant->slug]);
    expect($this->tenant->fresh()->zerobounceKey())->toBe('zb_ENV');
});

/**
 * Tracerfy DNC + Twilio Lookup fakes. $t->dncPending says whether the DNC
 * queue is still working; $dnc lists number => [national, state, litigator];
 * $lines number => [type or null for not real, status].
 *
 * @param  array<string, array{0: bool, 1: bool, 2: bool}>  $dnc
 * @param  array<string, array{0: ?string, 1?: string}>  $lines
 */
function phoneFakes(array $dnc, array $lines, ?Closure $twilioError = null): void
{
    $t = test();
    $t->dncPending = true;
    Http::fake([
        'tracerfy.com/v2/api/dnc/scrub/' => Http::response(['dnc_queue_id' => 77, 'status' => 'pending', 'phones_to_check' => count($dnc)]),
        'tracerfy.com/v2/api/dnc/queue/77' => fn () => Http::response($t->dncPending
            ? ['id' => 77, 'pending' => true]
            : ['id' => 77, 'pending' => false, 'download_url' => 'https://files.tracerfy.example/dnc77.csv', 'phones_checked' => count($dnc)]),
        'files.tracerfy.example/*' => function () use ($dnc) {
            $csv = "phone,label,national_dnc,state_dnc,state_dnc_list,litigator,is_clean\n";
            foreach ($dnc as $n => [$national, $state, $lit]) {
                $n = (string) $n;
                $csv .= "({$n[0]}{$n[1]}{$n[2]}) ".substr($n, 3, 3).'-'.substr($n, 6).',,'.($national ? 'True' : 'False').','.($state ? 'True' : 'False')
                    .','.($state ? 'NJ' : '').','.($lit ? 'True' : 'False').','.(! ($national || $state || $lit) ? 'True' : 'False')."\n";
            }

            return Http::response($csv);
        },
        'lookups.twilio.com/v2/PhoneNumbers/*' => function (Request $r) use ($lines, $twilioError) {
            $n = substr(urldecode((string) parse_url($r->url(), PHP_URL_PATH)), -10);
            if ($twilioError !== null && ($err = $twilioError($n, $r['Fields'])) !== null) {
                return $err;
            }
            // [line type, line status, caller name, caller type, reassigned answer]
            [$type, $status, $cnam, $ctype, $reassigned] = $lines[$n] + [null, 'active', null, null, 'no'];
            if ($type === null) {
                return Http::response(['phone_number' => '+1'.$n, 'valid' => false, 'line_type_intelligence' => null]);
            }

            return Http::response(match ($r['Fields']) {
                'line_status' => ['phone_number' => '+1'.$n, 'valid' => true, 'line_status' => ['status' => ucfirst($status), 'error_code' => null]],
                'caller_name' => ['phone_number' => '+1'.$n, 'valid' => true, 'caller_name' => ['caller_name' => $cnam, 'caller_type' => $ctype, 'error_code' => null]],
                'reassigned_number' => ['phone_number' => '+1'.$n, 'valid' => true, 'reassigned_number' => ['last_verified_date' => $r['LastVerifiedDate'],
                    'is_number_reassigned' => $reassigned, 'error_code' => $reassigned === null ? 60607 : null]],
                default => ['phone_number' => '+1'.$n, 'valid' => true, 'line_type_intelligence' => ['type' => $type, 'carrier_name' => 'Verizon Wireless', 'error_code' => null]],
            });
        },
    ]);
}

function checkPhonesJob(): ?int
{
    return app(PhoneChecks::class)->step(test()->area->fresh());
}

test('Check phones: DNC first, then Twilio line type on clean numbers and line status on mobiles only; Joby gets the best callable number', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    // a: a disconnected mobile (primary), a landline, a DNC mobile the office picked for Joby, a dropped number.
    ownerOf($this->a, ['primary_phone' => '9735550101', 'phones' => [
        ['number' => '9735550101', 'type' => 'Mobile'], ['number' => '9735550102', 'type' => 'Landline'],
        ['number' => '9735550103', 'type' => 'Mobile'], ['number' => '9735550109', 'type' => 'Mobile'],
    ], 'dropped' => ['phones' => ['9735550109'], 'emails' => []], 'joby_phone' => '9735550103']);
    // b: an app number, a number that isn't real, an active mobile, and one checked 10 days ago (skipped).
    ownerOf($this->b, ['primary_phone' => '9735550104', 'phones' => [
        ['number' => '9735550104', 'type' => 'Landline'], ['number' => '9735550105', 'type' => 'Landline'],
        ['number' => '9735550106', 'type' => 'Landline'], ['number' => '9735550107', 'type' => 'Mobile'],
    ], 'phone_checks' => ['9735550107' => [
        'dnc' => ['clean' => true, 'checked_at' => now()->subDays(10)->toIso8601String()],
        'line' => ['valid' => true, 'type' => 'landline', 'checked_at' => now()->subDays(10)->toIso8601String()],
    ]]]);
    $owner = fn (Parcel $p) => HomeOwner::withoutGlobalScopes()->where('parcel_id', $p->id)->first();

    $props = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props'];
    // 9735550107 was checked before caller name existed, so it needs only that.
    expect($props['phoneCheck'])->toMatchArray(['to_check' => 7, 'dnc' => 6, 'line' => 6, 'name' => 7, 'reassigned' => 0, 'reassigned_on' => false,
        'has_tracerfy' => true, 'has_twilio' => true, 'running' => false]);

    phoneFakes(
        ['9735550101' => [false, false, false], '9735550102' => [false, false, false], '9735550103' => [true, true, false],
            '9735550104' => [false, false, false], '9735550105' => [false, false, false], '9735550106' => [false, false, false]],
        ['9735550101' => ['mobile', 'inactive'], '9735550102' => ['landline'], '9735550104' => ['nonFixedVoip'],
            '9735550105' => [null], '9735550106' => ['mobile', 'active'], '9735550107' => ['landline']],
    );
    $url = "/target-areas/{$this->area->id}/owners/check-phones";
    $this->actingAs($this->office)->post($url, ['phones' => 6])->assertSessionHasErrors('phones');
    $this->actingAs($this->office)->post($url, ['phones' => 7])->assertSessionHas('success');
    Queue::assertPushed(CheckOwnerPhones::class, 1);
    Http::assertNothingSent();
    $this->actingAs($this->office)->post($url, ['phones' => 7])->assertSessionHasErrors('phones'); // already running

    // Step 1: the DNC list goes to Tracerfy once, with only the kept numbers not checked recently.
    expect(checkPhonesJob())->toBe(60);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/api/dnc/scrub/') && $r->hasHeader('Authorization', 'Bearer tf_SECRET_KEY')
        && $r['phones'] === ['9735550101', '9735550102', '9735550103', '9735550104', '9735550105', '9735550106']);

    // Still working: look again later, send nothing new.
    expect(checkPhonesJob())->toBe(60);
    Http::assertSentCount(2);
    expect(PhoneChecks::status($this->area))->toMatchArray(['state' => 'dnc', 'dnc_sent' => 6]);

    // Done: results saved, then Twilio for the 5 clean numbers, line status for the 2 mobiles, caller name on the ones that work.
    $this->dncPending = false;
    expect(checkPhonesJob())->toBeNull();
    $twilio = Http::recorded(fn (Request $r) => str_contains($r->url(), 'lookups.twilio.com'));
    $calls = $twilio->map(fn ($x) => substr(urldecode((string) parse_url($x[0]->url(), PHP_URL_PATH)), -10).':'.$x[0]['Fields'])->values()->all();
    expect($calls)->toBe([
        '9735550101:line_type_intelligence', '9735550101:line_status', '9735550102:line_type_intelligence', '9735550102:caller_name',
        '9735550104:line_type_intelligence', '9735550104:caller_name', '9735550105:line_type_intelligence',
        '9735550106:line_type_intelligence', '9735550106:line_status', '9735550106:caller_name', '9735550107:caller_name',
    ])->and($twilio->every(fn ($x) => $x[0]->hasHeader('Authorization', 'Basic '.base64_encode('SK_TEST:tw_SECRET_VALUE'))))->toBeTrue();
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '9735550103') && str_contains($r->url(), 'twilio'));

    $a = $owner($this->a);
    $b = $owner($this->b);
    expect($a->isDoNotCall('9735550103'))->toBeTrue()
        ->and($a->phoneCheck('9735550103')['dnc'])->toMatchArray(['national' => true, 'state' => true, 'states' => 'NJ', 'litigator' => false, 'clean' => false])
        ->and($a->dropped['phones'])->toBe(['9735550109', '9735550101'])           // disconnected mobile set aside
        ->and($a->jobyPhone())->toBe('9735550102')                                // DNC pick ignored; the landline is left
        ->and($a->jobyPhone2())->toBeNull()
        ->and($b->dropped['phones'])->toBe(['9735550105'])                        // not a real number
        ->and($b->phoneCheck('9735550106'))->toMatchArray(['line' => ['valid' => true, 'type' => 'mobile', 'carrier' => 'Verizon Wireless', 'checked_at' => now()->toIso8601String()]])
        ->and($b->jobyPhone())->toBe('9735550106')                                // active mobile first
        ->and($b->jobyPhone2())->toBe('9735550107')                               // then the landline, before the app number
        ->and(PhoneChecks::status($this->area))->toMatchArray(['state' => 'done', 'dnc_checked' => 6, 'do_not_call' => 1,
            'lines_checked' => 5, 'statuses_checked' => 2, 'names_checked' => 4, 'reassigned_checked' => 0, 'set_aside' => 2, 'error' => null]);

    // The page shows the tags, keeps the DNC number off Joby, and offers nothing more to check.
    $props = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props'];
    $phones = collect($props['homes'])->firstWhere('parcel_id', $this->a->id)['detail']['phones'];
    expect(collect($phones)->firstWhere('number', '9735550103'))->toMatchArray(['do_not_call' => true, 'tags' => [['label' => 'Do not call: national list, state list (NJ)', 'tone' => 'bad']]])
        ->and(collect($phones)->firstWhere('number', '9735550101')['tags'])->toBe([['label' => 'Not on DNC', 'tone' => 'good'],
            ['label' => 'Mobile · Verizon Wireless', 'tone' => 'good'], ['label' => 'Disconnected', 'tone' => 'bad']])
        ->and($props['phoneCheck']['to_check'])->toBe(0);

    // After 31 days DNC is due again for every kept number (a number can come off the list); line type lasts 90 days,
    // so only the DNC number, never looked up, would get one, and only if it comes back clean.
    CarbonImmutable::setTestNow(now()->addDays(32));
    $plan = app(PhoneChecks::class)->plan($this->area->fresh());
    expect($plan['dnc'])->toBe(5)->and($plan['line'])->toBe(1)->and($plan['name'])->toBe(1)->and($plan['count'])->toBe(5);
});

test('Check phones: caller name is compared with the owners; someone else\'s name moves a number down, a match moves it up', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    // Tracerfy's primary is an active mobile under someone else's name; a second mobile matches; a landline matches the second owner.
    ownerOf($this->a, ['first_name' => 'JOHNATHAN', 'last_name' => 'WILLIAMSON', 'second_first_name' => 'Mary', 'second_last_name' => 'Okafor',
        'primary_phone' => '9735550201', 'phones' => [
            ['number' => '9735550201', 'type' => 'Mobile'], ['number' => '9735550202', 'type' => 'Mobile'],
            ['number' => '9735550203', 'type' => 'Landline'], ['number' => '9735550204', 'type' => 'Landline'],
            ['number' => '9735550205', 'type' => 'Landline'],
        ]]);
    phoneFakes(
        array_fill_keys(['9735550201', '9735550202', '9735550203', '9735550204', '9735550205'], [false, false, false]),
        ['9735550201' => ['mobile', 'active', 'GARCIA MARIA', 'CONSUMER'],
            '9735550202' => ['mobile', 'active', 'WILLIAMSON JOHN'],       // cut at 15 characters
            '9735550203' => ['landline', null, 'OKAFOR,M'],                // second owner, first initial
            '9735550204' => ['landline', null, 'WIRELESS CALLER'],         // not a name
            '9735550205' => ['landline', null, 'ACME PLUMBING', 'BUSINESS']],
    );
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-phones", ['phones' => 5])->assertSessionHas('success');
    $this->dncPending = false;
    expect(checkPhonesJob())->toBe(60)->and(checkPhonesJob())->toBeNull();

    $a = HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    expect($a->phoneCheck('9735550201')['name'])->toMatchArray(['name' => 'GARCIA MARIA', 'type' => 'consumer'])
        ->and($a->callerNameMatch('9735550201'))->toBe('other')
        ->and($a->callerNameMatch('9735550202'))->toBe('full')
        ->and($a->callerNameMatch('9735550203'))->toBe('full')
        ->and($a->callerNameMatch('9735550204'))->toBeNull()
        ->and($a->callerNameMatch('9735550205'))->toBe('other')
        ->and($a->dropped['phones'] ?? [])->toBe([])                       // a name never sets a number aside
        ->and($a->jobyPhone())->toBe('9735550202')                         // the matching mobile beats the primary
        ->and($a->jobyPhone2())->toBe('9735550203');                       // then the matching landline

    // Someone else's number stays tickable and can still be picked for Joby by hand.
    $a->update(['joby_phone' => '9735550201']);
    expect($a->fresh()->jobyPhone())->toBe('9735550201');

    $props = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props'];
    $phones = collect(collect($props['homes'])->firstWhere('parcel_id', $this->a->id)['detail']['phones']);
    expect(collect($phones->firstWhere('number', '9735550201')['tags'])->pluck('label')->all())
        ->toBe(['Not on DNC', 'Mobile · Verizon Wireless', 'Active', 'Name on line: Garcia Maria'])
        ->and(collect($phones->firstWhere('number', '9735550203')['tags'])->pluck('label')->last())->toBe('Name matches')
        ->and(collect($phones->firstWhere('number', '9735550204')['tags'])->pluck('label')->last())->toBe('Caller name: Wireless Caller')
        ->and(collect($phones->firstWhere('number', '9735550205')['tags'])->pluck('label')->all())->toContain('Business line');
});

test('caller name matching: last name, truncation, initials, places and odd spellings', function () {
    $owners = [['John', "O'Brien"], ['', '']];
    expect(HomeOwner::nameMatch('OBRIEN JOHN', $owners))->toBe('full')
        ->and(HomeOwner::nameMatch('OBRIEN KATHLEEN', $owners))->toBe('last')
        ->and(HomeOwner::nameMatch('SMITH JOHN', $owners))->toBe('other')
        ->and(HomeOwner::nameMatch('NEWARK NJ', $owners))->toBeNull()
        ->and(HomeOwner::nameMatch('CELL PHONE NJ', $owners))->toBeNull()
        ->and(HomeOwner::nameMatch('VAN DYKE PETER', [['Peter', 'Van Dyke']]))->toBe('full')
        ->and(HomeOwner::nameMatch('VANDYKE P', [['Peter', 'Van Dyke']]))->toBe('full')
        ->and(HomeOwner::nameMatch('RODRIGUEZ JOSE', [['José', 'Rodríguez']]))->toBe('full')
        ->and(HomeOwner::nameMatch('MACDONALD-SMITH', [['Ann', 'MacDonald-Smith']]))->toBe('last')
        ->and(HomeOwner::nameMatch('CHRISTODOULOPOU', [['Nick', 'Christodoulopoulos']]))->toBe('last');
});

test('Check phones: reassigned number runs only when turned on, on traces 31+ days old, from the trace date; a yes sets the number aside', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    $traced = now()->subDays(40);
    ownerOf($this->a, ['traced_at' => $traced, 'primary_phone' => '9735550301', 'phones' => [
        ['number' => '9735550301', 'type' => 'Mobile'], ['number' => '9735550302', 'type' => 'Landline'],
    ]]);
    ownerOf($this->b, ['traced_at' => now()->subDays(5), 'phones' => [['number' => '9735550303', 'type' => 'Landline']]]);
    phoneFakes(
        array_fill_keys(['9735550301', '9735550302', '9735550303'], [false, false, false]),
        ['9735550301' => ['mobile', 'active', null, null, 'yes'], '9735550302' => ['landline', null, null, null, 'no'],
            '9735550303' => ['landline', null, null, null, 'no']],
    );
    $page = fn () => $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props']['phoneCheck'];

    // Off until Twilio approves it: no reassigned lookups.
    expect($page())->toMatchArray(['reassigned' => 0, 'reassigned_on' => false]);
    $this->tenant->update(['twilio_reassigned' => true]);
    expect($page())->toMatchArray(['to_check' => 3, 'reassigned' => 2, 'reassigned_on' => true]);   // b's trace is too new

    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-phones", ['phones' => 3])->assertSessionHas('success');
    $this->dncPending = false;
    expect(checkPhonesJob())->toBe(60)->and(checkPhonesJob())->toBeNull();

    $reassigned = Http::recorded(fn (Request $r) => str_contains($r->url(), 'twilio') && $r['Fields'] === 'reassigned_number');
    expect($reassigned->map(fn ($x) => substr(urldecode((string) parse_url($x[0]->url(), PHP_URL_PATH)), -10).':'.$x[0]['LastVerifiedDate'])->values()->all())
        ->toBe(['9735550301:'.$traced->format('Ymd'), '9735550302:'.$traced->format('Ymd')]);
    $a = HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first();
    expect($a->dropped['phones'])->toBe(['9735550301'])
        ->and($a->phoneCheck('9735550302')['reassigned'])->toMatchArray(['answer' => 'no', 'since' => $traced->toDateString()])
        ->and($a->jobyPhone())->toBe('9735550302')
        ->and(PhoneChecks::status($this->area))->toMatchArray(['reassigned_checked' => 2, 'reassigned_error' => null, 'set_aside' => 1]);
    $tags = collect(collect($this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->viewData('page')['props']['homes'])
        ->firstWhere('parcel_id', $this->a->id)['detail']['phones'])->firstWhere('number', '9735550301')['tags'];
    expect(collect($tags)->pluck('label')->last())->toBe('Reassigned since '.$traced->format('M j, Y'));

    // Within 31 days nothing is asked again.
    CarbonImmutable::setTestNow(now()->addDays(20));
    expect(app(PhoneChecks::class)->plan($this->area->fresh())['reassigned'])->toBe(0);
});

test('Check phones: if Twilio has not approved reassigned number, the run keeps going without it and says why', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE', 'twilio_reassigned' => true]);
    ownerOf($this->a, ['traced_at' => now()->subDays(40), 'phones' => [
        ['number' => '9735550401', 'type' => 'Landline'], ['number' => '9735550402', 'type' => 'Landline'],
    ]]);
    phoneFakes(
        array_fill_keys(['9735550401', '9735550402'], [false, false, false]),
        ['9735550401' => ['landline', null, 'SMITH JOHN', null, null], '9735550402' => ['landline', null, 'SMITH JOHN', null, null]],
    );
    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/owners/check-phones", ['phones' => 2])->assertSessionHas('success');
    $this->dncPending = false;
    expect(checkPhonesJob())->toBe(60)->and(checkPhonesJob())->toBeNull();

    // One failed reassigned lookup, never a second; caller names still saved; nothing set aside.
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'twilio') && $r['Fields'] === 'reassigned_number'))->toHaveCount(1)
        ->and(Http::recorded(fn (Request $r) => str_contains($r->url(), 'twilio') && $r['Fields'] === 'caller_name'))->toHaveCount(2);
    $s = PhoneChecks::status($this->area);
    expect($s['error'])->toBeNull()->and($s['names_checked'])->toBe(2)->and($s['reassigned_checked'])->toBe(0)
        ->and($s['reassigned_error'])->toContain('may not have approved Reassigned Number');
});

test('Check phones: the DNC note and Joby lead never carry a do-not-call number', function () {
    $o = ownerOf($this->a, ['phones' => [['number' => '9735550101', 'type' => 'Mobile'], ['number' => '9735550102', 'type' => 'Mobile'],
        ['number' => '9735550103', 'type' => 'Landline']],
        'phone_checks' => ['9735550101' => ['dnc' => ['clean' => false, 'litigator' => true, 'checked_at' => now()->toIso8601String()]]],
        'joby_phone' => '9735550101', 'joby_phone_2' => '9735550101']);
    expect($o->jobyPhone())->toBe('9735550102')->and($o->jobyPhone2())->toBe('9735550103');
});

test('Check phones: a Tracerfy error stops the run before Twilio, is never retried and never shows the key', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    ownerOf($this->a);
    Http::fake(['tracerfy.com/*' => Http::response(['detail' => 'Insufficient credits for tf_SECRET_KEY_LONG_ENOUGH_TO_HIDE'], 402)]);
    app(PhoneChecks::class)->start($this->area, 1);

    expect(checkPhonesJob())->toBeNull();
    Http::assertSentCount(1);
    $s = PhoneChecks::status($this->area);
    expect($s['state'])->toBe('done')->and($s['error'])->toContain('Not enough Tracerfy credits')->not->toContain('tf_SECRET_KEY')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first()->phone_checks)->toBeNull();
    expect(checkPhonesJob())->toBeNull();
    Http::assertSentCount(1);
});

test('Check phones: a run that died while sending the DNC list never sends it again', function () {
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    ownerOf($this->a);
    Http::fake();
    $this->area->forceFill(['phone_check' => ['state' => 'sending', 'count' => 1, 'at' => now()->toIso8601String()]])->save();

    expect(checkPhonesJob())->toBeNull();
    Http::assertNothingSent();
    expect(PhoneChecks::status($this->area)['error'])->toContain('may have been sent');
});

test('Check phones: a Twilio error keeps what was saved, stops, and never shows the secret', function () {
    Queue::fake();
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY', 'twilio_api_key' => 'SK_TEST', 'twilio_api_secret' => 'tw_SECRET_VALUE']);
    ownerOf($this->a, ['phones' => [['number' => '9735550101', 'type' => 'Landline'], ['number' => '9735550102', 'type' => 'Landline']]]);
    ownerOf($this->b, ['phones' => [['number' => '9735550103', 'type' => 'Landline']]]);
    phoneFakes(['9735550101' => [false, false, false], '9735550102' => [false, false, false], '9735550103' => [false, false, false]],
        ['9735550101' => ['landline'], '9735550103' => ['landline']],
        fn (string $n) => $n === '9735550102' ? Http::response(['message' => 'Authenticate tw_SECRET_VALUE_THAT_IS_LONG', 'status' => 401], 401) : null);
    $this->dncPending = false;
    app(PhoneChecks::class)->start($this->area, 3);

    checkPhonesJob();
    checkPhonesJob();
    $s = PhoneChecks::status($this->area);
    expect($s['error'])->toContain('Twilio did not accept the API key and secret')->not->toContain('tw_SECRET')
        ->and($s['lines_checked'])->toBe(1)
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->a->id)->first()->phoneCheck('9735550101')['line']['type'])->toBe('landline')
        ->and(HomeOwner::withoutGlobalScopes()->where('parcel_id', $this->b->id)->first()->phoneCheck('9735550103'))->toMatchArray(['dnc' => ['national' => false, 'state' => false, 'states' => null, 'litigator' => false, 'clean' => true, 'checked_at' => now()->toIso8601String()]]);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '9735550103') && str_contains($r->url(), 'twilio'));

    // A new press checks only what's left (102 and 103's line type); DNC is not sent again.
    expect(app(PhoneChecks::class)->plan($this->area->fresh()))->toMatchArray(['count' => 2, 'dnc' => 0, 'line' => 2]);
});

test('Check phones: needs both keys; the Twilio fallback env key is for one company only', function () {
    ownerOf($this->a);
    expect(fn () => app(PhoneChecks::class)->start($this->area, 1))->toThrow(InvalidArgumentException::class, 'No Tracerfy API key');
    $this->tenant->update(['tracerfy_api_key' => 'tf_SECRET_KEY']);
    expect(fn () => app(PhoneChecks::class)->start($this->area, 1))->toThrow(InvalidArgumentException::class, 'No Twilio API key');

    config(['piu.phone_checks.twilio_key' => 'SK_ENV', 'piu.phone_checks.twilio_secret' => 'env_secret', 'piu.phone_checks.fallback_tenant' => 'someone-else']);
    expect($this->tenant->fresh()->twilioCredentials())->toBeNull();
    config(['piu.phone_checks.fallback_tenant' => $this->tenant->slug]);
    expect($this->tenant->fresh()->twilioCredentials())->toBe(['SK_ENV', 'env_secret'])
        ->and($this->tenant->fresh()->toArray())->not->toHaveKey('twilio_api_secret');
});

test('Check phones: the DNC file is read whatever way Tracerfy writes yes and no', function () {
    $r = PhoneChecks::parseDnc("\u{FEFF}phone,label,national_dnc,state_dnc,state_dnc_list,litigator,is_clean\n"
        ."9735550101,,1,0,,0,0\n+1 (973) 555-0102,x,no,no,,no,yes\n973.555.0103,,,,,y,\nbad,,,,,,\n9735550104,,false,false,,false,true\n");
    expect(array_map('strval', array_keys($r)))->toBe(['9735550101', '9735550102', '9735550103', '9735550104'])
        ->and($r['9735550101']['clean'])->toBeFalse()->and($r['9735550101']['national'])->toBeTrue()
        ->and($r['9735550102']['clean'])->toBeTrue()
        ->and($r['9735550103'])->toMatchArray(['litigator' => true, 'clean' => false])
        ->and($r['9735550104']['clean'])->toBeTrue();
});

test('owner lives at a home whose post office town and ZIP differ from the parcel (Buckingham home, Doylestown mail)', function () {
    $home = new Parcel(['site_address' => '2145 BURNT HOUSE HILL RD', 'site_zip' => '18912', 'state' => 'PA', 'municipality' => 'BUCKINGHAM']);
    $owner = fn (array $a) => new HomeOwner($a + ['mail_city' => 'Doylestown', 'mail_state' => 'PA']);

    expect($owner(['mail_address' => '2145 Burnt House Hill Road', 'mail_zip' => '18902-1234'])->livesAt($home))->toBeTrue()
        ->and($owner(['mail_address' => '2145 Burnt House Hill Rd', 'mail_zip' => '18902'])->livesAt($home))->toBeTrue()
        // Not the same home: another house number, another street, or a ZIP in another postal area or state.
        ->and($owner(['mail_address' => '2147 Burnt House Hill Rd', 'mail_zip' => '18902'])->livesAt($home))->toBeFalse()
        ->and($owner(['mail_address' => '2145 Burnt Mill Rd', 'mail_zip' => '18902'])->livesAt($home))->toBeFalse()
        ->and($owner(['mail_address' => '2145 Burnt House Hill Rd', 'mail_zip' => '08540'])->livesAt($home))->toBeFalse()
        ->and($owner(['mail_address' => '2145 Burnt House Hill Rd', 'mail_zip' => '18902', 'mail_state' => 'NJ'])->livesAt($home))->toBeFalse()
        ->and($owner(['mail_address' => 'PO Box 2145', 'mail_zip' => '18902'])->livesAt($home))->toBeFalse()
        ->and($owner(['mail_address' => '2145 Burnt House Hill Rd', 'mail_zip' => null])->livesAt($home))->toBeFalse();

    // The street must match in full when the ZIP differs (the start alone isn't enough).
    $merry = new Parcel(['site_address' => '102 MERRYMET FARM DR', 'site_zip' => '19348', 'state' => 'PA']);
    expect((new HomeOwner(['mail_address' => '102 Merry Met Dr', 'mail_zip' => '19390']))->livesAt($merry))->toBeFalse()
        ->and((new HomeOwner(['mail_address' => '102 Merry Met Dr', 'mail_zip' => '19348']))->livesAt($merry))->toBeTrue();

    expect(HomeOwner::streetName('102 N. Main Street Apt 2'))->toBe('MAIN')
        ->and(HomeOwner::streetName('100 Deer Creek Xing'))->toBe(HomeOwner::streetName('100 DEER CREEK CROSSING'))
        ->and(HomeOwner::streetName('5 Main'))->toBe('MAIN')
        ->and(HomeOwner::streetName('PO BOX 12'))->toBe('');
});

test('the Owner names page shows owner-occupied when the mailing ZIP is the post office town\'s', function () {
    $this->a->refresh();
    $zip = (string) $this->a->site_zip;
    $other = substr($zip, 0, 3).(substr($zip, 3, 2) === '99' ? '98' : '99');
    ownerOf($this->a, ['review_status' => HomeOwner::PENDING, 'mail_address' => '14 North Main Street', 'mail_zip' => $other, 'mail_state' => $this->a->state]);

    $page = $this->actingAs($this->office)->get("/target-areas/{$this->area->id}/owners")->assertOk()->viewData('page');
    expect(collect($page['props']['homes'])->keyBy('parcel_id')[$this->a->id]['owner_occupied'])->toBeTrue();
});
