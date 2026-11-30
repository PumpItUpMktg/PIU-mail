<?php

namespace App\Console\Commands;

use App\Maps\GoogleMaps;
use Illuminate\Console\Command;

class CheckGoogleMaps extends Command
{
    protected $signature = 'piu:check-google-maps';

    protected $description = 'Check Google maps end to end (key, Map Tiles API, Places API, website restriction, billing)';

    public function handle(GoogleMaps $google): int
    {
        $ok = true;
        foreach ($google->diagnose() as $step) {
            $this->line(sprintf('%-18s %s  %s', $step['step'], $step['ok'] ? 'OK  ' : 'FAIL', $step['detail']));
            $ok = $ok && $step['ok'];
        }

        $this->newLine();
        $ok ? $this->info('Google maps and address search are working.') : $this->error('Not working yet: fix the first FAIL above, then run this again.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
