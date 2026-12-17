<?php

namespace App\TargetAreas;

use App\Enums\Role;
use App\Enums\SeedType;
use App\Enums\TargetAreaEvent;
use App\Enums\TargetAreaStatus;
use App\Jobs\PrepareAutoTargetArea;
use App\Mailing\Eligibility;
use App\Models\Brand;
use App\Models\JobyJob;
use App\Models\TargetArea;
use App\Models\TargetAreaParcel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Auto Target Areas (owner decision 2026-12-12, "go broad for now"): a
 * finished Joby job paid over the company's AreaRules amount (default
 * piu.auto_areas.min_paid), any job type, gets a Target Area by itself with up
 * to homesPerArea mailable look-alikes (best score, then nearest), in Pending
 * approval. The owner checks the rules turn on (Tracerfy, ZeroBounce, phones)
 * then run on it (PrepareAutoTargetArea). Office edits the homes, reviews the names, approves
 * and sends; nothing is ever mailed by itself.
 */
final class AutoTargetAreas
{
    public function __construct(
        private readonly TargetAreaBuilder $builder,
        private readonly SeedResolver $resolver,
        private readonly Eligibility $eligibility,
    ) {}

    public function create(string $jobId): ?TargetArea
    {
        $job = JobyJob::withoutGlobalScopes()->find($jobId);
        if ($job === null || $job->target_area_id !== null) {
            return null;
        }
        $brand = $job->brand_id ? Brand::withoutGlobalScopes()->active()->find($job->brand_id) : null;
        $seed = $job->parcel_id ? $this->resolver->fromParcel($job->parcel_id) : null;
        if ($brand === null || $seed === null) {
            $job->forceFill(['auto_area_note' => $brand === null ? 'No active brand for this job type.' : 'The job\'s home has no location.'])->save();

            return null;
        }
        $tenant = Tenant::query()->findOrFail($job->tenant_id);
        $rules = AreaRules::forTenant($tenant);
        $paid = number_format((float) $job->revenue, 2);
        $note = "Made automatically from Joby job #{$job->lead_number} ({$job->job_type}, \${$paid} paid).";

        return DB::transaction(function () use ($job, $tenant, $brand, $seed, $rules, $note, $paid) {
            // Two runs for one job: the second finds the area and stops.
            $locked = JobyJob::withoutGlobalScopes()->whereKey($job->id)->lockForUpdate()->first();
            if ($locked === null || $locked->target_area_id !== null) {
                return null;
            }
            $area = $this->builder->create($this->creator($tenant, $job), $brand, $seed, null,
                ['max_homes' => $rules->searchHomes()], $note, SeedType::Joby, $job->joby_lead_id);
            $kept = $this->keepBest($area, $rules->homesPerArea());

            $area->forceFill([
                'status' => TargetAreaStatus::PendingApproval,
                'submitted_at' => now(),
                'auto_steps' => ['job' => $job->lead_number, 'paid' => (float) $job->revenue, 'homes' => $kept, 'made_at' => now()->toIso8601String(), 'checks' => $rules->jobyChecks()],
            ])->save();
            Approval::log($area, null, TargetAreaEvent::Submitted, "Made automatically: Joby job #{$job->lead_number}, \${$paid} paid, {$kept} homes.");
            $locked->forceFill(['target_area_id' => $area->id, 'auto_area_note' => null])->save();
            PrepareAutoTargetArea::dispatch($area->id)->afterCommit();

            return $area;
        });
    }

    /**
     * Keep the best $max mailable look-alikes (score, then distance). Homes
     * that can't be mailed now (suppressed, county off, recently mailed) and
     * rank above the last kept one stay listed, as on any area; the rest go.
     */
    public function keepBest(TargetArea $area, int $max): int
    {
        $members = TargetAreaParcel::where('target_area_id', $area->id)->orderByDesc('score')->orderBy('distance_m')->get(['parcel_id']);
        $status = $this->eligibility->check($area->tenant_id, $area->brand_id, $members->pluck('parcel_id')->all(), $area->frequencyCapDays());
        $kept = 0;
        $drop = [];
        foreach ($members as $m) {
            if ($kept >= $max) {
                $drop[] = $m->parcel_id;
            } elseif (($status[$m->parcel_id]['status'] ?? Eligibility::ELIGIBLE) === Eligibility::ELIGIBLE) {
                $kept++;
            }
        }
        foreach (array_chunk($drop, 1000) as $ids) {
            TargetAreaParcel::where('target_area_id', $area->id)->whereIn('parcel_id', $ids)->delete();
        }

        return $kept;
    }

    /** The job's tech when their login is linked to Joby, else the company's switched-off "Auto" login. */
    private function creator(Tenant $tenant, JobyJob $job): User
    {
        foreach ((array) $job->field_workers as $w) {
            $id = is_array($w) ? ($w['id'] ?? null) : null;
            $user = $id === null ? null : User::withoutGlobalScopes()->where('tenant_id', $tenant->id)
                ->where('joby_field_worker_id', (string) $id)->whereNull('deactivated_at')->first();
            if ($user !== null) {
                return $user;
            }
        }

        return self::autoUser($tenant);
    }

    /** The company's switched-off "Auto" login, which areas made by the app are filed under. */
    public static function autoUser(Tenant $tenant): User
    {
        return User::withoutGlobalScopes()->firstOrCreate(
            ['email' => 'auto+'.Str::slug((string) $tenant->slug).'@piu-mail.invalid'],
            ['tenant_id' => $tenant->id, 'role' => Role::Tech, 'name' => 'Auto', 'password' => Hash::make(Str::random(48)), 'deactivated_at' => now()],
        );
    }
}
