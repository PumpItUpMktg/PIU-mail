<?php

namespace App\Support;

/**
 * The Pennsylvania counties we import (owner decision 2026-12-03: "Pike county
 * south, Harrisburg east", free county data first). Keys carry the state
 * because the county name is the import key and Cumberland exists in NJ too.
 *
 * Counties in that area without a usable free source yet (Monroe, Delaware,
 * Lackawanna, Lancaster, Lebanon, Carbon, Schuylkill, Pike, Luzerne,
 * Philadelphia) are not listed: see docs/pa-parcels.md.
 *
 * mailing_enabled = false: homes show on the map and can go in a Target Area,
 * but are never booked into a mailing until an Office/Super Admin switches the
 * county on in /admin > Counties (owner: "limit the use on our side until we
 * sweeten the data from other sources").
 */
final class PaCountyList
{
    public const COUNTIES = [
        'BERKS PA' => ['fips' => '42011', 'mailing_enabled' => false,
            'note' => 'Berks County open data: parcels + CAMA residential file (year built, stories, exterior). Its terms say the data "may NOT be copied, redistributed, resold". Land-use codes read from search snippets of the county PDF. Mailing off until the owner decides.'],
        'BUCKS PA' => ['fips' => '42017', 'mailing_enabled' => false,
            'note' => 'Bucks County parcels say "Not for commercial use or resale". Address, land use (style) and values; no year built. Codes read from search snippets of the county PDF. Mailing off until the data is replaced or the county agrees.'],
        'CHESTER PA' => ['fips' => '42029', 'mailing_enabled' => true,
            'note' => 'Chester County GIS hub: address, land use, assessment, last sale. No year built. R-10 single family mixes detached, twins and rows. No licence text found.'],
        'CUMBERLAND PA' => ['fips' => '42041', 'mailing_enabled' => true,
            'note' => 'Cumberland County tax parcels: year built, story height, dwelling type, exterior, basement.'],
        'DAUPHIN PA' => ['fips' => '42043', 'mailing_enabled' => true,
            'note' => 'Dauphin County GIS parcels + parcel characteristics (use code = stories). No year built; detached, twins and rows are not separated (Harrisburg rows count as homes).'],
        'LEHIGH PA' => ['fips' => '42077', 'mailing_enabled' => true,
            'note' => 'Lehigh County assessment parcels: address, class, land use, values. No year built. No licence text found.'],
        'MONTGOMERY PA' => ['fips' => '42091', 'mailing_enabled' => false,
            'note' => 'Montgomery County parcels + monthly assessment table: address, ZIP, year built, stories, values. County web terms say non-commercial; codes read from the data (no published list). Mailing off until confirmed.'],
        'NORTHAMPTON PA' => ['fips' => '42095', 'mailing_enabled' => true,
            'note' => 'Northampton County parcel CAMA: year built, stories, values. Style/exterior names not published (raw codes kept); single family mixes detached and attached.'],
        'YORK PA' => ['fips' => '42133', 'mailing_enabled' => true,
            'note' => 'York County Planning Commission open data: year built, stories, style, land use, values.'],
    ];
}
