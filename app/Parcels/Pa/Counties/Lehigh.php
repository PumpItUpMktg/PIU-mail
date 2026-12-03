<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;
use App\Parcels\Pa\PaJoin;

/**
 * Lehigh County "Assessment Parcels" (ArcGIS Online, updated monthly): the
 * polygon layer carries the site address, the assessment point layer (joined
 * on PIN) carries class, land use (coded-value domain USELAND) and values.
 * Owner columns of that layer (NAMOWN, AD1OWN, ...) are never requested.
 */
final class Lehigh extends PaCounty
{
    private const BASE = 'https://services1.arcgis.com/XWDNR4PQlDQwrRCL/arcgis/rest/services/ATestParcel/FeatureServer';

    public function key(): string
    {
        return 'LEHIGH PA';
    }

    public function fips(): string
    {
        return '42077';
    }

    public function layerUrl(): string
    {
        return self::BASE.'/1';
    }

    public function fields(): array
    {
        return ['PIN', 'ACRES', 'COUNTY_CODE', 'MUNI_CODE', 'SITUS_ADDR_NUM', 'SITUS_FDPRE', 'SITUS_FNAME', 'SITUS_FTYPE',
            'SITUS_FDSUF', 'SITUS_UNIT_NUM', 'SITUS_CITY', 'SITUS_ZIP', 'EDIT_DATE'];
    }

    public function idField(): string
    {
        return 'PIN';
    }

    public function join(): PaJoin
    {
        return new PaJoin(self::BASE.'/0', 'PIN', 'PIN', ['PIN', 'PARNUM', 'DIST', 'WARD', 'MAP', 'BLOCK', 'LOT1', 'LOT2',
            'LOT3', 'UCODE', 'TCODE', 'ZONING', 'CLASS', 'SCHZNE', 'SMON', 'SYEAR', 'SPRICE', 'USELAND', 'UNITS',
            'TAXLND', 'TAXBLD', 'TOTAPR', 'TAXAPR', 'TOTASMT', 'TAXASMT', 'DEDDIM', 'SUBDIV', 'DTLUSE']);
    }

    public function columns(array $a, array $j): array
    {
        $use = self::text($j['USELAND'] ?? null);

        $class = match (true) {
            // USELAND domain on the layer: 1101 detached, 1102 twin, 1103 row,
            // 1104 end of row, 1105 dwelling + garage apt, 1191-1195 condo,
            // 1196-1200 PUD (single/garden/townhouse/twin/cluster), 1270 cottage.
            in_array($use, ['1101', '1105', '1196', '1270'], true) => self::home(1, DwellingType::SingleFamily),
            in_array($use, ['1102', '1103', '1104', '1193', '1194', '1198', '1199'], true) => self::home(1, DwellingType::Townhouse),
            in_array($use, ['1191', '1192', '1195', '1197', '1200'], true) => self::home(1, DwellingType::Condo),
            in_array($use, ['1132', '1140'], true) => self::home(2, DwellingType::TwoFamily),
            in_array($use, ['1134', '1141'], true) => self::home(3, DwellingType::ThreeFamily),
            in_array($use, ['1136', '1142'], true) => self::home(4),
            in_array($use, ['1220', '1221'], true) => self::notHome('MH'),
            in_array($use, ['1143', '1144'], true) => self::notHome('4C'),
            $use !== null && $use >= '2101' && $use <= '2113' && strlen($use) === 4 => self::notHome('1'),
            default => self::notHome(match (self::upper($j['CLASS'] ?? null)) {
                'V' => '1', 'C' => '4A', 'I' => '4B', 'A', 'F' => '3A', 'G', 'S', 'P' => '15', 'R' => 'R', default => null,
            }),
        };

        $syear = self::int($j['SYEAR'] ?? null);
        $smon = self::int($j['SMON'] ?? null);

        return $class + [
            'municipality' => self::upper($a['SITUS_CITY'] ?? null),
            'site_address' => self::address($a['SITUS_ADDR_NUM'] ?? null, $a['SITUS_FDPRE'] ?? null, $a['SITUS_FNAME'] ?? null,
                $a['SITUS_FTYPE'] ?? null, $a['SITUS_FDSUF'] ?? null, ($u = self::text($a['SITUS_UNIT_NUM'] ?? null)) ? "UNIT {$u}" : null),
            'site_zip' => self::zip($a['SITUS_ZIP'] ?? null),
            'prop_use' => $use,
            'calc_acre' => self::decimal($a['ACRES'] ?? null),
            'land_val' => self::int($j['TAXLND'] ?? null),
            'imprvt_val' => self::int($j['TAXBLD'] ?? null),
            'net_value' => self::int($j['TOTASMT'] ?? null),
            'sale_price' => self::int($j['SPRICE'] ?? null),
            'deed_date' => $syear && $syear >= 1900 ? sprintf('%04d-%02d-01', $syear, max(1, min(12, $smon ?? 1))) : null,
        ];
    }
}
