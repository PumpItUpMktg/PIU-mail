<?php

namespace App\Console\Commands;

use App\Enums\CountyStatus;
use App\Models\County;
use App\Parcels\PageStats;
use App\Parcels\Pa\PaCounties;
use App\Parcels\Pa\PaParcelFeed;
use App\Parcels\ParcelImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportPaParcels extends Command
{
    protected $signature = 'piu:import-pa-parcels
    {--county=* : One or more PA counties (e.g. york, northampton); omit for all}
    {--dry-run : Count and sample the first page only; write nothing}
    {--refresh : Re-import only counties already loaded (the monthly schedule)}';

    protected $description = 'Queue an import of Pennsylvania county parcels, one job chain per county';

    public function handle(ParcelImporter $importer, PaParcelFeed $feed): int
    {
        $requested = array_map(fn ($c) => County::paKey((string) $c), (array) $this->option('county'));
        $unknown = array_values(array_filter($requested, fn ($k) => PaCounties::find($k) === null));
        if ($unknown !== []) {
            $this->error('No Pennsylvania source for: '.implode(', ', $unknown).'. Known: '.implode(', ', PaCounties::keys()));

            return self::FAILURE;
        }

        $counties = County::query()->where('state', 'PA')
            ->whereIn('name', $requested !== [] ? $requested : PaCounties::keys())
            ->when($this->option('refresh'), fn ($q) => $q->where('status', CountyStatus::Loaded))
            ->orderBy('name')->get();

        if ($counties->isEmpty()) {
            $this->line($this->option('refresh') ? 'No loaded PA counties to refresh.' : 'No PA counties registered. Run `php artisan migrate`.');

            return $this->option('refresh') ? self::SUCCESS : self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->dryRun($counties->pluck('name')->all(), $feed);
        }

        foreach ($counties as $county) {
            $report = $importer->start($county, $this->option('refresh') ? 'freshness' : 'manual');
            $this->info("Queued {$county->name} (report {$report->id})");
        }
        $this->line('Each county runs as its own queued job chain. Watch progress in /admin (Counties, Import Reports).');

        return self::SUCCESS;
    }

    /** @param  list<string>  $names */
    private function dryRun(array $names, PaParcelFeed $feed): int
    {
        $rows = [];
        $failed = false;
        foreach ($names as $name) {
            try {
                $count = $feed->count($name);
                $page = $feed->page($name, 0, 200);
                $stats = new PageStats;
                $homes = $addr = $year = 0;
                foreach ($page->features as $f) {
                    $m = $feed->map($name, $f);
                    $stats->observe($m);
                    $home = $m->columns['prop_class'] === '2' && $m->columns['dwell_units'] === 1;
                    $homes += (int) $home;
                    $addr += (int) ($home && $m->columns['site_address'] !== null);
                    $year += (int) ($home && $m->columns['yr_constr'] !== null);
                }
                $rows[] = [$name, number_format($count), count($page->features), $homes, $addr, $year];
            } catch (Throwable $e) {
                $failed = true;
                $rows[] = [$name, 'ERROR', '-', '-', '-', mb_substr($e->getMessage(), 0, 120)];
            }
        }

        $this->table(['County', 'Source rows', 'Sampled', 'Single-family', '…with address', '…with year built'], $rows);
        $this->line('Dry run: nothing was written.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
