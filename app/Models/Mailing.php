<?php

namespace App\Models;

use App\Enums\MailingStatus;
use App\Enums\PostcardSize;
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
        return ['status' => MailingStatus::class, 'mail_date' => 'date', 'sequence' => 'integer', 'test_mode' => 'boolean',
            'estimated_cost' => 'float', 'size' => PostcardSize::class, 'dispatched_at' => 'datetime', 'completed_at' => 'datetime', 'cancelled_at' => 'datetime',
            'joby_push_started_at' => 'datetime', 'joby_pushed_at' => 'datetime', 'joby_push_summary' => 'array'];
    }

    /** @return BelongsTo<TargetArea, $this> */
    public function targetArea(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class);
    }

    /** @return BelongsTo<PostcardDesign, $this> */
    public function design(): BelongsTo
    {
        return $this->belongsTo(PostcardDesign::class, 'postcard_design_id');
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** @return HasMany<MailingRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(MailingRecipient::class);
    }
}
