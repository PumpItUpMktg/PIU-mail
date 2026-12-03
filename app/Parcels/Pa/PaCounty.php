<?php

namespace App\Parcels\Pa;

use App\Enums\DwellingType;
use App\Parcels\SourceValues;
use App\Parcels\StreetNormalizer;
use Carbon\CarbonImmutable;

/**
 * One Pennsylvania county's free parcel data: where it lives, which fields we
 * read, and how they map onto our parcels columns.
 *
 * PRIVACY: fields() (and a join's fields) are an explicit allowlist of
 * non-owner fields. Only those are requested from the county, so owner names
 * and mailing addresses are never downloaded, stored or logged. A test checks
 * every definition against OWNER_FIELD_PATTERN.
 *
 * Classification follows NJ MOD-IV so the app's single residential rule
 * (prop_class '2', dwell_units <= 1) works unchanged: '2' = a home of 1-4
 * units (dwell_units says how many), '1' vacant land, '3A'/'3B' farm, '4A'
 * commercial, '4B' industrial, '4C' apartments, '15' exempt, null unknown.
 * Only codes the county documents as one dwelling get dwell_units = 1.
 * Mobile homes are 'MH' (not a home here: no basement, never a lookalike).
 */
abstract class PaCounty
{
    /** Field names that hold owner identity or the owner's mailing address. */
    public const OWNER_FIELD_PATTERN = '/(^|_)(OWN|OWNER|OWNERS|NAMOWN)|OWN(1|2|_?NAME)|MAIL|CARE_?OF|CAREOF|GRANTOR|GRANTEE|BILLING|LAST_?NAME|FIRST_?NAME|MIDDLE_?INITIAL|^NAME\d?$|^ADDR\d$|^ADDRESS[12]$|^AD\dOWN|^ZIPOWN|^RDOWN|HIDENAME|PREV_OWNER/i';

    /** "YORK PA": the county key (counties.name, parcels.county). */
    abstract public function key(): string;

    abstract public function fips(): string;

    abstract public function layerUrl(): string;

    /** @return list<string> non-owner fields read from the parcel layer */
    abstract public function fields(): array;

    /** The county's parcel id field (in fields()): our stable upsert key. */
    abstract public function idField(): string;

    /**
     * Typed parcels columns from the layer's attributes (+ the joined row).
     *
     * @param  array<string, mixed>  $a  parcel layer attributes (allowlisted)
     * @param  array<string, mixed>  $j  joined row, [] when none
     * @return array<string, mixed>
     */
    abstract public function columns(array $a, array $j): array;

    public function where(): string
    {
        return '1=1';
    }

    public function join(): ?PaJoin
    {
        return null;
    }

    /** Where the data comes from, for people (admin + docs). */
    public function sourceUrl(): string
    {
        return $this->layerUrl();
    }

    // ---- helpers ---------------------------------------------------------

    /** "12 N MAIN ST" from parts, tidied like NJ addresses. */
    protected static function address(mixed ...$parts): ?string
    {
        $text = implode(' ', array_filter(array_map(fn ($p) => is_scalar($p) ? trim((string) $p) : '', $parts), fn ($p) => $p !== '' && $p !== '0'));
        $text = trim((string) preg_replace('/\s+/', ' ', $text));

        return StreetNormalizer::tidy($text !== '' ? $text : null);
    }

    /** A 5-digit site ZIP, or null (then the ZCTA is derived). */
    protected static function zip(mixed $v): ?string
    {
        $d = substr((string) preg_replace('/\D/', '', (string) (is_scalar($v) ? $v : '')), 0, 5);

        return strlen($d) === 5 && $d !== '00000' ? $d : null;
    }

    protected static function text(mixed $v): ?string
    {
        return SourceValues::text($v);
    }

    protected static function upper(mixed $v): ?string
    {
        $t = SourceValues::text($v);

        return $t === null ? null : strtoupper($t);
    }

    protected static function int(mixed $v): ?int
    {
        return SourceValues::int($v);
    }

    protected static function decimal(mixed $v): ?float
    {
        $d = SourceValues::decimal($v);

        return $d === null ? null : (float) $d;
    }

    protected static function year(mixed $v): ?int
    {
        return SourceValues::yearBuilt($v);
    }

    /** Stories as a number: 2, "2.0", "2 Stories", "1.5 Stories (...)", "1 Story". */
    protected static function stories(mixed $v): ?float
    {
        if (is_numeric($v)) {
            $n = (float) $v;

            return $n > 0 && $n <= 6 ? $n : null;
        }
        if (is_string($v) && preg_match('/^\s*(\d+(?:\.\d+)?)\s*STOR/i', $v, $m)) {
            return self::stories($m[1]);
        }

        return null;
    }

    /** Epoch-ms / ISO / "10-JUN-2026" / "4/29/1986" => Y-m-d. */
    protected static function date(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            $d = is_numeric($v) ? CarbonImmutable::createFromTimestampMs((int) $v, 'UTC') : CarbonImmutable::parse((string) $v);
        } catch (\Throwable) {
            return null;
        }

        return $d->year >= 1900 && $d->lte(now()->addDay()) ? $d->toDateString() : null;
    }

    /**
     * prop_class / dwell_units / dwelling_type for a home.
     *
     * @return array{prop_class: string, dwell_units: int, dwelling_type: ?string}
     */
    protected static function home(int $units, ?DwellingType $type = null): array
    {
        return ['prop_class' => '2', 'dwell_units' => $units, 'dwelling_type' => $type?->value];
    }

    /**
     * Homestead / farmstead exclusion enrolled => the owner lives there
     * (PA Act 1 / Act 50: only a primary residence qualifies). A tax flag,
     * not owner identity. "Yes", "ACCEPTED: 01-JUL-05", "2024" => true.
     */
    protected static function homestead(mixed $v): ?bool
    {
        $t = strtoupper((string) self::text($v));
        if ($t === '') {
            return null;
        }

        return match (true) {
            in_array($t, ['NO', 'N', 'NOT ENROLLED', '0', 'FALSE'], true), str_starts_with($t, 'DENIED'), str_starts_with($t, 'REMOVED') => false,
            default => true,
        };
    }

    /** @return array{prop_class: ?string, dwell_units: null, dwelling_type: null} */
    protected static function notHome(?string $class): array
    {
        return ['prop_class' => $class, 'dwell_units' => null, 'dwelling_type' => null];
    }
}
