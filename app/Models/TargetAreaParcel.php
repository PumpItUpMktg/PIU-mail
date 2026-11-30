<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TargetAreaParcel extends Model
{
    public const SOURCE_SUGGESTED = 'suggested';

    public const SOURCE_MANUAL = 'manual';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['score' => 'float', 'distance_m' => 'integer', 'included' => 'boolean'];
    }

    /** @return BelongsTo<TargetArea, $this> */
    public function targetArea(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }
}
