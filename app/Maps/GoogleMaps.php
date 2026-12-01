<?php

namespace App\Maps;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Everything Google for the app (owner decision 2026-11-30: all maps are
 * Google, one provider, one key):
 *
 *  - Map Tiles API: the "Map" (roadmap) and "Satellite" (hybrid = imagery +
 *    roads/labels) basemaps. One session token per map type, shared by every
 *    user and cached until a day before it expires (Google issues them for
 *    two weeks), so tile URLs stay stable and browsers cache tiles.
 *  - Places API (New): address autocomplete for picking the job's home,
 *    limited to New Jersey street addresses. Calls go through our server.
 *    A search is one billing session: the suggestions are free when the
 *    session ends with one Place Details (Essentials: location + address)
 *    lookup. We use Google's point only to find OUR parcel and never store
 *    Google's address or coordinates.
 *
 * Website-restricted keys check the Referer, so server calls send APP_URL.
 * The key is never logged: Google puts it in URLs, so errors are reported by
 * status code only.
 */
final class GoogleMaps
{
    public const SESSION_CACHE = 'maps:google:session:';

    public const CREATE_SESSION_URL = 'https://tile.googleapis.com/v1/createSession';

    public const TILE_URL = 'https://tile.googleapis.com/v1/2dtiles/{z}/{x}/{y}';

    public const VIEWPORT_URL = 'https://tile.googleapis.com/tile/v1/viewport';

    public const AUTOCOMPLETE_URL = 'https://places.googleapis.com/v1/places:autocomplete';

    public const PLACE_URL = 'https://places.googleapis.com/v1/places/';

    /** Map types offered in the app, and the createSession body for each. */
    public const MAP_TYPES = [
        'roadmap' => ['mapType' => 'roadmap', 'language' => 'en-US', 'region' => 'US'],
        'satellite' => ['mapType' => 'satellite', 'language' => 'en-US', 'region' => 'US', 'layerTypes' => ['layerRoadmap']],
    ];

    /** New Jersey, slightly padded (autocomplete only suggests inside it). */
    private const NJ_BOX = ['low' => ['latitude' => 38.85, 'longitude' => -75.60], 'high' => ['latitude' => 41.40, 'longitude' => -73.85]];

    /** Seconds to wait before retrying after Google refused a session. */
    private const FAILURE_BACKOFF = 600;

    public function configured(): bool
    {
        return $this->key() !== '';
    }

    /**
     * What the browser needs to draw each basemap; a map type Google refused
     * is left out. Empty when no key is set.
     *
     * @return array<string, array{tiles: string, tileSize: int, session: string, key: string, viewportUrl: string}>
     */
    public function basemaps(): array
    {
        if (! $this->configured()) {
            return [];
        }

        $out = [];
        foreach (array_keys(self::MAP_TYPES) as $type) {
            $session = Cache::get(self::SESSION_CACHE.$type);
            if ($session === null) {
                $session = $this->createSession($type) ?? false;
                if ($session === false) {
                    Cache::put(self::SESSION_CACHE.$type, false, self::FAILURE_BACKOFF);
                }
            }
            if (is_array($session)) {
                $out[$type] = [
                    'tiles' => self::TILE_URL.'?session='.urlencode($session['token']).'&key='.urlencode($this->key()),
                    'tileSize' => $session['tileSize'],
                    'session' => $session['token'],
                    'key' => $this->key(),
                    'viewportUrl' => self::VIEWPORT_URL,
                ];
            }
        }

        return $out;
    }

    /**
     * Address suggestions for what the user typed, New Jersey only.
     *
     * @return list<array{place_id: string, text: string}>|null null when Google failed
     */
    public function autocomplete(string $input, string $sessionToken): ?array
    {
        if (! $this->configured() || mb_strlen(trim($input)) < 3) {
            return [];
        }

        try {
            $res = $this->http()
                ->withHeaders(['X-Goog-FieldMask' => 'suggestions.placePrediction.placeId,suggestions.placePrediction.text.text'])
                ->post(self::AUTOCOMPLETE_URL, [
                    'input' => $input,
                    'sessionToken' => $sessionToken,
                    'includedRegionCodes' => ['us'],
                    'locationRestriction' => ['rectangle' => self::NJ_BOX],
                    'languageCode' => 'en',
                ]);
        } catch (Throwable $e) {
            Log::warning('Google autocomplete failed: '.class_basename($e));

            return null;
        }
        if (! $res->successful()) {
            Log::warning('Google autocomplete refused: HTTP '.$res->status());

            return null;
        }

        return collect($res->json('suggestions', []))
            ->map(fn (array $s) => ['place_id' => (string) data_get($s, 'placePrediction.placeId'), 'text' => (string) data_get($s, 'placePrediction.text.text')])
            ->filter(fn (array $s) => $s['place_id'] !== '' && $s['text'] !== '')
            ->values()->all();
    }

    /**
     * The point for a chosen suggestion; ends the billing session. Returned
     * for immediate use only (Google's terms: don't store it).
     *
     * @return array{lat: float, lng: float, address: string}|null
     */
    public function placeLocation(string $placeId, string $sessionToken): ?array
    {
        if (! $this->configured() || ! preg_match('/^[A-Za-z0-9_-]{10,300}$/', $placeId)) {
            return null;
        }

        try {
            $res = $this->http()
                ->withHeaders(['X-Goog-FieldMask' => 'location,formattedAddress'])
                ->get(self::PLACE_URL.$placeId, ['sessionToken' => $sessionToken]);
        } catch (Throwable $e) {
            Log::warning('Google place lookup failed: '.class_basename($e));

            return null;
        }
        if (! $res->successful() || ! is_numeric($res->json('location.latitude'))) {
            Log::warning('Google place lookup refused: HTTP '.$res->status());

            return null;
        }

        return ['lat' => (float) $res->json('location.latitude'), 'lng' => (float) $res->json('location.longitude'), 'address' => (string) $res->json('formattedAddress')];
    }

    /**
     * End-to-end check for ops (piu:check-google-maps), each step in plain
     * words. Never returns or logs the key.
     *
     * @return list<array{step: string, ok: bool, detail: string}>
     */
    public function diagnose(): array
    {
        if (! $this->configured()) {
            return [['step' => 'API key', 'ok' => false, 'detail' => 'GOOGLE_MAPS_API_KEY is not set in the environment.']];
        }
        $out = [['step' => 'API key', 'ok' => true, 'detail' => 'set ('.strlen($this->key()).' characters), Referer sent: '.$this->referer()]];
        $step = function (string $name, callable $call, callable $ok) use (&$out) {
            try {
                $res = $call();
            } catch (Throwable $e) {
                $out[] = ['step' => $name, 'ok' => false, 'detail' => 'could not reach Google ('.class_basename($e).')'];

                return null;
            }
            $out[] = $res->successful() && ($detail = $ok($res)) !== null
                ? ['step' => $name, 'ok' => true, 'detail' => $detail]
                : ['step' => $name, 'ok' => false, 'detail' => $this->explain($res, $name)];

            return $res->successful() ? $res : null;
        };

        foreach (self::MAP_TYPES as $type => $body) {
            $session = $step(ucfirst($type).' session', fn () => $this->http()->post(self::CREATE_SESSION_URL.'?key='.urlencode($this->key()), $body),
                fn (Response $r) => is_string($r->json('session')) ? 'OK' : null);
            if ($session === null) {
                continue;
            }
            $token = (string) $session->json('session');
            // A home in Morris County at zoom 18.
            $step(ucfirst($type).' tile', fn () => $this->http()->get(str_replace(['{z}', '{x}', '{y}'], [18, 76881, 98416], self::TILE_URL), ['session' => $token, 'key' => $this->key()]),
                fn (Response $r) => 'OK ('.strlen($r->body()).' bytes)');
            if ($type === 'satellite') {
                $step('Attribution', fn () => $this->http()->get(self::VIEWPORT_URL, ['session' => $token, 'key' => $this->key(), 'zoom' => 16,
                    'north' => 40.87, 'south' => 40.85, 'east' => -74.41, 'west' => -74.43]),
                    fn (Response $r) => 'OK ("'.($r->json('copyright') ?? '').'")');
            }
        }

        $token = (string) Str::uuid();
        $suggest = $step('Autocomplete', fn () => $this->http()->withHeaders(['X-Goog-FieldMask' => 'suggestions.placePrediction.placeId,suggestions.placePrediction.text.text'])
            ->post(self::AUTOCOMPLETE_URL, ['input' => '1 Court St Morristown', 'sessionToken' => $token, 'includedRegionCodes' => ['us'], 'locationRestriction' => ['rectangle' => self::NJ_BOX]]),
            fn (Response $r) => count($r->json('suggestions', [])) > 0 ? 'OK ("'.data_get($r->json(), 'suggestions.0.placePrediction.text.text').'")' : null);
        $placeId = $suggest ? (string) data_get($suggest->json(), 'suggestions.0.placePrediction.placeId') : '';
        if ($placeId !== '') {
            $step('Place lookup', fn () => $this->http()->withHeaders(['X-Goog-FieldMask' => 'location,formattedAddress'])->get(self::PLACE_URL.$placeId, ['sessionToken' => $token]),
                fn (Response $r) => is_numeric($r->json('location.latitude')) ? 'OK' : null);
        }

        if (collect($out)->every('ok')) {
            foreach (array_keys(self::MAP_TYPES) as $type) {
                Cache::forget(self::SESSION_CACHE.$type); // pick up a working key at once
            }
        }

        return $out;
    }

    /** Google's error, translated into the setting to change. */
    private function explain(Response $res, string $step = ''): string
    {
        $body = $res->json();
        $reasons = collect(data_get($body, 'error.details', []))->pluck('reason')->filter()->implode(', ');
        $message = (string) data_get($body, 'error.message', '');
        $text = strtoupper($reasons.' '.$message.' '.data_get($body, 'error.status', ''));
        // Which API the failing step uses (Google's message often doesn't say).
        $api = in_array($step, ['Autocomplete', 'Place lookup'], true) || str_contains(strtoupper($message), 'PLACES')
            ? 'Places API (New)' : 'Map Tiles API';

        $hint = match (true) {
            str_contains($text, 'REFERER') || str_contains($text, 'REFERRER') => "the key's Website restrictions don't include {$this->referer()}* (add it, and check APP_URL).",
            str_contains($text, 'SERVICE_DISABLED') || str_contains($text, 'HAS NOT BEEN USED') || str_contains($text, 'IS DISABLED') => "enable \"{$api}\" in APIs & Services > Library for this project.",
            str_contains($text, 'API_KEY_SERVICE_BLOCKED') || str_contains($text, 'ARE BLOCKED') => "the key's API restrictions don't allow \"{$api}\" (add it).",
            str_contains($text, 'API_KEY_INVALID') || str_contains($text, 'NOT VALID') => 'the key is wrong (check GOOGLE_MAPS_API_KEY for typos or a deleted key).',
            str_contains($text, 'BILLING') => 'billing is not enabled on the Google Cloud project.',
            $res->status() === 429 => 'a quota limit was hit (Quotas & system limits).',
            // Google's generic "Permission denied on the service": the API is
            // off for the project, or the key's API restrictions leave it out.
            $res->status() === 403 => "enable \"{$api}\" in APIs & Services > Library, and tick it in the key's API restrictions (Credentials > your key). Changes can take a few minutes.",
            default => 'see Google\'s message.',
        };

        return trim("HTTP {$res->status()}: {$hint}".($message !== '' ? ' Google says: '.str_replace($this->key(), '***', $message) : ''));
    }

    /** @return array{token: string, tileSize: int}|null */
    private function createSession(string $type): ?array
    {
        try {
            $res = $this->http()->post(self::CREATE_SESSION_URL.'?key='.urlencode($this->key()), self::MAP_TYPES[$type]);
        } catch (Throwable $e) {
            Log::warning("Google {$type} session failed: ".class_basename($e));

            return null;
        }
        if (! $res->successful() || ! is_string($res->json('session'))) {
            Log::warning("Google {$type} session refused: HTTP ".$res->status());

            return null;
        }

        $session = ['token' => $res->json('session'), 'tileSize' => (int) ($res->json('tileWidth') ?: 256)];
        $expiry = is_numeric($res->json('expiry')) ? CarbonImmutable::createFromTimestamp((int) $res->json('expiry')) : now()->addDays(14);
        Cache::put(self::SESSION_CACHE.$type, $session, max(3600, (int) now()->diffInSeconds($expiry->subDay(), false)));

        return $session;
    }

    private function http(): PendingRequest
    {
        return Http::timeout(10)->acceptJson()->withHeaders(['Referer' => $this->referer(), 'X-Goog-Api-Key' => $this->key()]);
    }

    private function key(): string
    {
        return (string) config('services.google_maps.key');
    }

    private function referer(): string
    {
        return rtrim((string) config('app.url'), '/').'/';
    }
}
