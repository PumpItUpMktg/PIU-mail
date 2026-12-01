<?php

namespace App\Http\Controllers;

use App\Models\JobyJob;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Joby jobs inbox: finished New Jersey jobs ready to become Target Areas,
 * and the leads that came from postcards. Tenant-scoped through JobyJob.
 */
class JobyController extends Controller
{
    public function index(Request $request): Response
    {
        $tab = $request->query('tab') === 'postcards' ? 'postcards' : 'inbox';

        $inbox = JobyJob::query()->with('brand:id,name')
            ->where('status', config('piu.joby.done_status'))->where('state', 'NJ')
            ->whereNull('target_area_id')->whereNull('dismissed_at')
            ->orderByDesc('done_at')->limit(200)->get()
            ->map(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'job_type' => $j->job_type, 'brand' => $j->brand?->name, 'done_at' => $j->done_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'matched' => $j->parcel_id !== null,
            ]);

        $postcards = JobyJob::query()->with('mailing:id,name,estimated_cost')
            ->whereNotNull('attribution')->orderByDesc('joby_created_at')->limit(200)->get()
            ->map(fn (JobyJob $j) => [
                'id' => $j->id, 'number' => $j->lead_number ?? $j->joby_lead_id, 'address' => $j->oneLineAddress(),
                'job_type' => $j->job_type, 'status' => $j->status,
                'created_at' => $j->joby_created_at?->setTimezone(config('piu.timezone'))->format('M j, Y'),
                'mailing' => $j->mailing ? ['id' => $j->mailing->id, 'name' => $j->mailing->name] : null,
                'how' => $j->attribution === 'address' ? 'Mailed this home' : 'Ad source says postcard',
                'invoiced' => $j->invoiced, 'revenue' => $j->revenue,
            ]);

        $tenant = $request->user()->tenant_id ? Tenant::find($request->user()->tenant_id) : null;

        return Inertia::render('Joby/Index', [
            'tab' => $tab,
            'inbox' => $inbox,
            'postcards' => $postcards,
            'totals' => ['leads' => $postcards->count(), 'revenue' => round((float) $postcards->sum('revenue'), 2)],
            'connected' => $tenant ? $tenant->jobyKey() !== null : null,
            'lastSync' => $tenant?->joby_last_sync_at?->diffForHumans(),
            'lastError' => $tenant?->joby_last_error,
        ]);
    }

    public function dismiss(string $id): RedirectResponse
    {
        $job = JobyJob::findOrFail($id);
        $job->update(['dismissed_at' => now()]);

        return back()->with('success', 'Hidden from the inbox.');
    }
}
