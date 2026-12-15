<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Whether one phone may get texts from one company now (text-in opt-in,
 * owner decision 2026-12-15). The proof is the texts in sms_messages.
 */
class SmsConsent extends Model
{
    use BelongsToTenant, HasUlids;

    public const OPTED_IN = 'opted_in';

    public const OPTED_OUT = 'opted_out';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opted_in_at' => 'datetime', 'opted_out_at' => 'datetime', 'joby_synced_at' => 'datetime'];
    }

    public function isOptedIn(): bool
    {
        return $this->status === self::OPTED_IN;
    }

    /** @return HasMany<SmsMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<Mailing, $this> */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(Mailing::class);
    }
}
