<?php

namespace App\Console\Commands;

use App\Joby\JobySync;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

/** Pulls changed Joby jobs for every company with a Joby key (scheduled every 10 minutes). */
class SyncJoby extends Command
{
    protected $signature = 'piu:sync-joby {--tenant= : Only this company (slug)} {--full : Re-read the whole attribution window (e.g. after adding a field)}';

    protected $description = 'Sync Joby jobs: seeds for Target Areas and postcard attribution';

    public function handle(JobySync $sync): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->orderBy('name')->get()
            ->filter(fn (Tenant $t) => $t->jobyKey() !== null);

        if ($tenants->isEmpty()) {
            $this->line('No company has a Joby key yet (admin > Tenants).');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($tenants as $tenant) {
            try {
                $s = $sync->sync($tenant, full: (bool) $this->option('full'));
                $this->info("{$tenant->name}: {$s['seen']} changed, {$s['new']} new, {$s['done']} finished, {$s['attributed']} from postcards");
            } catch (Throwable $e) {
                $this->error("{$tenant->name}: ".$e->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
