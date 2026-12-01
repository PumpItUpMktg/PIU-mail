<?php

use App\Enums\PostcardSize;
use App\Enums\Role;
use App\Mailing\MailingPlanner;
use App\Models\Brand;
use App\Models\PostcardDesign;
use App\Models\Tenant;
use App\Models\User;
use App\Postcards\StarterDesign;
use App\Support\CurrentTenant;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-01 15:00:00');
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create([
        'tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus', 'phone' => '973-555-0100',
        'primary_color' => '#1d4ed8', 'return_address' => "Sump Pump Gurus\n1 Main St\nMorristown NJ 07960",
    ]));
    $this->office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    $this->fields = ['headline' => 'We just fixed a basement on {street}', 'offer' => '$100 off', 'body' => 'Same homes, same problems.',
        'cta' => 'Call for a free inspection', 'phone' => '973-555-0100', 'website' => 'sumppumpgurus.com', 'color' => '', 'photo_url' => ''];
});

test('the layout escapes text, turns {street} into Lob\'s merge variable, and is the card size with bleed', function () {
    $front = StarterDesign::html('front', PostcardSize::Medium, ['headline' => '<script>x</script> on {street}', 'phone' => '1'] + $this->fields, $this->brand);

    expect($front)->toContain('&lt;script&gt;x&lt;/script&gt; on {{street}}')->not->toContain('<script>')
        ->toContain('width:9.25in;height:6.25in')
        ->toContain('#1d4ed8'); // brand colour when none given

    expect(StarterDesign::html('front', PostcardSize::Small, $this->fields, $this->brand))->toContain('width:6.25in;height:4.25in')
        ->and(StarterDesign::html('front', PostcardSize::Large, $this->fields, $this->brand))->toContain('width:11.25in;height:6.25in')
        ->and(StarterDesign::html('front', PostcardSize::Medium, $this->fields, $this->brand, preview: true))->toContain('on Maple Ave');
});

test('the back keeps Lob\'s address area clear and carries the return address', function () {
    $back = StarterDesign::html('back', PostcardSize::Medium, $this->fields, $this->brand);

    expect($back)->toContain('width:4.65in')          // 9.25 - 4.6 clear on the right
        ->toContain('Sump Pump Gurus<br />')
        ->toContain('Morristown NJ 07960')
        ->not->toContain('Lob prints here');       // the dashed guide is preview-only
    expect(StarterDesign::html('back', PostcardSize::Medium, $this->fields, $this->brand, preview: true))->toContain('Lob prints here');
});

test('every field at its maximum length still fits Lob\'s 10,000-character limit', function () {
    $max = collect(StarterDesign::FIELDS)->map(fn ($n) => str_repeat('&', $n))->all() + ['color' => '#123456', 'photo_url' => 'https://example.com/'.str_repeat('a', 400).'.jpg'];
    $brand = $this->brand->replicate()->fill(['name' => str_repeat('&', 100), 'return_address' => str_repeat('&', 300)]);

    foreach (PostcardSize::cases() as $size) {
        foreach (['front', 'back'] as $side) {
            expect(strlen(StarterDesign::html($side, $size, $max, $brand)))->toBeLessThan(StarterDesign::MAX_HTML);
        }
    }
});

test('only safe https photos are used', function () {
    $ok = StarterDesign::html('front', PostcardSize::Medium, ['photo_url' => 'https://cdn.example.com/house.jpg'] + $this->fields, $this->brand);
    $bad = StarterDesign::html('front', PostcardSize::Medium, ['photo_url' => "https://x.com/a.jpg') ;background:url('javascript:1"] + $this->fields, $this->brand);
    $http = StarterDesign::html('front', PostcardSize::Medium, ['photo_url' => 'http://cdn.example.com/house.jpg'] + $this->fields, $this->brand);

    expect($ok)->toContain("url('https://cdn.example.com/house.jpg')")
        ->and($bad)->not->toContain('javascript')
        ->and($http)->not->toContain('http://cdn.example.com');
});

test('street merge value: house number dropped, title case', function () {
    expect(StarterDesign::streetName('14 N MAIN ST'))->toBe('N Main St')
        ->and(StarterDesign::streetName('12-14 PARK PL'))->toBe('Park Pl')
        ->and(StarterDesign::streetName(''))->toBe('your street');
});

test('Office saves a starter design; previews work; artwork designs have no layout preview', function () {
    $this->actingAs($this->office)->post('/designs', ['kind' => 'starter', 'brand_id' => $this->brand->id, 'name' => 'Neighbors 6x9', 'size' => '6x9'] + $this->fields)
        ->assertSessionHas('success');
    $d = PostcardDesign::withoutGlobalScopes()->firstOrFail();
    expect($d->kind)->toBe('starter')->and($d->starter['headline'])->toBe('We just fixed a basement on {street}')->and($d->front)->toBeNull();

    $this->actingAs($this->office)->getJson("/designs/{$d->id}/preview")->assertOk()
        ->assertJsonPath('inches', [9.25, 6.25])->assertJson(fn ($j) => $j->where('front', fn ($h) => str_contains($h, 'Maple Ave'))->etc());
    $this->actingAs($this->office)->getJson('/designs/preview?'.http_build_query(['brand_id' => $this->brand->id, 'size' => '4x6', 'headline' => 'Hi']))
        ->assertOk()->assertJsonPath('inches', [6.25, 4.25]);

    $this->actingAs($this->office)->post('/designs', ['kind' => 'starter', 'brand_id' => $this->brand->id, 'name' => 'x', 'size' => '6x9', 'phone' => '1'])
        ->assertSessionHasErrors('headline');
    $this->actingAs($this->office)->post('/designs', ['kind' => 'starter', 'brand_id' => $this->brand->id, 'name' => 'x', 'size' => '6x9', 'photo_url' => 'http://x.com/a.jpg'] + $this->fields)
        ->assertSessionHasErrors('photo_url');

    $art = PostcardDesign::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'name' => 'a', 'size' => '6x9', 'front' => 'tmpl_aaaaaaaa1', 'back' => 'tmpl_bbbbbbbb1']);
    $this->actingAs($this->office)->getJson("/designs/{$art->id}/preview")->assertNotFound();

    $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'role' => Role::Office]);
    $this->actingAs($outsider)->getJson("/designs/{$d->id}/preview")->assertNotFound();
});

test('sending a starter design gives Lob the HTML and each home\'s street', function () {
    config(['piu.lob.key' => 'live_k']);
    $design = PostcardDesign::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'name' => 's',
        'size' => '6x9', 'kind' => 'starter', 'starter' => $this->fields]);
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000];
    $seed = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    DB::table('parcels')->update(['site_zip' => '07054']);
    $tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $area = app(TargetAreaBuilder::class)->create($tech, $this->brand, app(SeedResolver::class)->seed($seed));
    app(Approval::class)->approve($this->office, $area);
    Http::fake([
        'api.lob.com/v1/us_verifications' => Http::response(['deliverability' => 'deliverable', 'primary_line' => '14 N MAIN ST', 'components' => ['city' => 'PARSIPPANY', 'state' => 'NJ', 'zip_code' => '07054']]),
        'api.lob.com/v1/postcards' => fn () => Http::response(['id' => 'psc_'.Str::random(10)]),
    ]);

    app(MailingPlanner::class)->create($this->office, $area->fresh(), $design, CarbonImmutable::today(config('piu.timezone')));

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/postcards')
        && str_contains($r['front'], 'We just fixed a basement on {{street}}') && str_contains($r['back'], 'Sump Pump Gurus')
        && $r['merge_variables'] === ['street' => 'N Main St']);
});
