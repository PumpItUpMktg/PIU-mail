<?php

namespace App\Console\Commands;

use App\Joby\JobyClient;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Throwable;

/** Checks each company's Joby connection: key, the "Done" status, recent jobs. Never prints a key or a customer. */
class CheckJoby extends Command
{
    protected $signature = 'piu:check-joby';

    protected $description = 'Check the Joby connection for every company';

    public function handle(): int
    {
        $ok = true;
        foreach (Tenant::query()->orderBy('name')->get() as $tenant) {
            $key = $tenant->jobyKey();
            if ($key === null) {
                $this->line("{$tenant->name}: no Joby key (admin > Tenants)");

                continue;
            }
            $source = filled($tenant->joby_api_key) ? 'saved on the company' : 'JOBY_API_KEY fallback';
            try {
                $client = new JobyClient($key);
                $statuses = $client->leadStatuses();
                $done = in_array(config('piu.joby.done_status'), $statuses, true);
                $recent = iterator_count((function () use ($client) {
                    foreach ($client->leadsUpdatedSince(now()->toImmutable()->subDays(7)) as $lead) {
                        yield $lead;
                    }
                })());
                $this->line(sprintf('%s: OK (key %s); statuses: %s; "%s" %s; %d jobs changed in the last 7 days; default brand: %s',
                    $tenant->name, $source, implode(', ', $statuses), config('piu.joby.done_status'),
                    $done ? 'found' : 'NOT FOUND (seeds need it)', $recent,
                    $tenant->joby_default_brand_id ? 'set' : 'NOT SET (admin > Tenants)'));
                $ok = $ok && $done && $tenant->joby_default_brand_id !== null;
            } catch (Throwable $e) {
                $this->error("{$tenant->name}: ".$e->getMessage().(str_contains($e->getMessage(), '401') ? ' (the key is wrong or revoked)' : '')
                    .(str_contains($e->getMessage(), '403') ? ' (the key lacks a scope: needs leads:read, invoices:read, settings:read)' : ''));
                $ok = false;
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
