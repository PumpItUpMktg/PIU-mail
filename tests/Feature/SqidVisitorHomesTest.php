<?php

use App\Enums\Role;
use App\Enums\SeedType;
use App\Enums\SuppressionReason;
use App\Enums\TargetAreaStatus;
use App\Models\Brand;
use App\Models\JobyJob;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use App\Sqid\VisitorRecord;
use App\Support\CurrentTenant;
use App\Suppression\SuppressionList;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-17 15:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']));
    $this->tenant->update(['joby_default_brand_id' => $this->brand->id]);
    config([
        'piu.sqid.webhook_username' => 'sqid', 'piu.sqid.webhook_password' => 'longrandompassword',
        'piu.sqid.tenant' => 'pump-it-up-marketing', 'piu.sqid.sdk_key' => null, 'piu.sqid.brand' => null,
        'piu.sqid.api_url' => 'https://sqid.test/api/v1',
    ]);

    $this->home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST']);
    $this->other = makeParcel(40.861, -74.42, ['site_address' => '40 ELM ST']);
    DB::table('parcels')->update(['site_zip' => '07054']);
});

function visitorPost(array $data, bool $sandbox = false)
{
    $body = ['type' => 'visitor.identification.created', 'data' => $data] + ($sandbox ? ['sandbox' => true] : []);

    return test()->call('POST', '/webhooks/sqid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('sqid:longrandompassword'),
    ], json_encode($body));
}

function visitorData(string $id = '65a1b2c3d4e5f60718293a4b', ?array $location = null, array $traits = []): array
{
    return array_filter([
        'profile' => ['id' => $id],
        'traits' => $traits + ['first_name' => 'Pat'],
        'location' => $location,
    ], fn ($v) => $v !== null);
}

function lastVisitor(): SqidEvent
{
    return SqidEvent::withoutGlobalScopes()->latest('received_at')->latest('id')->firstOrFail();
}

it('puts a live visitor\'s home in this month\'s website-visitors area, Pending approval', function () {
    visitorPost(visitorData(location: ['street_address' => '12 North Main Street', 'region' => 'New Jersey', 'postal_code' => '07054-1234'], traits: ['mobile_phone' => '+19735550100']))->assertOk();

    $e = lastVisitor();
    $area = TargetArea::withoutGlobalScopes()->sole();
    expect($e->outcome)->toBe(SqidEvent::ADDED)
        ->and($e->visitor_id)->toBe('65a1b2c3d4e5f60718293a4b')
        ->and($e->parcel_id)->toBe($this->home->id)
        ->and($e->state)->toBe('NJ')
        ->and($e->mobile_phone)->toBe('+19735550100')
        ->and($e->target_area_id)->toBe($area->id)
        ->and($area->name)->toBe('WEBVISITORS-MORRIS-2612-01')
        ->and($area->status)->toBe(TargetAreaStatus::PendingApproval)
        ->and($area->seed_type)->toBe(SeedType::WebsiteVisitor)
        ->and($area->brand_id)->toBe($this->brand->id)
        ->and(User::withoutGlobalScopes()->find($area->created_by)->name)->toBe('Auto')
        ->and($area->members()->pluck('parcel_id')->all())->toBe([$this->home->id])
        ->and($area->history()->pluck('event')->map->value->all())->toBe(['submitted']);
    Http::assertNothingSent();
});

it('adds later visitors to the same open area, a home once, and starts a new area once it is approved', function () {
    visitorPost(visitorData(location: ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054']));
    visitorPost(visitorData('65a1b2c3d4e5f60718293a4c', ['street_address' => '40 Elm Street', 'state' => 'NJ', 'postal_code' => '07054']));
    visitorPost(visitorData('65a1b2c3d4e5f60718293a4d', ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054']));

    $area = TargetArea::withoutGlobalScopes()->sole();
    expect($area->members()->count())->toBe(2)
        ->and(lastVisitor()->outcome)->toBe(SqidEvent::ALREADY_LISTED);

    $area->update(['status' => TargetAreaStatus::Approved]);
    $third = makeParcel(40.862, -74.42, ['site_address' => '7 OAK ST', 'site_zip' => '07054']);
    visitorPost(visitorData('65a1b2c3d4e5f60718293a4e', ['street_address' => '7 Oak St', 'state' => 'NJ', 'postal_code' => '07054']));

    expect(TargetArea::withoutGlobalScopes()->orderBy('seq')->pluck('name')->all())->toBe(['WEBVISITORS-MORRIS-2612-01', 'WEBVISITORS-MORRIS-2612-02'])
        ->and(lastVisitor()->parcel_id)->toBe($third->id);
});

it('looks a visitor up once with the SDK key when the delivery has no address', function () {
    config(['piu.sqid.sdk_key' => 'sdk_TESTKEY']);
    Http::fake(['sqid.test/*' => Http::response(['street_addresses' => [['street_address' => '40 Elm St', 'region' => 'NJ', 'postal_code' => '07054']], 'traits' => ['phone_numbers' => [['number' => '+19735550111']]]])]);

    visitorPost(visitorData())->assertOk();

    $e = lastVisitor();
    expect($e->outcome)->toBe(SqidEvent::ADDED)
        ->and($e->parcel_id)->toBe($this->other->id)
        ->and($e->mobile_phone)->toBe('+19735550111')
        ->and($e->identity['street_addresses'][0]['street_address'])->toBe('40 Elm St');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET'
        && $r->url() === 'https://sqid.test/api/v1/visitors/65a1b2c3d4e5f60718293a4b/identity'
        && $r->hasHeader('Authorization', 'Bearer sdk_TESTKEY'));
});

it('keeps visitors with no usable address, says why, and never shows the key', function () {
    visitorPost(visitorData())->assertOk();
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_ADDRESS)
        ->and(lastVisitor()->outcome_note)->toContain('SQID_SDK_KEY is not set');
    Http::assertNothingSent();

    config(['piu.sqid.sdk_key' => 'sdk_TESTKEY']);
    Http::fake(['sqid.test/*' => Http::sequence()->push(['error' => 'boom'], 500)->push([], 404)->push(['traits' => ['first_name' => 'Pat']])]);
    visitorPost(visitorData('65a1b2c3d4e5f60718293a41'));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::LOOKUP_FAILED)
        ->and(lastVisitor()->outcome_note)->toBe('SQID answered HTTP 500.');
    visitorPost(visitorData('65a1b2c3d4e5f60718293a42'));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_ADDRESS);
    visitorPost(visitorData('65a1b2c3d4e5f60718293a43'));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_ADDRESS);

    visitorPost(visitorData('not-a-visitor-id'));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_VISITOR_ID);

    visitorPost(visitorData('65a1b2c3d4e5f60718293a44', ['street_address' => '999 Nowhere Rd', 'state' => 'NJ', 'postal_code' => '07054']));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_HOME)->and(lastVisitor()->outcome_note)->toBe('House number not in the county data');
    visitorPost(visitorData('65a1b2c3d4e5f60718293a45', ['street_address' => '1 Broadway', 'state' => 'New York', 'postal_code' => '10004']));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NO_HOME)->and(lastVisitor()->outcome_note)->toBe('State outside our service area');

    expect(TargetArea::withoutGlobalScopes()->count())->toBe(0)
        ->and(SqidEvent::withoutGlobalScopes()->whereIn('outcome', SqidEvent::NO_USABLE_ADDRESS)->count())->toBe(7)
        ->and(json_encode(SqidEvent::withoutGlobalScopes()->get()->toArray()))->not->toContain('sdk_TESTKEY');
});

it('skips Joby customers and homes that can\'t be mailed now', function () {
    JobyJob::withoutGlobalScopes()->forceCreate(['tenant_id' => $this->tenant->id, 'joby_lead_id' => 'lead_1', 'lead_number' => '2001', 'parcel_id' => $this->home->id]);
    visitorPost(visitorData(location: ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054']));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::JOBY_CUSTOMER)->and(lastVisitor()->outcome_note)->toContain('#2001');

    $office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    app(SuppressionList::class)->addParcel($office, $this->tenant->id, $this->other, SuppressionReason::DoNotMail);
    visitorPost(visitorData('65a1b2c3d4e5f60718293a4c', ['street_address' => '40 Elm St', 'state' => 'NJ', 'postal_code' => '07054']));
    expect(lastVisitor()->outcome)->toBe(SqidEvent::NOT_MAILABLE);

    expect(TargetArea::withoutGlobalScopes()->count())->toBe(0)->and(TargetAreaParcel::count())->toBe(0);
});

it('leaves SQID\'s test sample and sandbox deliveries out, with no lookup', function () {
    config(['piu.sqid.sdk_key' => 'sdk_TESTKEY']);
    Http::fake();

    visitorPost(['profile' => ['id' => 'squid_uuid'], 'traits' => ['id' => 'my-custom-id', 'first_name' => 'kristapor']])->assertOk();
    expect(lastVisitor()->outcome)->toBe(SqidEvent::TEST_SAMPLE);
    visitorPost(visitorData(location: ['street_address' => '12 N Main St', 'state' => 'NJ', 'postal_code' => '07054']), sandbox: true);
    expect(lastVisitor()->outcome)->toBe(SqidEvent::SANDBOX);

    Http::assertNothingSent();
    expect(TargetArea::withoutGlobalScopes()->count())->toBe(0);

    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin)->get('/admin/website-visitors')->assertOk()->assertSee('Test sample')->assertSee('No usable address');
});

it('reads SQID state names and phone lists', function () {
    $r = new VisitorRecord(['location' => ['street_address' => ' 5  Oak  Ave ', 'state' => 'pennsylvania', 'postal_code' => '19020'], 'traits' => ['phone_numbers' => ['+12155550100']]]);

    expect($r->address())->toBe(['street' => '5 Oak Ave', 'state' => 'PA', 'zip' => '19020'])
        ->and($r->mobilePhone())->toBe('+12155550100')
        ->and($r->visitorId())->toBeNull()
        ->and((new VisitorRecord(['profile' => ['id' => '65A1B2C3D4E5F60718293A4B']]))->visitorId())->toBe('65a1b2c3d4e5f60718293a4b');
});
