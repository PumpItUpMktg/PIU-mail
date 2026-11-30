<?php

namespace App\Enums;

/** Relay 04 drives these through Lob; relay 03 reads them for the frequency cap. */
enum MailingStatus: string
{
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';
    case Cancelled = 'cancelled';

    /** Statuses that count toward the frequency cap (anything not cancelled). */
    public static function countsTowardCap(): array
    {
        return [self::Scheduled->value, self::Sending->value, self::Sent->value];
    }
}
