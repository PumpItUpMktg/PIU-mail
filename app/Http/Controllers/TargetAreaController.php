<?php

namespace App\Http\Controllers;

use App\Enums\SeedType;
use App\Lob\LobClient;
use App\Mailing\Eligibility;
use App\Maps\GoogleMaps;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\Parcel;
use App\Models\PostcardDesign;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\TracerfyTrace;
use App\Owners\TracerfyClient;
use App\Owners\TracerfyCsv;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use App\TargetAreas\Approval;
use App\TargetAreas\AreaRules;
use App\TargetAreas\Lookalike;
use App\TargetAreas\LookalikeFinder;
use App\TargetAreas\NameGenerator;
use App\TargetAreas\ParcelFeatures;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TargetAreaController extends Controller
{
    public function __construct(private readonly Eligibility $eligibility) {}

    /** The map: pick a home, preview lookalikes, save a draft. */
    public function map(Request $request): Response
    {
        $user = $request->user();

        // Started from the Joby jobs inbox: the job's home is already picked.
        $job = $request->filled('joby') ? JobyJob::query()->visibleTo($request->user())->whereKey($request->query('joby'))->whereNull('target_area_id')->first() : null;
        $start = $job?->parcel_id ? ParcelFeatures::collection(ParcelFeatures::query()->whereKey($job->parcel_id)->get())['features'][0] ?? null : null;

        return Inertia::render('Map', [
            'start' => $start ? ['feature' => $start, 'joby_job_id' => $job->id, 'brand_id' => $job->brand_id,
                'label' => trim(($job->job_type ? $job->job_type.' · ' : '').'Joby #'.($job->lead_number ?? $job->joby_lead_id).($job->tech_first_name ? ' · tech '.$job->tech_first_name : ''))] : null,
            'brands' => $this->brands(),
            'defaults' => AreaRules::forTenant($user->tenant_id)->criteria()->toArray(),
            'canCreate' => $user->can('create', TargetArea::class),
            'basemaps' => app(GoogleMaps::class)->basemaps(),
            'addressAutocomplete' => app(GoogleMaps::class)->configured(),
            'center' => config('piu.map.center'),
        ]);
    }

    public function index(): Response
    {
        $areas = TargetArea::query()->with('brand:id,name', 'creator:id,name')->withCount(['members as homes' => fn ($q) => $q->where('included', true)])
            ->latest()->limit(200)->get()
            ->map(fn (TargetArea $a) => [
                'id' => $a->id, 'name' => $a->name, 'status' => $a->status->value, 'brand' => $a->brand?->name,
                'creator' => $a->creator?->name, 'homes' => $a->homes, 'created_at' => $a->created_at?->toDateString(),
            ]);

        return Inertia::render('TargetAreas/Index', ['areas' => $areas]);
    }

    /** GET /api/lookalikes?parcel_id=&brand_id=&subdivision=&radius_m=... : preview, writes nothing. */
    public function preview(Request $request, SeedResolver $resolver, LookalikeFinder $finder, NameGenerator $names): JsonResponse
    {
        $data = $request->validate($this->criteriaRules() + [
            'parcel_id' => ['required', 'string', 'exists:parcels,id'],
            'brand_id' => ['nullable', 'string'],
            'subdivision' => ['nullable', 'string', 'max:60'],
        ]);

        $seed = $resolver->fromParcel($data['parcel_id']);
        abort_if($seed === null, 422, 'That parcel has no location.');

        $brand = isset($data['brand_id']) ? Brand::find($data['brand_id']) : null;
        $rules = AreaRules::forTenant($brand?->tenant_id ?? $request->user()->tenant_id);
        $criteria = $rules->criteria($this->criteriaInput($data));
        $found = $finder->find($seed, $criteria);
        $parcels = ParcelFeatures::query()->whereIn('id', $found->pluck('parcelId'))->get();
        $extra = $found->mapWithKeys(fn (Lookalike $l) => [$l->parcelId => ['score' => $l->score, 'distance_m' => $l->distanceM, 'included' => true, 'source' => 'suggested']])->all();

        $eligibility = $brand ? $this->eligibility->check($brand->tenant_id, $brand->id, $found->pluck('parcelId')->all(), $rules->frequencyCapDays()) : collect();
        foreach ($eligibility as $parcelId => $e) {
            $extra[$parcelId]['eligibility'] = $e['status'];
            $extra[$parcelId]['eligibility_detail'] = $e['detail'];
        }
        $name = $brand ? $names->next($brand->tenant_id, $data['subdivision'] ?? null, $seed->address(), $seed->county())['name'] : null;

        return response()->json([
            'name' => $name,
            'criteria' => $criteria->toArray(),
            'seed' => ParcelFeatures::collection(ParcelFeatures::query()->whereKey($seed->parcel->id)->get())['features'][0] ?? null,
            'homes' => ParcelFeatures::collection($parcels, $extra),
            'blocked' => Eligibility::counts($eligibility),
        ]);
    }

    public function store(Request $request, SeedResolver $resolver, TargetAreaBuilder $builder): RedirectResponse
    {
        Gate::authorize('create', TargetArea::class);

        $data = $request->validate($this->criteriaRules() + [
            'brand_id' => ['required', 'string'],
            'parcel_id' => ['required', 'string', 'exists:parcels,id'],
            'subdivision' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'excluded' => ['array', 'max:5000'],
            'excluded.*' => ['string'],
            'added' => ['array', 'max:1000'],
            'added.*' => ['string'],
            'joby_job_id' => ['nullable', 'string'],
        ]);

        // Tenant-scoped: a Joby job of another company is simply not found.
        $job = filled($data['joby_job_id'] ?? null) ? JobyJob::query()->visibleTo($request->user())->find($data['joby_job_id']) : null;

        // Tenant-scoped lookup: another company's brand is simply not found.
        $brand = Brand::query()->active()->find($data['brand_id']);
        if ($brand === null) {
            return back()->withErrors(['brand_id' => 'Pick one of your brands.']);
        }

        $seed = $resolver->fromParcel($data['parcel_id']);
        abort_if($seed === null, 422, 'That parcel has no location.');

        $area = DB::transaction(function () use ($request, $builder, $brand, $seed, $data, $job) {
            $area = $builder->create(
                $request->user(), $brand, $seed, $data['subdivision'] ?? null, $this->criteriaInput($data), $data['notes'] ?? null,
                $job ? SeedType::Joby : SeedType::FieldFind, $job?->joby_lead_id,
            );
            $job?->update(['target_area_id' => $area->id]);

            if (! empty($data['excluded'])) {
                TargetAreaParcel::where('target_area_id', $area->id)->whereIn('parcel_id', $data['excluded'])->update(['included' => false]);
            }
            Parcel::query()->residential()->whereIn('id', $data['added'] ?? [])->get()->each(fn (Parcel $p) => $builder->addParcel($area, $p));

            return $area;
        });

        return redirect()->route('target-areas.show', $area->id)->with('success', "Saved {$area->name}.");
    }

    public function show(Request $request, string $id): Response
    {
        $area = TargetArea::with('brand:id,name', 'creator:id,name', 'approver:id,name', 'history.user:id,name')->findOrFail($id);
        Gate::authorize('view', $area);

        $members = TargetAreaParcel::where('target_area_id', $area->id)->get()->keyBy('parcel_id');
        $parcels = ParcelFeatures::query()->whereIn('id', $members->keys())->get();
        $eligibility = $this->eligibility->forArea($area);
        $extra = $members->map(fn (TargetAreaParcel $m) => [
            'score' => $m->score, 'distance_m' => $m->distance_m, 'included' => $m->included, 'source' => $m->source,
            'eligibility' => $eligibility[$m->parcel_id]['status'] ?? null,
            'eligibility_detail' => $eligibility[$m->parcel_id]['detail'] ?? null,
        ])->all();
        $seed = DB::selectOne('SELECT ST_Y(seed_point) AS lat, ST_X(seed_point) AS lng FROM target_areas WHERE id = ?', [$area->id]);
        $user = $request->user();

        return Inertia::render('TargetAreas/Show', [
            'area' => [
                'id' => $area->id, 'name' => $area->name, 'subdivision' => $area->subdivision, 'status' => $area->status->value,
                'brand' => $area->brand?->name, 'creator' => $area->creator?->name, 'seed_address' => $area->seed_address,
                'seed_parcel_id' => $area->seed_parcel_id, 'criteria' => $area->criteria, 'notes' => $area->notes,
                'auto' => $area->auto_steps === null ? null : self::autoSummary((array) $area->auto_steps),
                'frequency_cap_days' => $area->frequencyCapDays(), 'created_at' => $area->created_at?->setTimezone(config('piu.timezone'))->format('M j, Y g:i A'),
                'lat' => (float) $seed->lat, 'lng' => (float) $seed->lng,
                'approver' => $area->approver?->name, 'approved_at' => $area->approved_at?->setTimezone(config('piu.timezone'))->format('M j, Y g:i A'),
            ],
            'check' => Eligibility::counts($eligibility) + ['as_of' => now(config('piu.timezone'))->toDateString()],
            'history' => $area->history->map(fn ($h) => [
                'event' => $h->event->label(), 'user' => $h->user?->name, 'note' => $h->note,
                'at' => $h->created_at?->setTimezone(config('piu.timezone'))->format('M j, Y g:i A'),
            ])->values(),
            'homes' => ParcelFeatures::collection($parcels, $extra),
            'seed' => $area->seed_parcel_id
                ? (ParcelFeatures::collection(ParcelFeatures::query()->whereKey($area->seed_parcel_id)->get())['features'][0] ?? null)
                : null,
            'can' => [
                'update' => $user->can('update', $area),
                'editSubdivision' => $user->can('editSubdivision', $area),
                'delete' => $user->can('delete', $area),
                'submit' => $user->can('submit', $area),
                'approve' => $user->can('approve', $area),
                'sendBack' => $user->can('sendBack', $area),
                'archive' => $user->can('archive', $area),
                'mail' => $user->can('mail', $area),
                'owners' => $user->can('owners', $area),
            ],
            'mailings' => MailingController::forArea($area),
            'owners' => $this->owners($area),
            'designs' => PostcardDesign::query()->where('brand_id', $area->brand_id)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'size'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'size' => $d->size->value])->values(),
            'lob' => ['configured' => app(LobClient::class)->configured(), 'test_mode' => app(LobClient::class)->testMode()],
            'basemaps' => app(GoogleMaps::class)->basemaps(),
            'addressAutocomplete' => app(GoogleMaps::class)->configured(),
        ]);
    }

    public function update(Request $request, TargetAreaBuilder $builder, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        $data = $request->validate([
            'subdivision' => ['sometimes', 'nullable', 'string', 'max:60'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if (array_key_exists('subdivision', $data)) {
            Gate::authorize('editSubdivision', $area);
            $builder->rename($area, $data['subdivision'], $request->user());
        }
        if (array_key_exists('notes', $data)) {
            Gate::authorize('update', $area);
            $area->update(['notes' => $data['notes']]);
        }

        return back()->with('success', "Saved {$area->fresh()->name}.");
    }

    /** POST /target-areas/{id}/homes {parcel_id, included} : include, exclude or add a home. */
    public function home(Request $request, TargetAreaBuilder $builder, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('update', $area);
        $data = $request->validate([
            'parcel_id' => ['required_without:parcel_ids', 'string'],
            'parcel_ids' => ['required_without:parcel_id', 'array', 'max:5000'],
            'parcel_ids.*' => ['string'],
            'included' => ['required', 'boolean'],
        ]);

        // "All / None" for a match group: only homes already in this area change.
        if (isset($data['parcel_ids'])) {
            TargetAreaParcel::where('target_area_id', $area->id)->whereIn('parcel_id', $data['parcel_ids'])->update(['included' => (bool) $data['included']]);

            return back();
        }

        $exists = TargetAreaParcel::where('target_area_id', $area->id)->where('parcel_id', $data['parcel_id'])->exists();
        if ($exists) {
            $builder->setIncluded($area, $data['parcel_id'], (bool) $data['included']);
        } elseif ($data['included']) {
            $builder->addParcel($area, Parcel::query()->residential()->findOrFail($data['parcel_id']));
        }

        return back();
    }

    /** POST /target-areas/{id}/{action}: submit | approve | send-back | archive */
    public function transition(Request $request, Approval $approval, string $id, string $action): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        $data = $request->validate(['note' => [$action === 'send-back' ? 'required' : 'nullable', 'string', 'max:2000']]);
        $user = $request->user();

        try {
            match ($action) {
                'submit' => $approval->submit($user, $area),
                'approve' => $approval->approve($user, $area, $data['note'] ?? null),
                'send-back' => $approval->sendBack($user, $area, (string) $data['note']),
                'archive' => $approval->archive($user, $area),
                default => abort(404),
            };
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        $done = ['submit' => 'Submitted for approval', 'approve' => 'Approved', 'send-back' => 'Sent back', 'archive' => 'Archived'][$action];

        return back()->with('success', "{$done}: {$area->name}.");
    }

    public function destroy(string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('delete', $area);
        $area->delete();

        return redirect()->route('target-areas.index')->with('success', "Deleted {$area->name}.");
    }

    /** CSV of the included homes: "Current Resident" + site address. Never names. */
    public function export(string $id): StreamedResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('view', $area);

        return response()->streamDownload(function () use ($area) {
            $out = fopen('php://output', 'w');
            $eligibility = $this->eligibility->forArea($area);
            fputcsv($out, ['addressee', 'address', 'municipality', 'zip', 'county', 'score', 'source', 'status', 'status_detail']);
            DB::table('target_area_parcels as m')->join('parcels as p', 'p.id', '=', 'm.parcel_id')
                ->where('m.target_area_id', $area->id)->where('m.included', true)
                ->orderBy('p.site_address')
                ->select('p.id', 'p.site_address', 'p.municipality', 'p.site_zip', 'p.county', 'm.score', 'm.source')
                ->get()
                ->each(fn ($r) => fputcsv($out, ['Current Resident', $r->site_address, $r->municipality, $r->site_zip, $r->county, $r->score, $r->source,
                    $eligibility[$r->id]['status'] ?? Eligibility::ELIGIBLE, $eligibility[$r->id]['detail'] ?? '']));
            fclose($out);
        }, $area->name.'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Tracerfy upload file: the homes to trace (address only), plus the Joby client's own home. */
    public function tracerfyDownload(TracerfyCsv $tracerfy, string $id): StreamedResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $rows = $tracerfy->rows($area);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, TracerfyCsv::HEADER, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($out, array_values($row), ',', '"', '');
            }
            fclose($out);
        }, $area->name.'-tracerfy.csv', ['Content-Type' => 'text/csv']);
    }

    /** Tracerfy's results file for this area: owner names, phones, emails, matched by piu_parcel_id. */
    public function tracerfyUpload(Request $request, TracerfyCsv $tracerfy, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $request->validate(['file' => ['required', 'file', 'max:5120']]);
        try {
            $s = $tracerfy->import($area, (string) file_get_contents($request->file('file')->getRealPath()));
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['tracerfy' => $e->getMessage()]);
        }

        $extra = array_filter([
            $s['no_name'] ? "{$s['no_name']} had no name" : null,
            $s['blocked'] ? "{$s['blocked']} skipped (Daniel's Law notice)" : null,
            $s['not_in_area'] ? "{$s['not_in_area']} not in this area" : null,
        ]);

        return back()->with('success', "Owner names saved for {$s['saved']} of {$s['rows']} homes".($extra ? ' ('.implode(', ', $extra).')' : '').'.'
            .($s['saved'] > 0 ? ' Review them before they go on postcards or into Joby.' : ''));
    }

    /** Tracerfy's credit balance, for the "Trace owners" confirm box. Reads only. */
    public function tracerfyBalance(string $id): JsonResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $key = Tenant::query()->find($area->tenant_id)?->tracerfyKey();
        if ($key === null) {
            return response()->json(['balance' => null, 'error' => 'No Tracerfy API key is saved for this company.']);
        }
        try {
            return response()->json(['balance' => (new TracerfyClient($key))->balance(), 'error' => null]);
        } catch (\Throwable $e) {
            return response()->json(['balance' => null, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** Office pressed Confirm on "Trace owners": queue the trace (SubmitTracerfyTrace spends the credits). */
    public function tracerfyTrace(Request $request, TracerfyTraces $traces, string $id): RedirectResponse
    {
        $area = TargetArea::findOrFail($id);
        Gate::authorize('owners', $area);
        $data = $request->validate(['homes' => ['required', 'integer', 'min:1']]);
        try {
            $trace = $traces->start($area, $request->user(), (int) $data['homes']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['trace' => $e->getMessage()]);
        }

        return back()->with('success', ($trace->practice ? 'Practice trace started' : "Sent {$trace->homes} homes to Tracerfy")
            .'. Results usually take a few minutes; this page updates when they are in.');
    }

    /** Owner names on file for this area's homes (from Tracerfy), for the Owner names panel. */
    private function owners(TargetArea $area): array
    {
        $rows = app(TracerfyCsv::class)->rows($area);
        $ids = array_column($rows, 'piu_parcel_id');
        $owners = HomeOwner::query()->whereIn('parcel_id', $ids)->get(['parcel_id', 'traced_at', 'phones', 'emails', 'dropped', 'review_status']);
        $plan = app(TracerfyTraces::class)->plan($area);
        $last = TracerfyTrace::query()->where('target_area_id', $area->id)->latest()->first();
        $tz = config('piu.timezone');

        return [
            'homes' => count($rows),
            'named' => $owners->count(),
            'approved' => $owners->where('review_status', HomeOwner::APPROVED)->count(),
            'pending' => $owners->where('review_status', HomeOwner::PENDING)->count(),
            'with_contact' => $owners->filter(fn (HomeOwner $o) => $o->keptPhones() !== [] || $o->keptEmails() !== [])->count(),
            'traced_at' => $owners->max('traced_at')?->setTimezone($tz)->format('M j, Y'),
            'code_cities' => count(array_filter($rows, fn ($r) => TracerfyCsv::cityIsCode($r['city']))),
            'trace' => [
                'homes' => $plan['homes'],
                'skipped_named' => $plan['skipped_named'],
                'code_cities' => $plan['code_cities'],
                'credits' => $plan['credits'],
                'trace_type' => $plan['trace_type'],
                'practice' => $plan['practice'],
                'has_key' => Tenant::query()->find($area->tenant_id)?->tracerfyKey() !== null,
                'busy' => TracerfyTrace::query()->whereIn('status', TracerfyTrace::ACTIVE)->exists(),
                'last' => $last === null ? null : [
                    'status' => $last->status,
                    'practice' => $last->practice,
                    'homes' => $last->homes,
                    'credits_estimate' => $last->credits_estimate,
                    'credits_deducted' => $last->credits_deducted,
                    'result' => $last->result,
                    'error' => $last->error,
                    'started_at' => $last->created_at->setTimezone($tz)->format('M j, g:i A'),
                ],
            ],
        ];
    }

    /** @return list<array{id: string, name: string}> */
    private function brands(): array
    {
        // Tenant-scoped (super admins see every company's brands, labelled).
        $bypass = app(CurrentTenant::class)->isBypassed();

        return Brand::query()->active()->with('tenant:id,name')->orderBy('name')->get()
            ->map(fn (Brand $b) => ['id' => $b->id, 'name' => $bypass ? "{$b->name} ({$b->tenant?->name})" : $b->name])
            ->values()->all();
    }

    /** @return array<string, list<string>> */
    private function criteriaRules(): array
    {
        return [
            'radius_m' => ['nullable', 'integer', 'between:50,5000'],
            'year_tolerance' => ['nullable', 'integer', 'between:1,50'],
            'acreage_tolerance' => ['nullable', 'numeric', 'between:0.01,2'],
            'value_tolerance' => ['nullable', 'numeric', 'between:0.01,2'],
            'min_score' => ['nullable', 'integer', 'between:0,100'],
            'max_homes' => ['nullable', 'integer', 'between:1,5000'],
            'owner_occupied_only' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function criteriaInput(array $data): array
    {
        return array_intersect_key($data, $this->criteriaRules());
    }

    /**
     * What an automatic area's setup did, in plain lines for the area page.
     *
     * @param  array<string, mixed>  $steps
     * @return array{source: string, visited: ?string, home: ?string, town: ?string, job: mixed, paid: float, homes: int, trace: string, emails: string, phones: string}
     */
    private static function autoSummary(array $steps): array
    {
        $line = function (?array $s, string $running, string $done): string {
            return match ($s['state'] ?? null) {
                null => 'Waiting to start.',
                'started' => $running,
                'done' => $done,
                'failed' => 'Did not finish: '.($s['note'] ?? 'unknown error').' Run it by hand.',
                default => str_contains((string) ($s['note'] ?? ''), 'by hand') ? 'Not run: '.$s['note'] : 'Not run: '.($s['note'] ?? '').' Run it by hand.',
            };
        };

        $visited = isset($steps['visited_at']) ? CarbonImmutable::parse($steps['visited_at'])->timezone((string) config('piu.timezone')) : null;

        return [
            'source' => ($steps['source'] ?? 'joby') === 'website_visitor' ? 'website_visitor' : 'joby',
            'visited' => $visited?->format('M j, Y'),
            'home' => isset($steps['home']) ? (string) $steps['home'] : null,
            'town' => isset($steps['town']) ? (string) $steps['town'] : null,
            'job' => $steps['job'] ?? null,
            'paid' => (float) ($steps['paid'] ?? 0),
            'homes' => (int) ($steps['homes'] ?? 0),
            'trace' => $line($steps['trace'] ?? null, 'Tracing '.($steps['trace']['homes'] ?? '').' homes with Tracerfy…', 'Done.'),
            'emails' => $line($steps['emails'] ?? null, 'Checking '.($steps['emails']['count'] ?? '').' emails with ZeroBounce (results on Review owner names).', 'Done.'),
            'phones' => $line($steps['phones'] ?? null, 'Checking '.($steps['phones']['count'] ?? '').' phones: Do Not Call, then line type (results on Review owner names).', 'Done.'),
        ];
    }
}
