<?php

namespace App\Suppression;

use App\Enums\SuppressionReason;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\User;
use App\TargetAreas\SeedResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Adds homes to a company's suppression list. A typed address is matched to a
 * parcel when possible; either way the street + ZIP key is stored, so the home
 * is blocked even if it was never matched.
 */
final class SuppressionList
{
    public function __construct(private readonly SeedResolver $resolver) {}

    public function addParcel(User $user, string $tenantId, Parcel $parcel, SuppressionReason $reason, ?Brand $brand = null, ?string $note = null, ?CarbonImmutable $expiresOn = null, string $source = 'manual'): Suppression
    {
        return $this->store($user, $tenantId, $brand, $parcel->id, (string) $parcel->site_address,
            Suppression::keyFor($parcel->site_address, $parcel->site_zip), $reason, $note, $expiresOn, $source);
    }

    public function addAddress(User $user, string $tenantId, string $street, string $zip, SuppressionReason $reason, ?Brand $brand = null, ?string $note = null, ?CarbonImmutable $expiresOn = null, string $source = 'manual'): Suppression
    {
        $key = Suppression::keyFor($street, $zip);
        if ($key === null) {
            throw new InvalidArgumentException('Enter a street address and a 5-digit ZIP.');
        }
        $parcel = $this->resolver->searchAddress($street, zip: $zip, limit: 1)->first();

        return $this->store($user, $tenantId, $brand, $parcel?->id, strtoupper(trim($street)).', '.$zip, $key, $reason, $note, $expiresOn, $source);
    }

    /**
     * CSV columns: address, zip, reason (optional, default do_not_mail), note (optional).
     *
     * @return array{added: int, skipped: list<string>}
     */
    public function import(User $user, string $tenantId, string $csv, ?Brand $brand = null): array
    {
        $rows = array_map('str_getcsv', preg_split('/\r\n|\r|\n/', trim($csv)) ?: []);
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), $rows[0] ?? []);
        if (! in_array('address', $header, true) || ! in_array('zip', $header, true)) {
            throw new InvalidArgumentException('The CSV needs "address" and "zip" columns.');
        }

        $added = 0;
        $skipped = [];
        DB::transaction(function () use ($rows, $header, $user, $tenantId, $brand, &$added, &$skipped) {
            foreach (array_slice($rows, 1) as $i => $row) {
                if ($row === [null] || $row === ['']) {
                    continue;
                }
                $r = array_combine($header, array_pad(array_slice($row, 0, count($header)), count($header), null));
                $reason = SuppressionReason::tryFrom(strtolower(trim((string) ($r['reason'] ?? ''))) ?: 'do_not_mail');
                if ($reason === null || Suppression::keyFor($r['address'] ?? null, $r['zip'] ?? null) === null) {
                    $skipped[] = 'Line '.($i + 2).': '.($reason === null ? 'unknown reason' : 'needs an address and a 5-digit ZIP');

                    continue;
                }
                $this->addAddress($user, $tenantId, (string) $r['address'], (string) $r['zip'], $reason, $brand, ($r['note'] ?? null) ?: null, source: 'csv');
                $added++;
            }
        });

        return ['added' => $added, 'skipped' => $skipped];
    }

    private function store(User $user, string $tenantId, ?Brand $brand, ?string $parcelId, string $address, ?string $key, SuppressionReason $reason, ?string $note, ?CarbonImmutable $expiresOn, string $source): Suppression
    {
        if ($brand !== null && $brand->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('That brand belongs to another company.');
        }

        // Daniel's Law (N.J.S.A. 56:8-166.1): a covered person's notice must be
        // honoured within 10 business days. The home is never mailed again (no
        // expiry, every brand) and the company's stored owner name, phones and
        // emails for it are deleted. A lead already in Joby is removed in Joby by hand.
        if ($reason === SuppressionReason::DanielsLaw) {
            $brand = null;
            $expiresOn = null;
            $parcelIds = array_filter([$parcelId]);
            if ($key !== null && $key !== '') {
                [$street, $zip] = explode('|', $key) + [null, null];
                $parcelIds = array_merge($parcelIds, Parcel::query()->where('site_zip', $zip)
                    ->where('site_address', 'like', explode(' ', (string) $street)[0].' %')->get(['id', 'site_address', 'site_zip'])
                    ->filter(fn (Parcel $p) => Suppression::keyFor($p->site_address, $p->site_zip) === $key)->pluck('id')->all());
            }
            if ($parcelIds !== []) {
                HomeOwner::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereIn('parcel_id', array_unique($parcelIds))->delete();
            }
        }

        return Suppression::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'brand_id' => $brand?->id,
            'parcel_id' => $parcelId,
            'address' => $address,
            'address_key' => $key ?? '',
            'reason' => $reason,
            'note' => $note,
            'expires_on' => $expiresOn?->toDateString(),
            'source' => $source,
            'created_by' => $user->id,
        ]);
    }
}
