<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\JobyJob;
use App\Models\Tenant;
use App\Support\ServiceArea;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Joby jobs inbox: finished jobs in our service area (NJ + eastern PA) ready to become Target Areas,
 * matched to a home (owner decision 2026-12-15: a job with no home stays out; it is listed with its reason
 * on the All jobs tab and in Administration),
 * and the leads that came from postcards. Tenant-scoped through JobyJob;
 * a tech sees only the jobs assigned to them (JobyJob::visibleTo).
 */
class JobyController extends Controller
{
    public function index(Request $request): Response
    {
        $tab = in_array($request->query('tab'), ['postcards', 'all'], true) ? $request->query('tab') : 'inbox';

        $inbox = JobyJob::query()->visibleTo($request->user())->with('brand:id,name')
            ->where('status', config('piu.joby.done_status'))->whereIn('state', ServiceArea::states())
            ->whereNotNull('parcel_id')->whereNull('target_area_id')->whereNull('dismissed_at')
            ->orderByDesc('done_at')->limit(200)->get()
            ->map(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'job_type' => $j->job_type, 'tech' => $j->tech_first_name, 'brand' => $j->brand?->name, 'done_at' => $j->done_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'matched' => $j->parcel_id !== null, 'name_check' => $j->name_check,
            ]);

        $postcards = JobyJob::query()->visibleTo($request->user())->with('mailing:id,name,estimated_cost')
            ->whereNotNull('attribution')->orderByDesc('joby_created_at')->limit(200)->get()
            ->map(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'job_type' => $j->job_type, 'tech' => $j->tech_first_name, 'status' => $j->status,
                'created_at' => $j->joby_created_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'mailing' => $j->mailing ? ['id' => $j->mailing->id, 'name' => $j->mailing->name] : null,
                'how' => $j->neighbor_lead ? 'Neighbor follow-up you added' : ($j->attribution === 'address' ? 'Mailed this home' : 'Ad source says postcard'),
                'invoiced' => $j->invoiced, 'revenue' => $j->revenue,
            ]);

        $tenant = $request->user()->tenant_id ? Tenant::find($request->user()->tenant_id) : null;

        return Inertia::render('Joby/Index', [
            'tab' => $tab,
            'all' => $tab === 'all' ? $this->all($request) : null,
            'filters' => ['q' => (string) $request->query('q', ''), 'status' => (string) $request->query('status', '')],
            'statuses' => JobyJob::query()->visibleTo($request->user())->whereNotNull('status')->distinct()->orderBy('status')->pluck('status'),
            'counts' => ['all' => JobyJob::query()->visibleTo($request->user())->count()],
            'techUnlinked' => $request->user()->role === Role::Tech && blank($request->user()->joby_field_worker_id),
            'inbox' => $inbox,
            'postcards' => $postcards,
            'totals' => ['leads' => $postcards->count(), 'revenue' => round((float) $postcards->sum('revenue'), 2)],
            'connected' => $tenant ? $tenant->jobyKey() !== null : null,
            'lastSync' => $tenant?->joby_last_sync_at?->diffForHumans(),
            'lastError' => $tenant?->joby_last_error,
        ]);
    }

    /** Every synced job, newest change first; search by address, job number or service type. */
    private function all(Request $request): LengthAwarePaginator
    {
        $q = trim((string) $request->query('q', ''));
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%';

        return JobyJob::query()->visibleTo($request->user())->with('brand:id,name', 'mailing:id,name')
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('address', 'ilike', $like)->orWhere('city', 'ilike', $like)
                ->orWhere('postal_code', 'ilike', $like)->orWhere('lead_number', 'ilike', $like)->orWhere('job_type', 'ilike', $like)))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->orderByDesc('joby_updated_at')
            ->paginate(50)->withQueryString()
            ->through(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'status' => $j->status, 'job_type' => $j->job_type, 'tech' => $j->tech_first_name, 'brand' => $j->brand?->name,
                'updated' => $j->joby_updated_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'in_area' => ServiceArea::covers($j->state), 'matched' => $j->parcel_id !== null, 'unmatched' => $j->unmatchedLabel(), 'name_check' => $j->name_check,
                'target_area_id' => $j->target_area_id, 'hidden' => $j->dismissed_at !== null,
                'mailing' => $j->mailing ? ['id' => $j->mailing->id, 'name' => $j->mailing->name] : null,
                'can_target' => $j->status === config('piu.joby.done_status') && ServiceArea::covers($j->state) && $j->parcel_id !== null && $j->target_area_id === null,
            ]);
    }

    public function unhide(Request $request, string $id): RedirectResponse
    {
        JobyJob::query()->visibleTo($request->user())->findOrFail($id)->update(['dismissed_at' => null]);

        return back()->with('success', 'Back in the inbox.');
    }

    public function dismiss(Request $request, string $id): RedirectResponse
    {
        $job = JobyJob::query()->visibleTo($request->user())->findOrFail($id);
        $job->update(['dismissed_at' => now()]);

        return back()->with('success', 'Hidden from the inbox.');
    }
}
