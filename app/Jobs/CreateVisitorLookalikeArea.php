<?php

namespace App\Jobs;

use App\Models\SqidEvent;
use App\Sqid\VisitorLookalikes;
use App\Support\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A website visitor's home was added: make its look-alike neighbors' Target Area. Spends nothing. */
class CreateVisitorLookalikeArea implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $sqidEventId) {}

    public function handle(VisitorLookalikes $lookalikes, CurrentTenant $tenant): void
    {
        $tenantId = SqidEvent::withoutGlobalScopes()->whereKey($this->sqidEventId)->value('tenant_id');
        if ($tenantId === null) {
            return;
        }
        $tenant->set($tenantId);
        try {
            $lookalikes->create($this->sqidEventId);
        } finally {
            $tenant->clear();
        }
    }
}
