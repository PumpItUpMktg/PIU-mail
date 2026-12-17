<?php

use App\Enums\TargetAreaStatus;
use App\Filament\Resources\SqidEvents\Pages\ListSqidEvents;
use App\Models\Brand;
use App\Models\SqidEmailLookup;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\User;
use App\Sqid\EmailLookups;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const LOOKUP_URL = 'https://lookup.test/v1/api/reverse-email-append/lookup/';

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-17 16:00:00');
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing', 'tracerfy_api_key' => 'tenant-tracerfy-key']);
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id]));
    $this->tenant->update(['joby_default_brand_id' => $this->brand->id]);
    config(['piu.tracerfy.email_lookup_url' => LOOKUP_URL, 'piu.tracerfy.email_lookup_key' => null, 'piu.sqid.brand' => null]);

    $this->home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST']);
    DB::table('parcels')->update(['site_zip' => '07054']);
});

function emailVisitor(array $traits = [], array $attrs = []): SqidEvent
{
    return SqidEvent::withoutGlobalScopes()->create($attrs + [
        'tenant_id' => test()->tenant->id,
        'type' => 'visitor.identification.created',
        'sandbox' => false,
        'payload' => ['type' => 'visitor.identification.created', 'data' => [
            'profile' => ['id' => '65a1b2c3d4e5f60718293a4b'],
            'traits' => $traits + ['email' => 'pat@acme-corp.com', 'personal_emails' => ['Pat.Doe@Gmail.com'], 'note' => 'not an email'],
        ]],
        'payload_hash' => bin2hex(random_bytes(16)),
        'received_at' => now(),
        'visitor_id' => '65a1b2c3d4e5f60718293a4b',
        'outcome' => SqidEvent::NO_ADDRESS,
        'outcome_note' => 'SQID found no home address for this visitor.',
        'processed_at' => now(),
    ]);
}

function tracerfyHit(string $street = '12 North Main Street', string $state = 'NJ', string $zip = '07054'): array
{
    return [
        'input_email' => 'pat.doe@gmail.com', 'hit' => true, 'matched_people_count' => 2, 'credits_deducted' => 2,
        'matched_people' => [
            ['full_name' => 'OTHER PERSON', 'rank' => 2, 'mailing_address' => ['street' => '1 Far Rd', 'city' => 'X', 'state' => 'NJ', 'zip' => '07001']],
            ['full_name' => 'PAT M DOE', 'rank' => 1, 'phones' => [['number' => '9735550100', 'dnc' => true]],
                'mailing_address' => ['street' => $street, 'city' => 'Morristown', 'state' => $state, 'zip' => $zip]],
        ],
    ];
}

it('lists the visitor\'s emails, personal mailboxes first, from the delivery and the identity lookup', function () {
    $e = emailVisitor(attrs: ['identity' => ['emails' => [['email' => 'pat@yahoo.com']]]]);

    expect($e->emails())->toBe(['pat.doe@gmail.com', 'pat@yahoo.com', 'pat@acme-corp.com']);
});

it('finds the home from an email and puts it in this month\'s visitors area, Pending approval', function () {
    Http::fake([LOOKUP_URL => Http::response(tracerfyHit())]);
    $e = emailVisitor();

    $lookup = app(EmailLookups::class)->run($e, 'Pat.Doe@gmail.com');

    Http::assertSent(fn (Request $r) => $r->url() === LOOKUP_URL && $r->hasHeader('Authorization', 'Bearer tenant-tracerfy-key') && $r['email'] === 'pat.doe@gmail.com');
    Http::assertSentCount(1);
    $e->refresh();
    $area = TargetArea::withoutGlobalScopes()->sole();
    expect($lookup->status)->toBe(SqidEmailLookup::FOUND)
        ->and($lookup->full_name)->toBe('PAT M DOE')
        ->and($lookup->street)->toBe('12 North Main Street')
        ->and($lookup->credits_deducted)->toBe(2)
        ->and($lookup->summary())->toBe('PAT M DOE, 12 North Main Street, Morristown NJ 07054')
        ->and($lookup->response['matched_people'][1]['phones'][0]['dnc'])->toBeTrue()
        ->and($e->outcome)->toBe(SqidEvent::ADDED)
        ->and($e->outcome_note)->toBe('From Tracerfy: '.$area->name)
        ->and($e->parcel_id)->toBe($this->home->id)
        ->and($area->status)->toBe(TargetAreaStatus::PendingApproval)
        ->and($area->members()->pluck('parcel_id')->all())->toBe([$this->home->id]);
});

it('keeps a found home outside our states without adding it', function () {
    Http::fake([LOOKUP_URL => Http::response(tracerfyHit('5 Elm St', 'Connecticut', '06098'))]);
    $e = emailVisitor();

    $lookup = app(EmailLookups::class)->run($e, 'pat.doe@gmail.com');

    expect($lookup->state)->toBe('CT')
        ->and($e->refresh()->outcome)->toBe(SqidEvent::NO_HOME)
        ->and($e->outcome_note)->toBe('From Tracerfy: State outside our service area')
        ->and($e->street_address)->toBe('5 Elm St')
        ->and(TargetArea::withoutGlobalScopes()->count())->toBe(0);
});

it('saves a miss, never sends the same email twice, and sends only emails from the record', function () {
    Http::fake([LOOKUP_URL => Http::response(['input_email' => 'pat.doe@gmail.com', 'hit' => false, 'matched_people_count' => 0, 'credits_deducted' => 0, 'matched_people' => []])]);
    $e = emailVisitor();

    $lookup = app(EmailLookups::class)->run($e, 'pat.doe@gmail.com');
    expect($lookup->status)->toBe(SqidEmailLookup::NOT_FOUND)
        ->and($lookup->credits_deducted)->toBe(0)
        ->and($e->refresh()->outcome)->toBe(SqidEvent::NO_ADDRESS);

    expect(fn () => app(EmailLookups::class)->run($e, 'pat.doe@gmail.com'))->toThrow(InvalidArgumentException::class, 'already looked up');
    expect(fn () => app(EmailLookups::class)->run($e, 'someone@else.com'))->toThrow(InvalidArgumentException::class, 'not in this visitor');
    Http::assertSentCount(1);
});

it('saves a refused key as failed, without the key, and lets the email be tried again', function () {
    Http::fakeSequence(LOOKUP_URL)
        ->push(['detail' => 'Invalid token tenant-tracerfy-key-abcdefghijklmnop'], 401)
        ->push(tracerfyHit());
    $e = emailVisitor();

    $failed = app(EmailLookups::class)->run($e, 'pat.doe@gmail.com');
    expect($failed->status)->toBe(SqidEmailLookup::FAILED)
        ->and($failed->error)->toContain('did not accept the key')->toContain('HTTP 401')
        ->and($failed->error)->not->toContain('tenant-tracerfy-key')
        ->and($e->refresh()->outcome)->toBe(SqidEvent::NO_ADDRESS);

    expect(app(EmailLookups::class)->run($e, 'pat.doe@gmail.com')->status)->toBe(SqidEmailLookup::FOUND);
});

it('uses TRACERFY_EMAIL_LOOKUP_KEY when set, and sends nothing without any key', function () {
    Http::fake([LOOKUP_URL => Http::response(tracerfyHit())]);
    config(['piu.tracerfy.email_lookup_key' => 'separate-key']);
    app(EmailLookups::class)->run(emailVisitor(), 'pat.doe@gmail.com');
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer separate-key'));

    config(['piu.tracerfy.email_lookup_key' => null, 'piu.tracerfy.key' => null]);
    $this->tenant->update(['tracerfy_api_key' => null]);
    expect(fn () => app(EmailLookups::class)->run(emailVisitor(), 'pat.doe@gmail.com'))->toThrow(InvalidArgumentException::class, 'No Tracerfy API key');
    Http::assertSentCount(1);
});

it('leaves a visitor that already has a home alone', function () {
    Http::fake([LOOKUP_URL => Http::response(tracerfyHit())]);
    $e = emailVisitor(attrs: ['outcome' => SqidEvent::NOT_MAILABLE, 'outcome_note' => 'Mailed recently']);

    app(EmailLookups::class)->run($e, 'pat.doe@gmail.com');

    expect($e->refresh()->outcome)->toBe(SqidEvent::NOT_MAILABLE)
        ->and(TargetArea::withoutGlobalScopes()->count())->toBe(0);
});

it('has a Find home button in admin for visitors with no usable address, and shows the result', function () {
    Http::fake([LOOKUP_URL => Http::response(tracerfyHit())]);
    $e = emailVisitor();
    $added = emailVisitor(attrs: ['outcome' => SqidEvent::ADDED]);
    $this->actingAs(User::factory()->superAdmin()->create());
    app(CurrentTenant::class)->bypass();

    Livewire\Livewire::test(ListSqidEvents::class)
        ->assertTableActionVisible('findHome', $e)
        ->assertTableActionHidden('findHome', $added)
        ->callTableAction('findHome', $e, data: ['email' => 'pat.doe@gmail.com'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Found: PAT M DOE, 12 North Main Street, Morristown NJ 07054');

    expect($e->refresh()->outcome)->toBe(SqidEvent::ADDED);
    $this->get('/admin/website-visitors')->assertOk()->assertSee('pat.doe@gmail.com: PAT M DOE');
});
