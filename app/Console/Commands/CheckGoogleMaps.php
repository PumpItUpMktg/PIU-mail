<?php

namespace App\Console\Commands;

use App\Maps\GoogleSatellite;
use Illuminate\Console\Command;

class CheckGoogleMaps extends Command
{
    protected $signature = 'piu:check-google-maps';

    protected $description = 'Check the Google satellite basemap end to end (key, Map Tiles API, website restriction, billing)';

    public function handle(GoogleSatellite $satellite): int
    {
        $ok = true;
        foreach ($satellite->diagnose() as $step) {
            $this->line(sprintf('%-16s %s  %s', $step['step'], $step['ok'] ? 'OK  ' : 'FAIL', $step['detail']));
            $ok = $ok && $step['ok'];
        }

        $this->newLine();
        $ok ? $this->info('Satellite is working.') : $this->error('Satellite is not working yet: fix the first FAIL above, then run this again.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
