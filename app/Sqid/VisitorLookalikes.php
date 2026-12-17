<?php

namespace App\Sqid;

use App\Enums\SeedType;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Jobs\PrepareAutoTargetArea;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\TargetAreas\Approval;
use App\TargetAreas\AreaRules;
use App\TargetAreas\AutoTargetAreas;
use App\TargetAreas\LookalikeFinder;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Look-alike neighbors of a website visitor's home (owner decision
 * 2026-12-17): when a visitor's home is added to the month's visitors area,
 * a Target Area of its own gets the best look-alike homes that can be mailed,
 * found the way a Joby job's are, using the company's target area rules
 * (admin > Tenants > Target area rules). The area waits in Pending approval.
 *
 * Owner decision 2026-12-17 ("Build it", second PR): the visitor's own home
 * moves out of the month's visitors area into its look-alike area, so the
 * visitor and their neighbors are one mailing; the area page shows where it
 * came from; and Tracerfy, ZeroBounce and phone checks run by themselves only
 * where the rules turn them on (off unless the company turns them on).
 * Nothing is mailed by itself.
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

        $rules = AreaRules::forTenant($tenant);
        $count = $rules->homesPerArea();
        $radius = $rules->radiusM();
        $criteria = ['max_homes' => $rules->searchHomes()];

        // Nothing to mail nearby: say so rather than make an empty area.
        $found = $this->finder->find($seed, $rules->criteria($criteria))->pluck('parcelId')->all();
        $status = $found === [] ? [] : $this->eligibility->check($tenant->id, $brand->id, $found, $rules->frequencyCapDays());
        if (collect($status)->where('status', Eligibility::ELIGIBLE)->isEmpty()) {
            return $this->note($event, "No look-alike homes that can be mailed within {$radius} m.");
        }

        return DB::transaction(function () use ($event, $tenant, $brand, $seed, $rules, $criteria, $count, $radius) {
            // Two presses or runs for one visitor: the second finds the area and stops.
            $locked = SqidEvent::withoutGlobalScopes()->whereKey($event->id)->lockForUpdate()->first();
            if ($locked === null || $locked->lookalike_area_id !== null) {
                return null;
            }
            $checks = $rules->visitorChecks();
            $byHand = array_keys(array_filter($checks, fn (bool $on) => ! $on));
            $note = "Look-alike neighbors of a website visitor's home ({$seed->address()}): up to {$count} within {$radius} m, plus the visitor's own home. "
                .'Made automatically; nothing is mailed until it is approved and a mailing is scheduled.'
                .($byHand === [] ? '' : ' '.self::byHand($byHand));
            $area = $this->builder->create(AutoTargetAreas::autoUser($tenant), $brand, $seed, null, $criteria, $note, SeedType::VisitorNeighbors);
            $kept = $this->auto->keepBest($area, $count);
            $this->moveHome($locked, $area);

            $area->forceFill([
                'status' => TargetAreaStatus::PendingApproval,
                'submitted_at' => now(),
                'auto_steps' => [
                    'source' => 'website_visitor',
                    'visited_at' => ($locked->received_at ?? $locked->created_at)?->toIso8601String(),
                    'home' => $seed->address(),
                    'town' => $seed->parcel->municipality ?? null,
                    'homes' => $kept,
                    'made_at' => now()->toIso8601String(),
                    'checks' => $checks,
                ],
            ])->save();
            Approval::log($area, null, TargetAreaEvent::Submitted, "Made automatically: look-alikes of a website visitor's home, {$kept} homes plus the visitor's.");
            $locked->forceFill(['lookalike_area_id' => $area->id, 'lookalike_note' => null])->save();

            // Records each check as run or turned off, like a Joby job's area.
            PrepareAutoTargetArea::dispatch($area->id)->afterCommit();

            return $area;
        });
    }

    /**
     * The visitor's own home leaves the month's visitors area and joins its
     * look-alike area. A visitors area left with no homes is removed, since it
     * was made only to hold them and is never mailed while Pending approval.
     */
    private function moveHome(SqidEvent $event, TargetArea $area): void
    {
        $monthly = TargetArea::withoutGlobalScopes()->find($event->target_area_id);
        if ($monthly !== null && $monthly->seed_type === SeedType::WebsiteVisitor && $monthly->status === TargetAreaStatus::PendingApproval) {
            TargetAreaParcel::query()->where('target_area_id', $monthly->id)->where('parcel_id', $event->parcel_id)->delete();
            if (! TargetAreaParcel::query()->where('target_area_id', $monthly->id)->exists()) {
                $monthly->delete();
            }
        }

        $member = TargetAreaParcel::firstOrNew(['target_area_id' => $area->id, 'parcel_id' => $event->parcel_id], ['source' => TargetAreaParcel::SOURCE_MANUAL]);
        $member->included = true;
        $member->save();

        // Every delivery for this home now points at the look-alike area.
        SqidEvent::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('parcel_id', $event->parcel_id)
            ->where('target_area_id', $event->target_area_id)->update(['target_area_id' => $area->id]);
        $event->target_area_id = $area->id;
    }

    /** @param  list<string>  $checks */
    private static function byHand(array $checks): string
    {
        $words = ['trace' => 'trace owners', 'emails' => 'check emails', 'phones' => 'check phones'];
        $list = array_map(fn (string $c) => $words[$c], $checks);
        $last = array_pop($list);

        return ucfirst(($list === [] ? $last : implode(', ', $list).' and '.$last)).' by hand.';
    }

    private function note(SqidEvent $event, string $note): null
    {
        $event->forceFill(['lookalike_note' => mb_substr($note, 0, 300)])->save();

        return null;
    }
}
