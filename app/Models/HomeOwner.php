<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The owner of one home as one company bought it from Tracerfy: name, mailing
 * address, phones and emails (owner decision 2026-12-12). Tenant-owned.
 */
class HomeOwner extends Model
{
    use BelongsToTenant, HasUlids;

    /** Lob's limit for the name line. */
    public const NAME_MAX = 40;

    /** Review: a name is used on postcards and in Joby only once a person approves it. */
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['phones' => 'array', 'emails' => 'array', 'traced_at' => 'datetime', 'joby_pushed_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function isApproved(): bool
    {
        return $this->review_status === self::APPROVED;
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    public function fullName(): ?string
    {
        $name = trim(self::titleCase($this->first_name).' '.self::titleCase($this->last_name));

        return $name === '' ? null : $name;
    }

    /**
     * The owner's mailing address is this home: same house number, same ZIP,
     * and the street starts the same. Loose on purpose: Tracerfy writes the
     * postal form ("102 Merry Met Dr", "100 Deer Creek Xing") where the
     * assessor has "102 MERRYMET FARM DR" / "100 DEER CREEK CROSSING".
     */
    public function livesAt(Parcel $parcel): bool
    {
        [$mailNo, $mailStreet] = self::splitStreet($this->mail_address);
        [$siteNo, $siteStreet] = self::splitStreet($parcel->site_address);
        $zip = fn (?string $z) => substr((string) preg_replace('/\D/', '', (string) $z), 0, 5);

        return $mailNo !== '' && $mailNo === $siteNo
            && strlen($zip($this->mail_zip)) === 5 && $zip($this->mail_zip) === $zip($parcel->site_zip)
            && $mailStreet !== '' && $siteStreet !== ''
            && substr($mailStreet, 0, 5) === substr($siteStreet, 0, 5);
    }

    /** "102 Merry Met Dr" -> ["102", "MERRYMETDR"] (house number, street letters). */
    public static function splitStreet(?string $street): array
    {
        $s = strtoupper(trim((string) $street));
        if (! preg_match('/^(\d+)[A-Z]?\s+(.*)$/', $s, $m)) {
            return ['', ''];
        }
        $rest = (string) preg_replace('/^(N|S|E|W|NORTH|SOUTH|EAST|WEST)\s+/', '', $m[2]);

        return [ltrim($m[1], '0'), (string) preg_replace('/[^A-Z]/', '', $rest)];
    }

    /**
     * The postcard's name line: "Jane Smith or Current Resident" when the name
     * is approved, the owner lives there and the trace is fresh, else "Current Resident".
     */
    public static function addresseeFor(?self $owner, Parcel $parcel): string
    {
        $fresh = $owner?->traced_at !== null
            && $owner->traced_at->gte(now()->subDays((int) config('piu.owners.name_max_age_days', 365)));
        $name = $owner?->fullName();

        if ($fresh && $name !== null && $owner->isApproved() && $owner->livesAt($parcel)) {
            $line = $name.' or Current Resident';
            if (mb_strlen($line) <= self::NAME_MAX) {
                return $line;
            }
        }

        return 'Current Resident';
    }

    /** "SMITH" / "smith" -> "Smith"; "MCCOY" -> "Mccoy"; keeps O'Brien / Smith-Jones. */
    public static function titleCase(?string $s): string
    {
        $s = trim((string) $s);
        if ($s === '') {
            return '';
        }

        return $s === mb_strtoupper($s) || $s === mb_strtolower($s)
            ? mb_convert_case(mb_strtolower($s), MB_CASE_TITLE)
            : $s;
    }
}
