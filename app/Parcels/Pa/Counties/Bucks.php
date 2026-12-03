<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;

/**
 * Bucks County parcels (ArcGIS Online). Licence: "Not for commercial use or
 * resale" — the county row is created with mailing switched OFF (owner
 * decision 2026-12-03: import, limit use on our side). Address, land use
 * and values only. Owner columns (OWNER1, OWNER2, CARE_OF) are never read.
 */
final class Bucks extends PaCounty
{
    /** @var array<string, array{0: int, 1: DwellingType}> LAND_USE_CODE => one-dwelling kind */
    public const HOMES = [];

    public function key(): string
    {
        return 'BUCKS PA';
    }

    public function fips(): string
    {
        return '42017';
    }

    public function layerUrl(): string
    {
        return 'https://services3.arcgis.com/SP47Tddf7RK32lBU/arcgis/rest/services/Bucks_County_Parcels/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['PARCEL_NUM', 'ADDRESS', 'MUNICIPALITY', 'DEED_AREA', 'LAND_VALUE', 'BUILDING_VALUE', 'TOTAL_VALUE',
            'LAND_USE_CODE', 'MODIFY_DATE'];
    }

    public function idField(): string
    {
        return 'PARCEL_NUM';
    }

    public function columns(array $a, array $j): array
    {
        $code = self::text($a['LAND_USE_CODE'] ?? null);
        $home = $code !== null ? (self::HOMES[$code] ?? null) : null;

        return ($home ? self::home($home[0], $home[1]) : self::notHome($code !== null ? 'R' : null)) + [
            'municipality' => self::upper($a['MUNICIPALITY'] ?? null),
            'site_address' => self::address($a['ADDRESS'] ?? null),
            'prop_use' => $code,
            'calc_acre' => self::decimal($a['DEED_AREA'] ?? null),
            'land_val' => self::int($a['LAND_VALUE'] ?? null),
            'imprvt_val' => self::int($a['BUILDING_VALUE'] ?? null),
            'net_value' => self::int($a['TOTAL_VALUE'] ?? null),
        ];
    }
}
