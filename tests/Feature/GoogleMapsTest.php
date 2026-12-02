<?php

use App\Maps\GoogleMaps;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Cache::flush();
    config(['services.google_maps.key' => 'test-key-123', 'app.url' => 'https://mail.example.com']);
});

function sessionResponse(string $token = 'TOKEN'): array
{
    return ['session' => $token, 'expiry' => (string) now()->addDays(14)->timestamp, 'tileWidth' => 256, 'tileHeight' => 256, 'imageFormat' => 'jpeg'];
}

function fakeGoogle(int $sessionStatus = 200): void
{
    Http::fake([
        'tile.googleapis.com/v1/createSession*' => fn (Request $r) => $sessionStatus === 200
            ? Http::response(sessionResponse(strtoupper($r['mapType']).'-TOKEN'))
            : Http::response(['error' => ['code' => $sessionStatus]], $sessionStatus),
        'tile.googleapis.com/v1/2dtiles/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
        'tile.googleapis.com/tile/v1/viewport*' => Http::response(['copyright' => 'Imagery ©2026 Maxar', 'maxZoomRects' => []]),
        'places.googleapis.com/v1/places:autocomplete' => Http::response(['suggestions' => [
            ['placePrediction' => ['placeId' => 'ChIJ_abcdefghij12', 'text' => ['text' => '12 N Main St, Parsippany, NJ, USA']]],
        ]]),
        'places.googleapis.com/v1/places/*' => Http::response(['location' => ['latitude' => 40.86, 'longitude' => -74.42], 'formattedAddress' => '12 N Main St, Parsippany, NJ 07054, USA']),
    ]);
}

test('opens a road map and a hybrid satellite session and hands the browser both tile templates', function () {
    fakeGoogle();

    $maps = app(GoogleMaps::class)->basemaps();

    expect(array_keys($maps))->toBe(['roadmap', 'satellite'])
        ->and($maps['roadmap']['tiles'])->toBe('https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session=ROADMAP-TOKEN&key=test-key-123')
        ->and($maps['satellite']['session'])->toBe('SATELLITE-TOKEN')
        ->and($maps['satellite']['tileSize'])->toBe(256);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'createSession') && $r['mapType'] === 'satellite'
        && $r['layerTypes'] === ['layerRoadmap'] && $r->header('Referer') === ['https://mail.example.com/']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'createSession') && $r['mapType'] === 'roadmap');
});

test('sessions are shared and cached: Google is asked once per map type', function () {
    fakeGoogle();

    app(GoogleMaps::class)->basemaps();
    app(GoogleMaps::class)->basemaps();

    Http::assertSentCount(2);
});

test('no key: no maps and no calls to Google', function () {
    Http::fake();
    config(['services.google_maps.key' => null]);

    expect(app(GoogleMaps::class)->basemaps())->toBe([])
        ->and(app(GoogleMaps::class)->autocomplete('12 Main St', 'x'))->toBe([]);
    Http::assertNothingSent();
});

test('Google refusing: no imagery, backs off, and never logs the key', function () {
    fakeGoogle(403);
    Log::spy();

    expect(app(GoogleMaps::class)->basemaps())->toBe([])
        ->and(app(GoogleMaps::class)->basemaps())->toBe([]);

    Http::assertSentCount(2); // one try per map type, then backed off
    Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $m) => str_contains($m, 'HTTP 403') && ! str_contains($m, 'test-key-123'));
});

test('the map and detail pages pass the Google basemaps to the browser', function () {
    fakeGoogle();
    $user = User::factory()->superAdmin()->create();

    $this->actingAs($user)->get('/new')->assertInertia(fn (Assert $p) => $p->component('Map')
        ->where('basemaps.roadmap.session', 'ROADMAP-TOKEN')
        ->where('basemaps.satellite.session', 'SATELLITE-TOKEN')
        ->where('addressAutocomplete', true)
        ->missing('mapStyle'));
});

test('address autocomplete: New Jersey only, one billing session, through our server', function () {
    fakeGoogle();
    $user = User::factory()->superAdmin()->create();
    $session = (string) Str::uuid();

    $this->actingAs($user)->getJson('/api/places/suggest?'.http_build_query(['q' => '12 N Main', 'session' => $session]))
        ->assertOk()->assertJsonPath('suggestions.0.text', '12 N Main St, Parsippany, NJ, USA');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'places:autocomplete')
        && $r['sessionToken'] === $session && $r['includedRegionCodes'] === ['us']
        && $r['locationRestriction']['rectangle']['low']['latitude'] === 38.85
        && $r->header('X-Goog-Api-Key') === ['test-key-123']);
});

test('picking a suggestion finds OUR home at Google\'s point and ends the session', function () {
    fakeGoogle();
    $home = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST']);
    $user = User::factory()->superAdmin()->create();
    $session = (string) Str::uuid();

    $this->actingAs($user)->getJson('/api/places/pick?'.http_build_query(['place_id' => 'ChIJ_abcdefghij12', 'session' => $session]))
        ->assertOk()->assertJsonPath('feature.id', $home->id);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'places/ChIJ_abcdefghij12') && str_contains($r->url(), 'sessionToken='.$session)
        && $r->header('X-Goog-FieldMask') === ['location,formattedAddress']);
});

test('a curbside point within 60 m still finds the home', function () {
    Http::fake(['places.googleapis.com/v1/places/*' => Http::response(['location' => ['latitude' => 40.8604, 'longitude' => -74.42], 'formattedAddress' => '12 N Main St'])]);
    $home = makeParcel(40.86, -74.42); // ~45 m south of Google's point
    $user = User::factory()->superAdmin()->create();

    $this->actingAs($user)->getJson('/api/places/pick?place_id=ChIJ_abcdefghij12&session='.Str::uuid())
        ->assertOk()->assertJsonPath('feature.id', $home->id);
});

test('no home at Google\'s point says so plainly', function () {
    Http::fake(['places.googleapis.com/v1/places/*' => Http::response(['location' => ['latitude' => 40.90, 'longitude' => -74.42], 'formattedAddress' => '99 Far Rd'])]);
    makeParcel(40.86, -74.42);
    $user = User::factory()->superAdmin()->create();

    $this->actingAs($user)->getJson('/api/places/pick?place_id=ChIJ_abcdefghij12&session='.Str::uuid())
        ->assertNotFound()->assertJsonPath('message', 'No home found at 99 Far Rd. Click the house on the map.');
});

test('check command passes end to end and reports each step', function () {
    fakeGoogle();

    $this->artisan('piu:check-google-maps')
        ->expectsOutputToContain('Roadmap tile')
        ->expectsOutputToContain('Imagery ©2026 Maxar')
        ->expectsOutputToContain('12 N Main St, Parsippany')
        ->expectsOutputToContain('Google maps and address search are working.')
        ->assertSuccessful();
});

test('check command explains Google errors as the setting to fix, never printing the key', function (array $error, string $hint) {
    Http::fake(['*' => Http::response(['error' => $error], 403)]);

    $this->artisan('piu:check-google-maps')
        ->expectsOutputToContain($hint)
        ->doesntExpectOutputToContain('test-key-123')
        ->assertFailed();
})->with([
    'referrer' => [['status' => 'PERMISSION_DENIED', 'message' => 'Requests from referer https://mail.example.com/ are blocked.', 'details' => [['reason' => 'API_KEY_HTTP_REFERRER_BLOCKED']]], "Website restrictions don't include https://mail.example.com/*"],
    'tiles off' => [['status' => 'PERMISSION_DENIED', 'message' => 'Map Tiles API has not been used in project 123 before or it is disabled.', 'details' => [['reason' => 'SERVICE_DISABLED']]], 'enable "Map Tiles API"'],
    'places off' => [['status' => 'PERMISSION_DENIED', 'message' => 'Places API (New) has not been used in project 123 before or it is disabled.', 'details' => [['reason' => 'SERVICE_DISABLED']]], 'enable "Places API (New)"'],
    'restricted' => [['status' => 'PERMISSION_DENIED', 'message' => 'Requests to this API tile.googleapis.com method are blocked.', 'details' => [['reason' => 'API_KEY_SERVICE_BLOCKED']]], 'API restrictions don\'t allow "Map Tiles API"'],
    'generic denial names the failing API' => [['code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Permission denied on the service.'], 'enable "Map Tiles API" in APIs & Services > Library, and tick it in the key\'s API restrictions'],
    'bad key test-key-123' => [['status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid: test-key-123', 'details' => [['reason' => 'API_KEY_INVALID']]], 'the key is wrong'],
]);

test('status shows the Google state', function () {
    config(['services.google_maps.key' => null]);
    $this->artisan('piu:status')->expectsOutputToContain('Google maps    NOT CONFIGURED');
});

test('a generic 403 on autocomplete only (production case) points at Places API (New)', function () {
    Http::fake([
        'places.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'status' => 'PERMISSION_DENIED', 'message' => 'Permission denied on the service.']], 403),
        'tile.googleapis.com/v1/createSession*' => Http::response(sessionResponse()),
        'tile.googleapis.com/v1/2dtiles/*' => Http::response('JPEGBYTES'),
        'tile.googleapis.com/tile/v1/viewport*' => Http::response(['copyright' => 'c']),
    ]);

    $this->artisan('piu:check-google-maps')
        ->expectsOutputToContain('Satellite tile')
        ->expectsOutputToContain('enable "Places API (New)" in APIs & Services > Library, and tick it in the key\'s API restrictions')
        ->assertFailed();
});
