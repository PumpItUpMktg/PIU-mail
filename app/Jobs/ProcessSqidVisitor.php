<?php

namespace App\Jobs;

use App\Models\SqidEvent;
use App\Sqid\SqidClient;
use App\Sqid\VisitorHomes;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A SQID delivery: find the visitor's home and put it in this month's
 * website-visitors Target Area (VisitorHomes). At most one SQID identity
 * lookup; never retried, so a lookup is never repeated by the queue.
 */
class ProcessSqidVisitor implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $sqidEventId) {}

    public function handle(VisitorHomes $homes, CurrentTenant $tenant): void
    {
        $event = SqidEvent::withoutGlobalScopes()->find($this->sqidEventId);
        if ($event === null || $event->processed_at !== null) {
            return;
        }
        $tenant->set($event->tenant_id);
        try {
            $homes->process($event, SqidClient::fromConfig());
        } finally {
            $tenant->clear();
        }
    }
}
