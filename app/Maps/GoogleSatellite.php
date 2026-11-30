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

    /**
     * End-to-end check for ops (piu:check-google-maps): a fresh session, one
     * tile and the attribution call, each reported in plain words. Never
     * returns or logs the key.
     *
     * @return list<array{step: string, ok: bool, detail: string}>
     */
    public function diagnose(): array
    {
        $key = (string) config('services.google_maps.key');
        if ($key === '') {
            return [['step' => 'API key', 'ok' => false, 'detail' => 'GOOGLE_MAPS_API_KEY is not set in the environment.']];
        }
        $out = [['step' => 'API key', 'ok' => true, 'detail' => 'set ('.strlen($key).' characters)']];
        $referer = rtrim((string) config('app.url'), '/').'/';
        $http = fn () => Http::timeout(10)->acceptJson()->withHeaders(['Referer' => $referer]);

        try {
            $res = $http()->post(self::CREATE_SESSION_URL.'?key='.urlencode($key), [
                'mapType' => 'satellite', 'language' => 'en-US', 'region' => 'US', 'layerTypes' => ['layerRoadmap'],
            ]);
        } catch (Throwable $e) {
            return [...$out, ['step' => 'Create session', 'ok' => false, 'detail' => 'could not reach Google ('.class_basename($e).')']];
        }
        if (! $res->successful() || ! is_string($res->json('session'))) {
            return [...$out, ['step' => 'Create session', 'ok' => false, 'detail' => self::explain($res->status(), $res->json(), $referer)]];
        }
        $session = (string) $res->json('session');
        $out[] = ['step' => 'Create session', 'ok' => true, 'detail' => 'OK (Referer sent: '.$referer.')'];

        // A home in Morris County at zoom 18.
        [$z, $x, $y] = [18, 76881, 98416];
        $tile = $http()->get(str_replace(['{z}', '{x}', '{y}'], [$z, $x, $y], self::TILE_URL), ['session' => $session, 'key' => $key]);
        $out[] = $tile->successful()
            ? ['step' => 'Satellite tile', 'ok' => true, 'detail' => 'OK ('.strlen($tile->body()).' bytes, '.$tile->header('Content-Type').')']
            : ['step' => 'Satellite tile', 'ok' => false, 'detail' => self::explain($tile->status(), $tile->json(), $referer)];

        $vp = $http()->get(self::VIEWPORT_URL, ['session' => $session, 'key' => $key, 'zoom' => 16,
            'north' => 40.87, 'south' => 40.85, 'east' => -74.41, 'west' => -74.43]);
        $out[] = $vp->successful()
            ? ['step' => 'Attribution', 'ok' => true, 'detail' => 'OK ("'.($vp->json('copyright') ?? '').'")']
            : ['step' => 'Attribution', 'ok' => false, 'detail' => self::explain($vp->status(), $vp->json(), $referer)];

        if (collect($out)->every('ok')) {
            Cache::forget(self::CACHE_KEY); // let the app pick up a working key at once
        }

        return $out;
    }

    /** Google's error, translated into the setting to change. */
    private static function explain(int $status, mixed $body, string $referer): string
    {
        $reasons = collect(data_get($body, 'error.details', []))->pluck('reason')->filter()->implode(', ');
        $message = (string) data_get($body, 'error.message', '');
        $text = strtoupper($reasons.' '.$message.' '.data_get($body, 'error.status', ''));

        $hint = match (true) {
            str_contains($text, 'REFERER') || str_contains($text, 'REFERRER') => "the key's Website restrictions don't include {$referer}* (add it, and check APP_URL).",
            str_contains($text, 'SERVICE_DISABLED') || str_contains($text, 'HAS NOT BEEN USED') || str_contains($text, 'IS DISABLED') => 'enable "Map Tiles API" in APIs & Services > Library for this project.',
            str_contains($text, 'API_KEY_SERVICE_BLOCKED') || str_contains($text, 'ARE BLOCKED') => 'the key\'s API restrictions don\'t allow "Map Tiles API" (add it).',
            str_contains($text, 'API_KEY_INVALID') || str_contains($text, 'NOT VALID') => 'the key is wrong (check GOOGLE_MAPS_API_KEY for typos or a deleted key).',
            str_contains($text, 'BILLING') => 'billing is not enabled on the Google Cloud project.',
            $status === 429 => 'a quota limit was hit (Quotas & system limits).',
            default => 'see Google\'s message.',
        };

        return trim("HTTP {$status}: {$hint}".($message !== '' ? ' Google says: '.str_replace((string) config('services.google_maps.key'), '***', $message) : ''));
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
