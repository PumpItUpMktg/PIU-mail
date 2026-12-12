<?php

namespace App\Jobs;

use App\Models\TracerfyTrace;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Checks a Tracerfy trace once a minute until its results are in, then saves them. Reads only. */
class PollTracerfyTrace implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public string $traceId) {}

    public function handle(TracerfyTraces $traces, CurrentTenant $tenant): void
    {
        $trace = TracerfyTrace::withoutGlobalScopes()->find($this->traceId);
        if ($trace === null) {
            return;
        }
        $tenant->set($trace->tenant_id);
        try {
            $finished = $traces->poll($trace);
        } finally {
            $tenant->clear();
        }
        if (! $finished) {
            self::dispatch($this->traceId)->delay(now()->addSeconds((int) config('piu.tracerfy.poll_seconds')));
        }
    }
}
