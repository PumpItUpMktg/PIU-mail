<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;

/**
 * Chester County GIS hub parcels (ArcGIS Online, weekly). LUC R-10 = single
 * family / cabin. No year built, stories or style in the free layer, so
 * matching there relies on lot size, value and distance. Owner columns (OWN1,
 * OWN2, ADDR1-3, ZIP1) are never read.
 */
final class Chester extends PaCounty
{
    public function key(): string
    {
        return 'CHESTER PA';
    }

    public function fips(): string
    {
        return '42029';
    }

    public function layerUrl(): string
    {
        return 'https://services.arcgis.com/G4S1dGvn7PIgYd6Y/arcgis/rest/services/Parcels_owners/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['UPI', 'PIN_MAP', 'PIN_COMMON', 'PIN_ASMNT', 'CODE', 'MULTI_POLY', 'POLY_PER_PARCEL', 'SQFT_PLAN_TOT',
            'ACRE_PLAN_TOT', 'ACRE_PLAN_POLY', 'LOC_ADDRESS', 'MUNI', 'ST_NUM', 'NUM_SUF', 'DIR', 'ST_NAME', 'ST_TYPE',
            'UNIT', 'UNIT_N', 'AD_ROLE', 'NO_ADDR_CODE', 'SUBDIV_NUMBER', 'LOT', 'LAND_DEV_ID', 'CREATE_DATE',
            'ACTIVE_DATE', 'TAXYR', 'JURIS', 'BOOK', 'PAGE', 'DEED_REC_DATE', 'LUC', 'CLASS', 'LOT_ASSESS',
            'PROP_ASSESS', 'TOT_ASSESS', 'LAST_SALE_PRICE', 'ASMT_DATE', 'SCHDIST', 'SUBDIV_NAME', 'PLAN_NUM', 'MODIFY_DATE'];
    }

    public function idField(): string
    {
        return 'UPI';
    }

    public function columns(array $a, array $j): array
    {
        $luc = self::upper($a['LUC'] ?? null);
        $prefix = $luc !== null ? explode('-', $luc)[0] : null;

        $class = match (true) {
            // Codes from the county's item description. R-10 "single family /
            // cabin" holds twins and rows too (only R-55 townhouses are split
            // out), so its dwelling_type stays unknown.
            $luc === 'R-10' => self::home(1),
            $luc === 'R-55' => self::home(1, DwellingType::Townhouse),
            $luc === 'R-50' => self::home(1, DwellingType::Condo),
            $luc === 'R-20' => self::home(2, DwellingType::TwoFamily),
            $luc === 'R-70', $prefix === 'T' => self::notHome('MH'),
            in_array($luc, ['R-40', 'R-90'], true) => self::notHome('4C'),
            $prefix === 'V' => self::notHome('1'),
            $prefix === 'F' => self::notHome('3A'),
            $prefix === 'C' => self::notHome('4A'),
            $prefix === 'I' || $prefix === 'M' => self::notHome('4B'),
            $prefix === 'E' => self::notHome('15'),
            $prefix === 'R' => self::notHome('R'), // other residential codes: not confirmed one dwelling
            default => self::notHome(null),
        };

        return $class + [
            'lot' => self::text($a['LOT'] ?? null),
            'gis_pin' => self::text($a['PIN_MAP'] ?? null),
            'municipality' => ($m = self::text($a['MUNI'] ?? null)) !== null ? 'MUNI '.$m : null,
            'site_address' => self::address($a['LOC_ADDRESS'] ?? null),
            'prop_use' => $luc,
            'calc_acre' => self::decimal($a['ACRE_PLAN_TOT'] ?? null),
            'land_val' => self::int($a['LOT_ASSESS'] ?? null),
            'imprvt_val' => self::int($a['PROP_ASSESS'] ?? null),
            'net_value' => self::int($a['TOT_ASSESS'] ?? null),
            'sale_price' => self::int($a['LAST_SALE_PRICE'] ?? null),
            'deed_book' => self::text($a['BOOK'] ?? null),
            'deed_page' => self::text($a['PAGE'] ?? null),
            'deed_date' => self::date($a['DEED_REC_DATE'] ?? null),
        ];
    }
}
