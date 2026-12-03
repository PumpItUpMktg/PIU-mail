<?php

namespace App\Http\Controllers;

use App\Maps\GoogleMaps;
use App\Models\Parcel;
use App\Support\ServiceArea;
use App\TargetAreas\ParcelFeatures;
use App\TargetAreas\SeedResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only parcel lookups for the map (residential homes only). */
class ParcelController extends Controller
{
    /** Largest viewport served, in square degrees (about 2.5 x 2.5 km in NJ). */
    public const MAX_BBOX_AREA = 0.0008;

    public const MAX_FEATURES = 4000;

    /** Google's point for an address can sit at the curb; this still finds the home. */
    public const ADDRESS_NEAREST_M = 60;

    /** GET /api/parcels?bbox=west,south,east,north */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['bbox' => ['required', 'string']]);
        $b = array_map('floatval', explode(',', (string) $request->query('bbox')));
        if (count($b) !== 4 || $b[0] >= $b[2] || $b[1] >= $b[3]) {
            return response()->json(['message' => 'bbox must be west,south,east,north.'], 422);
        }

        if (($b[2] - $b[0]) * ($b[3] - $b[1]) > self::MAX_BBOX_AREA) {
            return response()->json(['type' => 'FeatureCollection', 'features' => [], 'zoom_in' => true]);
        }

        $parcels = ParcelFeatures::query()->residential()
            ->whereRaw('geom && ST_MakeEnvelope(?, ?, ?, ?, 4326)', $b)
            ->limit(self::MAX_FEATURES + 1)
            ->get();

        $truncated = $parcels->count() > self::MAX_FEATURES;

        return response()->json(ParcelFeatures::collection($parcels->take(self::MAX_FEATURES)) + ['zoom_in' => $truncated]);
    }

    /** GET /api/parcels/at?lat=&lng= : the home under (or within 30 m of) a point. */
    public function at(Request $request, SeedResolver $resolver): JsonResponse
    {
        $box = ServiceArea::box();   // New Jersey + eastern Pennsylvania
        $data = $request->validate([
            'lat' => ['required', 'numeric', "between:{$box['south']},{$box['north']}"],
            'lng' => ['required', 'numeric', "between:{$box['west']},{$box['east']}"],
        ]);

        $seed = $resolver->fromPoint((float) $data['lat'], (float) $data['lng']);

        return $seed ? response()->json($this->seedJson($seed->parcel->id, $seed->lat, $seed->lng))
            : response()->json(['message' => 'No home found there.'], 404);
    }

    /** GET /api/parcels/search?street=&zip=&town= */
    public function search(Request $request, SeedResolver $resolver): JsonResponse
    {
        $data = $request->validate([
            'street' => ['required', 'string', 'max:120'],
            'zip' => ['nullable', 'digits:5', 'required_without:town'],
            'town' => ['nullable', 'string', 'max:80', 'required_without:zip'],
        ]);

        $results = $resolver->searchAddress($data['street'], $data['zip'] ?? null, $data['town'] ?? null)
            ->map(fn (Parcel $p) => $resolver->seed($p))
            ->filter()
            ->map(fn ($seed) => $this->seedJson($seed->parcel->id, $seed->lat, $seed->lng))
            ->values();

        return response()->json(['results' => $results]);
    }

    /** GET /api/places/suggest?q=&session= : Google address suggestions (service area). */
    public function suggest(Request $request, GoogleMaps $google): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:120'], 'session' => ['required', 'uuid']]);
        $suggestions = $google->autocomplete($data['q'], $data['session']);

        return $suggestions === null
            ? response()->json(['message' => 'Address search is unavailable right now. Click the house on the map instead.'], 503)
            : response()->json(['suggestions' => $suggestions]);
    }

    /**
     * GET /api/places/pick?place_id=&session= : the home at a chosen Google
     * address (ends the search session). Google's point is used once to find
     * our parcel and is not stored.
     */
    public function pick(Request $request, GoogleMaps $google, SeedResolver $resolver): JsonResponse
    {
        $data = $request->validate(['place_id' => ['required', 'string', 'max:300'], 'session' => ['required', 'uuid']]);
        $place = $google->placeLocation($data['place_id'], $data['session']);
        if ($place === null) {
            return response()->json(['message' => 'Could not look up that address. Click the house on the map instead.'], 503);
        }

        $seed = $resolver->fromPoint($place['lat'], $place['lng'], self::ADDRESS_NEAREST_M);

        return $seed
            ? response()->json($this->seedJson($seed->parcel->id, $seed->lat, $seed->lng))
            : response()->json(['message' => "No home found at {$place['address']}. Click the house on the map.", 'lat' => $place['lat'], 'lng' => $place['lng']], 404);
    }

    /** @return array<string, mixed> */
    private function seedJson(string $parcelId, float $lat, float $lng): array
    {
        $parcel = ParcelFeatures::query()->whereKey($parcelId)->firstOrFail();

        return ['lat' => $lat, 'lng' => $lng, 'feature' => ParcelFeatures::collection(collect([$parcel]))['features'][0] ?? null,
            'residential' => $parcel->prop_class === '2'];
    }
}
