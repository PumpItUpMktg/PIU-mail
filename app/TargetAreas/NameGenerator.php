<?php

namespace App\TargetAreas;

use App\Models\County;
use App\Models\TargetArea;
use App\Parcels\StreetNormalizer;
use Carbon\CarbonImmutable;

/**
 * Target Area names: {SUBDIVISION}-{COUNTY}-{YYMM}-{SEQ}, e.g.
 * HERITAGEHILLS-MORRIS-2611-01. Owner-confirmed 2026-11-30:
 *  - no subdivision entered -> the seed's main street name (MAIN for "12 N Main St");
 *  - YYMM = month the area was created (business timezone);
 *  - SEQ restarts at 01 and only increments when the same subdivision +
 *    county + month already exists in the tenant (deleted areas included,
 *    so a name is never reused);
 *  - county = full name, uppercase, without "County" (spaces removed: CAPEMAY).
 */
final class NameGenerator
{
    private const SUFFIXES = ['ST', 'AVE', 'RD', 'DR', 'LN', 'CT', 'PL', 'BLVD', 'TER', 'CIR', 'PKWY', 'HWY',
        'TPKE', 'SQ', 'TRL', 'WAY', 'RUN', 'PATH', 'ROW', 'XING', 'LOOP', 'PIKE', 'ALY', 'EXT'];

    private const DIRECTIONS = ['N', 'S', 'E', 'W', 'NE', 'NW', 'SE', 'SW'];

    /** The SUBDIVISION segment: entered subdivision, else the seed's main street. */
    public static function subdivisionKey(?string $subdivision, ?string $seedAddress): string
    {
        $key = self::alnum($subdivision);
        if ($key !== '') {
            return $key;
        }

        $street = self::mainStreet($seedAddress);

        return $street !== '' ? $street : 'UNNAMED';
    }

    /**
     * "12 N Main Street" -> MAIN; "45 Mount Pleasant Ave" -> MOUNTPLEASANT;
     * "3 North St" -> NORTH (a direction that is the name itself stays).
     */
    public static function mainStreet(?string $address): string
    {
        $tidy = StreetNormalizer::tidy($address);
        if ($tidy === null) {
            return '';
        }

        $words = array_values(array_filter(
            preg_split('/\s+/', trim((string) preg_replace('/[^A-Z0-9 ]/', ' ', str_replace(['.', "'"], '', $tidy)))) ?: [],
            fn (string $w) => $w !== '',
        ));
        $abbr = fn (string $w): string => StreetNormalizer::WORDS[$w] ?? $w;

        // House number (and fragments such as "12A" or "12-14").
        while ($words !== [] && preg_match('/^\d/', $words[0])) {
            array_shift($words);
        }
        if (count($words) > 1 && in_array($abbr(end($words)), self::DIRECTIONS, true)) {
            array_pop($words);
        }
        if (count($words) > 1 && in_array($abbr(end($words)), self::SUFFIXES, true)) {
            array_pop($words);
        }
        if (count($words) > 1 && in_array($abbr($words[0]), self::DIRECTIONS, true)) {
            array_shift($words);
        }

        return self::alnum(implode('', $words));
    }

    public static function countyKey(string $county): string
    {
        return self::alnum(County::normalizeName($county));
    }

    public static function yymm(?CarbonImmutable $at = null): string
    {
        return ($at ?? CarbonImmutable::now())->setTimezone(config('piu.timezone', 'America/New_York'))->format('ym');
    }

    /**
     * @return array{name: string, name_key: string, county: string, yymm: string, seq: int}
     */
    public function next(string $tenantId, ?string $subdivision, ?string $seedAddress, string $county, ?CarbonImmutable $at = null): array
    {
        $nameKey = self::subdivisionKey($subdivision, $seedAddress);
        $countyKey = self::countyKey($county);
        $yymm = self::yymm($at);

        $max = TargetArea::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name_key', $nameKey)
            ->where('county', $countyKey)
            ->where('yymm', $yymm)
            ->max('seq');
        $seq = ((int) $max) + 1;

        return [
            'name' => self::format($nameKey, $countyKey, $yymm, $seq),
            'name_key' => $nameKey,
            'county' => $countyKey,
            'yymm' => $yymm,
            'seq' => $seq,
        ];
    }

    public static function format(string $nameKey, string $countyKey, string $yymm, int $seq): string
    {
        return sprintf('%s-%s-%s-%02d', $nameKey, $countyKey, $yymm, $seq);
    }

    private static function alnum(?string $value): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $value));
    }
}
