<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;
use App\Parcels\Pa\PaJoin;

/**
 * Montgomery County parcels (county ArcGIS server). The polygon layer has no
 * address or land use; those come from the county's monthly "Montgomery
 * County Assessment Data" table, joined on PARCEL = TAXPIN. That table also
 * holds owner names and mailing addresses (OWN1/OWN2/CAREOF/ADDR1-3/
 * ZIP1_ZIP2): never requested. Mailing is switched OFF for this county
 * (owner decision 2026-12-03) until the data is checked.
 *
 * Codes: no published domains. LAND_USE 1101 = single family (detached and
 * attached alike; style names unknown, so dwelling_type stays unknown),
 * 1132/1134/1136 hold 2/3/4 living units, STYLE 15 = condo, 24/25 = mobile
 * home (read from the data, not a document).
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

    public function join(): PaJoin
    {
        return new PaJoin(
            'https://services1.arcgis.com/kOChldNuKsox8qZD/arcgis/rest/services/Montgomery_County_Assessment_Data/FeatureServer/0',
            'TAXPIN', 'PARCEL',
            ['PARCEL', 'ALT_ID', 'CLASS', 'LAND_USE', 'LIV_UNITS', 'ZONING', 'MUNI_CODE', 'SCH_DIST', 'SUBDIVISION', 'LOT_NO',
                'BLOCK', 'UNIT', 'LOC_NO', 'LOC_DIR', 'LOC_STR', 'LOC_SUF', 'LOC_UNITDESC', 'LOC_UNITNO', 'LOCATION1',
                'LOC_ZIP1_ZIP2', 'TOTAL_APPRAISAL', 'TOTAL_ASSESSMENT', 'DEED_BOOK', 'DEED_PAGE', 'SALE_DATE',
                'CONSIDERATION', 'LAND_SF', 'LAND_ACRES', 'CONDITION', 'SFLA', 'STORIES', 'EXTWALL', 'BASEMENT',
                'YEAR_BUILT', 'STYLE', 'BEDROOMS', 'BATHS', 'POOL'],
        );
    }

    public function columns(array $a, array $j): array
    {
        $use = self::text($j['LAND_USE'] ?? null);
        $style = self::text($j['STYLE'] ?? null);
        $units = self::int($j['LIV_UNITS'] ?? null);

        $class = match (true) {
            $use === null => self::notHome(null),
            in_array($style, ['24', '25'], true), in_array($use, ['1221', '1222'], true) => self::notHome('MH'),
            $style === '15', in_array($use, ['1175', '1188', '1201', '1202', '1203', '1204'], true) => self::home(1, DwellingType::Condo),
            $use === '1101' && ($units === null || $units === 1) => self::home(1),
            $use === '1132' => self::home(2, DwellingType::TwoFamily),
            $use === '1134' => self::home(3, DwellingType::ThreeFamily),
            $use === '1136' => self::home(4),
            ($use >= '2100' && $use <= '2108') || $use === '2900' => self::notHome('1'),
            default => self::notHome(match (self::upper($j['CLASS'] ?? null)) {
                'R' => 'R', 'C' => '4A', 'I' => '4B', 'A' => '4C', 'F' => '3A', 'E' => '15', default => null,
            }),
        };

        $unit = self::text($j['LOC_UNITNO'] ?? null);

        return $class + [
            'block' => self::text($j['BLOCK'] ?? null),
            'lot' => self::text($j['LOT_NO'] ?? null),
            'gis_pin' => self::text($a['ALTERNATEID'] ?? null),
            'municipality' => ($m = self::text($j['MUNI_CODE'] ?? null)) !== null ? 'MUNI '.$m : null,
            'site_address' => self::address($j['LOCATION1'] ?? null, $unit !== null ? 'UNIT '.$unit : null),
            'site_zip' => self::zip($j['LOC_ZIP1_ZIP2'] ?? null),
            'prop_use' => $use,
            'yr_constr' => self::year($j['YEAR_BUILT'] ?? null),
            'stories' => self::stories($j['STORIES'] ?? null),
            'style_code' => $style,
            'exterior_code' => self::text($j['EXTWALL'] ?? null),
            'calc_acre' => self::decimal($j['LAND_ACRES'] ?? null) ?? self::decimal($a['TrueCalculatedAcres'] ?? null) ?? self::decimal($a['CALCACREAGE'] ?? null),
            'net_value' => self::int($j['TOTAL_ASSESSMENT'] ?? null),
            'sale_price' => self::int($j['CONSIDERATION'] ?? null),
            'deed_book' => self::text($j['DEED_BOOK'] ?? null),
            'deed_page' => self::text($j['DEED_PAGE'] ?? null),
            'deed_date' => self::date($j['SALE_DATE'] ?? null),
        ];
    }
}
