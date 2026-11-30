<?php

namespace App\Models;

use App\Enums\TargetAreaEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One status change on a Target Area (table target_area_events). Append-only. */
class TargetAreaLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'target_area_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['event' => TargetAreaEvent::class, 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
