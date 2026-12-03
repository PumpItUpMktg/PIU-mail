<?php

namespace App\Models;

use App\Enums\CountyStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Registry of counties (NJ and PA) for parcel import status / refresh /
 * failures. Pennsylvania keys carry the state ("CUMBERLAND PA").
 * mailing_enabled = false keeps a county's homes out of every mailing.
 */
class County extends Model
{
    use HasUlids;

    protected $fillable = ['name', 'fips', 'state', 'status', 'loaded_at', 'source_pub_date', 'row_count', 'last_error', 'mailing_enabled', 'data_note'];

    protected function casts(): array
    {
        return [
            'status' => CountyStatus::class,
            'loaded_at' => 'datetime',
            'source_pub_date' => 'date',
            'row_count' => 'integer',
            'mailing_enabled' => 'boolean',
        ];
    }

    /**
     * County keys whose homes may not be mailed.
     *
     * @return list<string>
     */
    public static function mailingDisabledKeys(): array
    {
        return self::query()->where('mailing_enabled', false)->pluck('name')->all();
    }

    /** "Northampton County, PA" / "Morris County" for people. */
    public function label(): string
    {
        $base = preg_replace('/ PA$/', '', $this->name);

        return ucwords(strtolower((string) $base)).' County'.($this->state === 'PA' ? ', PA' : '');
    }

    /** "york", "York County", "YORK PA" => "YORK PA". */
    public static function paKey(string $name): string
    {
        $n = self::normalizeName((string) preg_replace('/,?\s+(PA|PENNSYLVANIA)$/i', '', trim($name)));

        return $n.' PA';
    }

    public static function normalizeName(string $name): string
    {
        $name = strtoupper(trim($name));

        return trim((string) preg_replace('/\s+COUNTY$/', '', $name));
    }
}
