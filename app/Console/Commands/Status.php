<?php

namespace App\Console\Commands;

use App\Enums\CountyStatus;
use App\Http\Controllers\LobWebhookController;
use App\Maps\GoogleMaps;
use App\Models\County;
use App\Models\Tenant;
use App\Support\PaCountyList;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One-screen health check for production: database/PostGIS, scheduler,
 * queue, county load status and the last freshness check.
 */
class Status extends Command
{
    public const FRESHNESS_KEY = 'piu:freshness:last_run';

    protected $signature = 'piu:status';

    protected $description = 'Show PostGIS, scheduler, queue and county import health';

    public function handle(): int
    {
        $problems = 0;

        try {
            $v = DB::selectOne('SELECT postgis_lib_version() AS v')->v;
            $this->line("PostGIS        OK ({$v})");
        } catch (Throwable $e) {
            $this->error('PostGIS        FAILED: '.$e->getMessage());
            $problems++;
        }

        $beat = Cache::get(SchedulerHeartbeat::KEY);
        if ($beat === null) {
            $this->warn('Scheduler      NEVER RAN: turn on "Scheduler" on the App cluster in Laravel Cloud');
            $problems++;
        } else {
            $ago = CarbonImmutable::parse($beat);
            $stale = $ago->lt(now()->subMinutes(30));
            $this->{$stale ? 'warn' : 'line'}(sprintf('Scheduler      %s (last heartbeat %s)', $stale ? 'STALE' : 'OK', $ago->diffForHumans()));
            $problems += $stale ? 1 : 0;
        }

        $jobs = DB::table('jobs')->count();
        $failed = DB::table('failed_jobs')->count();
        $this->line(sprintf('Queue          %d waiting, %d failed', $jobs, $failed));

        foreach (['NJ', 'PA'] as $state) {
            $counts = County::query()->where('state', $state)->selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status');
            $loaded = (int) ($counts[CountyStatus::Loaded->value] ?? 0);
            $off = County::query()->where('state', $state)->where('mailing_enabled', false)->orderBy('name')->pluck('name');
            $this->line(sprintf('Counties %s    %d/%d loaded%s%s', $state, $loaded, $state === 'NJ' ? count((array) config('piu.nj_counties')) : count(PaCountyList::COUNTIES),
                $counts->except(CountyStatus::Loaded->value)->map(fn ($n, $s) => ", {$n} {$s}")->implode(''),
                $off->isEmpty() ? '' : '; mailing off: '.$off->implode(', ')));
        }

        $sessions = collect(array_keys(GoogleMaps::MAP_TYPES))->map(fn ($t) => Cache::get(GoogleMaps::SESSION_CACHE.$t));
        $google = match (true) {
            (string) config('services.google_maps.key') === '' => 'NOT CONFIGURED: set GOOGLE_MAPS_API_KEY (maps show no imagery)',
            $sessions->contains(false) => 'FAILING: run php artisan piu:check-google-maps',
            $sessions->every(fn ($s) => is_array($s)) => 'OK (map sessions cached)',
            default => 'not checked yet: run php artisan piu:check-google-maps',
        };
        $this->line('Google maps    '.$google);
        $problems += str_starts_with($google, 'OK') || str_starts_with($google, 'not checked') ? 0 : 1;

        $lobEvent = Cache::get(LobWebhookController::LAST_EVENT_KEY);
        $this->line('Lob            '.match (true) {
            (string) config('piu.lob.key') === '' => 'not configured (LOB_API_KEY empty: mailing is off)',
            default => (str_starts_with((string) config('piu.lob.key'), 'live_') ? 'LIVE' : 'TEST mode')
                .((string) config('piu.lob.webhook_secret') === '' ? ', tracking webhooks not set up' : ', last tracking event '.($lobEvent ? CarbonImmutable::parse($lobEvent)->diffForHumans() : 'none yet')),
        });

        foreach (Tenant::query()->whereNotNull('joby_last_sync_at')->orWhereNotNull('joby_api_key')->get() as $t) {
            $this->line(sprintf('Joby           %s: %s', $t->name, match (true) {
                $t->joby_last_error !== null => 'FAILING: '.$t->joby_last_error,
                $t->joby_last_sync_at === null => 'not synced yet',
                default => 'last sync '.$t->joby_last_sync_at->diffForHumans(),
            }));
            $problems += $t->joby_last_error !== null ? 1 : 0;
        }

        $fresh = Cache::get(self::FRESHNESS_KEY);
        $this->line('Freshness      '.($fresh ? 'last checked '.CarbonImmutable::parse($fresh)->diffForHumans() : 'not run yet (weekly, Mondays 04:17)'));

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
