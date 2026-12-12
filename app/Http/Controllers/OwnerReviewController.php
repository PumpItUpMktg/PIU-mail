<?php

namespace App\Http\Controllers;

use App\Models\HomeOwner;
use App\Models\Parcel;
use App\Models\TargetArea;
use App\Owners\TracerfyCsv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Review owner names for one Target Area after a trace or an upload. Only
 * approved names go on postcards and into Joby; the rest mail as "Current
 * Resident" (owner decision 2026-12-12).
 */
class OwnerReviewController extends Controller
{
    public function show(Request $request, TracerfyCsv $csv, string $id): Response
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('view', $area);

        $rows = $csv->rows($area);
        $ids = array_column($rows, 'piu_parcel_id');
        $parcels = Parcel::query()->whereIn('id', $ids)->get(['id', 'site_address', 'site_zip'])->keyBy('id');
        $owners = HomeOwner::query()->whereIn('parcel_id', $ids)->get()->keyBy('parcel_id');

        $homes = collect($rows)->map(function (array $r) use ($parcels, $owners) {
            $o = $owners[$r['piu_parcel_id']] ?? null;
            $p = $parcels[$r['piu_parcel_id']] ?? null;

            return [
                'parcel_id' => $r['piu_parcel_id'],
                'address' => $r['address'],
                'city' => $r['city'],
                'name' => $o?->fullName(),
                'owner_occupied' => $o !== null && $p !== null ? $o->livesAt($p) : null,
                'mail_address' => $o === null ? null : trim(implode(', ', array_filter([$o->mail_address, $o->mail_city, trim($o->mail_state.' '.$o->mail_zip)]))),
                'phones' => count((array) $o?->phones),
                'emails' => count((array) $o?->emails),
                'status' => $o === null || $o->fullName() === null ? 'not_found' : $o->review_status,
                'traced_at' => $o?->traced_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
            ];
        })->values();

        return Inertia::render('TargetAreas/Owners', [
            'area' => ['id' => $area->id, 'name' => $area->name],
            'homes' => $homes,
            'canReview' => $request->user()->can('mail', $area),
        ]);
    }

    /**
     * Save the review: every named home in the area is approved if ticked and
     * set aside if not. Homes outside this area are never touched.
     */
    public function update(Request $request, TracerfyCsv $csv, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('mail', $area);
        $data = $request->validate(['approved' => ['present', 'array'], 'approved.*' => ['string']]);

        $ids = array_column($csv->rows($area), 'piu_parcel_id');
        $approved = array_values(array_intersect($ids, $data['approved']));
        $stamp = ['reviewed_at' => now(), 'reviewed_by' => $request->user()->id];

        $yes = HomeOwner::query()->whereIn('parcel_id', $approved)->update(['review_status' => HomeOwner::APPROVED] + $stamp);
        $no = HomeOwner::query()->whereIn('parcel_id', array_diff($ids, $approved))
            ->where('review_status', '!=', HomeOwner::REJECTED)->update(['review_status' => HomeOwner::REJECTED] + $stamp);

        return redirect()->route('target-areas.show', $area->id)
            ->with('success', "Owner names approved for {$yes} homes".($no > 0 ? ", {$no} set aside (they mail as Current Resident)" : '').'.');
    }
}
