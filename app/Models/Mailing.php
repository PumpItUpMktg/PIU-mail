<?php

namespace App\Models;

use App\Enums\MailingStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One send of a Target Area ({AREA}-S{n}). Sent through Lob in relay 04. */
class Mailing extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => MailingStatus::class, 'mail_date' => 'date', 'sequence' => 'integer'];
    }

    /** @return BelongsTo<TargetArea, $this> */
    public function targetArea(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class);
    }

    /** @return HasMany<MailingRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(MailingRecipient::class);
    }
}
