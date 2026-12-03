<?php

use App\Enums\CountyStatus;
use App\Enums\DwellingType;
use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Jobs\SendPostcard;
use App\Lob\LobClient;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\County;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Tenant;
use App\Models\User;
use App\Parcels\Pa\PaCounties;
use App\Parcels\Pa\PaCounty;
use App\Parcels\Source\PaLayerSource;
use App\Support\CurrentTenant;
use App\Support\PaCountyList;
use App\Support\ServiceArea;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Database\Seeders\CountySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakePaLayerSource;

const LEHIGH = 'https://services1.arcgis.com/XWDNR4PQlDQwrRCL/arcgis/rest/services/ATestParcel/FeatureServer';
const YORK = 'https://arcweb1.ycpc.org/server/rest/services/OPEN_DATA/Parcels/FeatureServer/0';

/** Owner data a careless server might send back; none of it may be stored. */
const OWNER_SENTINELS = ['NAMOWN' => 'SENTINEL SMITH', 'AD1OWN' => '99 SENTINEL RD', 'OWNER_NAME' => 'SENTINEL JONES',
    'MAIL_ADDR' => 'PO BOX SENTINEL', 'GRANTEE' => 'SENTINEL TRUST'];

function paSquare(float $lat, float $lng): array
{
    $h = 0.0001;

    return ['type' => 'Polygon', 'coordinates' => [[[$lng - $h, $lat - $h], [$lng + $h, $lat - $h], [$lng + $h, $lat + $h], [$lng - $h, $lat + $h], [$lng - $h, $lat - $h]]]];
}

beforeEach(function () {
    $this->seed(CountySeeder::class);
    $this->pa = new FakePaLayerSource;
    $this->app->instance(PaLayerSource::class, $this->pa);

    // Lehigh: polygons with the site address, assessment rows joined on PIN.
    $this->pa->layers[LEHIGH.'/1'] = [
        ['type' => 'Feature', 'geometry' => paSquare(40.60, -75.49), 'properties' => [
            'PIN' => '548123456701', 'ACRES' => 0.25, 'SITUS_ADDR_NUM' => '12', 'SITUS_FDPRE' => 'N', 'SITUS_FNAME' => 'MAIN',
            'SITUS_FTYPE' => 'ST', 'SITUS_CITY' => 'ALLENTOWN', 'SITUS_ZIP' => '18104-1234'] + OWNER_SENTINELS],
        ['type' => 'Feature', 'geometry' => paSquare(40.601, -75.49), 'properties' => [
            'PIN' => '548123456702', 'ACRES' => 0.05, 'SITUS_ADDR_NUM' => '14', 'SITUS_FNAME' => 'MAIN', 'SITUS_FTYPE' => 'ST',
            'SITUS_UNIT_NUM' => '2B', 'SITUS_CITY' => 'ALLENTOWN', 'SITUS_ZIP' => '18104']],
        ['type' => 'Feature', 'geometry' => paSquare(40.602, -75.49), 'properties' => [
            'PIN' => '548123456703', 'ACRES' => 2.1, 'SITUS_ADDR_NUM' => '100', 'SITUS_FNAME' => 'HAMILTON', 'SITUS_FTYPE' => 'ST',
            'SITUS_CITY' => 'ALLENTOWN', 'SITUS_ZIP' => '18101']],
    ];
    $this->pa->tables[LEHIGH.'/0'] = [
        ['PIN' => '548123456701', 'CLASS' => 'R', 'USELAND' => '1101', 'TAXLND' => 50000, 'TAXBLD' => 150000, 'TOTASMT' => 200000,
            'SPRICE' => 1, 'SYEAR' => 2019, 'SMON' => 7] + OWNER_SENTINELS,
        ['PIN' => '548123456702', 'CLASS' => 'R', 'USELAND' => '1191', 'TOTASMT' => 90000],
        ['PIN' => '548123456703', 'CLASS' => 'C', 'USELAND' => '4000', 'TOTASMT' => 900000],
    ];

    // York: one layer, everything on it.
    $this->pa->layers[YORK] = [
        ['type' => 'Feature', 'geometry' => paSquare(39.96, -76.73), 'properties' => [
            'PIDN' => '51-000-12-0034', 'PROPADR' => '5 ELM AVE', 'DISTRICT' => '51', 'CLASS' => 'R', 'LUC' => '101',
            'STYLE' => 'CO', 'NUM_STORIE' => 2, 'YRBLT' => 1994, 'ACRES' => 0.3, 'APRTOTAL' => 250000, 'PRICE' => 310000,
            'SALEDT' => 1561939200000, 'OWNER' => 'SENTINEL OWNER'] + OWNER_SENTINELS],
    ];
});

test('every PA definition requests only non-owner fields', function () {
    expect(PaCounties::keys())->toEqualCanonicalizing(array_keys(PaCountyList::COUNTIES));

    foreach (PaCounties::all() as $def) {
        $fields = array_merge($def->fields(), $def->join()?->fields ?? []);
        $owner = array_filter($fields, fn ($f) => preg_match(PaCounty::OWNER_FIELD_PATTERN, $f));
        expect($owner)->toBe([], $def->key().' requests owner fields')
            ->and($fields)->toContain($def->idField())
            ->and(PaCountyList::COUNTIES[$def->key()]['fips'])->toBe($def->fips());
    }

    foreach (['OWNER', 'OWNER1', 'OWN_NAME', 'NAMOWN', 'AD1OWN', 'MAILADDR', 'MAIL_CITY', 'CAREOF', 'GRANTEE', 'NAME', 'NAME2', 'ADDR1', 'ZIPOWN', 'LAST_NAME'] as $f) {
        expect(preg_match(PaCounty::OWNER_FIELD_PATTERN, $f))->toBe(1, $f);
    }
});

test('imports a PA county with a joined assessment table; owner fields never stored', function () {
    $this->artisan('piu:import-pa-parcels', ['--county' => ['lehigh']])->assertSuccessful();

    expect(Parcel::where('county', 'LEHIGH PA')->count())->toBe(3)
        ->and(County::where('name', 'LEHIGH PA')->first()->status)->toBe(CountyStatus::Loaded);

    $home = Parcel::where('pams_pin', '548123456701')->firstOrFail();
    expect($home->pcl_guid)->toBe('PA:42077:548123456701')
        ->and($home->state)->toBe('PA')
        ->and($home->site_address)->toBe('12 N MAIN ST')
        ->and($home->site_zip)->toBe('18104')               // the county's own ZIP, kept
        ->and($home->municipality)->toBe('ALLENTOWN')
        ->and($home->prop_class)->toBe('2')
        ->and($home->dwell_units)->toBe(1)
        ->and($home->dwelling_type)->toBe(DwellingType::SingleFamily)
        ->and($home->net_value)->toBe(200000)
        ->and($home->sale_nominal)->toBeTrue()
        ->and($home->deed_date->toDateString())->toBe('2019-07-01')
        ->and($home->source_attributes['assessment']['USELAND'])->toBe('1101');

    expect(Parcel::where('pams_pin', '548123456702')->value('dwelling_type'))->toBe(DwellingType::Condo)
        ->and(Parcel::where('pams_pin', '548123456703')->value('prop_class'))->toBe('4A')
        ->and(Parcel::residential()->where('county', 'LEHIGH PA')->count())->toBe(2);

    // Owner data never reaches the database (columns or source_attributes).
    $dump = json_encode(DB::table('parcels')->get());
    foreach (OWNER_SENTINELS as $value) {
        expect($dump)->not->toContain($value);
    }

    // The join asked only for allowlisted fields, keyed by the page's PINs.
    $join = collect($this->pa->requests)->firstWhere('url', LEHIGH.'/0');
    expect($join['where'])->toContain("PIN IN ('548123456701','548123456702','548123456703')")
        ->and($join['fields'])->not->toContain('NAMOWN');
});

test('re-importing updates PA rows in place (stable ids); York maps style, stories and sale', function () {
    $this->artisan('piu:import-pa-parcels', ['--county' => ['york']])->assertSuccessful();
    $first = Parcel::where('pams_pin', '51-000-12-0034')->firstOrFail();
    expect($first->style)->toBe('Colonial')->and($first->stories)->toBe(2.0)->and($first->yr_constr)->toBe(1994)
        ->and($first->sale_price)->toBe(310000)->and($first->deed_date->toDateString())->toBe('2019-07-01')
        ->and($first->site_zip)->toBeNull(); // no ZIP published and no PA ZCTA in the test fixture
    expect(json_encode($first->source_attributes))->not->toContain('SENTINEL');

    $this->artisan('piu:import-pa-parcels', ['--county' => ['york']])->assertSuccessful();
    expect(Parcel::where('county', 'YORK PA')->count())->toBe(1)
        ->and(Parcel::where('pams_pin', '51-000-12-0034')->value('id'))->toBe($first->id);
});

test('--refresh re-imports only loaded PA counties; NJ commands ignore PA', function () {
    $this->artisan('piu:import-pa-parcels', ['--refresh' => true])->expectsOutputToContain('No loaded')->assertSuccessful();
    $this->artisan('piu:import-pa-parcels', ['--county' => ['york']])->assertSuccessful();
    $this->artisan('piu:import-pa-parcels', ['--refresh' => true])->expectsOutputToContain('YORK PA')->assertSuccessful();
    $this->artisan('piu:import-nj-parcels', ['--county' => ['york pa']])->assertFailed();
});

test('a county with mailing switched off: shown, never booked, and a queued postcard is cancelled', function () {
    $tenant = Tenant::factory()->create();
    $brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $tenant->id]));
    $office = User::factory()->create(['tenant_id' => $tenant->id, 'role' => Role::Office]);
    $attrs = ['county' => 'BUCKS PA', 'state' => 'PA', 'municipality' => 'DOYLESTOWN', 'yr_constr' => 1990, 'calc_acre' => 0.3, 'stories' => 2];
    $seed = makeParcel(40.31, -75.13, ['site_address' => '1 OAK LN'] + $attrs);
    $other = makeParcel(40.3104, -75.13, ['site_address' => '3 OAK LN'] + $attrs);

    expect(County::where('name', 'BUCKS PA')->value('mailing_enabled'))->toBeFalse();

    $area = app(TargetAreaBuilder::class)->create($office, $brand, app(SeedResolver::class)->seed($seed), 'Oak Hill');
    expect($area->name)->toStartWith('OAKHILL-BUCKSPA-');
    $check = app(Eligibility::class)->forArea($area);
    expect($check[$other->id]['status'])->toBe(Eligibility::COUNTY_OFF)
        ->and($check[$other->id]['detail'])->toBe('Mailing is not switched on yet for Bucks County, PA')
        ->and(Eligibility::counts($check)['county_off'])->toBe($check->count())->and($check->count())->toBeGreaterThan(0);

    // Switching it on makes the homes eligible at once.
    County::where('name', 'BUCKS PA')->update(['mailing_enabled' => true]);
    expect(app(Eligibility::class)->forArea($area)[$other->id]['status'])->toBe(Eligibility::ELIGIBLE);

    // A postcard already booked when the county is switched off is cancelled, never sent to Lob.
    $r = app(CurrentTenant::class)->withoutScope(function () use ($tenant, $brand, $area, $other) {
        $m = Mailing::create(['tenant_id' => $tenant->id, 'brand_id' => $brand->id, 'target_area_id' => $area->id,
            'name' => $area->name.'-S1', 'sequence' => 1, 'status' => MailingStatus::Sending, 'mail_date' => now()->toDateString()]);

        return MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $tenant->id, 'parcel_id' => $other->id, 'mail_date' => now()->toDateString()]);
    });
    County::where('name', 'BUCKS PA')->update(['mailing_enabled' => false]);
    Http::fake();
    config(['piu.lob.key' => 'test_key_123']);
    (new SendPostcard($r->id))->handle(app(LobClient::class));

    expect($r->fresh()->status)->toBe(MailingRecipient::CANCELLED)
        ->and($r->fresh()->error)->toBe('Mailing is switched off for this county.');
    Http::assertNothingSent();
});

test('service area: NJ + PA', function () {
    expect(ServiceArea::states())->toBe(['NJ', 'PA'])
        ->and(ServiceArea::covers('PA'))->toBeTrue()
        ->and(ServiceArea::covers('NY'))->toBeFalse();
    $b = ServiceArea::box();
    // Harrisburg, Carlisle (Cumberland), Milford (Pike), Cape May.
    foreach ([[40.27, -76.88], [40.20, -77.19], [41.32, -74.80], [38.94, -74.90]] as [$lat, $lng]) {
        expect($lat)->toBeBetween($b['south'], $b['north'])->and($lng)->toBeBetween($b['west'], $b['east']);
    }
});
