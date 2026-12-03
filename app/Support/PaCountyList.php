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
        'BERKS PA' => ['fips' => '42011', 'mailing_enabled' => true,
            'note' => 'Berks County open data: parcels + free CAMA residential file (year built, stories, exterior, basement).'],
        'BUCKS PA' => ['fips' => '42017', 'mailing_enabled' => false,
            'note' => 'Bucks County parcels say "Not for commercial use or resale". Address, land use and values only. Mailing off until the data is replaced or the county agrees.'],
        'CHESTER PA' => ['fips' => '42029', 'mailing_enabled' => true,
            'note' => 'Chester County GIS hub: address, land use, assessment, last sale. No year built. No licence text found.'],
        'CUMBERLAND PA' => ['fips' => '42041', 'mailing_enabled' => true,
            'note' => 'Cumberland County tax parcels: year built, story height, dwelling type, exterior, basement.'],
        'DAUPHIN PA' => ['fips' => '42043', 'mailing_enabled' => true,
            'note' => 'Dauphin County GIS parcels + parcel characteristics (use code). No year built.'],
        'LEHIGH PA' => ['fips' => '42077', 'mailing_enabled' => true,
            'note' => 'Lehigh County assessment parcels: address, class, land use, values. No year built. No licence text found.'],
        'MONTGOMERY PA' => ['fips' => '42091', 'mailing_enabled' => false,
            'note' => 'Montgomery County open data ("free and open resource"; county web terms say non-commercial). Mailing off until confirmed.'],
        'NORTHAMPTON PA' => ['fips' => '42095', 'mailing_enabled' => true,
            'note' => 'Northampton County parcel CAMA: year built, stories, style, exterior, basement, values.'],
        'YORK PA' => ['fips' => '42133', 'mailing_enabled' => true,
            'note' => 'York County Planning Commission open data: year built, stories, style, land use, values.'],
    ];
}
