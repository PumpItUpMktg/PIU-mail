<?php

namespace App\Jobs;

use App\Joby\NeighborPush;
use App\Models\Mailing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Office pressed "Add to Joby" on a mailing. One run, never retried (a retry could add leads twice). */
class PushNeighborsToJoby implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $mailingId) {}

    public function handle(NeighborPush $push): void
    {
        $mailing = Mailing::withoutGlobalScopes()->find($this->mailingId);
        if ($mailing === null) {
            return;
        }
        try {
            $push->run($mailing);
        } catch (Throwable $e) {
            $mailing->forceFill(['joby_pushed_at' => now(), 'joby_push_summary' => ['error' => mb_substr($e->getMessage(), 0, 300)]])->save();
        }
    }
}
