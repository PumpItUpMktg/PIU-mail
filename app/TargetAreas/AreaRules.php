<?php

namespace App\TargetAreas;

use App\Models\Tenant;

/**
 * A company's Target Area rules (admin > Tenants > Target area rules): one
 * shared set for Joby job areas, website visitor areas and the starting
 * values of areas made by hand. Stored as tenants.area_rules; anything not
 * saved there takes today's value from config, so a company that never opens
 * the page works exactly as before. An area keeps the criteria it was made
 * with, so a change here only affects areas made afterwards.
 */
final class AreaRules
{
    /** Scoring factors in LookalikeFinder, each with an on/off and a weight. */
    public const FACTORS = ['year', 'lot', 'stories', 'exterior', 'value', 'proximity'];

    public const MAX_WEIGHT = 50;

    /** Automatic owner checks on a Joby job's area, in the order they run. */
    public const CHECKS = ['trace', 'emails', 'phones'];

    /** @param  array<string, int|float|bool>  $values  normalized, see normalize() */
    private function __construct(private readonly array $values) {}

    public static function forTenant(Tenant|string|null $tenant): self
    {
        $model = is_string($tenant) ? Tenant::query()->find($tenant) : $tenant;

        return self::fromArray((array) ($model?->area_rules ?? []));
    }

    /** @param  array<string, mixed>  $stored */
    public static function fromArray(array $stored): self
    {
        return new self(self::normalize($stored));
    }

    /** @return array<string, int|float|bool> today's values */
    public static function defaults(): array
    {
        $l = (array) config('piu.lookalike', []);
        $auto = (array) config('piu.auto_areas', []);
        $d = [
            'joby_min_paid' => (float) ($auto['min_paid'] ?? 750),
            'homes_per_area' => (int) ($auto['max_homes'] ?? 50),
            'radius_m' => (int) ($l['radius_m'] ?? 800),
            'min_score' => (int) ($l['min_score'] ?? 60),
            'year_tolerance' => (int) ($l['year_tolerance'] ?? 5),
            'lot_tolerance_pct' => (int) round(100 * (float) ($l['acreage_tolerance'] ?? 0.30)),
            'value_tolerance_pct' => (int) round(100 * (float) ($l['value_tolerance'] ?? 0.25)),
            'style_bonus' => true,
            'dwelling_bonus' => true,
            'owner_occupied_only' => (bool) ($l['owner_occupied_only'] ?? false),
            'frequency_cap_days' => (int) config('piu.frequency_cap.default_days', 90),
        ];
        foreach (LookalikeFinder::WEIGHTS as $factor => $weight) {
            $d["{$factor}_on"] = true;
            $d["{$factor}_weight"] = $weight;
        }
        foreach (self::CHECKS as $check) {
            $d["joby_{$check}"] = true;
            // A website visitor's look-alike area: checks by hand unless turned on.
            $d["visitor_{$check}"] = false;
        }

        return $d;
    }

    /**
     * Fill gaps with today's values and keep every value in range.
     *
     * @param  array<string, mixed>  $stored
     * @return array<string, int|float|bool>
     */
    public static function normalize(array $stored): array
    {
        $v = array_merge(self::defaults(), array_filter($stored, fn ($x) => $x !== null && $x !== ''));
        $int = fn (string $k, int $min, int $max) => max($min, min($max, (int) round((float) $v[$k])));

        $out = [
            'joby_min_paid' => round(max(0, min(1_000_000, (float) $v['joby_min_paid'])), 2),
            'homes_per_area' => $int('homes_per_area', 1, 500),
            'radius_m' => $int('radius_m', 50, 5000),
            'min_score' => $int('min_score', 0, 100),
            'year_tolerance' => $int('year_tolerance', 1, 50),
            'lot_tolerance_pct' => $int('lot_tolerance_pct', 1, 200),
            'value_tolerance_pct' => $int('value_tolerance_pct', 1, 200),
            'style_bonus' => (bool) $v['style_bonus'],
            'dwelling_bonus' => (bool) $v['dwelling_bonus'],
            'owner_occupied_only' => (bool) $v['owner_occupied_only'],
            'frequency_cap_days' => $int('frequency_cap_days', 1, 730),
        ];
        foreach (self::FACTORS as $factor) {
            $out["{$factor}_on"] = (bool) $v["{$factor}_on"];
            $out["{$factor}_weight"] = $int("{$factor}_weight", 1, self::MAX_WEIGHT);
        }
        foreach (self::CHECKS as $check) {
            $out["joby_{$check}"] = (bool) $v["joby_{$check}"];
            $out["visitor_{$check}"] = (bool) $v["visitor_{$check}"];
        }

        return $out;
    }

    /** @return array<string, int|float|bool> */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * The look-alike search these rules give, with an area's own overrides
     * (the criteria typed on the map) on top.
     *
     * @param  array<string, mixed>  $overrides  piu.lookalike keys
     */
    public function criteria(array $overrides = []): LookalikeCriteria
    {
        return LookalikeCriteria::make(array_merge($this->criteriaDefaults(), array_filter($overrides, fn ($x) => $x !== null)));
    }

    /** @return array<string, mixed> starting values for a search, in piu.lookalike keys */
    public function criteriaDefaults(): array
    {
        $v = $this->values;

        return [
            'radius_m' => $v['radius_m'],
            'year_tolerance' => $v['year_tolerance'],
            'acreage_tolerance' => $v['lot_tolerance_pct'] / 100,
            'value_tolerance' => $v['value_tolerance_pct'] / 100,
            'min_score' => $v['min_score'],
            'max_homes' => $v['homes_per_area'],
            'owner_occupied_only' => $v['owner_occupied_only'],
            'weights' => $this->weights(),
            'style_bonus' => $v['style_bonus'],
            'dwelling_bonus' => $v['dwelling_bonus'],
        ];
    }

    /** @return array<string, int> factor => weight; 0 = turned off */
    public function weights(): array
    {
        $w = [];
        foreach (self::FACTORS as $factor) {
            $w[$factor] = $this->values["{$factor}_on"] ? (int) $this->values["{$factor}_weight"] : 0;
        }

        return $w;
    }

    public function jobyMinPaid(): float
    {
        return (float) $this->values['joby_min_paid'];
    }

    public function homesPerArea(): int
    {
        return (int) $this->values['homes_per_area'];
    }

    public function radiusM(): int
    {
        return (int) $this->values['radius_m'];
    }

    public function frequencyCapDays(): int
    {
        return (int) $this->values['frequency_cap_days'];
    }

    /** Look-alikes searched before keeping the best homesPerArea() that can be mailed. */
    public function searchHomes(): int
    {
        return max((int) config('piu.auto_areas.search_homes', 200), $this->homesPerArea() * 4);
    }

    /** @return array<string, bool> trace / emails / phones run by themselves on a Joby job's area */
    public function jobyChecks(): array
    {
        return $this->checks('joby');
    }

    /** @return array<string, bool> trace / emails / phones run by themselves on a website visitor's look-alike area */
    public function visitorChecks(): array
    {
        return $this->checks('visitor');
    }

    /** @return array<string, bool> */
    private function checks(string $source): array
    {
        $c = [];
        foreach (self::CHECKS as $check) {
            $c[$check] = (bool) $this->values["{$source}_{$check}"];
        }

        return $c;
    }
}
