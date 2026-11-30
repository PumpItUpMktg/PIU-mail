<?php

namespace App\TargetAreas;

final class Lookalike
{
    /** @param  array<string, float>  $parts  similarity (0-1) per factor that had data */
    public function __construct(
        public readonly string $parcelId,
        public readonly float $score,
        public readonly int $distanceM,
        public readonly array $parts = [],
    ) {}
}
