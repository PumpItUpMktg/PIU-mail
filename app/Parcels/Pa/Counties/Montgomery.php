<?php

namespace App\Parcels\Pa\Counties;

use App\Parcels\Pa\PaCounty;

/**
 * Montgomery County parcels (county ArcGIS server). The polygon layer has no
 * address or land use; those come from the county's monthly assessment table
 * (join added once its URL and codes are confirmed). Mailing is switched OFF
 * for this county (owner decision 2026-12-03).
 */
final class Montgomery extends PaCounty
{
    public function key(): string
    {
        return 'MONTGOMERY PA';
    }

    public function fips(): string
    {
        return '42091';
    }

    public function layerUrl(): string
    {
        return 'https://gis.montcopa.org/arcgis/rest/services/Parcels/Montgomery_County_Parcels/FeatureServer/10';
    }

    public function fields(): array
    {
        return ['TAXPIN', 'ALTERNATEID', 'PARCELTYPE', 'CALCACREAGE', 'TrueCalculatedAcres'];
    }

    public function idField(): string
    {
        return 'TAXPIN';
    }

    public function columns(array $a, array $j): array
    {
        return self::notHome(null) + [
            'calc_acre' => self::decimal($a['TrueCalculatedAcres'] ?? null) ?? self::decimal($a['CALCACREAGE'] ?? null),
        ];
    }
}
