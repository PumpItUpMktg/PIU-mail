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
        return ['phones' => 'array', 'emails' => 'array', 'traced_at' => 'datetime', 'joby_pushed_at' => 'datetime', 'reviewed_at' => 'datetime', 'edited_at' => 'datetime', 'dropped' => 'array', 'email_checks' => 'array', 'phone_checks' => 'array'];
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

    /**
     * The phone for the Joby lead: the one a person chose, else the best kept
     * number by phoneRank() (active mobile, mobile, home VoIP, landline, app
     * number), Tracerfy's primary first within a rank. A number whose caller
     * name is someone else's goes after the rest; one whose caller name matches
     * an owner goes first within its rank. A number on a Do Not Call list or
     * flagged as a litigator never goes to Joby, even if picked.
     */
    public function jobyPhone(): ?string
    {
        return $this->bestPhones($this->joby_phone)[0] ?? null;
    }

    /** Joby's second phone: the person's pick if it is kept, callable and not the first, else the next best. */
    public function jobyPhone2(): ?string
    {
        $first = $this->jobyPhone();
        $pick = $this->joby_phone_2 !== $first ? $this->joby_phone_2 : null;
        $rest = array_values(array_filter($this->bestPhones($pick), fn ($n) => $n !== $first));

        return $rest[0] ?? null;
    }

    /**
     * Kept numbers that may be called, best first, with $pick (when kept and
     * callable) at the front.
     *
     * @return list<string>
     */
    private function bestPhones(?string $pick): array
    {
        $ranked = [];
        foreach ($this->keptPhones() as $i => $p) {
            $n = (string) $p['number'];
            if ($this->isDoNotCall($n)) {
                continue;
            }
            $match = $this->callerNameMatch($n);
            $ranked[] = [$n === $pick ? -1 : ($match === 'other' ? 1 : 0), $this->phoneRank($n),
                in_array($match, ['full', 'last'], true) ? 0 : 1, $n === $this->primary_phone ? 0 : 1, $i, $n];
        }
        sort($ranked);

        return array_column($ranked, 5);
    }

    /**
     * The checks on one number: dnc {national, state, states, litigator,
     * clean, checked_at}, line {valid, type, carrier, checked_at}, status
     * {status, checked_at}, name {name, type, checked_at} (caller name),
     * reassigned {answer, since, checked_at}; each part only once it has run.
     *
     * @return array{dnc?: array<string, mixed>, line?: array<string, mixed>, status?: array<string, mixed>, name?: array<string, mixed>, reassigned?: array<string, mixed>}|null
     */
    public function phoneCheck(string $number): ?array
    {
        $c = ((array) $this->phone_checks)[$number] ?? null;

        return is_array($c) ? $c : null;
    }

    /**
     * How the caller name on a number compares with the owners: full (last and
     * first name), last (last name only), other (someone else's name), or
     * null when there is no caller name yet or it isn't a person's name.
     */
    public function callerNameMatch(string $number): ?string
    {
        $name = $this->phoneCheck($number)['name']['name'] ?? null;
        if (! is_string($name) || $name === '') {
            return null;
        }

        return self::nameMatch($name, [
            [$this->first_name, $this->last_name],
            [$this->second_first_name, $this->second_last_name],
        ]);
    }

    /**
     * Compare a caller name (CNAM: upper case, often "LAST FIRST" or
     * "LAST,FIRST", cut at 15 characters) with owner names.
     *
     * @param  list<array{0: ?string, 1: ?string}>  $people  [first, last] pairs
     */
    public static function nameMatch(string $cnam, array $people): ?string
    {
        $words = self::nameWords($cnam);
        if ($words === [] || array_intersect($words, ['WIRELESS', 'CALLER', 'CELLULAR', 'CELL', 'UNAVAILABLE', 'UNKNOWN', 'PRIVATE', 'ANONYMOUS']) !== []) {
            return null;
        }
        // The carrier cuts names at 15 characters, so the last word may be only the start of a name.
        $cut = mb_strlen(trim($cnam)) >= 15;
        $has = function (string $want) use ($words, $cut): bool {
            foreach ($words as $i => $w) {
                if ($w === $want || ($cut && $i === count($words) - 1 && strlen($w) >= 3 && str_starts_with($want, $w))) {
                    return true;
                }
            }

            return false;
        };
        $best = 'other';
        foreach ($people as [$first, $last]) {
            $lastWords = array_values(array_filter(self::nameWords((string) $last), fn ($w) => strlen($w) > 1));
            if ($lastWords === []) {
                continue;
            }
            $lastHit = array_filter($lastWords, $has) === $lastWords || $has(implode('', $lastWords));
            if (! $lastHit) {
                continue;
            }
            $firstWord = self::nameWords((string) $first)[0] ?? null;
            $firstHit = $firstWord !== null && ($has($firstWord)
                || in_array(substr($firstWord, 0, 1), array_filter($words, fn ($w) => strlen($w) === 1), true));
            if ($firstHit) {
                return 'full';
            }
            $best = 'last';
        }
        // "NEWARK NJ" and the like: a place, not a person.
        if ($best === 'other' && count($words) <= 3 && strlen((string) end($words)) === 2) {
            return null;
        }

        return $best;
    }

    /** @return list<string> upper-case words of a name, letters only */
    private static function nameWords(string $name): array
    {
        $ascii = (string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name);

        return preg_split('/[^A-Z]+/', strtoupper(str_replace("'", '', $ascii)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** On a federal or state Do Not Call list, or a known litigator: never sent to Joby. */
    public function isDoNotCall(string $number): bool
    {
        $dnc = $this->phoneCheck($number)['dnc'] ?? null;

        return is_array($dnc) && ($dnc['clean'] ?? true) === false;
    }

    /**
     * Lower is better: active mobile 0, other mobile 1, home VoIP 2, landline
     * 3, app number (non-fixed VoIP) 4, anything else 5. A number Twilio hasn't
     * typed yet goes by Tracerfy's type (mobile 1, else 3).
     */
    public function phoneRank(string $number): int
    {
        $c = $this->phoneCheck($number);
        $type = $c['line']['type'] ?? null;
        if ($type === null) {
            foreach ((array) $this->phones as $p) {
                if (($p['number'] ?? null) === $number) {
                    $t = strtolower((string) ($p['type'] ?? ''));

                    return str_contains($t, 'mobile') || str_contains($t, 'wireless') ? 1 : 3;
                }
            }

            return 3;
        }

        return match ($type) {
            'mobile' => in_array($c['status']['status'] ?? null, ['active', 'reachable'], true) ? 0 : 1,
            'fixedVoip' => 2,
            'landline' => 3,
            'nonFixedVoip' => 4,
            default => 5,
        };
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
     * The owner's mailing address is this home. Same house number, and either
     * the same ZIP with the street starting the same, or the same street name
     * with a ZIP in the same postal area (first 3 digits) and the same state.
     * Loose on purpose: Tracerfy writes the postal form ("102 Merry Met Dr",
     * "100 Deer Creek Xing") where the assessor has "102 MERRYMET FARM DR" /
     * "100 DEER CREEK CROSSING". The city is never compared, and the ZIP may
     * differ, because the post office town and ZIP often aren't the township's
     * (a Buckingham, PA home gets mail as Doylestown 18902), and our site ZIP
     * comes from the Census ZIP map, not the post office.
     */
    public function livesAt(Parcel $parcel): bool
    {
        [$mailNo, $mailStreet] = self::splitStreet($this->mail_address);
        [$siteNo, $siteStreet] = self::splitStreet($parcel->site_address);
        $zip = fn (?string $z) => substr((string) preg_replace('/\D/', '', (string) $z), 0, 5);
        $mailZip = $zip($this->mail_zip);
        $siteZip = $zip($parcel->site_zip);
        if ($mailNo === '' || $mailNo !== $siteNo || $mailStreet === '' || $siteStreet === ''
            || strlen($mailZip) !== 5 || strlen($siteZip) !== 5) {
            return false;
        }
        if ($mailZip === $siteZip && substr($mailStreet, 0, 5) === substr($siteStreet, 0, 5)) {
            return true;
        }
        $state = fn (?string $s) => strtoupper(trim((string) $s));
        $sameState = $state($this->mail_state) === '' || $state($parcel->state) === '' || $state($this->mail_state) === $state($parcel->state);
        $name = self::streetName($this->mail_address);

        return $sameState && substr($mailZip, 0, 3) === substr($siteZip, 0, 3)
            && $name !== '' && $name === self::streetName($parcel->site_address);
    }

    /** Street suffixes dropped from a street name, long and postal forms. */
    private const SUFFIXES = ['ST', 'STREET', 'STR', 'AVE', 'AVENUE', 'AV', 'RD', 'ROAD', 'DR', 'DRIVE', 'LN', 'LANE', 'CT', 'COURT',
        'PL', 'PLACE', 'BLVD', 'BOULEVARD', 'TER', 'TERR', 'TERRACE', 'CIR', 'CIRCLE', 'PKWY', 'PARKWAY', 'HWY', 'HIGHWAY', 'WAY',
        'TRL', 'TRAIL', 'XING', 'CROSSING', 'PIKE', 'TPKE', 'TURNPIKE', 'SQ', 'SQUARE', 'LOOP', 'PATH', 'RUN', 'ROW', 'ALY', 'ALLEY'];

    /**
     * The street's name alone, for an exact compare: "102 N. Main Street Apt 2"
     * -> "MAIN". House number, leading direction, unit and suffix dropped.
     */
    public static function streetName(?string $street): string
    {
        $s = strtoupper(trim((string) $street));
        $s = (string) preg_replace('/\s+(APT|UNIT|STE|SUITE|#)\b.*$|\s*#.*$/', '', $s);
        if (! preg_match('/^\d+[A-Z]?\s+(.*)$/', $s, $m)) {
            return '';
        }
        $words = array_values(array_filter(preg_split('/\s+/', (string) preg_replace('/[^A-Z0-9 ]/', ' ', str_replace(['.', "'"], '', $m[1]))) ?: [], fn ($w) => $w !== ''));
        if (count($words) > 1 && in_array($words[0], ['N', 'S', 'E', 'W', 'NORTH', 'SOUTH', 'EAST', 'WEST'], true)) {
            array_shift($words);
        }
        if (count($words) > 1 && in_array($words[count($words) - 1], self::SUFFIXES, true)) {
            array_pop($words);
        }

        return implode('', $words);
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
