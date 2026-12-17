<?php

namespace App\Sqid;

use App\Enums\SeedType;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\TargetAreas\Approval;
use App\TargetAreas\AutoTargetAreas;
use App\TargetAreas\LookalikeCriteria;
use App\TargetAreas\LookalikeFinder;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Look-alike neighbors of a website visitor's home (owner decision
 * 2026-12-17): when a visitor's home is added to the month's visitors area,
 * a Target Area of its own gets the best look-alike homes that can be mailed,
 * found the way a Joby job's are. How many (25, 50 or 100) and how far come
 * from admin > Tenants. The area waits in Pending approval. Tracerfy,
 * ZeroBounce and phone checks are left for Office; nothing is mailed by itself.
 */
final class VisitorLookalikes
{
    public function __construct(
        private readonly TargetAreaBuilder $builder,
        private readonly LookalikeFinder $finder,
        private readonly SeedResolver $resolver,
        private readonly Eligibility $eligibility,
        private readonly AutoTargetAreas $auto,
    ) {}

    /** Whether this visitor can get a look-alike area now. */
    public static function eligible(SqidEvent $event): bool
    {
        return ! $event->isTestSample() && ! $event->sandbox && $event->outcome === SqidEvent::ADDED
            && $event->parcel_id !== null && $event->target_area_id !== null && $event->lookalike_area_id === null;
    }

    public function create(string $eventId): ?TargetArea
    {
        $event = SqidEvent::withoutGlobalScopes()->find($eventId);
        if ($event === null || ! self::eligible($event)) {
            return null;
        }
        $tenant = Tenant::query()->findOrFail($event->tenant_id);
        $brandId = TargetArea::withoutGlobalScopes()->whereKey($event->target_area_id)->value('brand_id');
        $brand = $brandId ? Brand::withoutGlobalScopes()->active()->find($brandId) : null;
        $seed = $this->resolver->fromParcel($event->parcel_id);
        if ($brand === null || $seed === null) {
            return $this->note($event, $brand === null ? 'The visitors area\'s brand is not active.' : 'The home has no location.');
        }

        $count = $tenant->sqidLookalikes();
        $radius = $tenant->sqidRadiusM();
        $criteria = ['max_homes' => max((int) config('piu.auto_areas.search_homes'), $count * 4), 'radius_m' => $radius];

        // Nothing to mail nearby: say so rather than make an empty area.
        $found = $this->finder->find($seed, LookalikeCriteria::make($criteria))->pluck('parcelId')->all();
        $status = $found === [] ? [] : $this->eligibility->check($tenant->id, $brand->id, $found, (int) config('piu.frequency_cap.default_days', 90));
        if (collect($status)->where('status', Eligibility::ELIGIBLE)->isEmpty()) {
            return $this->note($event, "No look-alike homes that can be mailed within {$radius} m.");
        }

        return DB::transaction(function () use ($event, $tenant, $brand, $seed, $criteria, $count, $radius) {
            // Two presses or runs for one visitor: the second finds the area and stops.
            $locked = SqidEvent::withoutGlobalScopes()->whereKey($event->id)->lockForUpdate()->first();
            if ($locked === null || $locked->lookalike_area_id !== null) {
                return null;
            }
            $note = "Look-alike neighbors of a website visitor's home ({$seed->address()}): up to {$count} within {$radius} m. "
                .'Made automatically; nothing is mailed until it is approved and a mailing is scheduled. Trace owners and check emails and phones by hand.';
            $area = $this->builder->create(AutoTargetAreas::autoUser($tenant), $brand, $seed, null, $criteria, $note, SeedType::VisitorNeighbors);
            $kept = $this->auto->keepBest($area, $count);

            $area->forceFill(['status' => TargetAreaStatus::PendingApproval, 'submitted_at' => now()])->save();
            Approval::log($area, null, TargetAreaEvent::Submitted, "Made automatically: look-alikes of a website visitor's home, {$kept} homes.");
            $locked->forceFill(['lookalike_area_id' => $area->id, 'lookalike_note' => null])->save();

            return $area;
        });
    }

    private function note(SqidEvent $event, string $note): null
    {
        $event->forceFill(['lookalike_note' => mb_substr($note, 0, 300)])->save();

        return null;
    }
}
