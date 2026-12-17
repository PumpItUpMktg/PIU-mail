<?php

namespace App\Joby;

use App\Jobs\CreateAutoTargetArea;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\MailingRecipient;
use App\Models\Parcel;
use App\Models\Suppression;
use App\Models\Tenant;
use App\Owners\NameCheck;
use App\Support\ServiceArea;
use App\TargetAreas\AreaRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pulls one company's Joby leads that changed since the last run and:
 *
 *  - keeps them as JobyJob rows (no names / phones / emails: JobyClient drops them);
 *  - checks the client's name against the owner on file for the matched home
 *    (NameCheck; only the result is kept) and marks leads PIU-mail itself
 *    created for mailed neighbors (`neighbor_lead`);
 *  - matches jobs in our service area (NJ + eastern PA) to our parcel (the "Joby jobs" inbox seeds);
 *    a job with no home is tagged with the reason (JobParcelMatcher) and left out
 *    of the inbox and automatic Target Areas; a few are checked again each run;
 *  - attributes NEW leads to a postcard: the address matches a home the company
 *    mailed (any brand) within attribution_days before the lead was created,
 *    or the lead's ad/job source says "postcard";
 *  - keeps the invoiced / paid money of attributed jobs up to date;
 *  - checks the money of newly finished jobs and queues an automatic Target
 *    Area for each one paid over the company's AreaRules amount (CreateAutoTargetArea).
 *
 * The first run looks back attribution_days; later runs start from the newest
 * Joby updated_at seen (minus 10 minutes of overlap; upserts make that safe).
 */
final class JobySync
{
    private const OVERLAP_MINUTES = 10;

    /** Attributed jobs whose money is re-checked per run (oldest check first). */
    private const REVENUE_REFRESH_LIMIT = 100;

    public function __construct(private readonly JobParcelMatcher $matcher) {}

    /** @return array{seen: int, new: int, done: int, attributed: int, rematched?: int, auto_areas?: int} */
    public function sync(Tenant $tenant, ?JobyClient $client = null, bool $full = false): array
    {
        $key = $tenant->jobyKey();
        if ($key === null) {
            throw new \RuntimeException("{$tenant->name} has no Joby key.");
        }
        $client ??= new JobyClient($key);
        $days = (int) config('piu.joby.attribution_days', 180);
        $since = $tenant->joby_synced_until && ! $full
            ? CarbonImmutable::parse($tenant->joby_synced_until)->subMinutes(self::OVERLAP_MINUTES)
            : CarbonImmutable::now()->subDays($days);

        $stats = ['seen' => 0, 'new' => 0, 'done' => 0, 'attributed' => 0];
        $highWater = $tenant->joby_synced_until ? CarbonImmutable::parse($tenant->joby_synced_until) : null;

        try {
            foreach ($client->leadsUpdatedSince($since) as $lead) {
                $stats['seen']++;
                $job = $this->upsert($tenant, $lead, $stats);
                if ($job->wasRecentlyCreated || $job->attributed_at === null) {
                    if ($this->attribute($job, $days)) {
                        $stats['attributed']++;
                    }
                }
                if ($job->attribution !== null) {
                    $this->refreshMoney($job, $client);
                }
                $updated = $job->joby_updated_at ? CarbonImmutable::parse($job->joby_updated_at) : null;
                if ($updated && (! $highWater || $updated->gt($highWater))) {
                    $highWater = $updated;
                }
            }

            JobyJob::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNotNull('attribution')
                ->where('updated_at', '<', now()->subDay())->orderBy('updated_at')->limit(self::REVENUE_REFRESH_LIMIT)
                ->get()->each(fn (JobyJob $j) => $this->refreshMoney($j, $client));

            $stats['rematched'] = $this->recheckUnmatched($tenant);
            $stats['auto_areas'] = $this->queueAutoAreas($tenant, $client);

            $tenant->forceFill(['joby_synced_until' => $highWater ?? now(), 'joby_last_sync_at' => now(), 'joby_last_error' => null])->save();
        } catch (Throwable $e) {
            // Keep what was saved; the next run starts from the old high-water mark.
            $tenant->forceFill(['joby_last_sync_at' => now(), 'joby_last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            throw $e;
        }

        return $stats;
    }

    /**
     * @param  array<string, mixed>  $lead  already reduced to JobyClient::LEAD_FIELDS (+ `_client_name`, used in memory only)
     * @param  array<string, int>  $stats
     */
    private function upsert(Tenant $tenant, array $lead, array &$stats): JobyJob
    {
        $job = JobyJob::withoutGlobalScopes()->firstOrNew(['tenant_id' => $tenant->id, 'joby_lead_id' => (string) $lead['id']]);
        $addressChanged = $job->address !== ($lead['address'] ?? null) || $job->postal_code !== ($lead['postal_code'] ?? null);
        $isDone = ($lead['status'] ?? null) === config('piu.joby.done_status');

        $job->fill([
            'lead_number' => $lead['lead_number'] ?? null,
            'status' => $lead['status'] ?? null,
            'job_type' => $lead['job_type'] ?? null,
            'tech_first_name' => $lead['tech_first_name'] ?? null,
            'field_workers' => $lead['field_workers'] ?? [],
            'ad_source' => $lead['ad_source'] ?? null,
            'job_source' => $lead['job_source'] ?? null,
            'address' => $lead['address'] ?? null,
            'unit' => $lead['unit'] ?? null,
            'city' => $lead['city'] ?? null,
            'state' => self::state($lead['state'] ?? null),
            'postal_code' => isset($lead['postal_code']) ? substr(trim((string) $lead['postal_code']), 0, 10) : null,
            'lead_at' => self::time($lead['lead_datetime'] ?? null),
            'joby_created_at' => self::time($lead['created_at'] ?? null),
            'joby_updated_at' => self::time($lead['updated_at'] ?? null),
            'status_changed_at' => self::time($lead['status_changed_at'] ?? null),
        ]);
        $job->address_key = Suppression::keyFor($job->address, $job->postal_code);
        $job->brand_id = $this->brandFor($tenant, $job->job_type);

        if ($addressChanged || $job->parcel_id === null) {
            $match = $this->matcher->match($job);
            $job->parcel_id = $match['parcel_id'];
            $job->unmatched_reason = $match['reason'];
            $job->match_checked_at = now();
        }
        $name = $lead['_client_name'] ?? null;
        if (is_array($name)) {
            $job->name_check = $job->parcel_id === null ? null : NameCheck::compare($name['first'] ?? null, $name['last'] ?? null,
                HomeOwner::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('parcel_id', $job->parcel_id)->first());
            $job->name_checked_at = now();
        }
        if (! $job->neighbor_lead) {
            $job->neighbor_lead = HomeOwner::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('joby_lead_id', (string) $lead['id'])->exists();
        }
        if ($isDone && $job->done_at === null) {
            $job->done_at = $job->status_changed_at ?? now();
            $stats['done']++;
        }
        if (! $job->exists) {
            $stats['new']++;
        }
        $job->save();

        return $job;
    }

    /** Owner decision 2026-12-01: every service type goes to the default brand unless mapped. */
    private function brandFor(Tenant $tenant, ?string $jobType): ?string
    {
        $map = (array) ($tenant->joby_brand_map ?? []);

        $id = ($jobType !== null ? ($map[$jobType] ?? null) : null) ?: $tenant->joby_default_brand_id;

        // A rule pointing at an archived brand falls back to the default brand.
        if ($id !== null && $id !== $tenant->joby_default_brand_id
            && ! Brand::withoutGlobalScopes()->active()->whereKey($id)->exists()) {
            return $tenant->joby_default_brand_id;
        }

        return $id;
    }

    /**
     * Jobs with no home whose match is untagged or older than recheck_days get
     * looked up again, at most per_run a sync (tags old jobs, and finds homes
     * once a county is loaded). Returns how many now match a home.
     */
    public function recheckUnmatched(Tenant $tenant): int
    {
        $cfg = (array) config('piu.joby.match_recheck');
        $jobs = JobyJob::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('parcel_id')
            ->where(fn ($q) => $q->whereNull('match_checked_at')->orWhere('match_checked_at', '<', now()->subDays((int) $cfg['days'])))
            ->orderByRaw('match_checked_at asc nulls first')->limit((int) $cfg['per_run'])->get();

        $found = 0;
        foreach ($jobs as $job) {
            $found += $this->rematch($job) ? 1 : 0;
        }

        return $found;
    }

    /** Looks the job's home up again now (Administration's "Check again"); true when it now matches one. */
    public function rematch(JobyJob $job): bool
    {
        $match = $this->matcher->match($job);
        // Not a change to the job itself: leave updated_at (money re-checks go by it) alone.
        DB::table('joby_jobs')->where('id', $job->id)->update([
            'parcel_id' => $match['parcel_id'], 'unmatched_reason' => $match['reason'], 'match_checked_at' => now(),
        ]);

        return $match['parcel_id'] !== null;
    }

    /** A new lead from a home we mailed (or that says "postcard") is attributed to that mailing. */
    private function attribute(JobyJob $job, int $days): bool
    {
        if ($job->joby_created_at === null) {
            return false;
        }
        $created = CarbonImmutable::parse($job->joby_created_at);

        $match = null;
        if ($job->parcel_id !== null || $job->address_key !== null) {
            $parcelIds = $job->parcel_id ? [$job->parcel_id] : [];
            if ($job->address_key) {
                [$street, $zip] = explode('|', $job->address_key) + [null, null];
                $parcelIds = array_merge($parcelIds, Parcel::query()->where('site_zip', $zip)
                    ->where('site_address', 'like', explode(' ', (string) $street)[0].' %')->get(['id', 'site_address', 'site_zip'])
                    ->filter(fn (Parcel $p) => Suppression::keyFor($p->site_address, $p->site_zip) === $job->address_key)
                    ->pluck('id')->all());
            }
            if ($parcelIds !== []) {
                $match = DB::table('mailing_recipients')
                    ->where('tenant_id', $job->tenant_id)
                    ->whereIn('parcel_id', array_unique($parcelIds))
                    ->where('status', MailingRecipient::SUBMITTED)
                    ->whereBetween('mail_date', [$created->subDays($days)->toDateString(), $created->toDateString()])
                    ->orderByDesc('mail_date')
                    ->first(['mailing_id']);
            }
        }

        $saysPostcard = (bool) preg_match('/post\s*card|direct\s*mail|mailer/i', (string) $job->ad_source.' '.(string) $job->job_source);
        if ($match === null && ! $saysPostcard) {
            return false;
        }

        $job->forceFill([
            'mailing_id' => $match?->mailing_id,
            'attribution' => $match ? 'address' : 'ad_source',
            'attributed_at' => now(),
        ])->save();

        return true;
    }

    private function refreshMoney(JobyJob $job, JobyClient $client): void
    {
        $money = $client->invoiceTotals($job->joby_lead_id);
        $job->forceFill(['invoiced' => $money['invoiced'], 'revenue' => $money['paid'], 'money_checked_at' => now(), 'updated_at' => now()])->save();
    }

    /**
     * Finished jobs (after the company's auto_areas_since, in our service
     * area, matched to a home, no Target Area yet, not hidden) get their money
     * checked, at most per_run a sync and again every recheck_hours for
     * check_days. One paid over the company's AreaRules amount is queued for an automatic Target Area.
     */
    private function queueAutoAreas(Tenant $tenant, JobyClient $client): int
    {
        if ($tenant->auto_areas_since === null) {
            return 0;
        }
        $cfg = (array) config('piu.auto_areas');
        $since = CarbonImmutable::parse($tenant->auto_areas_since)->max(now()->subDays((int) $cfg['check_days']));
        $jobs = JobyJob::withoutGlobalScopes()->where('tenant_id', $tenant->id)
            ->where('status', config('piu.joby.done_status'))->whereIn('state', ServiceArea::states())
            ->whereNotNull('parcel_id')->whereNull('target_area_id')->whereNull('dismissed_at')->whereNull('auto_area_queued_at')
            ->where('done_at', '>=', $since)
            ->where(fn ($q) => $q->whereNull('money_checked_at')->orWhere('money_checked_at', '<', now()->subHours((int) $cfg['recheck_hours'])))
            ->orderByRaw('money_checked_at asc nulls first')->limit((int) $cfg['per_run'])->get();

        $minPaid = AreaRules::forTenant($tenant)->jobyMinPaid();
        $queued = 0;
        foreach ($jobs as $job) {
            $this->refreshMoney($job, $client);
            if ((float) $job->revenue > $minPaid) {
                $job->forceFill(['auto_area_queued_at' => now()])->save();
                CreateAutoTargetArea::dispatch($job->id);
                $queued++;
            }
        }

        return $queued;
    }

    /** "NJ", "N.J.", "New Jersey", "PA", "Penn", "Pennsylvania" (Joby's state field is free text). */
    public static function state(mixed $value): ?string
    {
        $v = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^A-Za-z ]/', '', (string) $value))));

        return match (true) {
            $v === '' => null,
            $v === 'NEW JERSEY' => 'NJ',
            $v === 'PENNSYLVANIA', $v === 'PENN', $v === 'PENNA' => 'PA',
            default => mb_substr($v, 0, 8),
        };
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
