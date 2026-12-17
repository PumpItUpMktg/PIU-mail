<?php

use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Models\Brand;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use App\Sqid\SqidClient;
use App\Sqid\VisitorHomes;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const AGAIN_VISITOR = '65a1b2c3d4e5f60718293a4b';

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-17 16:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->tenant->update(['joby_default_brand_id' => $this->brand->id]);
    config([
        'piu.sqid.webhook_username' => 'sqid', 'piu.sqid.webhook_password' => 'longrandompassword',
        'piu.sqid.tenant' => 'pump-it-up-marketing', 'piu.sqid.sdk_key' => null, 'piu.sqid.brand' => null,
        'piu.sqid.api_url' => 'https://sqid.test/api/v1',
    ]);
    $this->home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST']);
    DB::table('parcels')->update(['site_zip' => '07054']);
});

function arriveWithoutKey(array $extra = []): SqidEvent
{
    test()->call('POST', '/webhooks/sqid', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Basic '.base64_encode('sqid:longrandompassword'),
    ], json_encode(['type' => 'visitor.identification.created', 'data' => ['profile' => ['id' => AGAIN_VISITOR], 'traits' => ['first_name' => 'Pat']]] + $extra))->assertOk();

    return SqidEvent::withoutGlobalScopes()->latest('received_at')->latest('id')->firstOrFail();
}

function fakeIdentity(): void
{
    Http::fake(['sqid.test/*' => Http::response(['data' => ['location' => ['street_address' => '12 North Main Street', 'region' => 'New Jersey', 'postal_code' => '07054']]])]);
}

it('looks a visitor up again once the SDK key is set, and finds the home', function () {
    $e = arriveWithoutKey();
    expect($e->outcome)->toBe(SqidEvent::NO_ADDRESS)->and($e->outcome_note)->toContain('SQID_SDK_KEY is not set');

    fakeIdentity();
    config(['piu.sqid.sdk_key' => 'site-sdk-key']);
    $e = app(VisitorHomes::class)->lookUpAgain($e, SqidClient::fromConfig())->refresh();

    Http::assertSent(fn (Request $r) => $r->url() === 'https://sqid.test/api/v1/visitors/'.AGAIN_VISITOR.'/identity' && $r->hasHeader('Authorization', 'Bearer site-sdk-key'));
    Http::assertSentCount(1);
    expect($e->outcome)->toBe(SqidEvent::ADDED)
        ->and($e->parcel_id)->toBe($this->home->id)
        ->and($e->identity)->not->toBeNull()
        ->and(TargetArea::withoutGlobalScopes()->sole()->members()->pluck('parcel_id')->all())->toBe([$this->home->id]);
});

it('still says the key is not set when it isn\'t, and sends nothing', function () {
    Http::fake();
    $e = app(VisitorHomes::class)->lookUpAgain(arriveWithoutKey(), SqidClient::fromConfig())->refresh();

    expect($e->outcome)->toBe(SqidEvent::NO_ADDRESS)->and($e->outcome_note)->toContain('SQID_SDK_KEY is not set');
    Http::assertNothingSent();
});

it('leaves sandbox visitors and visitors that already have a home alone', function () {
    fakeIdentity();
    config(['piu.sqid.sdk_key' => 'site-sdk-key']);
    $sandbox = arriveWithoutKey(['sandbox' => true]);
    $added = SqidEvent::withoutGlobalScopes()->create([
        'tenant_id' => $this->tenant->id, 'type' => 'visitor.identification.created', 'sandbox' => false,
        'payload' => ['data' => ['profile' => ['id' => '65a1b2c3d4e5f60718293aff']]], 'payload_hash' => 'x', 'received_at' => now(),
        'visitor_id' => '65a1b2c3d4e5f60718293aff', 'outcome' => SqidEvent::NOT_MAILABLE, 'processed_at' => now(),
    ]);

    app(VisitorHomes::class)->lookUpAgain($sandbox, SqidClient::fromConfig());
    app(VisitorHomes::class)->lookUpAgain($added, SqidClient::fromConfig());

    expect($sandbox->refresh()->outcome)->toBe(SqidEvent::SANDBOX)->and($added->refresh()->outcome)->toBe(SqidEvent::NOT_MAILABLE);
    Http::assertNothingSent();
});

it('has a Look up again button in admin for visitors SQID gave no address', function () {
    $e = arriveWithoutKey();
    fakeIdentity();
    config(['piu.sqid.sdk_key' => 'site-sdk-key']);
    $this->actingAs(User::factory()->superAdmin()->create());
    app(CurrentTenant::class)->bypass();

    Livewire\Livewire::test(ListSqidEvents::class)
        ->assertTableActionVisible('lookUpAgain', $e)
        ->callTableAction('lookUpAgain', $e)
        ->assertNotified('Added to a Target Area');

    expect($e->refresh()->outcome)->toBe(SqidEvent::ADDED);
    Livewire\Livewire::test(ListSqidEvents::class)->assertTableActionHidden('lookUpAgain', $e);
});
