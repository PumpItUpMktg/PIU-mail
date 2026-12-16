<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** One SQID webhook delivery (a website visitor SQID identified), kept whole (Postgres jsonb, so key order may differ). */
class SqidEvent extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sandbox' => 'boolean', 'received_at' => 'datetime'];
    }
}
