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

    /** Typed-ZIP fallback: homes this close to the ZIP's area still match. */
    public const NEAR_ZIP_M = 2000;

    public function fromParcel(string $parcelId): ?Seed
    {
        $parcel = Parcel::find($parcelId);

        return $parcel ? $this->seed($parcel) : null;
    }

    /** The parcel under the point (residential preferred), else the nearest home within 30 m. */
    public function fromPoint(float $lat, float $lng, int $nearestM = self::NEAREST_M): ?Seed
    {
        $point = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)';

        $hit = DB::selectOne(
            "SELECT id FROM parcels WHERE geom && {$point} AND ST_Contains(geom, {$point})
             ORDER BY (prop_class = '2') DESC, calc_acre ASC NULLS LAST LIMIT 1",
            [$lng, $lat, $lng, $lat],
        );

        if ($hit === null) {
            $deg = $nearestM / 80000; // generous bbox at NJ latitudes
            $hit = DB::selectOne(
                "SELECT id FROM parcels
                 WHERE centroid && ST_Expand({$point}, ?) AND prop_class = '2'
                   AND ST_DWithin(centroid::geography, {$point}::geography, ?)
                 ORDER BY centroid::geography <-> {$point}::geography LIMIT 1",
                [$lng, $lat, $deg, $lng, $lat, $nearestM, $lng, $lat],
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
        $match = fn ($query) => $query
            ->where('site_address', 'like', $number.' %')
            ->orderByRaw("(prop_class = '2') DESC")
            ->limit(500)
            ->get()
            ->filter(fn (Parcel $p) => StreetNormalizer::key($p->site_address) === $key)
            ->take($limit)
            ->values();

        $found = $match(Parcel::query()
            ->when($zip, fn ($q) => $q->where('site_zip', substr((string) $zip, 0, 5)))
            ->when($municipality, fn ($q) => $q->whereRaw('upper(municipality) = ?', [strtoupper(trim((string) $municipality))])));

        // A typed (postal) ZIP can differ from the Census ZCTA we derived for
        // the parcel near ZIP boundaries, and a few parcels have no ZIP. So
        // when nothing matched, look within NEAR_ZIP_M of that ZIP's area.
        if ($found->isEmpty() && $zip !== null && $municipality === null) {
            $found = $match(Parcel::query()->whereRaw(
                'centroid && (SELECT ST_Expand(geom, ?) FROM zctas WHERE zcta5 = ?)
                 AND ST_DWithin(centroid::geography, (SELECT geom::geography FROM zctas WHERE zcta5 = ?), ?)',
                [self::NEAR_ZIP_M / 80000, substr((string) $zip, 0, 5), substr((string) $zip, 0, 5), self::NEAR_ZIP_M],
            ));
        }

        return $found;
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
