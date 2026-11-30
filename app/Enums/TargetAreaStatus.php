<?php

namespace App\Enums;

/** Approval and sending arrive in relay 03; relay 02 creates drafts. */
enum TargetAreaStatus: string
{
    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Archived = 'archived';
}
