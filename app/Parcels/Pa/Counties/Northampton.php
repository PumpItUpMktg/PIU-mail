<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;

/**
 * Northampton County parcel + CAMA layer (county ArcGIS server). LUC 110 is
 * the single-family code (91k parcels, all with a building style); 120 is
 * two-family. Style / exterior / basement codes are kept as the county's own
 * codes (equal codes = same kind of house, which is all matching needs).
 * Owner columns (OWNERS_NAME_*, MAIL_ADDRESS_*, OWNERS_HIDENAME) are never read.
 */
final class Northampton extends PaCounty
{
    public function key(): string
    {
        return 'NORTHAMPTON PA';
    }

    public function fips(): string
    {
        return '42095';
    }

    public function layerUrl(): string
    {
        return 'https://gis.northamptoncounty.org/arcgisweb/rest/services/Addressing/ParcelCAMA/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['PARCEL_ID', 'CAMA_ID', 'MAP', 'BLOCK', 'LOT', 'SCHDIST', 'MUNI', 'FLAG', 'GIS_ACREAGE', 'ASMT_ACREAGE',
            'DEED', 'LOCATION', 'LUC', 'NBHD', 'TOTAL_VALUE', 'BLDG_VALUE', 'LAND_VALUE', 'TOTAL_ASSESSED_VALUE',
            'BUILDING_ASSESSMENT', 'LAND_ASSESSMENT', 'SALE_PRICE', 'SALE_DATE', 'SALE_VALIDITY_CODE', 'SALE_TYPE',
            'SQFT_LIVING_AREA', 'NOTE_3_GIS_CODE', 'FLAG_1_319_515', 'FLAG_2_LERTA', 'FLAG_3_HMSTD', 'FLAG_4_FMSTD',
            'NUMBER_OF_CARDS', 'NUMBER_OF_STORIES', 'EXTERIOR', 'BASEMENT', 'YEAR_BUILT', 'BUILDING_STYLE',
            'NUMBER_OF_BEDROOMS', 'NUMBER_OF_BATHS', 'NUMBER_HALF_BATHS', 'TOTAL_ROOMS', 'SWIMMING_POOL', 'COMM_CARDS',
            'COMMERCIAL_STRUCTURE_TYPE', 'COM_YEAR_BUILT', 'RES_YEAR_BUILT'];
    }

    public function idField(): string
    {
        return 'CAMA_ID';
    }

    public function columns(array $a, array $j): array
    {
        $luc = self::text($a['LUC'] ?? null);
        $style = self::text($a['BUILDING_STYLE'] ?? null);
        $ext = self::text($a['EXTERIOR'] ?? null);

        $class = match (true) {
            // "Tax Record Codes and Descriptions": 110 single family (detached
            // and attached alike: the style names aren't published, so
            // dwelling_type stays unknown), 210/211 rural with residence,
            // 120 2-4 family, 151/152 condo, 171/172 mobile home.
            in_array($luc, ['110', '210', '211'], true) => self::home(1),
            $luc === '120' => self::home(2),
            in_array($luc, ['151', '152'], true) => self::home(1, DwellingType::Condo),
            in_array($luc, ['171', '172'], true) => self::notHome('MH'),
            $luc === null => self::notHome(null),
            in_array($luc, ['90', '92', '93', '200', '201'], true) => self::notHome('1'),
            in_array($luc, ['98', '99', '100', '180', '220'], true) => self::notHome('R'),
            $luc[0] === '2' && strlen($luc) === 3 => self::notHome('4C'),
            in_array($luc[0], ['3', '4'], true) && strlen($luc) === 3 => self::notHome('4A'),
            $luc[0] === '5' && strlen($luc) === 3 => self::notHome('4B'),
            default => self::notHome('R'),
        };

        return $class + [
            'block' => self::text($a['BLOCK'] ?? null),
            'lot' => self::text($a['LOT'] ?? null),
            'gis_pin' => self::text($a['PARCEL_ID'] ?? null),
            'municipality' => ($m = self::text($a['MUNI'] ?? null)) !== null ? 'MUNI '.$m : null,
            'site_address' => self::address($a['LOCATION'] ?? null),
            'prop_use' => $luc,
            'yr_constr' => self::year($a['RES_YEAR_BUILT'] ?? null) ?? self::year($a['YEAR_BUILT'] ?? null),
            'stories' => self::stories($a['NUMBER_OF_STORIES'] ?? null),
            'style_code' => $style,
            'exterior_code' => $ext,
            'calc_acre' => self::decimal($a['GIS_ACREAGE'] ?? null) ?? self::decimal($a['ASMT_ACREAGE'] ?? null),
            'land_val' => self::int($a['LAND_ASSESSMENT'] ?? null),
            'imprvt_val' => self::int($a['BUILDING_ASSESSMENT'] ?? null),
            'net_value' => self::int($a['TOTAL_ASSESSED_VALUE'] ?? null),
            'sale_price' => self::int($a['SALE_PRICE'] ?? null),
            'sales_code' => self::text($a['SALE_VALIDITY_CODE'] ?? null),
            'deed_date' => self::date($a['SALE_DATE'] ?? null),
            'owner_occupied' => self::text($a['FLAG_3_HMSTD'] ?? null) !== null ? true : null,
        ];
    }
}
