<?php

namespace App\Sqid;

/**
 * Reads the visitor id, home address and mobile out of a SQID record: the
 * webhook's "data" (legacy "Visitor identified", with the Location section
 * on) or the identity lookup. Field names are from SQID's identity docs
 * (location.street_address, location.state / region, location.postal_code,
 * street_addresses[], traits.mobile_phone, traits.phone_numbers[]); no real
 * delivery with an address has been seen yet, so each is read tolerantly.
 */
final class VisitorRecord
{
    private const STATES = [
        'NEW JERSEY' => 'NJ', 'PENNSYLVANIA' => 'PA', 'NEW YORK' => 'NY', 'DELAWARE' => 'DE',
        'MARYLAND' => 'MD', 'CONNECTICUT' => 'CT',
    ];

    /** @param  array<string, mixed>  $data */
    public function __construct(private readonly array $data) {}

    public static function isVisitorId(?string $id): bool
    {
        return $id !== null && preg_match('/^[a-f0-9]{24}$/i', $id) === 1;
    }

    /** SQID's visitor id (24 hex characters), when the record has one. */
    public function visitorId(): ?string
    {
        foreach ([$this->get('profile.id'), $this->get('visitor_id'), $this->get('visitorId'), $this->get('visitor.id'), $this->get('id')] as $id) {
            if (is_string($id) && self::isVisitorId($id)) {
                return strtolower($id);
            }
        }

        return null;
    }

    /**
     * The home address: the first of street_addresses[], else location.
     *
     * @return array{street: string, state: ?string, zip: ?string}|null
     */
    public function address(): ?array
    {
        $candidates = [];
        foreach ((array) ($this->data['street_addresses'] ?? []) as $a) {
            if (is_array($a)) {
                $candidates[] = $a;
            }
        }
        if (is_array($this->data['location'] ?? null)) {
            $candidates[] = $this->data['location'];
        }

        foreach ($candidates as $a) {
            $street = self::text($a['street_address'] ?? $a['street'] ?? $a['address'] ?? null);
            if ($street === null) {
                continue;
            }
            $zip = self::text($a['postal_code'] ?? $a['zip'] ?? null);

            return [
                'street' => $street,
                'state' => self::state($a['region'] ?? $a['state'] ?? null),
                'zip' => $zip === null ? null : substr($zip, 0, 10),
            ];
        }

        return null;
    }

    /** traits.mobile_phone, else the first traits.phone_numbers[] entry. */
    public function mobilePhone(): ?string
    {
        $phone = $this->get('traits.mobile_phone');
        if (! is_string($phone) || trim($phone) === '') {
            $first = ((array) $this->get('traits.phone_numbers'))[0] ?? null;
            $phone = is_array($first) ? ($first['number'] ?? $first['phone'] ?? null) : $first;
        }
        $phone = self::text(is_scalar($phone) ? (string) $phone : null);

        return $phone === null ? null : substr($phone, 0, 32);
    }

    /**
     * The visitor's name: traits.first_name / last_name (or the same at the
     * top level), else a full name split at its last word.
     *
     * @return array{first: ?string, last: ?string}|null
     */
    public function name(): ?array
    {
        $first = self::text($this->get('traits.first_name') ?? $this->get('first_name'));
        $last = self::text($this->get('traits.last_name') ?? $this->get('last_name'));
        if ($first === null && $last === null) {
            $full = self::text($this->get('traits.name') ?? $this->get('traits.full_name') ?? $this->get('full_name') ?? $this->get('name'));
            if ($full === null || str_contains($full, '@')) {
                return null;
            }
            $at = mb_strrpos($full, ' ');
            [$first, $last] = $at === false ? [null, $full] : [mb_substr($full, 0, $at), mb_substr($full, $at + 1)];
        }

        return ['first' => $first === null ? null : mb_substr($first, 0, 80), 'last' => $last === null ? null : mb_substr($last, 0, 80)];
    }

    /** Two-letter state: "NJ", "nj" or "New Jersey" -> NJ. */
    public static function state(mixed $value): ?string
    {
        $v = strtoupper((string) self::text(is_scalar($value) ? (string) $value : null));
        if ($v === '') {
            return null;
        }
        if (preg_match('/^[A-Z]{2}$/', $v)) {
            return $v;
        }

        return self::STATES[$v] ?? substr($v, 0, 40);
    }

    private function get(string $path): mixed
    {
        $v = $this->data;
        foreach (explode('.', $path) as $key) {
            if (! is_array($v) || ! array_key_exists($key, $v)) {
                return null;
            }
            $v = $v[$key];
        }

        return $v;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
