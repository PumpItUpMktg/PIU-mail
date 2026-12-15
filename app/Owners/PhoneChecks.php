<?php

namespace App\Owners;

use App\Jobs\CheckOwnerPhones;
use App\Models\HomeOwner;
use App\Models\TargetArea;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "Check phones" on the owner review page (owner decision 2026-12-15).
 *
 * 1. Tracerfy DNC scrub of the kept phones (1 credit = 2 cents each): federal
 *    and state Do Not Call lists and known litigators. A flagged number is
 *    tagged "Do not call" and never goes to Joby. Rechecked after 31 days.
 * 2. Twilio line type on the clean numbers only (0.8 cents), then line status
 *    on the mobiles only (0.7 cents). Rechecked after 90 days.
 * 3. Twilio caller name (1 cent) on the clean numbers that work, compared with
 *    the owner names on the review page; someone else's name moves a number
 *    down the Joby order. Rechecked after 90 days.
 * 4. Twilio reassigned number (2 cents), once the company has it turned on
 *    (Twilio must approve it), on the same numbers when the trace is 31 or
 *    more days old: was the number disconnected since the trace? A yes sets
 *    it aside. Rechecked after 31 days (the FCC list updates monthly).
 *
 * A number Twilio says isn't real, or a disconnected mobile, is set aside (a
 * person can tick it back on Edit). Landlines and VoIP are kept; Joby gets the
 * best number by HomeOwner::phoneRank().
 *
 * Money is spent only by step(), from CheckOwnerPhones, after a confirm press
 * or an automatic Target Area. Nothing is retried: the DNC list is sent once
 * (its queue id is saved on the area before anything else), and a Twilio error
 * stops the run with what was already saved.
 */
final class PhoneChecks
{
    private const RUNNING = ['queued', 'sending', 'dnc', 'lines'];

    public function __construct(private readonly TracerfyCsv $csv) {}

    /**
     * What a press would check now, per number, and an estimate for the confirm box.
     *
     * @return array{phones: array<string, array{dnc: bool, line: bool, status: bool, maybe_mobile: bool, name: bool, reassigned: bool}>, count: int,
     *     dnc: int, line: int, status: int, name: int, reassigned: int, cents: float, already_checked: int, homes: int}
     */
    public function plan(TargetArea $area): array
    {
        $phones = [];
        $checked = 0;
        $homes = 0;
        $reassignOn = (bool) Tenant::query()->find($area->tenant_id)?->twilioReassigned();
        foreach ($this->owners($area) as $owner) {
            $mine = 0;
            foreach ($owner->keptPhones() as $p) {
                $n = (string) $p['number'];
                if (isset($phones[$n])) {
                    continue;
                }
                $need = self::needs($owner, $n, (string) ($p['type'] ?? ''), $reassignOn);
                if ($need === null) {
                    $checked++;

                    continue;
                }
                $phones[$n] = $need;
                $mine++;
            }
            $homes += $mine > 0 ? 1 : 0;
        }
        $dnc = count(array_filter($phones, fn ($x) => $x['dnc']));
        $line = count(array_filter($phones, fn ($x) => $x['line']));
        $status = count(array_filter($phones, fn ($x) => $x['status'] || ($x['line'] && $x['maybe_mobile'])));
        $name = count(array_filter($phones, fn ($x) => $x['name']));
        $reassigned = count(array_filter($phones, fn ($x) => $x['reassigned']));
        $cost = (array) config('piu.phone_checks.cost_cents');

        return [
            'phones' => $phones, 'count' => count($phones), 'dnc' => $dnc, 'line' => $line, 'status' => $status,
            'name' => $name, 'reassigned' => $reassigned,
            'cents' => round($dnc * (float) $cost['dnc'] + $line * (float) $cost['line'] + $status * (float) $cost['status']
                + $name * (float) $cost['name'] + $reassigned * (float) $cost['reassigned'], 1),
            'already_checked' => $checked, 'homes' => $homes,
        ];
    }

    /**
     * What one kept number still needs, or null when nothing (checked recently,
     * or already known to be Do Not Call).
     *
     * @return array{dnc: bool, line: bool, status: bool, maybe_mobile: bool, name: bool, reassigned: bool}|null
     */
    private static function needs(HomeOwner $owner, string $number, string $tracerfyType, bool $reassignOn = false): ?array
    {
        $c = $owner->phoneCheck($number) ?? [];
        $dncFresh = self::fresh($c['dnc'] ?? null, (int) config('piu.phone_checks.dnc_recheck_days'));
        if ($dncFresh && ($c['dnc']['clean'] ?? null) === false) {
            return null;
        }
        $days = (int) config('piu.phone_checks.recheck_days');
        $lineFresh = self::fresh($c['line'] ?? null, $days);
        $status = $lineFresh && ($c['line']['type'] ?? null) === 'mobile' && ($c['line']['valid'] ?? true) !== false
            && ! self::fresh($c['status'] ?? null, $days);
        $t = strtolower($tracerfyType);
        // Caller name and reassigned run only on numbers that work (as far as we know before the run).
        $works = ! ($lineFresh && ($c['line']['valid'] ?? true) === false)
            && ! (self::fresh($c['status'] ?? null, $days) && ($c['status']['status'] ?? null) === 'inactive');
        $need = ['dnc' => ! $dncFresh, 'line' => ! $lineFresh, 'status' => $status,
            'maybe_mobile' => str_contains($t, 'mobile') || str_contains($t, 'wireless'),
            'name' => $works && ! self::fresh($c['name'] ?? null, $days),
            'reassigned' => $works && $reassignOn && self::reassignDue($owner, $c)];

        return $need['dnc'] || $need['line'] || $need['status'] || $need['name'] || $need['reassigned'] ? $need : null;
    }

    /**
     * Reassigned number is worth asking once the trace is old enough for the
     * number to have changed hands, and not again within the recheck window.
     *
     * @param  array<string, mixed>  $check
     */
    private static function reassignDue(HomeOwner $owner, array $check): bool
    {
        return $owner->traced_at !== null
            && $owner->traced_at->lte(now()->subDays((int) config('piu.phone_checks.reassigned_after_days')))
            && ! self::fresh($check['reassigned'] ?? null, (int) config('piu.phone_checks.reassigned_recheck_days'));
    }

    /** @param  array<string, mixed>|null  $part */
    private static function fresh(?array $part, int $days): bool
    {
        return is_array($part) && isset($part['checked_at'])
            && strtotime((string) $part['checked_at']) >= now()->subDays($days)->getTimestamp();
    }

    /** Office pressed Confirm. $count is the number of phones the confirm box showed. */
    public function start(TargetArea $area, int $count): int
    {
        $tenant = Tenant::query()->find($area->tenant_id);
        if ($tenant?->tracerfyKey() === null) {
            throw new InvalidArgumentException('No Tracerfy API key is saved for this company (admin > Tenants).');
        }
        if ($tenant->twilioCredentials() === null) {
            throw new InvalidArgumentException('No Twilio API key and secret are saved for this company (admin > Tenants).');
        }
        if (self::running($area)) {
            throw new InvalidArgumentException('Phones for this area are already being checked.');
        }
        $plan = $this->plan($area);
        if ($plan['count'] === 0) {
            throw new InvalidArgumentException('Every kept phone here was checked recently.');
        }
        if ($plan['count'] !== $count) {
            throw new InvalidArgumentException("The phones to check changed ({$plan['count']} now, {$count} shown). Look again and confirm.");
        }
        self::remember($area, ['state' => 'queued', 'count' => $plan['count'], 'started_at' => now()->toIso8601String()]);
        CheckOwnerPhones::dispatch($area->id);

        return $plan['count'];
    }

    /**
     * Move the run one step on (SPENDS CREDITS AND MONEY). Returns the seconds
     * to wait before the next look, or null when the run is over.
     */
    public function step(TargetArea $area): ?int
    {
        $s = self::status($area);

        return match ($s['state'] ?? null) {
            'queued' => $this->sendDnc($area, $s),
            'sending' => $this->finish($area, $s, 'The DNC list may have been sent to Tracerfy but its id was not saved. Nothing more was checked; look in Tracerfy before checking again.'),
            'dnc' => $this->readDnc($area, $s),
            'lines' => $this->lines($area, $s),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $s */
    private function sendDnc(TargetArea $area, array $s): ?int
    {
        $plan = $this->plan($area);
        // Keys like 9735550101 become integers in PHP arrays: send them as strings.
        $send = array_map('strval', array_keys(array_filter($plan['phones'], fn ($x) => $x['dnc'])));
        if ($plan['count'] === 0) {
            return $this->finish($area, $s, null);
        }
        if ($send === []) {
            self::remember($area, ['state' => 'lines', 'dnc_sent' => 0] + $s);

            return $this->lines($area, self::status($area));
        }
        $key = Tenant::query()->find($area->tenant_id)?->tracerfyKey();
        if ($key === null) {
            return $this->finish($area, $s, 'No Tracerfy API key is saved for this company.');
        }
        // Mark the send first: if anything dies before the id is saved, the list is never sent again.
        self::remember($area, ['state' => 'sending', 'dnc_sent' => count($send)] + $s);
        try {
            $id = (new TracerfyClient($key))->dncScrub($send);
        } catch (Throwable $e) {
            return $this->finish($area, ['dnc_sent' => 0] + $s, mb_substr($e->getMessage(), 0, 300));
        }
        self::remember($area, ['state' => 'dnc', 'dnc_queue_id' => $id, 'dnc_sent' => count($send), 'dnc_at' => now()->toIso8601String()] + $s);

        return (int) config('piu.phone_checks.wait_seconds');
    }

    /** Look at the DNC queue (reads only); when it's done, save the results and go on to Twilio. */
    private function readDnc(TargetArea $area, array $s): ?int
    {
        $key = Tenant::query()->find($area->tenant_id)?->tracerfyKey();
        $gaveUp = CarbonImmutable::parse($s['dnc_at'] ?? now())->lt(now()->subHours((int) config('piu.phone_checks.max_wait_hours')));
        try {
            if ($key === null) {
                throw new RuntimeException('No Tracerfy API key is saved for this company.');
            }
            $client = new TracerfyClient($key);
            $q = $client->dncQueue((string) $s['dnc_queue_id']);
            if ($q['pending']) {
                if ($gaveUp) {
                    return $this->finish($area, $s, "Tracerfy's DNC check didn't finish in ".config('piu.phone_checks.max_wait_hours').' hours, so nothing more was checked. Its results may still show in Tracerfy.');
                }

                return (int) config('piu.phone_checks.wait_seconds');
            }
            if ($q['download_url'] === null) {
                throw new RuntimeException('Tracerfy finished the DNC check but gave no results file.');
            }
            $results = self::parseDnc($client->download($q['download_url']));
        } catch (Throwable $e) {
            if (! $gaveUp) {
                self::remember($area, ['poll_error' => mb_substr($e->getMessage(), 0, 300)] + $s);

                return (int) config('piu.phone_checks.wait_seconds');
            }

            return $this->finish($area, $s, mb_substr($e->getMessage(), 0, 300));
        }

        $now = now()->toIso8601String();
        foreach ($this->owners($area) as $owner) {
            $updates = [];
            foreach ((array) $owner->phones as $p) {
                $r = $results[(string) ($p['number'] ?? '')] ?? null;
                if ($r !== null) {
                    $updates[(string) $p['number']] = ['dnc' => $r + ['checked_at' => $now]];
                }
            }
            self::save($owner, $updates, []);
        }
        $flagged = count(array_filter($results, fn ($r) => $r['clean'] === false));
        self::remember($area, ['state' => 'lines', 'dnc_checked' => count($results), 'do_not_call' => $flagged] + $s);

        return $this->lines($area, self::status($area));
    }

    /** Twilio line type on the clean numbers, line status on the mobiles, then caller name and reassigned number on the ones that work (SPENDS MONEY). */
    private function lines(TargetArea $area, array $s): ?int
    {
        $creds = Tenant::query()->find($area->tenant_id)?->twilioCredentials();
        if ($creds === null) {
            return $this->finish($area, $s, 'No Twilio API key and secret are saved for this company, so line types were not checked.');
        }
        $twilio = new TwilioLookupClient($creds[0], $creds[1]);
        $days = (int) config('piu.phone_checks.recheck_days');
        $reassignOn = (bool) Tenant::query()->find($area->tenant_id)?->twilioReassigned();
        $seen = [];   // number => [line?, status?, name?, reassigned?] already looked up in this run (two owners can share a number)
        $lines = $statuses = $names = $reassigned = $setAside = 0;
        $error = $reassignError = null;

        foreach ($this->owners($area) as $owner) {
            $updates = [];
            $drop = [];
            foreach ($owner->keptPhones() as $p) {
                $n = (string) $p['number'];
                $c = $owner->phoneCheck($n) ?? [];
                // Only numbers whose DNC check is clean and current are looked up.
                if (! self::fresh($c['dnc'] ?? null, (int) config('piu.phone_checks.dnc_recheck_days')) || ($c['dnc']['clean'] ?? null) !== true) {
                    continue;
                }
                try {
                    $line = $c['line'] ?? null;
                    if (! self::fresh($line, $days)) {
                        if (! isset($seen[$n]['line'])) {
                            $seen[$n]['line'] = $twilio->lineType($n) + ['checked_at' => now()->toIso8601String()];
                            $lines++;
                        }
                        $line = $seen[$n]['line'];
                        $updates[$n]['line'] = $line;
                    }
                    if (($line['valid'] ?? true) === false) {
                        $drop[] = $n;

                        continue;
                    }
                    if (($line['type'] ?? null) === 'mobile' && ! self::fresh($c['status'] ?? null, $days)) {
                        if (! isset($seen[$n]['status'])) {
                            $seen[$n]['status'] = ['status' => $twilio->lineStatus($n), 'checked_at' => now()->toIso8601String()];
                            $statuses++;
                        }
                        $updates[$n]['status'] = $seen[$n]['status'];
                        if ($seen[$n]['status']['status'] === 'inactive') {
                            $drop[] = $n;

                            continue;
                        }
                    }
                    if (! self::fresh($c['name'] ?? null, $days)) {
                        if (! isset($seen[$n]['name'])) {
                            $seen[$n]['name'] = $twilio->callerName($n) + ['checked_at' => now()->toIso8601String()];
                            $names++;
                        }
                        $updates[$n]['name'] = $seen[$n]['name'];
                    }
                    if ($reassignOn && $reassignError === null && self::reassignDue($owner, $c)) {
                        if (! isset($seen[$n]['reassigned'])) {
                            $since = $owner->traced_at->toImmutable();
                            try {
                                $seen[$n]['reassigned'] = ['answer' => $twilio->reassigned($n, $since),
                                    'since' => $since->toDateString(), 'checked_at' => now()->toIso8601String()];
                                $reassigned++;
                            } catch (Throwable $e) {
                                // Stop asking this run (it would fail the same way) but keep the other checks going.
                                $reassignError = mb_substr($e->getMessage(), 0, 300);
                            }
                        }
                        if (isset($seen[$n]['reassigned'])) {
                            $updates[$n]['reassigned'] = $seen[$n]['reassigned'];
                            if ($seen[$n]['reassigned']['answer'] === 'yes') {
                                $drop[] = $n;
                            }
                        }
                    }
                } catch (Throwable $e) {
                    $error = mb_substr($e->getMessage(), 0, 300);
                    break;
                }
            }
            $setAside += self::save($owner, $updates, $drop);
            if ($error !== null) {
                break; // keep what was saved; never look a number up twice
            }
        }

        return $this->finish($area, ['lines_checked' => $lines, 'statuses_checked' => $statuses, 'names_checked' => $names,
            'reassigned_checked' => $reassigned, 'reassigned_error' => $reassignError, 'set_aside' => $setAside] + $s, $error);
    }

    /**
     * Tracerfy's DNC results file: phone, label, national_dnc, state_dnc,
     * state_dnc_list, litigator, is_clean.
     *
     * @return array<string, array{national: bool, state: bool, states: ?string, litigator: bool, clean: bool}>
     */
    public static function parseDnc(string $csv): array
    {
        $f = fopen('php://temp', 'r+');
        fwrite($f, $csv);
        rewind($f);
        $head = null;
        $out = [];
        while (($line = fgetcsv($f, null, ',', '"', '')) !== false) {
            if ($head === null) {
                $head = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $line);

                continue;
            }
            $r = array_combine($head, array_pad(array_slice($line, 0, count($head)), count($head), ''));
            $n = TracerfyCsv::phone($r['phone'] ?? null);
            if ($n === null) {
                continue;
            }
            $national = self::yes($r['national_dnc'] ?? '');
            $state = self::yes($r['state_dnc'] ?? '');
            $litigator = self::yes($r['litigator'] ?? '');
            $clean = isset($r['is_clean']) && trim((string) $r['is_clean']) !== ''
                ? self::yes($r['is_clean'])
                : ! ($national || $state || $litigator);
            $states = trim((string) ($r['state_dnc_list'] ?? ''));
            $out[$n] = [
                'national' => $national, 'state' => $state, 'states' => $states === '' ? null : mb_substr($states, 0, 60),
                'litigator' => $litigator,
                // Any flag wins over a "clean" column that disagrees.
                'clean' => $clean && ! ($national || $state || $litigator),
            ];
        }
        fclose($f);

        return $out;
    }

    private static function yes(mixed $v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'y', 't'], true);
    }

    /**
     * Merge results into one owner (read fresh, so a review edit or an email
     * check saved meanwhile is kept) and set aside $drop. Returns how many
     * numbers were newly set aside.
     *
     * @param  array<string, array<string, mixed>>  $updates
     * @param  list<string>  $drop
     */
    private static function save(HomeOwner $owner, array $updates, array $drop): int
    {
        if ($updates === [] && $drop === []) {
            return 0;
        }
        $owner->refresh();
        $checks = (array) $owner->phone_checks;
        foreach ($updates as $n => $parts) {
            $checks[$n] = array_merge((array) ($checks[$n] ?? []), $parts);
        }
        $dropped = (array) $owner->dropped;
        $phones = (array) ($dropped['phones'] ?? []);
        $new = 0;
        foreach (array_unique($drop) as $n) {
            if (! in_array($n, $phones, true)) {
                $phones[] = $n;
                $new++;
            }
        }
        $dropped['phones'] = $phones;
        $owner->forceFill(['phone_checks' => $checks, 'dropped' => $dropped + ['emails' => []]])->save();

        return $new;
    }

    /** @param  array<string, mixed>  $s */
    private function finish(TargetArea $area, array $s, ?string $error): ?int
    {
        self::remember($area, ['state' => 'done', 'error' => $error] + $s);

        return null;
    }

    /** @return array<string, mixed> the last run: state, count, dnc_sent, do_not_call, lines_checked, statuses_checked, names_checked, reassigned_checked, reassigned_error, set_aside, error, at */
    public static function status(TargetArea $area): array
    {
        return (array) (TargetArea::withoutGlobalScopes()->find($area->id)?->phone_check ?? []);
    }

    /** A run is going unless it finished, or went quiet for longer than the DNC wait allows (a stopped worker). */
    public static function running(TargetArea $area): bool
    {
        $s = self::status($area);

        return in_array($s['state'] ?? null, self::RUNNING, true)
            && CarbonImmutable::parse($s['at'] ?? now())->gte(now()->subHours((int) config('piu.phone_checks.max_wait_hours') + 1));
    }

    /** @param  array<string, mixed>  $s */
    private static function remember(TargetArea $area, array $s): void
    {
        unset($s['at']);
        $s['at'] = now()->toIso8601String();
        TargetArea::withoutGlobalScopes()->whereKey($area->id)->update(['phone_check' => json_encode($s)]);
        $area->phone_check = $s;
        $area->syncOriginalAttribute('phone_check');
    }

    /** @return iterable<HomeOwner> the area's homes that have an owner name */
    private function owners(TargetArea $area): iterable
    {
        $ids = array_column($this->csv->rows($area), 'piu_parcel_id');

        return HomeOwner::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)->whereIn('parcel_id', $ids)
            ->where(fn ($q) => $q->whereNotNull('first_name')->orWhereNotNull('last_name'))->orderBy('parcel_id')->get();
    }
}
