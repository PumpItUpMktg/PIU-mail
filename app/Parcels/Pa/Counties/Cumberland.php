<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;

/**
 * Cumberland County tax parcels (ArcGIS Online). Self-describing: LUC is
 * "Residential 1 Family (101)", DWELLING_T / STORY_HEIG / PRIMARY_EX are words.
 */
final class Cumberland extends PaCounty
{
    public function key(): string
    {
        return 'CUMBERLAND PA';
    }

    public function fips(): string
    {
        return '42041';
    }

    public function layerUrl(): string
    {
        return 'https://services1.arcgis.com/1Cfo0re3un0w6a30/arcgis/rest/services/Tax_Parcels/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['PID', 'Fcode', 'PIN', 'Suffix', 'CalcAcre', 'SITUS', 'SITUS2', 'SITUS_ZIP', 'P_TYPE', 'LUC', 'SUBDIVISIO',
            'NBHD_ID', 'LAND_DESC', 'DB_PG', 'DEEDED_AC', 'SQFT', 'TAX_STAT', 'C_G_FLAG', 'HOMESTEAD', 'FARMSTEAD',
            'LAND_VAL', 'BLDG_VAL', 'TOTAL_VAL', 'SALEPRICE', 'SALEDATE', 'YEAR_BLT', 'MUNI_CODE', 'MUNI_NAME',
            'SCHOOL_DIST', 'STORY_HEIG', 'DWELLING_T', 'FINISHED_B', 'BASEMENT_G', 'FULL_BATH_', 'HALF_BATH_',
            'TOTAL_ROOM', 'BEDROOM_CO', 'PRIMARY_EX', 'AIR_CONDIT', 'BASEMENT_P'];
    }

    public function idField(): string
    {
        return 'PIN';
    }

    public function columns(array $a, array $j): array
    {
        $luc = self::text($a['LUC'] ?? null);
        $code = $luc !== null && preg_match('/\((\d{3})\)\s*$/', $luc, $m) ? $m[1] : null;
        $dwelling = strtoupper((string) self::text($a['DWELLING_T'] ?? null));
        $story = self::text($a['STORY_HEIG'] ?? null);

        $class = match (true) {
            str_contains($dwelling, 'MOBILE'), str_contains($dwelling, 'MANUFACTURED'), $code === '108' => self::notHome('MH'),
            $code === '101' => self::home(1, match (true) {
                str_contains($dwelling, 'TOWN HOUSE'), str_contains($dwelling, 'ROW'), str_contains($dwelling, 'SEMI') => DwellingType::Townhouse,
                str_contains($dwelling, 'CONDO') => DwellingType::Condo,
                default => DwellingType::SingleFamily,
            }),
            in_array($code, ['107', '131'], true) => self::home(1, str_contains($dwelling, 'CONDO') ? DwellingType::Condo : DwellingType::Townhouse),
            $code === '102' => self::home(2, DwellingType::TwoFamily),
            $code === '103' => self::home(3, DwellingType::ThreeFamily),
            $code === '104' => self::home(4),
            in_array($code, ['100', '125', '129', '130', '132', '133'], true) => self::notHome('1'),
            in_array($code, ['124', '128'], true) => self::notHome('3A'),
            $code !== null && $code[0] === '2' => self::notHome('4C'),
            $code !== null && $code[0] === '3' => self::notHome('4A'),
            $code !== null && $code[0] === '4' => self::notHome('4B'),
            $code !== null && $code[0] === '6' => self::notHome('15'),
            default => self::notHome($code !== null ? 'R' : null),
        };

        $ext = self::text($a['PRIMARY_EX'] ?? null);
        $hasExt = $ext !== null && ! in_array(strtoupper($ext), ['NO VALUE/NA', 'OTHER'], true);

        return $class + [
            'municipality' => self::upper($a['MUNI_NAME'] ?? null),
            'site_address' => self::address($a['SITUS'] ?? null),
            'site_zip' => self::zip($a['SITUS_ZIP'] ?? null),
            'prop_use' => $code ?? $luc,
            'yr_constr' => self::year($a['YEAR_BLT'] ?? null),
            'stories' => self::stories($story),
            'style_code' => match (true) {
                $story === null => null,
                stripos($story, 'Split') !== false => 'S',
                stripos($story, 'Bi-Level') !== false => '2',
                default => null,
            },
            'style' => $story !== null && preg_match('/split|bi-level/i', $story) ? $story : null,
            'exterior_code' => $hasExt ? strtoupper(substr((string) preg_replace('/[^A-Z]/i', '', $ext), 0, 4)) : null,
            'exterior' => $hasExt ? $ext : null,
            'calc_acre' => self::decimal($a['CalcAcre'] ?? null) ?? self::decimal($a['DEEDED_AC'] ?? null),
            'land_val' => self::int($a['LAND_VAL'] ?? null),
            'imprvt_val' => self::int($a['BLDG_VAL'] ?? null),
            'net_value' => self::int($a['TOTAL_VAL'] ?? null),
            'sale_price' => self::int($a['SALEPRICE'] ?? null),
            'deed_date' => self::date($a['SALEDATE'] ?? null),
            // Homestead exclusion = the owner's primary residence (no identity involved).
            'owner_occupied' => self::homestead($a['HOMESTEAD'] ?? null),
        ];
    }
}
