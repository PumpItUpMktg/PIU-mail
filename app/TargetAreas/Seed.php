<?php

namespace App\TargetAreas;

use App\Models\Parcel;

/** Where a Target Area starts: a parcel and its centroid. */
final class Seed
{
    public function __construct(
        public readonly Parcel $parcel,
        public readonly float $lat,
        public readonly float $lng,
    ) {}

    public function address(): ?string
    {
        return $this->parcel->site_address;
    }

    public function county(): string
    {
        return (string) $this->parcel->county;
    }
}
