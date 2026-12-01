<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Joby job (lead) as PIU-mail sees it: address, status, dates, money. Never a name, phone or email. */
class JobyJob extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lead_at' => 'datetime', 'joby_created_at' => 'datetime', 'joby_updated_at' => 'datetime',
            'status_changed_at' => 'datetime', 'done_at' => 'datetime', 'dismissed_at' => 'datetime',
            'attributed_at' => 'datetime', 'revenue' => 'float', 'invoiced' => 'float',
        ];
    }

    /** @return BelongsTo<Mailing, $this> */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(Mailing::class);
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function oneLineAddress(): string
    {
        return trim(implode(', ', array_filter([trim($this->address.' '.$this->unit), $this->city, trim($this->state.' '.$this->postal_code)])));
    }
}
