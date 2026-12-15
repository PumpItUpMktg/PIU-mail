<?php

namespace App\Mail;

use App\Models\Parcel;
use App\Models\SmsConsent;
use App\Models\SmsMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A text to the company's number that a person should read (a reply, or a stop worded in a sentence). */
class TextInReplyMail extends Mailable
{
    use Queueable;

    public function __construct(public string $messageId) {}

    public function envelope(): Envelope
    {
        $m = SmsMessage::withoutGlobalScopes()->findOrFail($this->messageId);

        return new Envelope(subject: ($m->kind === SmsMessage::OPT_OUT ? 'Text opt-out from ' : 'Text from ').$m->from_number);
    }

    public function content(): Content
    {
        $m = SmsMessage::withoutGlobalScopes()->findOrFail($this->messageId);
        $consent = $m->sms_consent_id ? SmsConsent::withoutGlobalScopes()->find($m->sms_consent_id) : null;
        $parcel = $consent?->parcel_id ? Parcel::query()->find($consent->parcel_id) : null;

        return new Content(text: 'mail.text-in-reply', with: [
            'from' => $m->from_number,
            'to' => $m->to_number,
            'body' => $m->body,
            'at' => $m->received_at->timezone((string) config('piu.timezone'))->format('M j, Y g:i A'),
            'optOut' => $m->kind === SmsMessage::OPT_OUT,
            'home' => $parcel ? trim($parcel->site_address.', '.$parcel->site_zip) : null,
        ]);
    }
}
