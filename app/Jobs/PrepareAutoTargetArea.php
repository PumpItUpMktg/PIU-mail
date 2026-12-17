<?php

namespace App\Jobs;

use App\Models\TargetArea;
use App\Models\TracerfyTrace;
use App\Owners\EmailChecks;
use App\Owners\PhoneChecks;
use App\Owners\TracerfyClient;
use App\Owners\TracerfyTraces;
use App\Support\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use InvalidArgumentException;

/**
 * After an automatic Target Area is made: trace its owners with Tracerfy, then
 * check their emails with ZeroBounce, then (once that has finished, since both
 * save to the same owners) check their phones: Tracerfy DNC, then Twilio. Each step is started once, the same way
 * Office's confirm press starts it (the spending jobs are never retried).
 * While another trace runs for the company, this waits its turn. A step that
 * can't run (no key, nothing to send, practice mode) is noted on the area and
 * left for Office to run by hand. This job only looks and starts; it re-queues
 * itself rather than retrying.
 */
class PrepareAutoTargetArea implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $areaId) {}

    public function handle(TracerfyTraces $traces, EmailChecks $checks, PhoneChecks $phones, CurrentTenant $tenant): void
    {
        $area = TargetArea::withoutGlobalScopes()->find($this->areaId);
        if ($area === null || $area->auto_steps === null) {
            return;
        }
        $tenant->set($area->tenant_id);
        try {
            $this->step($area, $traces, $checks, $phones);
        } finally {
            $tenant->clear();
        }
    }

    private function step(TargetArea $area, TracerfyTraces $traces, EmailChecks $checks, PhoneChecks $phones): void
    {
        $steps = (array) $area->auto_steps;
        $now = now()->toIso8601String();
        // Which checks run by themselves: set from the company's AreaRules when
        // the area was made (areas made before the rules existed run all three).
        $on = fn (string $check) => (bool) ($steps['checks'][$check] ?? true);
        $off = ['state' => 'skipped', 'note' => 'Turned off in the company\'s target area rules; run it by hand if wanted.', 'at' => $now];

        if (! isset($steps['trace'])) {
            if (! $on('trace')) {
                $steps['trace'] = $off;
            } elseif (TracerfyClient::practice()) {
                $steps['trace'] = ['state' => 'skipped', 'note' => 'Tracerfy is in practice mode; trace owners by hand.', 'at' => $now];
            } elseif (TracerfyTrace::withoutGlobalScopes()->where('tenant_id', $area->tenant_id)->whereIn('status', TracerfyTrace::ACTIVE)->exists()) {
                $this->waitOrGiveUp($area, $steps, 'trace', 'Another owner trace was still running; trace owners by hand.');

                return;
            } else {
                try {
                    $trace = $traces->start($area, null, $traces->plan($area)['homes']);
                    $steps['trace'] = ['state' => 'started', 'trace_id' => $trace->id, 'homes' => $trace->homes, 'at' => $now];
                } catch (InvalidArgumentException $e) {
                    $steps['trace'] = ['state' => 'skipped', 'note' => $e->getMessage(), 'at' => $now];
                }
            }
            $this->save($area, $steps);
        }

        if (($steps['trace']['state'] ?? null) === 'started') {
            $trace = TracerfyTrace::withoutGlobalScopes()->find($steps['trace']['trace_id'] ?? null);
            if ($trace !== null && in_array($trace->status, TracerfyTrace::ACTIVE, true)) {
                $this->again($area);

                return;
            }
            $steps['trace']['state'] = $trace?->status === TracerfyTrace::DONE ? 'done' : 'failed';
            $steps['trace']['note'] = $trace?->status === TracerfyTrace::DONE ? null : ($trace?->error ?? 'The trace was not found.');
            $this->save($area, $steps);
        }

        if (! isset($steps['emails'])) {
            if (! $on('emails')) {
                $steps['emails'] = $off;
            } else {
                $count = $checks->plan($area)['count'];
                try {
                    if ($count === 0) {
                        throw new InvalidArgumentException('The traced owners have no emails to check.');
                    }
                    $n = $checks->start($area, $count);
                    $steps['emails'] = ['state' => 'started', 'count' => $n, 'at' => $now];
                } catch (InvalidArgumentException $e) {
                    $steps['emails'] = ['state' => 'skipped', 'note' => $e->getMessage(), 'at' => $now];
                }
            }
            $this->save($area, $steps);
        }

        if (($steps['emails']['state'] ?? null) === 'started') {
            if (in_array(EmailChecks::status($area)['state'] ?? null, ['queued', 'running'], true)) {
                $this->again($area);

                return;
            }
            $steps['emails']['state'] = 'done';
            $this->save($area, $steps);
        }

        if (! isset($steps['phones'])) {
            if (! $on('phones')) {
                $steps['phones'] = $off;
            } else {
                $count = $phones->plan($area)['count'];
                try {
                    if ($count === 0) {
                        throw new InvalidArgumentException('The traced owners have no phones to check.');
                    }
                    $n = $phones->start($area, $count);
                    $steps['phones'] = ['state' => 'started', 'count' => $n, 'at' => $now];
                } catch (InvalidArgumentException $e) {
                    $steps['phones'] = ['state' => 'skipped', 'note' => $e->getMessage(), 'at' => $now];
                }
            }
            $this->save($area, $steps);
        }
    }

    /** @param  array<string, mixed>  $steps */
    private function waitOrGiveUp(TargetArea $area, array $steps, string $key, string $note): void
    {
        $since = CarbonImmutable::parse($steps['made_at'] ?? now());
        if ($since->lt(now()->subHours((int) config('piu.auto_areas.max_wait_hours')))) {
            $steps[$key] = ['state' => 'skipped', 'note' => $note, 'at' => now()->toIso8601String()];
            $this->save($area, $steps);
            self::dispatch($area->id); // go on to the email check

            return;
        }
        $this->again($area);
    }

    private function again(TargetArea $area): void
    {
        self::dispatch($area->id)->delay(now()->addMinutes((int) config('piu.auto_areas.wait_minutes')));
    }

    /** @param  array<string, mixed>  $steps */
    private function save(TargetArea $area, array $steps): void
    {
        $area->forceFill(['auto_steps' => $steps])->save();
    }
}
