<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;
use App\Parcels\Pa\PaJoin;

/**
 * Dauphin County GIS parcels (county ArcGIS server: site address, land and
 * building values) joined on property_id to the county's "Parcel
 * Characteristics" table for the use code only. That table also holds owner
 * names and the owner's mailing address: none of those columns are requested.
 */
final class Dauphin extends PaCounty
{
    /** @var array<string, array{0: int, 1: DwellingType}> py_use_code => home */
    public const HOMES = [];

    public function key(): string
    {
        return 'DAUPHIN PA';
    }

    public function fips(): string
    {
        return '42043';
    }

    public function layerUrl(): string
    {
        return 'https://gis.dauphincounty.org/arcgis/rest/services/Parcels/MapServer/1';
    }

    public function fields(): array
    {
        return ['PID', 'MUNICIPALITY', 'property_id', 'land', 'building', 'house_number', 'prefix_directional',
            'street_name', 'street_suffix', 'acres'];
    }

    public function idField(): string
    {
        return 'property_id';
    }

    public function join(): PaJoin
    {
        return new PaJoin(
            'https://services2.arcgis.com/EEtiX55QzkHKYQKY/arcgis/rest/services/DC_ParcelCharacteristic/FeatureServer/0',
            'property_id', 'property_id',
            ['property_id', 'py_tax_code', 'py_use_code', 'exeland', 'exebuild', 'taxland', 'taxbuild', 'prefland'],
        );
    }

    public function columns(array $a, array $j): array
    {
        $code = self::upper($j['py_use_code'] ?? null);
        $home = $code !== null ? (self::HOMES[$code] ?? null) : null;
        $land = self::int($a['land'] ?? null);
        $bldg = self::int($a['building'] ?? null);

        return ($home ? self::home($home[0], $home[1]) : self::notHome(match ($code[0] ?? null) {
            'L' => '1', 'C' => '4A', 'I' => '4B', 'E' => '15', 'F', 'A' => '3A', 'R' => 'R', default => null,
        })) + [
            'municipality' => self::upper($a['MUNICIPALITY'] ?? null),
            'site_address' => self::address($a['house_number'] ?? null, $a['prefix_directional'] ?? null, $a['street_name'] ?? null, $a['street_suffix'] ?? null),
            'prop_use' => $code,
            'calc_acre' => self::decimal($a['acres'] ?? null),
            'land_val' => $land,
            'imprvt_val' => $bldg,
            'net_value' => $land !== null || $bldg !== null ? (int) $land + (int) $bldg : null,
        ];
    }
}
