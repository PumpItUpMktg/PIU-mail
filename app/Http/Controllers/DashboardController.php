<?php

namespace App\Http\Controllers;

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Models\JobyJob;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\TargetArea;
use App\Models\TargetAreaLog;
use App\Models\User;
use App\Support\ServiceArea;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page everyone lands on after signing in (owner decision 2026-12-02).
 * Office: what needs approving, what's mailing, what postcards brought in.
 * Tech: their jobs ready to target and their own Target Areas.
 * Tenant-scoped through the models (super admins see every company).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        // Old "Create Target Area" links were /?joby=… (the map used to live at /).
        if ($request->filled('joby')) {
            return redirect('/new?joby='.urlencode((string) $request->query('joby')));
        }
        $user = $request->user();
        $isTech = $user->role === Role::Tech;
        $tz = (string) config('piu.timezone');
        $date = fn ($d) => $d?->setTimezone($tz)->format('M j');

        $areas = TargetArea::query()->with('brand:id,name', 'creator:id,name')
            ->withCount(['members as homes' => fn ($q) => $q->where('included', true)])
            ->when($isTech, fn ($q) => $q->where('created_by', $user->id));
        $areaRow = fn (TargetArea $a) => [
            'id' => $a->id, 'name' => $a->name, 'status' => $a->status->value, 'brand' => $a->brand?->name,
            'creator' => $a->creator?->name, 'homes' => $a->homes, 'when' => $date($a->submitted_at ?? $a->updated_at),
        ];

        $jobs = JobyJob::query()->visibleTo($user)
            ->where('status', config('piu.joby.done_status'))->whereIn('state', ServiceArea::states())
            ->whereNotNull('parcel_id')->whereNull('target_area_id')->whereNull('dismissed_at');

        $since = now()->subDays(90);
        $fromPostcards = JobyJob::query()->visibleTo($user)->whereNotNull('attribution')->where('joby_created_at', '>=', $since);

        return Inertia::render('Dashboard', [
            'isTech' => $isTech,
            'firstName' => strtok((string) $user->name, ' ') ?: $user->name,
            'stats' => [
                'pending' => (clone $areas)->where('status', TargetAreaStatus::PendingApproval)->count(),
                'drafts' => (clone $areas)->where('status', TargetAreaStatus::Draft)->count(),
                'jobs' => (clone $jobs)->count(),
                'upcoming' => $isTech ? null : Mailing::query()->whereIn('status', [MailingStatus::Scheduled, MailingStatus::Sending])->count(),
                'postcards30' => $isTech ? null : MailingRecipient::query()->where('status', MailingRecipient::SUBMITTED)->where('mail_date', '>=', now()->subDays(30)->toDateString())->count(),
                'leads90' => (clone $fromPostcards)->count(),
                'revenue90' => round((float) (clone $fromPostcards)->sum('revenue'), 2),
            ],
            // Office: waiting for approval. Tech: their own drafts and pending areas.
            'areas' => (clone $areas)
                ->whereIn('status', $isTech ? [TargetAreaStatus::Draft, TargetAreaStatus::PendingApproval] : [TargetAreaStatus::PendingApproval])
                ->orderByDesc('updated_at')->limit(8)->get()->map($areaRow),
            'sentBack' => $isTech ? $this->sentBack($user) : [],
            'jobs' => (clone $jobs)->orderByDesc('done_at')->limit(5)->get()->map(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'job_type' => $j->job_type, 'tech' => $j->tech_first_name, 'matched' => $j->parcel_id !== null, 'done' => $date($j->done_at),
            ]),
            'mailings' => $isTech ? [] : Mailing::query()->withCount('recipients')
                ->whereIn('status', [MailingStatus::Scheduled, MailingStatus::Sending])
                ->orderBy('mail_date')->limit(6)->get()
                ->map(fn (Mailing $m) => ['id' => $m->id, 'name' => $m->name, 'status' => $m->status->value, 'homes' => $m->recipients_count, 'date' => $m->mail_date?->format('M j')]),
        ]);
    }

    /**
     * The tech's drafts that Office sent back, with the reason.
     *
     * @return list<array{id: string, name: string, reason: ?string}>
     */
    private function sentBack(User $user): array
    {
        return TargetArea::query()->where('created_by', $user->id)->where('status', TargetAreaStatus::Draft)->get()
            ->map(function (TargetArea $a) {
                $last = TargetAreaLog::query()->where('target_area_id', $a->id)->latest('id')->first();

                return $last?->event === TargetAreaEvent::SentBack ? ['id' => $a->id, 'name' => $a->name, 'reason' => $last->note] : null;
            })->filter()->values()->all();
    }
}
