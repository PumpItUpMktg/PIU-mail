<?php

namespace App\Jobs;

use App\Models\JobyJob;
use App\Support\CurrentTenant;
use App\TargetAreas\AutoTargetAreas;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A Joby job paid over the minimum: make its Target Area. Spends nothing. */
class CreateAutoTargetArea implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $jobyJobId) {}

    public function handle(AutoTargetAreas $areas, CurrentTenant $tenant): void
    {
        $tenantId = JobyJob::withoutGlobalScopes()->whereKey($this->jobyJobId)->value('tenant_id');
        if ($tenantId === null) {
            return;
        }
        $tenant->set($tenantId);
        try {
            $areas->create($this->jobyJobId);
        } finally {
            $tenant->clear();
        }
    }
}
