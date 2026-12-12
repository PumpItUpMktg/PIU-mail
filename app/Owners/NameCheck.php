<?php

namespace App\Owners;

use App\Models\HomeOwner;

/**
 * Joby client's name vs the owner on file for the home the job matched
 * (owner decision 2026-12-12: a flag, never a block). Only the result is
 * kept; the Joby name is compared in memory and dropped.
 *
 *  - match:     same last name and same first name (or one first name starts the other: "Rob" / "Robert")
 *  - last_name: same last name, different first name (spouse, family member)
 *  - different: no shared last name (renter, recent sale or a wrong home match)
 *  - no_owner:  no owner name on file for that home yet
 *  - null:      Joby has no client name, or the job isn't matched to a home
 */
final class NameCheck
{
    public const MATCH = 'match';

    public const LAST_NAME = 'last_name';

    public const DIFFERENT = 'different';

    public const NO_OWNER = 'no_owner';

    public const LABELS = [
        self::MATCH => 'Owner',
        self::LAST_NAME => 'Same last name',
        self::DIFFERENT => 'Not the owner',
        self::NO_OWNER => 'No owner on file',
    ];

    public static function compare(?string $jobyFirst, ?string $jobyLast, ?HomeOwner $owner): ?string
    {
        $jFirst = self::letters($jobyFirst);
        $jLast = self::parts($jobyLast);
        if ($jLast === [] && $jFirst === '') {
            return null;
        }
        if ($owner === null || ($owner->first_name === null && $owner->last_name === null)) {
            return self::NO_OWNER;
        }
        // Either owner counts: a Joby client named for the second owner is still the owner.
        $best = self::against($jFirst, $jLast, $owner->first_name, $owner->last_name);
        if ($best !== self::MATCH && ($owner->second_first_name !== null || $owner->second_last_name !== null)) {
            $second = self::against($jFirst, $jLast, $owner->second_first_name, $owner->second_last_name ?? $owner->last_name);
            $rank = [self::DIFFERENT => 0, self::LAST_NAME => 1, self::MATCH => 2];
            $best = $rank[$second] > $rank[$best] ? $second : $best;
        }

        return $best;
    }

    /** @param  list<string>  $jLast */
    private static function against(string $jFirst, array $jLast, ?string $first, ?string $last): string
    {
        $oFirst = self::letters($first);
        $oLast = self::parts($last);

        if ($jLast === [] || $oLast === [] || array_intersect($jLast, $oLast) === []) {
            return self::DIFFERENT;
        }
        $sameFirst = $jFirst !== '' && $oFirst !== ''
            && (str_starts_with($jFirst, $oFirst) || str_starts_with($oFirst, $jFirst));

        return $sameFirst ? self::MATCH : self::LAST_NAME;
    }

    private static function letters(?string $s): string
    {
        return (string) preg_replace('/[^a-z]/', '', mb_strtolower(trim((string) $s)));
    }

    /** "Smith-Jones Jr." -> ["smith", "jones"] (parts of 2+ letters, suffixes dropped). */
    private static function parts(?string $s): array
    {
        $words = preg_split('/[\s\-]+/', mb_strtolower(trim((string) $s))) ?: [];
        $words = array_map(fn ($w) => (string) preg_replace('/[^a-z]/', '', $w), $words);

        return array_values(array_filter($words, fn ($w) => strlen($w) >= 2 && ! in_array($w, ['jr', 'sr', 'ii', 'iii', 'iv'], true)));
    }
}
