<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Tracerfy email-to-home lookup on a website visitor ("Find home" in
 * admin > Website visitors (SQID)), with Tracerfy's answer kept whole.
 */
class SqidEmailLookup extends Model
{
    use BelongsToTenant, HasUlids;

    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'response' => 'array',
            'credits_deducted' => 'integer',
        ];
    }

    /** @return BelongsTo<SqidEvent, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(SqidEvent::class, 'sqid_event_id')->withoutGlobalScopes();
    }

    /** "Jane Doe, 12 Main St, Morristown NJ 07960", "Not found" or the error. */
    public function summary(): string
    {
        return match ($this->status) {
            self::FOUND => trim(implode(', ', array_filter([
                $this->full_name,
                $this->street,
                trim("{$this->city} {$this->state} {$this->zip}"),
            ]))) ?: 'Found a person, with no mailing address',
            self::NOT_FOUND => 'Not found',
            default => 'Failed: '.$this->error,
        };
    }
}
