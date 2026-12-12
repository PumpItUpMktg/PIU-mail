<?php

namespace App\Jobs;

use App\Models\TracerfyTrace;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Office pressed Confirm on "Trace owners": send the homes to Tracerfy. SPENDS CREDITS; never retried. */
class SubmitTracerfyTrace implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $traceId) {}

    public function handle(TracerfyTraces $traces, CurrentTenant $tenant): void
    {
        $trace = TracerfyTrace::withoutGlobalScopes()->find($this->traceId);
        if ($trace === null) {
            return;
        }
        $tenant->set($trace->tenant_id);
        try {
            $traces->submit($trace);
        } finally {
            $tenant->clear();
        }
    }
}
