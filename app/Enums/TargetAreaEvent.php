<?php

namespace App\Enums;

enum TargetAreaEvent: string
{
    case Created = 'created';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case SentBack = 'sent_back';
    case Archived = 'archived';
    case Renamed = 'renamed';
    case MailingScheduled = 'mailing_scheduled';
    case MailingCancelled = 'mailing_cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::Submitted => 'Submitted for approval',
            self::Approved => 'Approved',
            self::SentBack => 'Sent back',
            self::Archived => 'Archived',
            self::Renamed => 'Renamed',
            self::MailingScheduled => 'Mailing scheduled',
            self::MailingCancelled => 'Mailing cancelled',
        };
    }
}
