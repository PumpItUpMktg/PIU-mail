<?php

use App\Maps\GoogleSatellite;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Cache::flush();
    config(['services.google_maps.key' => 'test-key-123', 'services.google_maps.satellite' => true, 'app.url' => 'https://mail.example.com']);
});

function fakeSession(int $status = 200): void
{
    Http::fake(['tile.googleapis.com/v1/createSession*' => Http::response(
        $status === 200 ? ['session' => 'SESSION-TOKEN', 'expiry' => (string) now()->addDays(14)->timestamp, 'tileWidth' => 256, 'tileHeight' => 256, 'imageFormat' => 'jpeg'] : ['error' => ['code' => $status]],
        $status,
    )]);
}

test('creates a hybrid satellite session and hands the browser a tile template', function () {
    fakeSession();

    $map = app(GoogleSatellite::class)->basemap();

    expect($map['tiles'])->toBe('https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}?session=SESSION-TOKEN&key=test-key-123')
        ->and($map['tileSize'])->toBe(256)
        ->and($map['viewportUrl'])->toBe('https://tile.googleapis.com/tile/v1/viewport');

    Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://tile.googleapis.com/v1/createSession?key=test-key-123')
        && $r['mapType'] === 'satellite' && $r['layerTypes'] === ['layerRoadmap'] && $r['region'] === 'US'
        && $r->header('Referer') === ['https://mail.example.com/']);
});

test('one session is shared and cached: Google is asked once', function () {
    fakeSession();

    app(GoogleSatellite::class)->basemap();
    app(GoogleSatellite::class)->basemap();

    Http::assertSentCount(1);
});

test('no key or switched off: no satellite and no call to Google', function () {
    Http::fake();
    config(['services.google_maps.key' => null]);
    expect(app(GoogleSatellite::class)->basemap())->toBeNull();

    config(['services.google_maps.key' => 'k', 'services.google_maps.satellite' => false]);
    expect(app(GoogleSatellite::class)->basemap())->toBeNull();

    Http::assertNothingSent();
});

test('Google refusing falls back to the street map, backs off, and never logs the key', function () {
    fakeSession(403);
    Log::spy();

    expect(app(GoogleSatellite::class)->basemap())->toBeNull()
        ->and(app(GoogleSatellite::class)->basemap())->toBeNull();

    Http::assertSentCount(1); // backed off, not retried on every page load
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $m) => $m === 'Google satellite session refused: HTTP 403' && ! str_contains($m, 'test-key-123'));
});

test('the map and detail pages pass the satellite basemap to the browser', function () {
    fakeSession();
    $user = User::factory()->superAdmin()->create();

    $this->actingAs($user)->get('/')->assertInertia(fn (Assert $p) => $p->component('Map')
        ->where('satellite.tileSize', 256)
        ->where('satellite.session', 'SESSION-TOKEN'));
});

test('check command passes end to end and reports each step', function () {
    Http::fake([
        'tile.googleapis.com/v1/createSession*' => Http::response(['session' => 'S', 'expiry' => (string) now()->addDays(14)->timestamp, 'tileWidth' => 256]),
        'tile.googleapis.com/v1/2dtiles/*' => Http::response('JPEGBYTES', 200, ['Content-Type' => 'image/jpeg']),
        'tile.googleapis.com/tile/v1/viewport*' => Http::response(['copyright' => 'Imagery ©2026 Maxar', 'maxZoomRects' => []]),
    ]);

    $this->artisan('piu:check-google-maps')
        ->expectsOutputToContain('Satellite tile   OK')
        ->expectsOutputToContain('Imagery ©2026 Maxar')
        ->expectsOutputToContain('Satellite is working.')
        ->assertSuccessful();
});

test('check command explains Google errors as the setting to fix, never printing the key', function (array $error, string $hint) {
    Http::fake(['tile.googleapis.com/v1/createSession*' => Http::response(['error' => $error], 403)]);

    $this->artisan('piu:check-google-maps')
        ->expectsOutputToContain($hint)
        ->doesntExpectOutputToContain('test-key-123')
        ->assertFailed();
})->with([
    'referrer' => [['status' => 'PERMISSION_DENIED', 'message' => 'Requests from referer https://mail.example.com/ are blocked.', 'details' => [['reason' => 'API_KEY_HTTP_REFERRER_BLOCKED']]], "Website restrictions don't include https://mail.example.com/*"],
    'api off' => [['status' => 'PERMISSION_DENIED', 'message' => 'Map Tiles API has not been used in project 123 before or it is disabled.', 'details' => [['reason' => 'SERVICE_DISABLED']]], 'enable "Map Tiles API"'],
    'restricted' => [['status' => 'PERMISSION_DENIED', 'message' => 'Requests to this API tile.googleapis.com method are blocked.', 'details' => [['reason' => 'API_KEY_SERVICE_BLOCKED']]], 'API restrictions don\'t allow "Map Tiles API"'],
    'bad key test-key-123' => [['status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid: test-key-123', 'details' => [['reason' => 'API_KEY_INVALID']]], 'the key is wrong'],
]);

test('status shows the satellite state', function () {
    config(['services.google_maps.key' => null]);
    $this->artisan('piu:status')->expectsOutputToContain('Satellite      not configured');
});
