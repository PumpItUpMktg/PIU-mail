<?php

namespace App\Jobs;

use App\Joby\JobyClient;
use App\Models\HomeOwner;
use App\Models\JobyJob;
use App\Models\Tenant;
use App\Owners\NameCheck;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * After owner names arrive for some homes, re-check the Joby jobs at those
 * homes: one read of each lead from Joby, name compared in memory, only the
 * result kept. Light (a handful of reads), safe to run beside other work.
 */
class CheckJobyNames implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** @param  list<string>  $parcelIds */
    public function __construct(public string $tenantId, public array $parcelIds) {}

    public function handle(): void
    {
        $tenant = Tenant::find($this->tenantId);
        $key = $tenant?->jobyKey();
        if ($key === null) {
            return;
        }
        $client = new JobyClient($key);

        JobyJob::withoutGlobalScopes()->where('tenant_id', $this->tenantId)->whereIn('parcel_id', $this->parcelIds)->get()
            ->each(function (JobyJob $job) use ($client) {
                try {
                    $name = JobyClient::clientName($client->lead($job->joby_lead_id));
                } catch (Throwable) {
                    return; // the next sync of that lead checks it again
                }
                $owner = HomeOwner::withoutGlobalScopes()->where('tenant_id', $job->tenant_id)->where('parcel_id', $job->parcel_id)->first();
                $job->forceFill(['name_check' => NameCheck::compare($name['first'], $name['last'], $owner), 'name_checked_at' => now()])->save();
            });
    }
}
