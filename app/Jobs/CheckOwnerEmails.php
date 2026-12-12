<?php

namespace App\Jobs;

use App\Models\TargetArea;
use App\Owners\EmailChecks;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Office pressed Confirm on "Check emails": send them to ZeroBounce. SPENDS CREDITS; never retried. */
class CheckOwnerEmails implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $areaId) {}

    public function handle(EmailChecks $checks, CurrentTenant $tenant): void
    {
        $area = TargetArea::withoutGlobalScopes()->find($this->areaId);
        if ($area === null) {
            return;
        }
        $tenant->set($area->tenant_id);
        try {
            $checks->run($area);
        } finally {
            $tenant->clear();
        }
    }
}
