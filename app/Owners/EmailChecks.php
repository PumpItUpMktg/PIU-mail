<?php

namespace App\Owners;

use App\Jobs\CheckOwnerEmails;
use App\Models\HomeOwner;
use App\Models\TargetArea;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * "Check emails" on the owner review page (owner decision 2026-12-12): sends
 * the kept emails of the area's named homes to ZeroBounce and saves, per
 * email, whether it is good and when the inbox was last used.
 *
 * Picks Eric approved: a button with a confirm box (never automatic); invalid,
 * spam-trap and do-not-mail addresses are set aside (a person can tick them
 * back on Edit); catch-all and unknown are only tagged; recent-use data on.
 * An email checked within piu.zerobounce.recheck_days is not sent again.
 * Credits are spent only by run(), from CheckOwnerEmails, never retried.
 */
final class EmailChecks
{
    public function __construct(private readonly TracerfyCsv $csv) {}

    /**
     * The emails a press would send now.
     *
     * @return array{emails: list<string>, count: int, already_checked: int, homes: int}
     */
    public function plan(TargetArea $area): array
    {
        $since = now()->subDays((int) config('piu.zerobounce.recheck_days'));
        $send = [];
        $checked = 0;
        $homes = 0;
        foreach ($this->owners($area) as $owner) {
            $mine = 0;
            foreach ($owner->keptEmails() as $email) {
                $c = $owner->emailCheck($email);
                if ($c !== null && isset($c['checked_at']) && strtotime($c['checked_at']) >= $since->getTimestamp()) {
                    $checked++;
                } elseif (! in_array($email, $send, true)) {
                    $send[] = $email;
                    $mine++;
                }
            }
            $homes += $mine > 0 ? 1 : 0;
        }

        return ['emails' => $send, 'count' => count($send), 'already_checked' => $checked, 'homes' => $homes];
    }

    /** Office pressed Confirm. $count is the number the confirm box showed. */
    public function start(TargetArea $area, int $count): int
    {
        if (Tenant::query()->find($area->tenant_id)?->zerobounceKey() === null) {
            throw new InvalidArgumentException('No ZeroBounce API key is saved for this company (admin > Tenants).');
        }
        if (in_array(self::status($area)['state'] ?? null, ['queued', 'running'], true)) {
            throw new InvalidArgumentException('Emails for this area are already being checked.');
        }
        $plan = $this->plan($area);
        if ($plan['count'] === 0) {
            throw new InvalidArgumentException('Every kept email here was checked in the last '.config('piu.zerobounce.recheck_days').' days.');
        }
        if ($plan['count'] !== $count) {
            throw new InvalidArgumentException("The emails to check changed ({$plan['count']} now, {$count} shown). Look again and confirm.");
        }
        self::remember($area, ['state' => 'queued', 'count' => $plan['count']]);
        CheckOwnerEmails::dispatch($area->id);

        return $plan['count'];
    }

    /** Send the emails to ZeroBounce (SPENDS CREDITS) and save the results. */
    public function run(TargetArea $area): void
    {
        $key = Tenant::query()->find($area->tenant_id)?->zerobounceKey();
        $plan = $this->plan($area);
        if ($key === null || $plan['count'] === 0) {
            self::remember($area, ['state' => 'done', 'count' => 0, 'checked' => 0, 'set_aside' => 0, 'error' => $key === null ? 'No ZeroBounce API key is saved for this company.' : null]);

            return;
        }
        self::remember($area, ['state' => 'running', 'count' => $plan['count']]);
        $client = new ZeroBounceClient($key);
        $results = [];
        $error = null;
        foreach (array_chunk($plan['emails'], max(1, (int) config('piu.zerobounce.batch_size'))) as $batch) {
            try {
                $results += $client->validate($batch);
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 300);
                break; // save what came back; never resend a batch (it could charge twice)
            }
        }

        $setAside = 0;
        $now = now()->toIso8601String();
        foreach ($this->owners($area) as $owner) {
            $checks = (array) $owner->email_checks;
            $dropped = (array) $owner->dropped;
            $drop = (array) ($dropped['emails'] ?? []);
            $changed = false;
            foreach ((array) $owner->emails as $email) {
                $r = $results[mb_strtolower($email)] ?? null;
                if ($r === null) {
                    continue;
                }
                $checks[$email] = $r + ['checked_at' => $now];
                $changed = true;
                if (in_array($r['status'], ZeroBounceClient::BAD, true) && ! in_array($email, $drop, true)) {
                    $drop[] = $email;
                    $setAside++;
                }
            }
            if ($changed) {
                $dropped['emails'] = $drop;
                $owner->forceFill(['email_checks' => $checks, 'dropped' => $dropped + ['phones' => []]])->save();
            }
        }

        self::remember($area, ['state' => 'done', 'count' => $plan['count'], 'checked' => count($results), 'set_aside' => $setAside, 'error' => $error]);
    }

    /** @return array{state?: string, count?: int, checked?: int, set_aside?: int, error?: ?string, at?: string} */
    public static function status(TargetArea $area): array
    {
        return (array) Cache::get(self::cacheKey($area), []);
    }

    private static function remember(TargetArea $area, array $s): void
    {
        Cache::put(self::cacheKey($area), $s + ['at' => now()->toIso8601String()], now()->addDays(7));
    }

    private static function cacheKey(TargetArea $area): string
    {
        return "zerobounce:area:{$area->id}";
    }

    /** @return iterable<HomeOwner> the area's homes that have an owner name */
    private function owners(TargetArea $area): iterable
    {
        $ids = array_column($this->csv->rows($area), 'piu_parcel_id');

        return HomeOwner::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)->whereIn('parcel_id', $ids)
            ->where(fn ($q) => $q->whereNotNull('first_name')->orWhereNotNull('last_name'))->orderBy('parcel_id')->get();
    }
}
