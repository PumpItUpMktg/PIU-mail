<?php

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A Joby job (lead) as PIU-mail sees it: address, status, dates, money, and the
 * owner-name check result. Never the client's name, phone or email.
 */
class JobyJob extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lead_at' => 'datetime', 'joby_created_at' => 'datetime', 'joby_updated_at' => 'datetime',
            'status_changed_at' => 'datetime', 'done_at' => 'datetime', 'dismissed_at' => 'datetime',
            'attributed_at' => 'datetime', 'revenue' => 'float', 'invoiced' => 'float', 'field_workers' => 'array',
            'name_checked_at' => 'datetime', 'neighbor_lead' => 'boolean', 'money_checked_at' => 'datetime', 'auto_area_queued_at' => 'datetime',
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

    /**
     * The jobs this user may see: a tech only the jobs Joby assigns to their
     * field worker (primary or helper); a tech not linked yet sees none.
     *
     * @param  Builder<JobyJob>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->role !== Role::Tech) {
            return;
        }
        if (blank($user->joby_field_worker_id)) {
            $query->whereRaw('false');

            return;
        }
        $query->whereRaw('field_workers @> ?::jsonb', [json_encode([['id' => $user->joby_field_worker_id]])]);
    }

    /**
     * Joby field workers seen on this company's jobs, as [id => first name]
     * (the Team page's picker; no Joby call needed).
     *
     * @return array<string, string>
     */
    public static function knownFieldWorkers(string $tenantId): array
    {
        return collect(DB::select(
            "select w->>'id' as id, max(w->>'first') as first from joby_jobs, jsonb_array_elements(coalesce(field_workers, '[]'::jsonb)) w
             where tenant_id = ? and w->>'id' is not null group by w->>'id' order by 2, 1",
            [$tenantId],
        ))->mapWithKeys(fn ($r) => [$r->id => ($r->first ?: 'Unnamed').' ('.substr($r->id, 0, 8).')'])->all();
    }

    public function oneLineAddress(): string
    {
        return trim(implode(', ', array_filter([trim($this->address.' '.$this->unit), $this->city, trim($this->state.' '.$this->postal_code)])));
    }
}
