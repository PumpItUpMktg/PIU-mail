<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;
use App\Parcels\Pa\PaJoin;

/**
 * Berks County open data: parcel polygons (address, class, land use, values)
 * joined on PROPID = PARID to the free CAMA residential file (card 1: year
 * built, stories, exterior wall, basement, living units). Owner columns
 * (NAME1, FULLMAILADDRESS, OWN1/2, MAILING, CAREOF...) are never read.
 */
final class Berks extends PaCounty
{
    /** @var list<string> CAMA LUC codes that are one dwelling (with LIVUNITS = 1) */
    /**
     * CAMA LUC (Berks "CAMA Exports Metadata", read from search snippets:
     * confirm against the PDF). The code carries family, stories and
     * material; an R suffix is row, a P suffix a pool.
     */
    public const DETACHED = ['101', '102', '103', '105', '105A', '105B', '106', '107', '111', '112', '113', '115', '117', '121A'];

    /** Twins ("1 family ... double"). */
    public const TWIN = ['149', '161', '162'];

    /** EXTWALL codes. */
    public const EXTERIORS = ['1' => 'Frame', '2' => 'Block', '3' => 'Stucco', '4' => 'Aluminum/vinyl', '5' => 'Composition',
        '6' => 'Asbestos', '7' => 'Brick', '8' => 'Stone', '9' => 'Masonry/frame'];

    public function key(): string
    {
        return 'BERKS PA';
    }

    public function fips(): string
    {
        return '42011';
    }

    public function layerUrl(): string
    {
        return 'https://services3.arcgis.com/dGYe1jDYrTw1wwpc/arcgis/rest/services/Berks_County_Parcels/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['PROPID', 'FULLSITEADDRESS', 'MUNI', 'ACREAGE', 'DEEDBOOK', 'DEEDPAGE', 'DEED_DATE', 'DEEDAMOUNT',
            'PLANBKPG', 'LOT', 'TAX_DIST', 'CLNGREEN', 'SCHOOL', 'CLASS', 'VALULNDMKT', 'VALULAND', 'VALUBLDG',
            'VALUTOTAL', 'LANDUSE', 'HOMESTEAD', 'MUNICIPALNAME', 'DATADATE', 'TAX_DIST_NAME'];
    }

    public function idField(): string
    {
        return 'PROPID';
    }

    public function join(): PaJoin
    {
        return new PaJoin(
            'https://services3.arcgis.com/dGYe1jDYrTw1wwpc/arcgis/rest/services/Berks_Assessment_CAMA_Residential_File/FeatureServer/15',
            'PROPID', 'PARID',
            ['PARID', 'CARD', 'TOTCARDS', 'LUC', 'LIVUNITS', 'STORIES', 'EXTWALL', 'STYLE', 'YRBLT', 'BSMT', 'SFLA',
                'TOTROOMS', 'BEDROOMS', 'FULLBATHS', 'HALFBATHS', 'HEATING', 'FUEL', 'ATTIC', 'PHYCOND', 'BASE_GARAGE'],
            'CARD = 1',
        );
    }

    public function columns(array $a, array $j): array
    {
        $luc = self::upper($j['LUC'] ?? null) ?? self::upper($a['LANDUSE'] ?? null);
        $units = self::int($j['LIVUNITS'] ?? null);
        $ext = self::text($j['EXTWALL'] ?? null);

        $base = $luc !== null ? (string) preg_replace('/[PR]$/', '', $luc) : null;
        $row = $luc !== null && str_ends_with($luc, 'R');
        $one = $units === null || $units === 1;

        $class = match (true) {
            $base === null => self::notHome(match (self::upper($a['CLASS'] ?? null)) {
                'R' => 'R', 'C' => '4A', 'I' => '4B', 'A', 'F' => '3A', 'E' => '15', default => null,
            }),
            in_array($base, ['148', '144', '145', '146', '147'], true) => self::notHome('MH'),
            in_array($base, ['151', '152'], true) => self::home(1, DwellingType::Condo),
            in_array($base, self::DETACHED, true) && $one => self::home(1, $row ? DwellingType::Townhouse : DwellingType::SingleFamily),
            in_array($base, self::TWIN, true) && $one => self::home(1, DwellingType::Townhouse),
            in_array($base, ['132', '133', '138'], true) && $units !== null && $units >= 2 && $units <= 4 => self::home($units, $units === 2 ? DwellingType::TwoFamily : ($units === 3 ? DwellingType::ThreeFamily : null)),
            in_array($base, ['100A', '100B'], true) => self::notHome('1'),
            default => self::notHome(match (self::upper($a['CLASS'] ?? null)) {
                'R' => 'R', 'C' => '4A', 'I' => '4B', 'A', 'F' => '3A', 'E' => '15', default => null,
            }),
        };

        return $class + [
            'lot' => self::text($a['LOT'] ?? null),
            'municipality' => self::upper($a['MUNICIPALNAME'] ?? null) ?? self::upper($a['MUNI'] ?? null),
            'site_address' => self::address($a['FULLSITEADDRESS'] ?? null),
            'prop_use' => $luc,
            'yr_constr' => self::year($j['YRBLT'] ?? null),
            'stories' => self::stories($j['STORIES'] ?? null),
            'exterior_code' => $ext,
            'exterior' => $ext !== null ? (self::EXTERIORS[$ext] ?? null) : null,
            'calc_acre' => self::decimal($a['ACREAGE'] ?? null),
            'land_val' => self::int($a['VALULAND'] ?? null),
            'imprvt_val' => self::int($a['VALUBLDG'] ?? null),
            'net_value' => self::int($a['VALUTOTAL'] ?? null),
            'sale_price' => self::int($a['DEEDAMOUNT'] ?? null),
            'deed_book' => self::text($a['DEEDBOOK'] ?? null),
            'deed_page' => self::text($a['DEEDPAGE'] ?? null),
            'deed_date' => self::date($a['DEED_DATE'] ?? null),
            'owner_occupied' => self::homestead($a['HOMESTEAD'] ?? null),
        ];
    }
}
