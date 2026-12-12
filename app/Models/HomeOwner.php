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
        return ['phones' => 'array', 'emails' => 'array', 'traced_at' => 'datetime', 'joby_pushed_at' => 'datetime', 'reviewed_at' => 'datetime', 'edited_at' => 'datetime', 'dropped' => 'array', 'email_checks' => 'array'];
    }

    public function isApproved(): bool
    {
        return $this->review_status === self::APPROVED;
    }

    /** @return list<array{number: string, type: string}> phones nobody set aside */
    public function keptPhones(): array
    {
        $drop = (array) ($this->dropped['phones'] ?? []);

        return array_values(array_filter((array) $this->phones, fn ($p) => ! in_array($p['number'] ?? '', $drop, true)));
    }

    /** @return list<string> emails nobody set aside */
    public function keptEmails(): array
    {
        $drop = (array) ($this->dropped['emails'] ?? []);

        return array_values(array_filter((array) $this->emails, fn ($e) => ! in_array($e, $drop, true)));
    }

    /** The phone for the Joby lead: the one a person chose, else the first mobile, else Tracerfy's primary, else the first kept. */
    public function jobyPhone(): ?string
    {
        $kept = $this->keptPhones();
        $numbers = array_column($kept, 'number');
        if ($this->joby_phone !== null && in_array($this->joby_phone, $numbers, true)) {
            return $this->joby_phone;
        }
        foreach ($kept as $p) {
            if (str_contains(strtolower((string) ($p['type'] ?? '')), 'mobile')) {
                return $p['number'];
            }
        }
        if ($this->primary_phone !== null && in_array($this->primary_phone, $numbers, true)) {
            return $this->primary_phone;
        }

        return $numbers[0] ?? null;
    }

    /**
     * Joby's second phone: the one a person chose (kept and not the first), else
     * the next kept mobile, else the next kept number.
     */
    public function jobyPhone2(): ?string
    {
        $first = $this->jobyPhone();
        $others = array_values(array_filter($this->keptPhones(), fn ($p) => $p['number'] !== $first));
        $numbers = array_column($others, 'number');
        if ($this->joby_phone_2 !== null && in_array($this->joby_phone_2, $numbers, true)) {
            return $this->joby_phone_2;
        }
        foreach ($others as $p) {
            if (str_contains(strtolower((string) ($p['type'] ?? '')), 'mobile')) {
                return $p['number'];
            }
        }

        return $numbers[0] ?? null;
    }

    /** The email for the Joby lead: the one a person chose, else the first kept. */
    /**
     * The one email Joby gets: the person's pick if still kept; otherwise
     * the best ZeroBounce result (valid, most recently used first, then
     * catch-all, then unknown or not yet checked), keeping Tracerfy's order
     * within a rank.
     */
    public function jobyEmail(): ?string
    {
        $kept = $this->keptEmails();
        if ($this->joby_email !== null && in_array($this->joby_email, $kept, true)) {
            return $this->joby_email;
        }
        $ranked = [];
        foreach ($kept as $i => $email) {
            $ranked[] = [$this->emailRank($email), $i, $email];
        }
        sort($ranked);

        return $ranked[0][2] ?? null;
    }

    /** @return array{status: string, sub_status: ?string, active_in_days: ?string, checked_at?: string}|null */
    public function emailCheck(string $email): ?array
    {
        $c = ((array) $this->email_checks)[$email] ?? null;

        return is_array($c) ? $c : null;
    }

    /** Lower is better. Valid 0-6 by recent use, catch-all 10, unknown/unchecked 20, anything else 30. */
    public function emailRank(string $email): int
    {
        $c = $this->emailCheck($email);
        if ($c === null) {
            return 20;
        }

        return match ($c['status'] ?? null) {
            'valid' => match ((string) ($c['active_in_days'] ?? '')) {
                '30' => 0, '60' => 1, '90' => 2, '180' => 3, '365' => 4, '365+' => 5, default => 6,
            },
            'catch-all' => 10,
            'unknown' => 20,
            default => 30,
        };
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

    /** The second owner typed on the review page ("Jane Doe"), or null. */
    public function secondName(): ?string
    {
        $name = trim(self::titleCase($this->second_first_name).' '.self::titleCase($this->second_last_name));

        return $name === '' ? null : $name;
    }

    /**
     * Both owners as [first, last] for one name line: "John & Jane" + "Smith"
     * when they share a last name (or the second has none), else
     * "John Smith & Jane" + "Doe". One owner: their own first and last.
     *
     * @return array{0: string, 1: string}
     */
    public function nameParts(): array
    {
        $first = self::titleCase($this->first_name);
        $last = self::titleCase($this->last_name);
        $first2 = self::titleCase($this->second_first_name);
        $last2 = self::titleCase($this->second_last_name);
        if ($first2 === '' && $last2 === '') {
            return [$first, $last];
        }
        $sameLast = $last2 === '' || mb_strtolower($last2) === mb_strtolower($last);
        if ($sameLast && $first !== '' && $first2 !== '') {
            return [$first.' & '.$first2, $last];
        }
        $one = trim($first.' '.$last);
        $two = $sameLast ? trim($first2.' '.$last) : trim($first2.' '.$last2);
        // Split the combined line at the last word, so Joby's last name is the second owner's.
        $both = trim($one.' & '.$two, ' &');
        $at = mb_strrpos($both, ' ');

        return $at === false ? ['', $both] : [mb_substr($both, 0, $at), mb_substr($both, $at + 1)];
    }

    /** Both owners on one line ("John & Jane Smith", "John Smith & Jane Doe"), else the one owner. */
    public function displayName(): ?string
    {
        if ($this->fullName() === null) {
            return null;
        }
        $name = trim(implode(' ', $this->nameParts()));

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
     * The postcard's name line: "John & Jane Smith or Current Resident" (or
     * "Jane Smith or Current Resident" with one owner, or when both don't fit in
     * 40 characters) when the name is approved, the owner lives there and the
     * trace is fresh, else "Current Resident".
     */
    public static function addresseeFor(?self $owner, Parcel $parcel): string
    {
        $fresh = $owner?->traced_at !== null
            && $owner->traced_at->gte(now()->subDays((int) config('piu.owners.name_max_age_days', 365)));
        if ($fresh && $owner->fullName() !== null && $owner->isApproved() && $owner->livesAt($parcel)) {
            // Both owners when they fit Lob's name line, else the first owner alone.
            foreach ([$owner->displayName(), $owner->fullName()] as $name) {
                $line = $name.' or Current Resident';
                if (mb_strlen($line) <= self::NAME_MAX) {
                    return $line;
                }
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
