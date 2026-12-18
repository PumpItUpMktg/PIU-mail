<?php

namespace App\Sqid;

use App\Enums\SeedType;
use App\Enums\TargetAreaStatus;
use App\Models\SqidEvent;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use Illuminate\Support\Facades\DB;

/**
 * One-time update for website visitors that came in before PR 47 and this
 * change (owner decision 2026-12-18, "Can we add for existing?" then "make
 * sure to include website visitors home and info for potential mailing"),
 * for every company:
 *
 * 1. Each matched live visitor's name, emails and phone go on the home's
 *    owner record (VisitorOwner), whatever its area's status.
 * 2. A look-alike area still Pending approval gets the visitor's own home
 *    (moved out of the month's visitors area, which is removed if left empty)
 *    and the "Made from a website visitor" panel. No owner check starts, so
 *    nothing is spent; each is marked to run by hand.
 *
 * Approved, scheduled and mailed areas keep their homes. Safe to run twice.
 */
final class VisitorBackfill
{
    public const BY_HAND = 'This area was made before owner checks could run by themselves; run it by hand if wanted.';

    public function __construct(
        private readonly VisitorOwner $owners,
        private readonly VisitorLookalikes $lookalikes,
    ) {}

    /** @return array{owners: int, areas: int} */
    public function run(): array
    {
        $stats = ['owners' => 0, 'areas' => 0];

        $matched = SqidEvent::withoutGlobalScopes()->where('sandbox', false)->whereNotNull('parcel_id')
            ->whereIn('outcome', [SqidEvent::ADDED, SqidEvent::ALREADY_LISTED])->orderBy('created_at')->get();
        foreach ($matched as $event) {
            if ($this->owners->save($event) !== null) {
                $stats['owners']++;
            }
        }

        $withArea = SqidEvent::withoutGlobalScopes()->where('sandbox', false)->whereNotNull('parcel_id')
            ->whereNotNull('lookalike_area_id')->orderBy('created_at')->get();
        foreach ($withArea as $event) {
            if ($this->area($event)) {
                $stats['areas']++;
            }
        }

        return $stats;
    }

    private function area(SqidEvent $event): bool
    {
        return DB::transaction(function () use ($event) {
            $area = TargetArea::withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->find($event->lookalike_area_id);
            if ($area === null || $area->seed_type !== SeedType::VisitorNeighbors || $area->status !== TargetAreaStatus::PendingApproval) {
                return false;
            }
            if (($area->auto_steps['source'] ?? null) === 'website_visitor') {
                return false; // made after PR 47, or already updated
            }

            $homes = TargetAreaParcel::query()->where('target_area_id', $area->id)->where('included', true)
                ->where('parcel_id', '!=', $event->parcel_id)->count();
            $this->lookalikes->moveHome($event, $area);

            $now = now()->toIso8601String();
            $skipped = ['state' => 'skipped', 'note' => self::BY_HAND, 'at' => $now];
            $parcel = $event->parcel;
            $area->forceFill([
                'auto_steps' => [
                    'source' => 'website_visitor',
                    'visited_at' => ($event->received_at ?? $event->created_at)?->toIso8601String(),
                    'home' => $parcel?->site_address ?? $area->seed_address,
                    'town' => $parcel->municipality ?? null,
                    'homes' => $homes,
                    'made_at' => $area->created_at?->toIso8601String() ?? $now,
                    'checks' => ['trace' => false, 'emails' => false, 'phones' => false],
                    'trace' => $skipped,
                    'emails' => $skipped,
                    'phones' => $skipped,
                ],
                'notes' => trim(($area->notes ?? '')." The visitor's own home was added to this area on ".now()->timezone((string) config('piu.timezone'))->format('M j, Y').'.'),
            ])->save();

            return true;
        });
    }
}
