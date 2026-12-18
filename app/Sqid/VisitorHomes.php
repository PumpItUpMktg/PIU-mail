<?php

namespace App\Sqid;

use App\Enums\SeedType;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Jobs\CreateVisitorLookalikeArea;
use App\Joby\JobParcelMatcher;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\JobyJob;
use App\Models\Parcel;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\TargetAreas\Approval;
use App\TargetAreas\AreaRules;
use App\TargetAreas\AutoTargetAreas;
use App\TargetAreas\NameGenerator;
use App\TargetAreas\SeedResolver;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Part 2 of SQID (owner decision 2026-12-17, "Build part 2"): a website
 * visitor SQID identified becomes a home in that month's website-visitors
 * Target Area, Pending approval, unless the home is a Joby customer's, can't
 * be mailed now (do-not-mail, mailed within the cap, county off) or can't be
 * found. No Tracerfy, no ZeroBounce, never mailed by itself. An added home's
 * look-alike neighbors then get an area of their own (VisitorLookalikes).
 *
 * The home address comes from the delivery when its Location section is on,
 * else from one identity lookup (SQID_SDK_KEY). Every outcome is kept on the
 * delivery, so admin > Website visitors (SQID) lists the ones with no usable
 * address.
 */
final class VisitorHomes
{
    public const SUBDIVISION = 'WEBVISITORS';

    private string $notePrefix = '';

    public function __construct(
        private readonly JobParcelMatcher $matcher,
        private readonly Eligibility $eligibility,
        private readonly SeedResolver $resolver,
        private readonly NameGenerator $names,
        private readonly VisitorOwner $owners,
    ) {}

    public function process(SqidEvent $event, ?SqidClient $client = null): SqidEvent
    {
        if ($event->processed_at !== null) {
            return $event;
        }
        if ($event->isTestSample()) {
            return $this->done($event, SqidEvent::TEST_SAMPLE);
        }
        if ($event->sandbox) {
            return $this->done($event, SqidEvent::SANDBOX, 'Sandbox deliveries are kept but not used for mail.');
        }

        $record = new VisitorRecord((array) ($event->payload['data'] ?? []));
        $event->visitor_id = $record->visitorId();
        $address = $record->address();
        $phone = $record->mobilePhone();

        if ($address === null) {
            if ($event->visitor_id === null) {
                return $this->done($event, SqidEvent::NO_VISITOR_ID, 'No home address in the delivery, and no SQID visitor id to look one up.');
            }
            if ($client === null) {
                return $this->done($event, SqidEvent::NO_ADDRESS, 'No home address in the delivery. SQID_SDK_KEY is not set, so it was not looked up.');
            }
            try {
                $identity = $client->identity($event->visitor_id);
            } catch (RuntimeException $e) {
                return $this->done($event, SqidEvent::LOOKUP_FAILED, $e->getMessage());
            }
            if ($identity === null) {
                return $this->done($event, SqidEvent::NO_ADDRESS, 'SQID has no record for this visitor.');
            }
            $event->identity = $identity;
            $looked = new VisitorRecord($identity);
            $address = $looked->address();
            $phone ??= $looked->mobilePhone();
        }

        $event->mobile_phone = $phone;
        if ($address === null) {
            return $this->done($event, SqidEvent::NO_ADDRESS, 'SQID found no home address for this visitor.');
        }

        return $this->fromAddress($event, $address);
    }

    /** Outcomes "Look up again" can redo: SQID gave no address, or the lookup failed or never ran. */
    public const LOOK_AGAIN = [SqidEvent::NO_ADDRESS, SqidEvent::LOOKUP_FAILED];

    /**
     * "Look up again" (owner decision 2026-12-17): a live visitor is checked
     * once, when the delivery arrives, so one that came in before SQID_SDK_KEY
     * was set keeps "not looked up". This forgets that result and runs the
     * whole check again now (one identity lookup when SQID_SDK_KEY is set).
     * Any other visitor is returned unchanged.
     */
    public function lookUpAgain(SqidEvent $event, ?SqidClient $client): SqidEvent
    {
        if ($event->isTestSample() || $event->sandbox || $event->visitor_id === null || ! in_array($event->outcome, self::LOOK_AGAIN, true)) {
            return $event;
        }
        $event->forceFill([
            'identity' => null, 'street_address' => null, 'state' => null, 'postal_code' => null, 'mobile_phone' => null,
            'parcel_id' => null, 'target_area_id' => null, 'outcome' => null, 'outcome_note' => null, 'processed_at' => null,
        ]);

        return $this->process($event, $client);
    }

    /**
     * A home address Tracerfy found from the visitor's email ("Find home"):
     * matched and listed the same way, but only for a live visitor SQID gave
     * no usable address for. Any other visitor is returned unchanged.
     *
     * @param  array{street: string, state: ?string, zip: ?string}  $address
     */
    public function useFoundAddress(SqidEvent $event, array $address): SqidEvent
    {
        if ($event->isTestSample() || $event->sandbox || ! in_array($event->outcome, SqidEvent::NO_USABLE_ADDRESS, true)) {
            return $event;
        }
        $event->forceFill(['parcel_id' => null, 'target_area_id' => null]);
        $this->notePrefix = 'From Tracerfy: ';
        try {
            return $this->fromAddress($event, $address);
        } finally {
            $this->notePrefix = '';
        }
    }

    /** @param  array{street: string, state: ?string, zip: ?string}  $address */
    private function fromAddress(SqidEvent $event, array $address): SqidEvent
    {
        $event->street_address = substr($address['street'], 0, 255);
        $event->state = $address['state'];
        $event->postal_code = $address['zip'];

        $match = $this->matcher->matchAddress($address['street'], $address['state'], $address['zip']);
        if ($match['parcel_id'] === null) {
            return $this->done($event, SqidEvent::NO_HOME, JobyJob::UNMATCHED_REASONS[$match['reason']] ?? $match['reason']);
        }
        $event->parcel_id = $match['parcel_id'];

        $job = JobyJob::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('parcel_id', $event->parcel_id)->first();
        if ($job !== null) {
            return $this->done($event, SqidEvent::JOBY_CUSTOMER, "Joby job #{$job->lead_number} is at this home.");
        }

        // A repeat visit from a home that already moved into its look-alike area.
        $earlier = SqidEvent::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('parcel_id', $event->parcel_id)
            ->whereKeyNot($event->id)->whereNotNull('lookalike_area_id')->latest('created_at')->first();
        $lookalike = $earlier === null ? null : TargetArea::withoutGlobalScopes()->whereNull('deleted_at')->find($earlier->lookalike_area_id);
        if ($lookalike !== null) {
            $event->target_area_id = $lookalike->id;
            $this->done($event, SqidEvent::ALREADY_LISTED, $lookalike->name);
            $this->owners->save($event);

            return $event;
        }

        $tenant = Tenant::query()->findOrFail($event->tenant_id);
        $brand = $this->brand($tenant);
        if ($brand === null) {
            return $this->done($event, SqidEvent::NO_BRAND, 'No brand for website visitors: set SQID_BRAND or the company\'s Joby default brand.');
        }

        $status = $this->eligibility->check($tenant->id, $brand->id, [$event->parcel_id], AreaRules::forTenant($tenant)->frequencyCapDays())[$event->parcel_id];
        if ($status['status'] !== Eligibility::ELIGIBLE) {
            return $this->done($event, SqidEvent::NOT_MAILABLE, $status['detail'] ?? $status['status']);
        }

        $parcel = Parcel::query()->findOrFail($event->parcel_id);
        if ($this->resolver->seed($parcel) === null) {
            return $this->done($event, SqidEvent::NO_HOME, 'The home has no location in the county data.');
        }
        [$area, $added] = $this->addToArea($tenant, $brand, $parcel);
        $event->target_area_id = $area->id;

        $this->done($event, $added ? SqidEvent::ADDED : SqidEvent::ALREADY_LISTED, $area->name);
        // The visitor's name, emails and phone go on the home's owner record (VisitorOwner).
        $this->owners->save($event);
        if ($added) {
            // Its look-alike neighbors get an area of their own (VisitorLookalikes).
            CreateVisitorLookalikeArea::dispatch($event->id)->afterCommit();
        }

        return $event;
    }

    /** SQID_BRAND, else the company's Joby default brand, else its only active brand. */
    private function brand(Tenant $tenant): ?Brand
    {
        $brands = Brand::withoutGlobalScopes()->where('tenant_id', $tenant->id)->active();
        $slug = (string) config('piu.sqid.brand');
        if ($slug !== '') {
            return (clone $brands)->where('slug', $slug)->first();
        }
        if ($tenant->joby_default_brand_id !== null) {
            $default = (clone $brands)->whereKey($tenant->joby_default_brand_id)->first();
            if ($default !== null) {
                return $default;
            }
        }
        $all = $brands->limit(2)->get();

        return $all->count() === 1 ? $all->first() : null;
    }

    /**
     * The open (Pending approval) website-visitors area for this county, brand
     * and month, made when there is none; then the home is added once.
     *
     * @return array{TargetArea, bool}
     */
    private function addToArea(Tenant $tenant, Brand $brand, Parcel $parcel): array
    {
        return DB::transaction(function () use ($tenant, $brand, $parcel) {
            // One delivery at a time per company, so a month's area is made once.
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first();

            $county = NameGenerator::countyKey((string) $parcel->county);
            $area = TargetArea::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)->where('brand_id', $brand->id)
                ->whereNull('deleted_at')->where('seed_type', SeedType::WebsiteVisitor)->where('status', TargetAreaStatus::PendingApproval)
                ->where('county', $county)->where('yymm', NameGenerator::yymm())
                ->orderByDesc('seq')->first();
            $area ??= $this->newArea($tenant, $brand, $parcel);

            $member = TargetAreaParcel::firstOrNew(['target_area_id' => $area->id, 'parcel_id' => $parcel->id], ['source' => TargetAreaParcel::SOURCE_MANUAL, 'included' => true]);
            $added = ! $member->exists;
            if ($added) {
                $member->save();
            }

            return [$area, $added];
        });
    }

    private function newArea(Tenant $tenant, Brand $brand, Parcel $parcel): TargetArea
    {
        $seed = $this->resolver->seed($parcel);
        if ($seed === null) {
            throw new RuntimeException('The home has no location.');
        }
        $name = $this->names->next($tenant->id, self::SUBDIVISION, null, (string) $parcel->county);

        $area = TargetArea::withoutGlobalScopes()->create($name + [
            'tenant_id' => $tenant->id,
            'brand_id' => $brand->id,
            'created_by' => AutoTargetAreas::autoUser($tenant)->id,
            'subdivision' => self::SUBDIVISION,
            'status' => TargetAreaStatus::PendingApproval,
            'submitted_at' => now(),
            'seed_type' => SeedType::WebsiteVisitor,
            'seed_address' => $parcel->site_address,
            'seed_parcel_id' => $parcel->id,
            'seed_point' => DB::raw(sprintf('ST_SetSRID(ST_MakePoint(%.8F, %.8F), 4326)', $seed->lng, $seed->lat)),
            'criteria' => AreaRules::forTenant($tenant)->criteria()->toArray(),
            'frequency_cap_days' => AreaRules::forTenant($tenant)->frequencyCapDays(),
            'notes' => 'Homes of website visitors SQID identified this month. Made automatically; nothing is mailed until it is approved and a mailing is scheduled.',
        ]);
        Approval::log($area, null, TargetAreaEvent::Submitted, 'Made automatically: website visitors (SQID).');

        return $area;
    }

    private function done(SqidEvent $event, string $outcome, ?string $note = null): SqidEvent
    {
        $event->forceFill([
            'outcome' => $outcome,
            'outcome_note' => $note === null ? null : mb_substr($this->notePrefix.$note, 0, 300),
            'processed_at' => now(),
        ])->save();

        return $event;
    }
}
