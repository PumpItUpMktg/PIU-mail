<?php

namespace App\Jobs;

use App\Models\TargetArea;
use App\Owners\PhoneChecks;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Office pressed Confirm on "Check phones" (or an automatic Target Area got
 * there): Tracerfy DNC, then Twilio. SPENDS CREDITS AND MONEY; never retried.
 * While Tracerfy works on the DNC list this job queues itself again to look
 * (looking reads only); PhoneChecks keeps the state on the area, so nothing is
 * ever sent twice.
 */
class CheckOwnerPhones implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $areaId) {}

    public function handle(PhoneChecks $checks, CurrentTenant $tenant): void
    {
        $area = TargetArea::withoutGlobalScopes()->find($this->areaId);
        if ($area === null) {
            return;
        }
        $tenant->set($area->tenant_id);
        try {
            $wait = $checks->step($area);
        } finally {
            $tenant->clear();
        }
        if ($wait !== null) {
            self::dispatch($this->areaId)->delay(now()->addSeconds($wait));
        }
    }
}
