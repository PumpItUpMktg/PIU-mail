<?php

namespace App\Console\Commands;

use App\Enums\MailingStatus;
use App\Jobs\SendMailing;
use App\Models\Mailing;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Hands mailings whose mail date has come to Lob (scheduled daily). */
class DispatchMailings extends Command
{
    protected $signature = 'piu:dispatch-mailings';

    protected $description = 'Send scheduled mailings whose mail date is today or earlier';

    public function handle(): int
    {
        $due = Mailing::withoutGlobalScopes()
            ->where('status', MailingStatus::Scheduled)
            ->whereNull('dispatched_at')
            ->where('mail_date', '<=', CarbonImmutable::today(config('piu.timezone'))->toDateString())
            ->pluck('name', 'id');

        $due->keys()->each(fn (string $id) => SendMailing::dispatch($id));
        $this->info($due->isEmpty() ? 'No mailings due.' : 'Sent to Lob: '.$due->implode(', '));

        return self::SUCCESS;
    }
}
