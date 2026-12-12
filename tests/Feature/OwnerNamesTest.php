<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\SuppressionReason;
use App\Jobs\CheckJobyNames;
use App\Jobs\PushNeighborsToJoby;
use App\Jobs\SendPostcard;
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
use App\Models\User;
use App\Owners\NameCheck;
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
        'traced_at' => now(),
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
        ->assertRedirect()->assertSessionHas('success', 'Owner names saved for 2 of 4 homes (1 had no name, 1 not in this area).');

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
                ? Http::response(['data' => ['id' => 'lead_new_'.Str::random(4), 'client_id' => 'cli_new']])
                : Http::response(['error' => ['message' => 'Key joby_live_SECRET lacks leads:create']], $createStatus);
        }
        if ($r->method() === 'PATCH' && str_contains($r->url(), '/v1/clients/cli_new')) {
            return Http::response(['data' => ['id' => 'cli_new', 'custom_fields' => $r['custom_fields']]]);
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
        && ! isset($r['custom_fields']) && str_contains($r['notes_internal'], 'Original customer: Pat Origin, 12 N Main St, Job 1001. Product: Sump Pump Install.'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/v1/clients/cli_new') && $r['custom_fields'] === [
        'client_neighbor_mailer' => $mailing->name, 'client_mailer_tech' => 'Mike Tech', 'client_mailer_customer' => 'Pat Origin, 12 N Main St, Job 1001',
        'client_mailer_date' => '2026-12-01', 'client_mailer_product' => 'Sump Pump Install',
    ]);
    Http::assertSentCount(3); // one read of the original job, one lead, its client's fields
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

test('Add to Joby: a key that cannot update clients still adds the leads, says the fields were not saved, and tries the fields only once', function () {
    ownerOf($this->a);
    ownerOf($this->b);
    Http::fake(function (Request $r) {
        if ($r->method() === 'POST') {
            return Http::response(['data' => ['id' => 'lead_'.Str::random(5), 'client_id' => 'cli_'.Str::random(5)]]);
        }

        return Http::response(['error' => ['message' => 'Key joby_live_SECRET lacks clients:update']], 403);
    });

    $s = app(NeighborPush::class)->run(sentMailing([$this->a, $this->b]));

    expect($s['added'])->toBe(2)
        ->and($s['error'])->toBeNull()
        ->and($s['fields_error'])->toContain('client fields were not saved')->toContain('HTTP 403')->not->toContain('joby_live_SECRET');
    Http::assertSentCount(3); // two leads, one refused client update
});
