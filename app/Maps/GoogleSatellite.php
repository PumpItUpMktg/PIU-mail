<?php

namespace App\Maps;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Google Map Tiles API satellite (hybrid: imagery + roads and labels) for the
 * app's map.
 *
 * One session token is shared by every user and cached until a day before it
 * expires (Google issues them for two weeks). Sharing it keeps tile URLs
 * stable, so browsers can cache tiles across page loads. Only tile requests
 * are billed; at PIU-mail's volume they stay inside the free 100,000 a month.
 *
 * The API key is never logged: Google puts it in the request URL, so errors
 * are reported by status code only.
 */
final class GoogleSatellite
{
    public const CACHE_KEY = 'maps:google:satellite-session';

    public const CREATE_SESSION_URL = 'https://tile.googleapis.com/v1/createSession';

    public const TILE_URL = 'https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}';

    public const VIEWPORT_URL = 'https://tile.googleapis.com/tile/v1/viewport';

    /** Seconds to wait before retrying after Google refused a session. */
    private const FAILURE_BACKOFF = 600;

    /**
     * What the browser needs to draw the satellite layer, or null (no key,
     * switched off, or Google unavailable): the app then shows the street map.
     *
     * @return array{tiles: string, tileSize: int, session: string, key: string, viewportUrl: string}|null
     */
    public function basemap(): ?array
    {
        $key = (string) config('services.google_maps.key');
        if ($key === '' || ! config('services.google_maps.satellite', true)) {
            return null;
        }

        $session = Cache::get(self::CACHE_KEY);
        if ($session === null) {
            $session = $this->createSession($key);
            if ($session === null) {
                Cache::put(self::CACHE_KEY, false, self::FAILURE_BACKOFF);

                return null;
            }
        }
        if ($session === false) {
            return null;
        }

        return [
            'tiles' => self::TILE_URL.'?session='.urlencode($session['token']).'&key='.urlencode($key),
            'tileSize' => $session['tileSize'],
            'session' => $session['token'],
            'key' => $key,
            'viewportUrl' => self::VIEWPORT_URL,
        ];
    }

    /** @return array{token: string, tileSize: int}|null */
    private function createSession(string $key): ?array
    {
        try {
            // A key restricted to "Websites" checks the Referer, so the server
            // presents the app's own address (APP_URL) like a browser would.
            $res = Http::timeout(10)->acceptJson()
                ->withHeaders(['Referer' => rtrim((string) config('app.url'), '/').'/'])
                ->post(self::CREATE_SESSION_URL.'?key='.urlencode($key), [
                    'mapType' => 'satellite',
                    'language' => 'en-US',
                    'region' => 'US',
                    'layerTypes' => ['layerRoadmap'], // hybrid: roads + labels over imagery
                ]);
        } catch (Throwable $e) {
            Log::warning('Google satellite session failed: '.class_basename($e));

            return null;
        }

        if (! $res->successful() || ! is_string($res->json('session'))) {
            Log::warning('Google satellite session refused: HTTP '.$res->status());

            return null;
        }

        $session = ['token' => $res->json('session'), 'tileSize' => (int) ($res->json('tileWidth') ?: 256)];
        $expiry = is_numeric($res->json('expiry')) ? CarbonImmutable::createFromTimestamp((int) $res->json('expiry')) : now()->addDays(14);
        $ttl = max(3600, (int) now()->diffInSeconds($expiry->subDay(), false));
        Cache::put(self::CACHE_KEY, $session, $ttl);

        return $session;
    }
}
