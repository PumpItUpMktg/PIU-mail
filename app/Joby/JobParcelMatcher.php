<?php

namespace App\Joby;

use App\Models\JobyJob;
use App\Models\Parcel;
use App\Parcels\StreetNormalizer;
use App\Support\ServiceArea;
use App\TargetAreas\SeedResolver;

/**
 * Finds the home (parcel) for a Joby job's address, and when there is none,
 * says why, so the job can be left out of Target Areas and fixed later
 * (owner decision 2026-12-15). Only indexed lookups on the job's ZIP.
 */
final class JobParcelMatcher
{
    public function __construct(private readonly SeedResolver $resolver) {}

    /** @return array{parcel_id: ?string, reason: ?string} */
    public function match(JobyJob $job): array
    {
        return $this->matchAddress($job->address, $job->state, $job->postal_code);
    }

    /**
     * The same match for any street line + two-letter state + ZIP (a SQID
     * website visitor's home uses it too).
     *
     * @return array{parcel_id: ?string, reason: ?string}
     */
    public function matchAddress(?string $address, ?string $state, ?string $postalCode): array
    {
        if (blank($state) || blank($address) || blank($postalCode)) {
            return self::miss(JobyJob::NO_ADDRESS);
        }
        if (! ServiceArea::covers($state)) {
            return self::miss(JobyJob::OUT_OF_AREA);
        }
        $key = StreetNormalizer::key((string) $address);
        $zip = substr(trim((string) $postalCode), 0, 5);
        if ($key === null || ! preg_match('/^\d{5}$/', $zip)) {
            return self::miss(JobyJob::NO_ADDRESS);
        }

        $id = $this->resolver->searchAddress((string) $address, zip: $zip, limit: 1)->first()?->id;
        if ($id !== null) {
            return ['parcel_id' => $id, 'reason' => null];
        }

        if (! Parcel::query()->where('site_zip', $zip)->exists()) {
            return self::miss(JobyJob::NO_HOMES_IN_ZIP);
        }
        $number = explode(' ', $key)[0]; // the key holds only A-Z, 0-9 and spaces

        return self::miss(Parcel::query()->where('site_zip', $zip)->where('site_address', 'like', $number.' %')->exists()
            ? JobyJob::STREET_DIFFERS
            : JobyJob::NUMBER_NOT_FOUND);
    }

    /** @return array{parcel_id: null, reason: string} */
    private static function miss(string $reason): array
    {
        return ['parcel_id' => null, 'reason' => $reason];
    }
}
