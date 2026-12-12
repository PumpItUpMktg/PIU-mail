<?php

namespace App\Http\Controllers;

use App\Enums\MailingStatus;
use App\Jobs\PushNeighborsToJoby;
use App\Lob\LobTracking;
use App\Mailing\MailingPlanner;
use App\Models\JobyJob;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\PostcardDesign;
use App\Models\TargetArea;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class MailingController extends Controller
{
    /** GET /target-areas/{id}/mailings/estimate?design_id=&mail_date= : the cost before confirming. */
    public function estimate(Request $request, MailingPlanner $planner, string $id): JsonResponse
    {
        [$area, $design, $date] = $this->inputs($request, $id);

        return response()->json($planner->estimate($area, $design, $date));
    }

    public function store(Request $request, MailingPlanner $planner, string $id): RedirectResponse
    {
        [$area, $design, $date] = $this->inputs($request, $id);

        try {
            $mailing = $planner->create($request->user(), $area, $design, $date);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['mailing' => $e->getMessage()]);
        }

        $when = $date->isToday() ? 'is being sent to Lob now' : 'goes to Lob on '.$date->format('M j, Y');

        return redirect()->route('mailings.show', $mailing->id)->with('success', "{$mailing->name} {$when}.");
    }

    public function show(Request $request, string $id): Response
    {
        $mailing = Mailing::with('design:id,name', 'brand:id,name')->findOrFail($id);
        $area = TargetArea::findOrFail($mailing->target_area_id);
        Gate::authorize('view', $area);

        $rows = DB::table('mailing_recipients as r')->join('parcels as p', 'p.id', '=', 'r.parcel_id')
            ->where('r.mailing_id', $mailing->id)->orderBy('p.site_address')
            ->get(['r.status', 'r.addressee', 'r.deliverability', 'r.postal_city', 'r.lob_postcard_id', 'r.expected_delivery_date', 'r.error', 'r.tracking_status', 'r.tracking_at', 'p.site_address', 'p.municipality', 'p.site_zip']);

        return Inertia::render('Mailings/Show', [
            'mailing' => [
                'id' => $mailing->id, 'name' => $mailing->name, 'status' => $mailing->status->value, 'test_mode' => $mailing->test_mode,
                'mail_date' => $mailing->mail_date?->format('M j, Y'), 'size' => $mailing->size?->value, 'design' => $mailing->design?->name,
                'brand' => $mailing->brand?->name, 'estimated_cost' => $mailing->estimated_cost,
                'area' => ['id' => $area->id, 'name' => $area->name],
                'can_cancel' => $request->user()->can('mail', $area) && $mailing->dispatched_at === null && $mailing->status->value === 'scheduled',
                // The page refreshes itself while Lob work is under way (or due now).
                'live' => $mailing->status === MailingStatus::Sending
                    || ($mailing->status === MailingStatus::Scheduled
                        && $mailing->mail_date?->toDateString() <= now(config('piu.timezone'))->toDateString()),
            ],
            'joby' => [
                'can_push' => $this->canPush($request, $mailing, $area),
                'started_at' => $mailing->joby_push_started_at?->setTimezone(config('piu.timezone'))->format('M j, Y g:i A'),
                'finished_at' => $mailing->joby_pushed_at?->setTimezone(config('piu.timezone'))->format('M j, Y g:i A'),
                'summary' => $mailing->joby_push_summary,
                'named' => $rows->whereNotNull('addressee')->where('addressee', '!=', 'Current Resident')->count(),
            ],
            'counts' => $rows->countBy('status'),
            'tracking' => $rows->whereNotNull('tracking_status')->countBy('tracking_status'),
            'results' => (function () use ($mailing) {
                $all = JobyJob::query()->where('mailing_id', $mailing->id)->get(['status', 'revenue', 'invoiced', 'neighbor_lead']);
                // Neighbors we added to Joby ourselves are follow-ups, not postcard responses.
                $jobs = $all->where('neighbor_lead', false);
                $followUps = $all->where('neighbor_lead', true);

                return ['leads' => $jobs->count(),
                    'follow_ups' => $followUps->count(), 'follow_up_revenue' => round((float) $followUps->sum('revenue'), 2), 'done' => $jobs->where('status', config('piu.joby.done_status'))->count(),
                    'invoiced' => round((float) $jobs->sum('invoiced'), 2), 'revenue' => round((float) $jobs->sum('revenue'), 2)];
            })(),
            'trackingLabels' => LobTracking::LABELS,
            'rows' => $rows,
        ]);
    }

    public function cancel(Request $request, MailingPlanner $planner, string $id): RedirectResponse
    {
        $mailing = Mailing::findOrFail($id);
        try {
            $planner->cancel($request->user(), $mailing);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['mailing' => $e->getMessage()]);
        }

        return back()->with('success', "Cancelled {$mailing->name}. Its homes can be mailed again.");
    }

    /**
     * POST /mailings/{id}/joby: Office adds this mailing's mailed neighbors to Joby
     * as leads. Runs once per mailing, in the background, never for test mode.
     */
    public function pushToJoby(Request $request, string $id): RedirectResponse
    {
        $mailing = Mailing::findOrFail($id);
        $area = TargetArea::findOrFail($mailing->target_area_id);
        Gate::authorize('mail', $area);
        if (! $this->canPush($request, $mailing, $area)) {
            return back()->withErrors(['joby' => $this->pushBlocker($mailing) ?? 'This mailing cannot be added to Joby.']);
        }

        // Claim the push atomically so a double press can't queue it twice.
        $claimed = Mailing::query()->whereKey($mailing->id)->whereNull('joby_push_started_at')->update(['joby_push_started_at' => now()]);
        if ($claimed === 0) {
            return back()->withErrors(['joby' => 'This mailing was already added to Joby.']);
        }
        PushNeighborsToJoby::dispatch($mailing->id);

        return back()->with('success', 'Adding the mailed neighbors to Joby as leads. This page shows the result when it finishes.');
    }

    private function canPush(Request $request, Mailing $mailing, TargetArea $area): bool
    {
        return $request->user()->can('mail', $area) && $this->pushBlocker($mailing) === null;
    }

    private function pushBlocker(Mailing $mailing): ?string
    {
        if ($mailing->test_mode) {
            return 'Test-mode mailings were never mailed, so their homes are not added to Joby.';
        }
        if ($mailing->joby_push_started_at !== null) {
            return 'This mailing was already added to Joby.';
        }
        if (! MailingRecipient::query()->where('mailing_id', $mailing->id)->where('status', MailingRecipient::SUBMITTED)->exists()) {
            return 'No postcards from this mailing have gone to Lob yet.';
        }
        if (Tenant::find($mailing->tenant_id)?->jobyKey() === null) {
            return 'Add a Joby key first.';
        }

        return null;
    }

    /** @return array{0: TargetArea, 1: PostcardDesign, 2: CarbonImmutable} */
    private function inputs(Request $request, string $areaId): array
    {
        $area = TargetArea::with('brand:id,name')->findOrFail($areaId);
        Gate::authorize('mail', $area);
        $data = $request->validate(['design_id' => ['required', 'string'], 'mail_date' => ['required', 'date_format:Y-m-d']]);
        $design = PostcardDesign::findOrFail($data['design_id']);

        return [$area, $design, CarbonImmutable::parse($data['mail_date'], config('piu.timezone'))->startOfDay()];
    }

    /** Mailings of one area for its detail page. */
    public static function forArea(TargetArea $area): array
    {
        $counts = MailingRecipient::query()->whereIn('mailing_id', Mailing::withoutGlobalScopes()->where('target_area_id', $area->id)->pluck('id'))
            ->selectRaw('mailing_id, status, count(*) AS n')->groupBy('mailing_id', 'status')->get()->groupBy('mailing_id');

        return Mailing::withoutGlobalScopes()->where('target_area_id', $area->id)->orderByDesc('sequence')->get()
            ->map(fn (Mailing $m) => [
                'id' => $m->id, 'name' => $m->name, 'status' => $m->status->value, 'test_mode' => $m->test_mode,
                'mail_date' => $m->mail_date?->format('M j, Y'), 'size' => $m->size?->value,
                'counts' => ($counts[$m->id] ?? collect())->pluck('n', 'status'),
            ])->values()->all();
    }
}
