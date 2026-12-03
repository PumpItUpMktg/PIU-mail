<?php

namespace App\Parcels\Pa\Counties;

use App\Enums\DwellingType;
use App\Parcels\Pa\PaCounty;

/**
 * York County Planning Commission open data. Codes come from the layer's own
 * coded-value domains (LUC, STYLE, CLASS, DISTRICT): one dwelling = LUC 101-109,
 * 113, 119 (condo), 118; two/three family = 122/123; mobile homes 111, 114-116.
 */
final class York extends PaCounty
{
    private const ONE_DWELLING = ['101', '102', '103', '104', '105', '106', '107', '109', '112', '199', '921'];

    public const STYLES = [
        'RC' => 'Ranch', 'SL' => 'Split level', 'DP' => 'Duplex', 'CO' => 'Colonial', 'CC' => 'Cape Cod',
        'CD' => 'Condominium', 'AF' => 'A-frame', 'RW' => 'Row house', 'BG' => 'Bungalow', 'CT' => 'Contemporary',
        'DM' => 'Dome', 'SW' => 'Single-wide mobile home', 'DW' => 'Double-wide', 'FH' => 'Farm house',
        'HD' => 'Half duplex', 'LG' => 'Log home', 'OC' => 'Old colonial', 'OT' => 'Other', 'RR' => 'Raised ranch',
        'SB' => 'Salt box', 'TD' => 'Tudor', 'TH' => 'Townhouse', 'VC' => 'Victorian',
    ];

    public function key(): string
    {
        return 'YORK PA';
    }

    public function fips(): string
    {
        return '42133';
    }

    public function layerUrl(): string
    {
        return 'https://arcweb1.ycpc.org/server/rest/services/OPEN_DATA/Parcels/FeatureServer/0';
    }

    public function fields(): array
    {
        return ['PIDN', 'DISTRICT', 'BLOCK', 'MAP', 'PARCEL', 'PARCEL_MAJOR', 'PARCEL_MINOR', 'LEASEHD', 'DEED_BK', 'DEED_PG',
            'SITE_ST_NO', 'SITE_ST_DIR', 'SITE_ST_NAME', 'SITE_ST_SUF', 'PROPADR', 'CLASS', 'LUC', 'ACRES', 'STYLE',
            'NUM_STORIE', 'RES_LIVING_AREA', 'YRBLT', 'CLEAN_GREEN', 'HEATSYS', 'FUEL', 'UTILITY', 'APRLAND', 'APRBLDG',
            'APRTOTAL', 'SALEDT', 'PRICE', 'PREV_PRICE', 'SCHOOL_DIS', 'COMM_STRUC', 'COMM_YEAR_BUILT',
            'COMM_BUILDING_SQ_FT', 'GRADE', 'CDU'];
    }

    public function idField(): string
    {
        return 'PIDN';
    }

    public function columns(array $a, array $j): array
    {
        $luc = self::text($a['LUC'] ?? null);
        $style = self::upper($a['STYLE'] ?? null);

        // LUC + STYLE domains published on the layer itself. Style says
        // attached (HD half duplex = twin, RW row, TH townhouse) even under
        // a "two-story house" LUC.
        $attached = in_array($style, ['HD', 'RW', 'TH'], true);
        $class = match (true) {
            in_array($luc, ['111', '114', '115', '116'], true), in_array($style, ['SW', 'DW'], true) => self::notHome('MH'),
            in_array($luc, ['113', '118', '119'], true), $style === 'CD' => self::home(1, DwellingType::Condo),
            in_array($luc, self::ONE_DWELLING, true) => self::home(1, match (true) {
                $attached => DwellingType::Townhouse,
                $style === 'DP' => DwellingType::TwoFamily,
                default => DwellingType::SingleFamily,
            }) + ($style === 'DP' ? ['dwell_units' => 2] : []),
            $luc === '108' => self::home(1, DwellingType::Townhouse),
            $luc === '122' => self::home(2, DwellingType::TwoFamily),
            $luc === '123' => self::home(3, DwellingType::ThreeFamily),
            in_array($luc, ['100', '117', '124', '126', '130', '197'], true) => self::notHome('1'),
            in_array($luc, ['201', '211', '212'], true) => self::notHome('4C'),
            default => self::notHome(match (self::upper($a['CLASS'] ?? null)) {
                'A' => '4C', 'C' => '4A', 'I' => '4B', 'F' => '3A', 'E' => '15', 'R' => 'R', default => null,
            }),
        };

        return $class + [
            'block' => self::text($a['BLOCK'] ?? null),
            'lot' => self::text($a['PARCEL'] ?? null),
            'municipality' => self::text($a['DISTRICT'] ?? null),
            'site_address' => self::address($a['PROPADR'] ?? null),
            'prop_use' => $luc,
            'bldg_class' => self::text($a['GRADE'] ?? null),
            'yr_constr' => self::year($a['YRBLT'] ?? null),
            'stories' => self::stories($a['NUM_STORIE'] ?? null),
            'style_code' => $style !== null && isset(self::STYLES[$style]) ? $style : null,
            'style' => $style !== null ? (self::STYLES[$style] ?? null) : null,
            'calc_acre' => self::decimal($a['ACRES'] ?? null),
            'land_val' => self::int($a['APRLAND'] ?? null),
            'imprvt_val' => self::int($a['APRBLDG'] ?? null),
            'net_value' => self::int($a['APRTOTAL'] ?? null),
            'sale_price' => self::int($a['PRICE'] ?? null),
            'deed_book' => self::text($a['DEED_BK'] ?? null),
            'deed_page' => self::text($a['DEED_PG'] ?? null),
            'deed_date' => self::date($a['SALEDT'] ?? null),
        ];
    }
}
