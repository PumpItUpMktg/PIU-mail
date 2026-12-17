<?php

namespace App\TargetAreas;

/**
 * Settings for finding lookalike homes. Defaults come from config
 * (piu.lookalike) or, for a company, its AreaRules; a Target Area stores the
 * exact settings it was built with.
 */
final class LookalikeCriteria
{
    public function __construct(
        public readonly int $radiusM,
        public readonly int $yearTolerance,
        public readonly float $acreageTolerance,
        public readonly float $valueTolerance,
        public readonly int $minScore,
        public readonly int $maxHomes,
        public readonly bool $ownerOccupiedOnly,
        /** @var array<string, int> factor => weight (LookalikeFinder::WEIGHTS keys); 0 = turned off */
        public readonly array $weights = LookalikeFinder::WEIGHTS,
        public readonly bool $styleBonus = true,
        public readonly bool $dwellingBonus = true,
    ) {}

    /** @param  array<string, mixed>  $overrides */
    public static function make(array $overrides = []): self
    {
        $v = array_merge((array) config('piu.lookalike', []), array_filter($overrides, fn ($x) => $x !== null));

        return new self(
            radiusM: max(50, min(5000, (int) ($v['radius_m'] ?? 800))),
            yearTolerance: max(1, (int) ($v['year_tolerance'] ?? 5)),
            acreageTolerance: max(0.01, (float) ($v['acreage_tolerance'] ?? 0.30)),
            valueTolerance: max(0.01, (float) ($v['value_tolerance'] ?? 0.25)),
            minScore: max(0, min(100, (int) ($v['min_score'] ?? 60))),
            maxHomes: max(1, min(5000, (int) ($v['max_homes'] ?? 250))),
            ownerOccupiedOnly: (bool) ($v['owner_occupied_only'] ?? false),
            weights: self::weights((array) ($v['weights'] ?? [])),
            styleBonus: (bool) ($v['style_bonus'] ?? true),
            dwellingBonus: (bool) ($v['dwelling_bonus'] ?? true),
        );
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, int>
     */
    private static function weights(array $given): array
    {
        $w = [];
        foreach (LookalikeFinder::WEIGHTS as $factor => $default) {
            $w[$factor] = max(0, min(AreaRules::MAX_WEIGHT, (int) ($given[$factor] ?? $default)));
        }

        return $w;
    }

    /** @return array<string, int|float|bool> */
    public function toArray(): array
    {
        return [
            'radius_m' => $this->radiusM,
            'year_tolerance' => $this->yearTolerance,
            'acreage_tolerance' => $this->acreageTolerance,
            'value_tolerance' => $this->valueTolerance,
            'min_score' => $this->minScore,
            'max_homes' => $this->maxHomes,
            'owner_occupied_only' => $this->ownerOccupiedOnly,
            'weights' => $this->weights,
            'style_bonus' => $this->styleBonus,
            'dwelling_bonus' => $this->dwellingBonus,
        ];
    }
}
