<?php

namespace App\TargetAreas;

use App\Models\Parcel;
use App\Parcels\StreetNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns what a tech has (a parcel picked on the map, a map click, or a typed
 * address) into a seed parcel. Parcels are global reference data, so no
 * tenant scope applies here.
 */
final class SeedResolver
{
    /** A click within this many metres of a home (but not on it) still counts. */
    public const NEAREST_M = 30;

    public function fromParcel(string $parcelId): ?Seed
    {
        $parcel = Parcel::find($parcelId);

        return $parcel ? $this->seed($parcel) : null;
    }

    /** The parcel under the point (residential preferred), else the nearest home within 30 m. */
    public function fromPoint(float $lat, float $lng): ?Seed
    {
        $point = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)';

        $hit = DB::selectOne(
            "SELECT id FROM parcels WHERE geom && {$point} AND ST_Contains(geom, {$point})
             ORDER BY (prop_class = '2') DESC, calc_acre ASC NULLS LAST LIMIT 1",
            [$lng, $lat, $lng, $lat],
        );

        if ($hit === null) {
            $deg = self::NEAREST_M / 80000; // generous bbox at NJ latitudes
            $hit = DB::selectOne(
                "SELECT id FROM parcels
                 WHERE centroid && ST_Expand({$point}, ?) AND prop_class = '2'
                   AND ST_DWithin(centroid::geography, {$point}::geography, ?)
                 ORDER BY centroid::geography <-> {$point}::geography LIMIT 1",
                [$lng, $lat, $deg, $lng, $lat, self::NEAREST_M, $lng, $lat],
            );
        }

        return $hit ? $this->fromParcel($hit->id) : null;
    }

    /**
     * Parcels whose site address matches a typed street line ("12 N Main
     * Street") within a ZIP or municipality. Several can match (duplicates
     * in the source), so the caller picks.
     *
     * @return Collection<int, Parcel>
     */
    public function searchAddress(string $street, ?string $zip = null, ?string $municipality = null, int $limit = 10): Collection
    {
        $key = StreetNormalizer::key($street);
        if ($key === null || ($zip === null && $municipality === null)) {
            return collect();
        }

        $number = explode(' ', $key)[0];

        return Parcel::query()
            ->when($zip, fn ($q) => $q->where('site_zip', substr((string) $zip, 0, 5)))
            ->when($municipality, fn ($q) => $q->whereRaw('upper(municipality) = ?', [strtoupper(trim((string) $municipality))]))
            ->where('site_address', 'like', $number.' %')
            ->orderByRaw("(prop_class = '2') DESC")
            ->limit(500)
            ->get()
            ->filter(fn (Parcel $p) => StreetNormalizer::key($p->site_address) === $key)
            ->take($limit)
            ->values();
    }

    public function seed(Parcel $parcel): ?Seed
    {
        $c = DB::selectOne(
            'SELECT ST_Y(c) AS lat, ST_X(c) AS lng FROM (SELECT COALESCE(centroid, ST_PointOnSurface(geom)) AS c FROM parcels WHERE id = ?) s',
            [$parcel->id],
        );

        if ($c === null || $c->lat === null) {
            return null;
        }

        return new Seed($parcel, (float) $c->lat, (float) $c->lng);
    }
}
