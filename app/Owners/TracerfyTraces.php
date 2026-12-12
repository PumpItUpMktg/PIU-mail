<?php

namespace App\Owners;

use App\Jobs\PollTracerfyTrace;
use App\Jobs\SubmitTracerfyTrace;
use App\Models\HomeOwner;
use App\Models\TargetArea;
use App\Models\Tenant;
use App\Models\TracerfyTrace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "Trace owners" on a Target Area (owner decision 2026-12-12): sends the
 * area's homes to Tracerfy's API and saves the results like an upload.
 *
 * Sent: the same homes as "Download for Tracerfy" (never suppressed, county
 * off or Daniel's Law), minus homes that already have an owner name younger
 * than piu.owners.name_max_age_days. Homes whose town is a county code
 * ("MUNI 61") are sent with their ZIP, with a warning that they may miss.
 *
 * Credits are spent only by submit(), which runs only after Office presses
 * Confirm with the home count it was shown. One trace per company at a time.
 */
final class TracerfyTraces
{
    public function __construct(private readonly TracerfyCsv $csv) {}

    /**
     * What a press would send now.
     *
     * @return array{rows: list<array{piu_parcel_id: string, address: string, city: string, state: string, zip: string}>, homes: int, skipped_named: int, code_cities: int, credits: int, trace_type: string, practice: bool}
     */
    public function plan(TargetArea $area): array
    {
        $rows = $this->csv->rows($area);
        $fresh = HomeOwner::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)
            ->whereIn('parcel_id', array_column($rows, 'piu_parcel_id'))
            ->where('traced_at', '>=', now()->subDays((int) config('piu.owners.name_max_age_days')))
            ->pluck('parcel_id')->flip();
        $send = array_values(array_filter($rows, fn ($r) => ! isset($fresh[$r['piu_parcel_id']])));
        $type = self::traceType();

        return [
            'rows' => $send,
            'homes' => count($send),
            'skipped_named' => count($rows) - count($send),
            'code_cities' => count(array_filter($send, fn ($r) => TracerfyCsv::cityIsCode($r['city']))),
            'credits' => count($send) * (int) (config('piu.tracerfy.credits_per_home')[$type] ?? 2),
            'trace_type' => $type,
            'practice' => TracerfyClient::practice(),
        ];
    }

    /** Office pressed Confirm. $homes is the count the confirm screen showed. */
    public function start(TargetArea $area, ?User $user, int $homes): TracerfyTrace
    {
        $tenant = Tenant::query()->findOrFail($area->tenant_id);
        if ($tenant->tracerfyKey() === null) {
            throw new InvalidArgumentException('No Tracerfy API key is saved for this company (admin > Tenants).');
        }
        $plan = $this->plan($area);
        if ($plan['homes'] === 0) {
            throw new InvalidArgumentException('No homes to trace: every home here already has an owner name or can\'t be mailed.');
        }
        if ($plan['homes'] !== $homes) {
            throw new InvalidArgumentException("The homes to trace changed ({$plan['homes']} now, not {$homes}). Look again and confirm.");
        }

        $trace = DB::transaction(function () use ($tenant, $area, $user, $plan) {
            Tenant::query()->whereKey($tenant->id)->lockForUpdate()->first(); // one press at a time per company
            if (TracerfyTrace::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereIn('status', TracerfyTrace::ACTIVE)->exists()) {
                throw new InvalidArgumentException('A Tracerfy trace is already running for this company. Wait for it to finish.');
            }

            return TracerfyTrace::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'target_area_id' => $area->id,
                'user_id' => $user?->id,
                'status' => TracerfyTrace::SENDING,
                'trace_type' => $plan['trace_type'],
                'practice' => $plan['practice'],
                'homes' => $plan['homes'],
                'credits_estimate' => $plan['credits'],
                'rows' => $plan['rows'],
            ]);
        });
        SubmitTracerfyTrace::dispatch($trace->id);

        return $trace;
    }

    /** Send the homes to Tracerfy (SPENDS CREDITS). Never retried. */
    public function submit(TracerfyTrace $trace): void
    {
        if ($trace->status !== TracerfyTrace::SENDING || $trace->queue_id !== null) {
            return;
        }
        try {
            $queueId = $this->client($trace)->trace(TracerfyCsv::toCsv($trace->rows), $trace->trace_type, self::fileName($trace));
        } catch (Throwable $e) {
            // Never retried. If Tracerfy timed out it may still have started, so say where to look.
            $reached = ! str_starts_with($e->getMessage(), 'Could not reach');
            $this->fail($trace, $e->getMessage().($reached ? '' : ' Check tracerfy.com before pressing again: the trace may have started.'));

            return;
        }
        $trace->forceFill(['queue_id' => $queueId, 'status' => TracerfyTrace::WAITING, 'submitted_at' => now()])->save();
        PollTracerfyTrace::dispatch($trace->id)->delay(now()->addSeconds((int) config('piu.tracerfy.poll_seconds')));
    }

    /** Check Tracerfy once. Returns true when the trace is finished (done or failed). */
    public function poll(TracerfyTrace $trace): bool
    {
        if ($trace->status !== TracerfyTrace::WAITING) {
            return true;
        }
        $trace->increment('polls');
        try {
            $client = $this->client($trace);
            $q = $client->queue((string) $trace->queue_id);
            if ($q === null || $q['pending'] || $q['download_url'] === null) {
                if ($trace->submitted_at->lt(now()->subHours((int) config('piu.tracerfy.max_wait_hours')))) {
                    $this->fail($trace, "Tracerfy's results were not ready after ".config('piu.tracerfy.max_wait_hours')." hours (queue {$trace->queue_id}). Download them on tracerfy.com and use Upload results.");

                    return true;
                }

                return false;
            }
            $csv = TracerfyCsv::withParcelIds($client->download($q['download_url']), $trace->rows);
            $result = $this->csv->import($trace->area()->withoutGlobalScopes()->firstOrFail(), $csv, save: ! $trace->practice);
        } catch (Throwable $e) {
            // A read failed: try again next time, unless it keeps failing past the wait limit.
            if ($trace->submitted_at->lt(now()->subHours((int) config('piu.tracerfy.max_wait_hours')))) {
                $this->fail($trace, mb_substr($e->getMessage(), 0, 400));

                return true;
            }

            return false;
        }

        $trace->forceFill([
            'status' => TracerfyTrace::DONE,
            'credits_deducted' => $q['credits_deducted'],
            'result' => $result,
            'error' => null,
            'finished_at' => now(),
        ])->save();

        return true;
    }

    /** The file name Tracerfy sees: the Target Area's name, e.g. AMY-MERCER-2612-01.csv. */
    public static function fileName(TracerfyTrace $trace): string
    {
        $name = (string) $trace->area()->withoutGlobalScopes()->value('name');
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $name), '-.');

        return ($safe !== '' ? $safe : 'piu-mail-trace').'.csv';
    }

    public static function traceType(): string
    {
        $type = (string) config('piu.tracerfy.trace_type');

        return array_key_exists($type, (array) config('piu.tracerfy.credits_per_home')) ? $type : 'advanced';
    }

    private function client(TracerfyTrace $trace): TracerfyClient
    {
        $key = Tenant::query()->find($trace->tenant_id)?->tracerfyKey();
        if ($key === null) {
            throw new RuntimeException('No Tracerfy API key is saved for this company.');
        }

        return new TracerfyClient($key);
    }

    private function fail(TracerfyTrace $trace, string $error): void
    {
        $trace->forceFill(['status' => TracerfyTrace::FAILED, 'error' => mb_substr($error, 0, 500), 'finished_at' => now()])->save();
    }
}
