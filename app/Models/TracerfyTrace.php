<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One "Trace owners" run on a Target Area through Tracerfy's API. Tenant-owned. */
class TracerfyTrace extends Model
{
    use BelongsToTenant, HasUlids;

    public const SENDING = 'sending';

    public const WAITING = 'waiting';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const ACTIVE = [self::SENDING, self::WAITING];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'result' => 'array', 'practice' => 'boolean',
            'submitted_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /** @return BelongsTo<TargetArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class, 'target_area_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
