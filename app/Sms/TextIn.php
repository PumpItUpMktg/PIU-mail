<?php

namespace App\Sms;

use App\Jobs\SyncTextInToJoby;
use App\Mail\TextInReplyMail;
use App\Models\HomeOwner;
use App\Models\MailingRecipient;
use App\Models\SmsConsent;
use App\Models\SmsMessage;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * One text that came in to a company's number (owner decision 2026-12-15).
 *
 * - The keyword alone (PUMP, any case, punctuation ignored) signs the phone up
 *   and gets the confirmation text back. Every text is kept word for word.
 * - STOP and Twilio's other stop words, or wording that plainly asks to stop
 *   ("stop texting me", "remove me"), sign it off. Twilio answers its own stop
 *   words and blocks later texts itself; we only record it.
 * - START or UNSTOP (or YES after a stop) signs it back up; Twilio answers.
 * - HELP and INFO: Twilio answers; we only record it.
 * - Anything else is a reply: kept and emailed to the company's reply address.
 *
 * The phone is matched to a mailed home by the traced phones, then sent to
 * Joby in the background (SyncTextInToJoby).
 */
final class TextIn
{
    /**
     * @param  array<string, mixed>  $post  Twilio's fields
     * @return string|null the text to send back, if any
     */
    public function receive(Tenant $tenant, array $post): ?string
    {
        $sid = (string) ($post['MessageSid'] ?? $post['SmsSid'] ?? '');
        if ($sid === '' || SmsMessage::withoutGlobalScopes()->where('message_sid', $sid)->exists()) {
            return null;   // Twilio sent the same text again: it was handled the first time
        }
        $from = (string) ($post['From'] ?? '');
        $body = mb_substr((string) ($post['Body'] ?? ''), 0, 1600);
        $phone = self::tenDigits($from);
        $consent = $phone === null ? null : SmsConsent::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('phone', $phone)->first();
        $kind = $this->kind($tenant, $body, strtoupper((string) ($post['OptOutType'] ?? '')), $consent);
        $reply = null;

        DB::transaction(function () use ($tenant, $phone, $kind, &$consent, &$reply, $sid, $from, $post, $body) {
            if ($phone !== null && in_array($kind, ['keyword', 'start', 'stop'], true)) {
                $consent ??= new SmsConsent(['tenant_id' => $tenant->id, 'phone' => $phone]);
                if ($kind === 'stop') {
                    $consent->status = SmsConsent::OPTED_OUT;
                    $consent->opted_out_at = now();
                } else {
                    $consent->status = SmsConsent::OPTED_IN;
                    $consent->opted_in_at = now();
                }
                if ($consent->parcel_id === null) {
                    $consent->fill($this->home($tenant, $phone));
                }
                $consent->save();
            }
            if ($kind === 'keyword') {
                $reply = str_replace(':sender', $tenant->smsSender(), (string) config('piu.sms.confirmation'));
            }

            SmsMessage::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'sms_consent_id' => $consent?->id,
                'message_sid' => $sid,
                'from_number' => mb_substr($from, 0, 20),
                'to_number' => mb_substr((string) ($post['To'] ?? ''), 0, 20),
                'body' => $body,
                'kind' => match ($kind) {
                    'keyword', 'start' => SmsMessage::OPT_IN,
                    'stop' => SmsMessage::OPT_OUT,
                    'help' => SmsMessage::HELP,
                    default => SmsMessage::REPLY,
                },
                'reply_body' => $reply,
                'received_at' => now(),
            ]);
        });

        $message = SmsMessage::withoutGlobalScopes()->where('message_sid', $sid)->first();
        if ($consent !== null && in_array($kind, ['keyword', 'start', 'stop'], true)) {
            SyncTextInToJoby::dispatch($consent->id);
        }
        // Replies, and stops worded in a sentence, go to a person.
        if ($message !== null && filled($tenant->sms_forward_email) && ($kind === 'reply' || ($kind === 'stop' && ! $this->isWord($body, (array) config('piu.sms.stop_words'))))) {
            Mail::to((string) $tenant->sms_forward_email)->queue(new TextInReplyMail($message->id));
            $message->forceFill(['forwarded_at' => now()])->save();
        }

        return $reply;
    }

    /** keyword | stop | start | help | reply */
    private function kind(Tenant $tenant, string $body, string $optOutType, ?SmsConsent $consent): string
    {
        if ($optOutType === 'STOP' || $this->isWord($body, (array) config('piu.sms.stop_words'))) {
            return 'stop';
        }
        if ($this->isWord($body, $tenant->smsKeywords())) {
            return 'keyword';
        }
        if ($optOutType === 'HELP' || $this->isWord($body, (array) config('piu.sms.help_words'))) {
            return 'help';
        }
        // YES is a START word at Twilio; it only signs a phone back up after a stop.
        if ($optOutType === 'START' || $this->isWord($body, ['START', 'UNSTOP'])
            || ($this->isWord($body, (array) config('piu.sms.start_words')) && $consent?->status === SmsConsent::OPTED_OUT)) {
            return 'start';
        }
        $lower = mb_strtolower(str_replace(['’', '‘'], "'", $body));
        foreach ((array) config('piu.sms.stop_phrases') as $phrase) {
            if (str_contains($lower, $phrase)) {
                return 'stop';
            }
        }

        return 'reply';
    }

    /** The whole text is one of the words (any case; spaces and punctuation around it ignored). */
    private function isWord(string $body, array $words): bool
    {
        $w = strtoupper(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $body)));

        return $w !== '' && in_array($w, array_map('strtoupper', $words), true);
    }

    /**
     * The mailed home whose traced phones include this one: the newest mailing
     * that went to it wins, else any home of this company with that phone.
     *
     * @return array<string, ?string>
     */
    private function home(Tenant $tenant, string $phone): array
    {
        $owners = HomeOwner::withoutGlobalScopes()->where('tenant_id', $tenant->id)
            ->where(fn ($q) => $q->where('primary_phone', $phone)->orWhereJsonContains('phones', [['number' => $phone]]))
            ->get(['id', 'parcel_id', 'target_area_id']);
        if ($owners->isEmpty()) {
            return [];
        }
        $mailed = MailingRecipient::query()
            ->join('mailings', 'mailings.id', '=', 'mailing_recipients.mailing_id')
            ->where('mailings.tenant_id', $tenant->id)
            ->where('mailings.test_mode', false)
            ->where('mailing_recipients.status', MailingRecipient::SUBMITTED)
            ->whereIn('mailing_recipients.parcel_id', $owners->pluck('parcel_id'))
            ->orderByDesc('mailings.mail_date')
            ->first(['mailing_recipients.parcel_id', 'mailings.id as mailing_id', 'mailings.target_area_id']);
        $owner = $mailed ? $owners->firstWhere('parcel_id', $mailed->parcel_id) : $owners->first();

        return [
            'home_owner_id' => $owner->id,
            'parcel_id' => $owner->parcel_id,
            'target_area_id' => $mailed->target_area_id ?? $owner->target_area_id,
            'mailing_id' => $mailed->mailing_id ?? null,
        ];
    }

    /** +19735550101 or 9735550101 -> 9735550101; anything else (not a US number) -> null. */
    public static function tenDigits(string $number): ?string
    {
        $d = (string) preg_replace('/\D/', '', $number);
        if (strlen($d) === 11 && $d[0] === '1') {
            $d = substr($d, 1);
        }

        return strlen($d) === 10 ? $d : null;
    }

    /** Any written US number -> +1XXXXXXXXXX, else the trimmed input. */
    public static function e164(string $number): string
    {
        $d = self::tenDigits($number);

        return $d !== null ? '+1'.$d : trim($number);
    }
}
