<?php

namespace App\TargetAreas;

use App\Models\Parcel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Parcels as GeoJSON features for the map. Parcels hold no owner data, so
 * nothing here can leak it; assessed value is sent with its municipality so
 * the UI only ever compares it within one town.
 */
final class ParcelFeatures
{
    public const COLUMNS = ['id', 'site_address', 'municipality', 'site_zip', 'county', 'yr_constr', 'stories', 'exterior',
        'style', 'dwelling_type', 'garage_cars', 'garage_type', 'calc_acre', 'net_value', 'owner_occupied', 'prop_class'];

    /** @return Builder<Parcel> */
    public static function query(): Builder
    {
        return Parcel::query()->select(self::COLUMNS)->selectRaw('ST_AsGeoJSON(geom, 6) AS geojson');
    }

    /**
     * @param  Collection<int, Parcel>  $parcels
     * @param  array<string, array<string, mixed>>  $extra  per-parcel-id properties (score, included, ...)
     * @return array{type: string, features: list<array<string, mixed>>}
     */
    public static function collection(Collection $parcels, array $extra = []): array
    {
        return [
            'type' => 'FeatureCollection',
            'features' => $parcels
                ->filter(fn (Parcel $p) => $p->getAttribute('geojson') !== null)
                ->map(fn (Parcel $p) => [
                    'type' => 'Feature',
                    'id' => $p->id,
                    'geometry' => json_decode((string) $p->getAttribute('geojson'), true),
                    'properties' => self::properties($p) + ($extra[$p->id] ?? []),
                ])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function properties(Parcel $p): array
    {
        return [
            'id' => $p->id,
            'address' => $p->site_address,
            'municipality' => $p->municipality,
            'zip' => $p->site_zip,
            'county' => $p->county,
            'year' => $p->yr_constr,
            'acres' => $p->calc_acre,
            'net_value' => $p->net_value,
            'owner_occupied' => $p->owner_occupied,
            'summary' => $p->summary(),
        ];
    }
}
