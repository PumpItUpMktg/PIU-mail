<?php

namespace App\Jobs;

use App\Enums\MailingStatus;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Hands a scheduled mailing to Lob: one SendPostcard job per home. Safe to run twice. */
class SendMailing implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $mailingId) {}

    public function handle(): void
    {
        $mailing = Mailing::withoutGlobalScopes()->find($this->mailingId);
        if ($mailing === null || $mailing->status !== MailingStatus::Scheduled) {
            return;
        }

        $mailing->update(['status' => MailingStatus::Sending, 'dispatched_at' => now()]);

        MailingRecipient::where('mailing_id', $mailing->id)->where('status', MailingRecipient::PENDING)
            ->orderBy('id')->pluck('id')
            ->each(fn (int $id) => SendPostcard::dispatch($id));

        SendPostcard::finishIfDone($mailing->id);
    }
}
