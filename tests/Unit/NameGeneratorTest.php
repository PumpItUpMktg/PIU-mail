<?php

use App\TargetAreas\NameGenerator;
use Carbon\CarbonImmutable;

test('entered subdivision is uppercased with spaces and punctuation removed', function () {
    expect(NameGenerator::subdivisionKey('Heritage Hills', '12 Main St'))->toBe('HERITAGEHILLS')
        ->and(NameGenerator::subdivisionKey("St. Mary's Estates", null))->toBe('STMARYSESTATES');
});

test('no subdivision falls back to the main street name', function (?string $address, string $expected) {
    expect(NameGenerator::subdivisionKey(null, $address))->toBe($expected)
        ->and(NameGenerator::subdivisionKey('  ', $address))->toBe($expected);
})->with([
    ['12 N Main Street', 'MAIN'],
    ['12 MAIN ST', 'MAIN'],
    ['45 Mount Pleasant Ave', 'MOUNTPLEASANT'],
    ['7 Old Mill Road West', 'OLDMILL'],
    ['12-14 Park Pl', 'PARK'],
    ['5 W Elm St E', 'ELM'],
    ['3 North St', 'NORTH'],     // a direction that IS the street name stays
    ['8 Avenue C', 'AVENUEC'],   // only a trailing suffix is dropped
    [null, 'UNNAMED'],
]);

test('county is the full uppercase name without County', function () {
    expect(NameGenerator::countyKey('Cape May County'))->toBe('CAPEMAY')
        ->and(NameGenerator::countyKey('MORRIS'))->toBe('MORRIS');
});

test('YYMM is the month in New Jersey, not UTC', function () {
    // 03:00 UTC on Dec 1 is still Nov 30 in New Jersey.
    expect(NameGenerator::yymm(CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC')))->toBe('2611')
        ->and(NameGenerator::format('HERITAGEHILLS', 'MORRIS', '2611', 1))->toBe('HERITAGEHILLS-MORRIS-2611-01');
});
