<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\SuppressionReason;
use App\Jobs\SendMailing;
use App\Jobs\SendPostcard;
use App\Lob\LobClient;
use App\Mailing\Eligibility;
use App\Mailing\MailingPlanner;
use App\Models\Brand;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\PostcardDesign;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Suppression\SuppressionList;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    config(['piu.lob.key' => 'live_secret_key_123']);
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']));
    $this->tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);

    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000, 'municipality' => 'PARSIPPANY-TROY HILLS TWP'];
    $this->seedHome = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->a = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    $this->b = makeParcel(40.8608, -74.42, ['site_address' => '16 N MAIN ST'] + $attrs);
    $this->c = makeParcel(40.8612, -74.42, ['site_address' => '18 N MAIN ST'] + $attrs);
    DB::table('parcels')->update(['site_zip' => '07054']);

    $this->area = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, app(SeedResolver::class)->seed($this->seedHome), 'Heritage Hills');
    app(Approval::class)->approve($this->office, $this->area);
    $this->area->refresh();

    $this->design = PostcardDesign::withoutGlobalScopes()->create([
        'tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'name' => 'Wet basement 6x9', 'size' => '6x9',
        'front' => 'tmpl_front12345678', 'back' => 'tmpl_back123456789',
    ]);
});

function lobFake(string $deliverability = 'deliverable', int $postcardStatus = 200): void
{
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response([
            'deliverability' => $deliverability, 'primary_line' => '14 N MAIN ST', 'secondary_line' => '',
            'components' => ['city' => 'PARSIPPANY', 'state' => 'NJ', 'zip_code' => '07054', 'zip_code_plus_4' => '1234'],
        ]),
        'api.lob.com/v1/postcards' => $postcardStatus === 200
            ? fn () => Http::response(['id' => 'psc_'.Str::random(12), 'expected_delivery_date' => '2026-12-05', 'url' => 'https://lob.example/proof.pdf'])
            : Http::response(['error' => ['message' => 'front template not found for live_secret_key_123', 'status_code' => $postcardStatus]], $postcardStatus),
    ]);
}

test('a mailing books the eligible homes, is named -S1, and shows its cost first', function () {
    Queue::fake();
    app(SuppressionList::class)->addParcel($this->tech, $this->tenant->id, $this->c, SuppressionReason::DoNotMail);
    $date = CarbonImmutable::parse('2026-12-10');

    $estimate = app(MailingPlanner::class)->estimate($this->area, $this->design, $date);
    expect($estimate)->toMatchArray(['homes' => 2, 'price_per_card' => 1.03, 'postcards' => 2.06, 'verification_max' => 0.1, 'total_max' => 2.16])
        ->and($estimate['blocked']['suppressed'])->toBe(1);

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, $date);

    expect($mailing->name)->toBe('HERITAGEHILLS-MORRIS-2612-01-S1')
        ->and($mailing->status)->toBe(MailingStatus::Scheduled)
        ->and($mailing->test_mode)->toBeFalse()
        ->and($mailing->size->value)->toBe('6x9')
        ->and(MailingRecipient::where('mailing_id', $mailing->id)->pluck('parcel_id')->sort()->values()->all())
        ->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all());
    Queue::assertNotPushed(SendMailing::class); // future date: held until then

    // Booked: the same homes can't go into a second mailing within 90 days.
    expect(fn () => app(MailingPlanner::class)->create($this->office, $this->area, $this->design, $date->addDays(5)))
        ->toThrow(InvalidArgumentException::class, 'No homes in this area can be mailed');
});

test('only Office mails, only approved areas, only the brand\'s active designs, only within 60 days', function () {
    Queue::fake();
    $planner = app(MailingPlanner::class);
    $date = CarbonImmutable::parse('2026-12-10');

    expect(fn () => $planner->create($this->tech, $this->area, $this->design, $date))->toThrow(AuthorizationException::class)
        ->and(fn () => $planner->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2026-11-30')))->toThrow(InvalidArgumentException::class, 'from today')
        ->and(fn () => $planner->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2027-03-01')))->toThrow(InvalidArgumentException::class, '60 days');

    $this->design->update(['active' => false]);
    expect(fn () => $planner->create($this->office, $this->area, $this->design, $date))->toThrow(InvalidArgumentException::class, 'active design');

    $this->design->update(['active' => true]);
    config(['piu.lob.key' => null]);
    expect(fn () => $planner->create($this->office, $this->area, $this->design, $date))->toThrow(InvalidArgumentException::class, 'LOB_API_KEY');

    $draft = app(TargetAreaBuilder::class)->create($this->tech, $this->brand, app(SeedResolver::class)->seed($this->seedHome));
    config(['piu.lob.key' => 'live_x']);
    expect(fn () => $planner->create($this->office, $draft, $this->design, $date))->toThrow(AuthorizationException::class);
});

test('mailing today goes to Lob at once: verified address, Current Resident, idempotency key; mailing ends Sent', function () {
    lobFake();

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::today(config('piu.timezone')));

    $mailing->refresh();
    $r = MailingRecipient::where('mailing_id', $mailing->id)->where('parcel_id', $this->a->id)->first();
    expect($mailing->status)->toBe(MailingStatus::Sent)
        ->and($mailing->dispatched_at)->not->toBeNull()
        ->and(MailingRecipient::where('mailing_id', $mailing->id)->where('status', 'submitted')->count())->toBe(3)
        ->and($r->lob_postcard_id)->toStartWith('psc_')
        ->and($r->postal_city)->toBe('PARSIPPANY')
        ->and($r->zip_plus4)->toBe('1234')
        ->and($r->expected_delivery_date->toDateString())->toBe('2026-12-05');

    Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/postcards')
        && $req['to']['name'] === 'Current Resident' && $req['to']['address_city'] === 'PARSIPPANY' && $req['to']['address_zip'] === '07054-1234'
        && $req['size'] === '6x9' && $req['mail_type'] === 'usps_first_class' && $req['use_type'] === 'marketing'
        && $req['front'] === 'tmpl_front12345678' && str_starts_with($req->header('Idempotency-Key')[0], 'piu-recipient-')
        && $req->header('Authorization')[0] === 'Basic '.base64_encode('live_secret_key_123:'));
});

test('undeliverable homes are not mailed and do not count toward the 90-day cap', function () {
    lobFake('undeliverable');

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::today(config('piu.timezone')));

    expect(MailingRecipient::where('mailing_id', $mailing->id)->pluck('status')->unique()->all())->toBe(['undeliverable'])
        ->and($mailing->fresh()->status)->toBe(MailingStatus::Sent);
    Http::assertNotSent(fn (Request $req) => str_ends_with($req->url(), '/postcards'));
    expect(app(Eligibility::class)->forArea($this->area->fresh())[$this->a->id]['status'])->toBe('eligible');
});

test('homes with no delivery to the door (PO Box-only ZIP) are held, not mailed, and do not count toward the cap', function () {
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response([
            'deliverability' => 'deliverable', 'primary_line' => '14 N MAIN ST', 'secondary_line' => '',
            'components' => ['city' => 'BUCKINGHAM', 'state' => 'PA', 'zip_code' => '18912', 'zip_code_plus_4' => '', 'zip_code_type' => 'po_box',
                'record_type' => 'street', 'carrier_route_type' => 'po_box'],
        ]),
        'api.lob.com/v1/postcards' => fn () => Http::response(['id' => 'psc_'.Str::random(12), 'expected_delivery_date' => '2026-12-05']),
    ]);

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::today(config('piu.timezone')));

    $r = MailingRecipient::where('mailing_id', $mailing->id)->where('parcel_id', $this->a->id)->first();
    expect($r->status)->toBe(MailingRecipient::NO_DOOR)
        ->and($r->zip_code_type)->toBe('po_box')
        ->and($r->carrier_route_type)->toBe('po_box')
        ->and($r->error)->toContain('no delivery to the door')
        ->and($mailing->fresh()->status)->toBe(MailingStatus::Sent);
    Http::assertNotSent(fn (Request $req) => str_ends_with($req->url(), '/postcards'));
    expect(app(Eligibility::class)->forArea($this->area->fresh())[$this->a->id]['status'])->toBe('eligible');

    // The mailing page counts them on their own.
    $page = $this->actingAs($this->office)->get("/mailings/{$mailing->id}")->assertOk()->viewData('page');
    expect($page['props']['counts']['no_door_delivery'] ?? null)->toBe(MailingRecipient::where('mailing_id', $mailing->id)->count());
});

test('door delivery: a standard ZIP with street delivery is mailed, and each test is enough alone to hold', function () {
    $ok = ['zip_code_type' => 'standard', 'record_type' => 'street', 'carrier_route_type' => 'city_delivery'];
    expect(MailingRecipient::noDoorDelivery($ok))->toBeFalse()
        ->and(MailingRecipient::noDoorDelivery([]))->toBeFalse()
        ->and(MailingRecipient::noDoorDelivery(['zip_code_type' => 'po_box'] + $ok))->toBeTrue()
        ->and(MailingRecipient::noDoorDelivery(['record_type' => 'po_box'] + $ok))->toBeTrue()
        ->and(MailingRecipient::noDoorDelivery(['record_type' => 'general_delivery'] + $ok))->toBeTrue()
        ->and(MailingRecipient::noDoorDelivery(['carrier_route_type' => 'general_delivery'] + $ok))->toBeTrue();
});

test('a Lob refusal marks the home failed with Lob\'s message, never the key', function () {
    lobFake('deliverable', 422);

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::today(config('piu.timezone')));

    $r = MailingRecipient::where('mailing_id', $mailing->id)->first();
    expect($r->status)->toBe('failed')
        ->and($r->error)->toContain('front template not found')
        ->and($r->error)->not->toContain('live_secret_key_123')
        ->and(app(Eligibility::class)->forArea($this->area->fresh())[$this->a->id]['status'])->toBe('eligible'); // failed = not mailed
});

test('Lob down: the postcard job is retried, not failed', function () {
    Http::fake(['api.lob.com/*' => Http::response(['error' => ['message' => 'Service unavailable']], 503)]);
    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2026-12-10'));
    $r = MailingRecipient::where('mailing_id', $mailing->id)->first();
    $mailing->update(['status' => MailingStatus::Sending]);

    $job = (new SendPostcard($r->id))->withFakeQueueInteractions();
    $job->handle(app(LobClient::class));

    $job->assertReleased();
    expect($r->fresh()->status)->toBe('pending');
});

test('test mode: Lob\'s simulated address check never blocks a card; our own address is used', function () {
    config(['piu.lob.key' => 'test_abc']);
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response(['error' => ['message' => 'test keys only accept sample inputs']], 422),
        'api.lob.com/v1/postcards' => fn () => Http::response(['id' => 'psc_'.Str::random(12), 'expected_delivery_date' => null]),
    ]);

    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::today(config('piu.timezone')));

    expect($mailing->fresh()->test_mode)->toBeTrue()
        ->and(MailingRecipient::where('mailing_id', $mailing->id)->pluck('status')->unique()->all())->toBe(['submitted']);
    Http::assertSent(fn (Request $req) => str_ends_with($req->url(), '/postcards') && $req['to']['address_city'] === 'PARSIPPANY-TROY HILLS'
        && $req['to']['address_zip'] === '07054');
});

test('a scheduled mailing is held until its date, then the hourly dispatch hands it to Lob; cancel frees the homes', function () {
    Queue::fake();
    $planner = app(MailingPlanner::class);
    $mailing = $planner->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2026-12-03'));

    $this->artisan('piu:dispatch-mailings')->expectsOutputToContain('No mailings due.');
    CarbonImmutable::setTestNow('2026-12-03 12:00:00');
    $this->artisan('piu:dispatch-mailings')->expectsOutputToContain($mailing->name);
    Queue::assertPushed(SendMailing::class, fn ($job) => $job->mailingId === $mailing->id);

    $planner->cancel($this->office, $mailing);
    expect($mailing->fresh()->status)->toBe(MailingStatus::Cancelled)
        ->and(app(Eligibility::class)->forArea($this->area->fresh())[$this->a->id]['status'])->toBe('eligible')
        ->and($this->area->history()->pluck('event')->map->value->all())->toContain('mailing_scheduled', 'mailing_cancelled');
});

test('an already-dispatched mailing cannot be cancelled here', function () {
    Queue::fake();
    $mailing = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2026-12-03'));
    $mailing->update(['dispatched_at' => now(), 'status' => MailingStatus::Sending]);

    expect(fn () => app(MailingPlanner::class)->cancel($this->office, $mailing))->toThrow(InvalidArgumentException::class, 'already gone to Lob');
});

test('designs: Office adds (artwork validated), tech cannot; another company\'s brand is refused', function () {
    $this->actingAs($this->tech)->post('/designs', ['brand_id' => $this->brand->id, 'name' => 'x', 'size' => '4x6', 'front' => 'tmpl_aaaaaaaa1', 'back' => 'tmpl_bbbbbbbb1'])->assertForbidden();
    $this->actingAs($this->office)->post('/designs', ['brand_id' => $this->brand->id, 'name' => 'Leak 4x6', 'size' => '4x6', 'front' => 'http://insecure.example/a.pdf', 'back' => 'tmpl_bbbbbbbb1'])
        ->assertSessionHasErrors('front');
    $this->actingAs($this->office)->post('/designs', ['brand_id' => $this->brand->id, 'name' => 'Leak 4x6', 'size' => '4x6', 'front' => 'https://cdn.example.com/front.pdf', 'back' => 'tmpl_bbbbbbbb1'])
        ->assertSessionHas('success');

    $foreign = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create());
    $this->actingAs($this->office)->post('/designs', ['brand_id' => $foreign->id, 'name' => 'x', 'size' => '4x6', 'front' => 'tmpl_aaaaaaaa1', 'back' => 'tmpl_bbbbbbbb1'])
        ->assertSessionHasErrors('brand_id');

    $this->actingAs($this->tech)->get('/designs')->assertInertia(fn (Assert $p) => $p->component('Designs/Index')->has('designs', 2)->where('canManage', false));
});

test('routes: Office sees the estimate and creates the mailing; tech is refused; other companies get 404', function () {
    Queue::fake();
    $q = ['design_id' => $this->design->id, 'mail_date' => '2026-12-10'];

    $this->actingAs($this->office)->getJson("/target-areas/{$this->area->id}/mailings/estimate?".http_build_query($q))
        ->assertOk()->assertJsonPath('homes', 3)->assertJsonPath('postcards', 3.09);
    $this->actingAs($this->tech)->getJson("/target-areas/{$this->area->id}/mailings/estimate?".http_build_query($q))->assertForbidden();

    $this->actingAs($this->office)->post("/target-areas/{$this->area->id}/mailings", $q)->assertRedirect();
    $mailing = Mailing::withoutGlobalScopes()->firstOrFail();
    $this->actingAs($this->tech)->get("/mailings/{$mailing->id}")->assertInertia(fn (Assert $p) => $p->component('Mailings/Show')
        ->where('mailing.name', 'HERITAGEHILLS-MORRIS-2612-01-S1')->where('counts.pending', 3)->where('mailing.can_cancel', false));
    $this->actingAs($this->office)->get("/target-areas/{$this->area->id}")->assertInertia(fn (Assert $p) => $p
        ->where('can.mail', true)->where('mailings.0.name', $mailing->name)->where('designs.0.size', '6x9')->where('lob.test_mode', false));

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->get("/mailings/{$mailing->id}")->assertNotFound();
    $this->actingAs($outsider)->post("/mailings/{$mailing->id}/cancel")->assertNotFound();
});

test('piu:check-lob: test mode checks a sample address and templates, and renders a proof', function () {
    config(['piu.lob.key' => 'test_abc', 'piu.lob.webhook_secret' => 'whsec']);
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response(['deliverability' => 'deliverable', 'components' => ['city' => 'SAN FRANCISCO']]),
        'api.lob.com/v1/templates/*' => Http::response(['id' => 'tmpl_front12345678']),
        'api.lob.com/v1/postcards' => Http::response(['id' => 'psc_proof', 'url' => 'https://lob.example/proof.pdf']),
    ]);

    $this->artisan('piu:check-lob', ['--proof' => $this->design->id])
        ->expectsOutputToContain('TEST mode')
        ->expectsOutputToContain('template tmpl_front12345678 found')
        ->expectsOutputToContain('https://lob.example/proof.pdf')
        ->expectsOutputToContain('Lob is working.')
        ->assertSuccessful();
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'us_verifications') && $r['primary_line'] === 'deliverable');
});

test('piu:check-lob: a wrong key is named plainly, and a live key never makes a proof', function () {
    Http::fake(['api.lob.com/*' => Http::response(['error' => ['message' => 'Your API key is not valid. Please sign up on lob.com to get a valid api key.']], 401)]);
    $this->artisan('piu:check-lob')->expectsOutputToContain('the key is wrong')->doesntExpectOutputToContain('live_secret_key_123')->assertFailed();

    Http::fake(['api.lob.com/*' => Http::response(['deliverability' => 'deliverable', 'components' => []])]);
    $this->artisan('piu:check-lob', ['--proof' => $this->design->id])->expectsOutputToContain('only made with a TEST key')->assertFailed();
});

test('mailing page live flag: future = off, due today = on, sending = on, sent = off', function () {
    Queue::fake();
    $m = app(MailingPlanner::class)->create($this->office, $this->area, $this->design, CarbonImmutable::parse('2026-12-10'));
    $live = fn () => $this->actingAs($this->office)->get("/mailings/{$m->id}")->viewData('page')['props']['mailing']['live'];

    expect($live())->toBeFalse();
    $m->update(['mail_date' => '2026-12-01']);
    expect($live())->toBeTrue();
    $m->update(['status' => MailingStatus::Sending]);
    expect($live())->toBeTrue();
    $m->update(['status' => MailingStatus::Sent]);
    expect($live())->toBeFalse();
});
