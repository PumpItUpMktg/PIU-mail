<?php

namespace App\Mailing;

use App\Enums\MailingStatus;
use App\Models\County;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\TargetArea;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decides, home by home, whether a company may mail it on a given date:
 *
 *  - suppressed:      on the company's suppression list (all brands, or this
 *                     brand), not expired; matched by parcel or street + ZIP;
 *  - recently_mailed: the company (ANY brand) has a non-cancelled mailing to it
 *                     within cap days before or after the date;
 *  - county_off:      the home's county has mailing switched off (PA counties
 *                     whose data we may not mail from yet, /admin > Counties);
 *  - eligible:        otherwise.
 *
 * County off wins over everything (nothing can be sent there); suppression
 * wins over recently mailed when both apply. Relay 04 must send
 * only to eligible homes.
 */
final class Eligibility
{
    public const ELIGIBLE = 'eligible';

    public const SUPPRESSED = 'suppressed';

    public const RECENTLY_MAILED = 'recently_mailed';

    public const COUNTY_OFF = 'county_off';

    /**
     * @param  list<string>  $parcelIds
     * @return Collection<string, array{status: string, detail: string|null}> keyed by parcel id
     */
    public function check(string $tenantId, ?string $brandId, array $parcelIds, int $capDays, ?CarbonImmutable $mailDate = null): Collection
    {
        $mailDate ??= CarbonImmutable::today(config('piu.timezone'));
        $result = collect($parcelIds)->mapWithKeys(fn (string $id) => [$id => ['status' => self::ELIGIBLE, 'detail' => null]]);
        if ($result->isEmpty()) {
            return $result;
        }

        foreach (array_chunk($parcelIds, 1000) as $ids) {
            foreach ($this->recentMailings($tenantId, $ids, $capDays, $mailDate) as $parcelId => $row) {
                $result[$parcelId] = ['status' => self::RECENTLY_MAILED, 'detail' => "{$row->name} on ".CarbonImmutable::parse($row->mail_date)->format('M j, Y')];
            }
            foreach ($this->suppressions($tenantId, $brandId, $ids) as $parcelId => $s) {
                $result[$parcelId] = ['status' => self::SUPPRESSED, 'detail' => $s->reason->label().($s->note ? ": {$s->note}" : '')];
            }
        }

        $off = County::mailingDisabledKeys();
        if ($off !== []) {
            $labels = County::query()->whereIn('name', $off)->get()->mapWithKeys(fn (County $c) => [$c->name => $c->label()]);
            foreach (array_chunk($parcelIds, 1000) as $ids) {
                foreach (Parcel::query()->whereIn('id', $ids)->whereIn('county', $off)->pluck('county', 'id') as $parcelId => $county) {
                    $result[$parcelId] = ['status' => self::COUNTY_OFF, 'detail' => 'Mailing is not switched on yet for '.($labels[$county] ?? $county)];
                }
            }
        }

        return $result;
    }

    /** @return Collection<string, array{status: string, detail: string|null}> */
    public function forArea(TargetArea $area, ?CarbonImmutable $mailDate = null): Collection
    {
        $ids = $area->members()->where('included', true)->pluck('parcel_id')->all();

        return $this->check($area->tenant_id, $area->brand_id, $ids, $area->frequencyCapDays(), $mailDate);
    }

    /**
     * @param  Collection<string, array{status: string, detail: string|null}>  $result
     * @return array{eligible: int, suppressed: int, recently_mailed: int, county_off: int}
     */
    public static function counts(Collection $result): array
    {
        $by = $result->countBy('status');

        return [
            self::ELIGIBLE => (int) ($by[self::ELIGIBLE] ?? 0),
            self::SUPPRESSED => (int) ($by[self::SUPPRESSED] ?? 0),
            self::RECENTLY_MAILED => (int) ($by[self::RECENTLY_MAILED] ?? 0),
            self::COUNTY_OFF => (int) ($by[self::COUNTY_OFF] ?? 0),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, object> parcel id => latest blocking mailing
     */
    private function recentMailings(string $tenantId, array $ids, int $capDays, CarbonImmutable $mailDate): array
    {
        $rows = DB::table('mailing_recipients as r')
            ->join('mailings as m', 'm.id', '=', 'r.mailing_id')
            ->where('r.tenant_id', $tenantId)
            ->whereIn('r.parcel_id', $ids)
            ->whereIn('m.status', MailingStatus::countsTowardCap())
            ->whereNotIn('r.status', MailingRecipient::NOT_MAILED) // never mailed: doesn't count
            ->where('r.mail_date', '>', $mailDate->subDays($capDays)->toDateString())
            ->where('r.mail_date', '<', $mailDate->addDays($capDays)->toDateString())
            ->orderBy('r.mail_date')
            ->get(['r.parcel_id', 'r.mail_date', 'm.name']);

        $out = [];
        foreach ($rows as $row) {
            $out[$row->parcel_id] = $row; // latest wins
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Suppression> parcel id => matching suppression
     */
    private function suppressions(string $tenantId, ?string $brandId, array $ids): array
    {
        $keys = Parcel::query()->whereIn('id', $ids)->get(['id', 'site_address', 'site_zip'])
            ->mapWithKeys(fn (Parcel $p) => [$p->id => Suppression::keyFor($p->site_address, $p->site_zip)])
            ->filter();

        $entries = Suppression::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $tenantId)
            ->where(fn ($q) => $q->whereNull('brand_id')->when($brandId, fn ($q) => $q->orWhere('brand_id', $brandId)))
            ->active()
            ->where(fn ($q) => $q->whereIn('parcel_id', $ids)->orWhereIn('address_key', $keys->values()->unique()->all()))
            ->get();

        $out = [];
        foreach ($entries as $s) {
            if ($s->parcel_id !== null && in_array($s->parcel_id, $ids, true)) {
                $out[$s->parcel_id] = $s;
            }
            foreach ($keys->filter(fn ($k) => $k === $s->address_key)->keys() as $parcelId) {
                $out[$parcelId] ??= $s;
            }
        }

        return $out;
    }
}
