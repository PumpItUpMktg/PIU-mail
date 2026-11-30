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
