<?php

use App\Enums\Role;
use App\Enums\SuppressionReason;
use App\Mailing\Eligibility;
use App\Mailing\MailingPlanner;
use App\Models\Brand;
use App\Models\MailingRecipient;
use App\Models\PostcardDesign;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Models\User;
use App\Support\CurrentTenant;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

const SECRET = 'whsec_test_secret';

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    config(['piu.lob.key' => 'live_k', 'piu.lob.webhook_secret' => SECRET]);
    $this->tenant = Tenant::factory()->create();
    $brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $seed = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->home = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    DB::table('parcels')->update(['site_zip' => '07054']);
    $this->area = app(TargetAreaBuilder::class)->create($tech, $brand, app(SeedResolver::class)->seed($seed));
    app(Approval::class)->approve($this->office, $this->area);
    $design = PostcardDesign::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'brand_id' => $brand->id, 'name' => 'd', 'size' => '6x9',
        'front' => 'tmpl_front12345678', 'back' => 'tmpl_back123456789']);

    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response(['deliverability' => 'deliverable', 'primary_line' => '14 N MAIN ST', 'components' => ['city' => 'PARSIPPANY', 'state' => 'NJ', 'zip_code' => '07054']]),
        'api.lob.com/v1/postcards' => fn () => Http::response(['id' => 'psc_'.Str::random(10)]),
    ]);
    $this->mailing = app(MailingPlanner::class)->create($this->office, $this->area->fresh(), $design, CarbonImmutable::today(config('piu.timezone')));
    $this->recipient = MailingRecipient::where('mailing_id', $this->mailing->id)->where('parcel_id', $this->home->id)->firstOrFail();
});

function lobEvent(string $type, string $lobId, ?string $eventId = null): array
{
    return ['id' => $eventId ?? 'evt_'.Str::random(10), 'object' => 'event', 'date_created' => '2026-12-02T10:00:00Z',
        'event_type' => ['id' => $type, 'resource' => 'postcards', 'object' => 'event_type'], 'reference_id' => $lobId, 'body' => ['id' => $lobId, 'object' => 'postcard']];
}

function postSigned(array $event, ?string $secret = SECRET, ?int $at = null)
{
    $raw = json_encode($event);
    $ts = (string) ($at ?? time());

    return test()->call('POST', '/webhooks/lob', [], [], [], [
        'HTTP_LOB_SIGNATURE_TIMESTAMP' => $ts,
        'HTTP_LOB_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$raw, (string) $secret),
        'CONTENT_TYPE' => 'application/json',
    ], $raw);
}

test('a signed Lob event moves the postcard\'s tracking forward, never back', function () {
    $id = $this->recipient->lob_postcard_id;

    postSigned(lobEvent('postcard.mailed', $id))->assertOk()->assertJson(['result' => 'tracking mailed']);
    postSigned(lobEvent('postcard.processed_for_delivery', $id))->assertOk()->assertJson(['result' => 'tracking processed_for_delivery']);
    postSigned(lobEvent('postcard.in_transit', $id))->assertOk()->assertJson(['result' => 'kept processed_for_delivery']);

    expect($this->recipient->fresh()->tracking_status)->toBe('processed_for_delivery')
        ->and($this->recipient->fresh()->tracking_at->toIso8601String())->toStartWith('2026-12-02T10:00:00');
});

test('the same event twice is applied once; other events and other postcards are recorded only', function () {
    $id = $this->recipient->lob_postcard_id;
    $event = lobEvent('postcard.mailed', $id, 'evt_same');

    postSigned($event)->assertJson(['result' => 'tracking mailed']);
    postSigned($event)->assertJson(['result' => 'duplicate']);
    postSigned(lobEvent('postcard.rendered_pdf', $id))->assertJson(['result' => 'recorded postcard.rendered_pdf']);
    postSigned(lobEvent('postcard.mailed', 'psc_not_ours'))->assertJson(['result' => 'ignored: not one of our postcards']);

    expect(DB::table('lob_events')->count())->toBe(3);
});

test('returned mail puts the home on the do-not-mail list for a year', function () {
    postSigned(lobEvent('postcard.mailed', $this->recipient->lob_postcard_id));
    postSigned(lobEvent('postcard.returned_to_sender', $this->recipient->lob_postcard_id))->assertJson(['result' => 'tracking returned_to_sender']);

    $s = Suppression::withoutGlobalScopes()->where('parcel_id', $this->home->id)->firstOrFail();
    expect($s->reason)->toBe(SuppressionReason::ReturnedMail)
        ->and($s->tenant_id)->toBe($this->tenant->id)
        ->and($s->source)->toBe('lob')
        ->and($s->expires_on->toDateString())->toBe('2027-12-01');

    CarbonImmutable::setTestNow('2027-06-01 12:00:00'); // past the 90-day cap, inside the year
    expect(app(Eligibility::class)->forArea($this->area->fresh())[$this->home->id]['status'])->toBe('suppressed');
});

test('unsigned, wrongly signed, stale, or unconfigured requests are refused', function () {
    $event = lobEvent('postcard.mailed', $this->recipient->lob_postcard_id);

    $this->postJson('/webhooks/lob', $event)->assertUnauthorized();
    postSigned($event, 'wrong-secret')->assertUnauthorized();
    postSigned($event, SECRET, time() - 3600)->assertUnauthorized();
    config(['piu.lob.webhook_secret' => null]);
    postSigned($event)->assertStatus(503);

    expect($this->recipient->fresh()->tracking_status)->toBeNull()->and(DB::table('lob_events')->count())->toBe(0);
});

test('the mailing page shows tracking counts per milestone', function () {
    postSigned(lobEvent('postcard.mailed', $this->recipient->lob_postcard_id));

    $this->actingAs($this->office)->get("/mailings/{$this->mailing->id}")->assertInertia(fn (Assert $p) => $p
        ->where('tracking.mailed', 1)->where('trackingLabels.processed_for_delivery', 'Out for delivery'));
});

test('piu:check-lob and piu:status report the tracking webhook', function () {
    Http::fake(['api.lob.com/*' => Http::response(['deliverability' => 'deliverable', 'components' => ['city' => 'MORRISTOWN']])]);
    config(['app.url' => 'https://mail.example.com']);

    $this->artisan('piu:check-lob')->expectsOutputToContain('webhook https://mail.example.com/webhooks/lob; last event none yet')->assertSuccessful();
    postSigned(lobEvent('postcard.mailed', $this->recipient->lob_postcard_id));
    $this->artisan('piu:status')->expectsOutputToContain('Lob            LIVE, last tracking event');

    config(['piu.lob.webhook_secret' => null]);
    $this->artisan('piu:check-lob')->expectsOutputToContain('LOB_WEBHOOK_SECRET not set')->assertFailed();
});
