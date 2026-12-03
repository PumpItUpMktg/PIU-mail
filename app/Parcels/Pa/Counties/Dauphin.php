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
    /**
     * The county's own "Tax Assessment Land Use Codes" table
     * (DC_TAX_LANDUSE_CODES). R01-R06/R08/R10/R33 are one dwelling by
     * stories, attached or not (Harrisburg rows sit in R03): type unknown.
     *
     * @var array<string, array{0: int, 1: ?DwellingType}>
     */
    public const HOMES = [
        'R01' => [1, null], 'R02' => [1, null], 'R03' => [1, null], 'R04' => [1, null], 'R33' => [1, null],
        'R05' => [1, null], 'R06' => [1, null], 'R08' => [1, null], 'R10' => [1, null], 'E19' => [1, null],
        'R07' => [1, DwellingType::Condo],
    ];

    public const STYLES = ['R05' => 'Split level', 'R06' => 'Bi-level'];

    public const STORIES = ['R01' => 1.0, 'R02' => 1.5, 'R03' => 2.0, 'R33' => 2.5, 'R04' => 3.0];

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

        $other = match (true) {
            $code === null => null,
            in_array($code, ['R09', 'L13', 'C14'], true) => 'MH',
            in_array($code, ['R12', 'R13'], true) => '4C',
            in_array($code, ['L01', 'L02', 'L03', 'L04', 'L14'], true) => '1',
            default => match ($code[0]) {
                'L' => '1', 'C' => '4A', 'I' => '4B', 'E' => '15', 'F', 'A' => '3A', default => 'R',
            },
        };

        return ($home ? self::home($home[0], $home[1]) : self::notHome($other)) + [
            'style' => $code !== null ? (self::STYLES[$code] ?? null) : null,
            'stories' => $code !== null ? (self::STORIES[$code] ?? null) : null,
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
