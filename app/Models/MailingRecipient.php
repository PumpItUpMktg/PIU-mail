<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailingRecipient extends Model
{
    public const PENDING = 'pending';

    public const SUBMITTED = 'submitted';

    public const UNDELIVERABLE = 'undeliverable';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Recipients that were never mailed: they don't count toward the frequency cap. */
    public const NOT_MAILED = [self::UNDELIVERABLE, self::FAILED, self::CANCELLED];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['mail_date' => 'date', 'expected_delivery_date' => 'date', 'attempts' => 'integer', 'tracking_at' => 'datetime'];
    }

    /** @return BelongsTo<Mailing, $this> */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(Mailing::class);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }
}
