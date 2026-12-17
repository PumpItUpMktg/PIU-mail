<?php

namespace App\Sqid;

use App\Models\SqidEmailLookup;
use App\Models\SqidEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * "Find home" on a website visitor (owner decision 2026-12-17: manual for
 * now, automatic later if the results are good): one of the visitor's
 * emails goes to Tracerfy's email lookup. A found home address goes through
 * the same matching as SQID's (VisitorHomes::useFoundAddress), so it lands in
 * that month's Pending approval visitors area or says why not.
 *
 * Spends credits only on a hit, once per press, never retried. Only an email
 * from the visitor's own record can be sent, and an email already answered
 * (found or not found) for this visitor isn't sent again.
 */
final class EmailLookups
{
    public function __construct(private readonly VisitorHomes $homes) {}

    public static function key(Tenant $tenant): ?string
    {
        $override = (string) config('piu.tracerfy.email_lookup_key');

        return $override !== '' ? $override : $tenant->tracerfyKey();
    }

    /** Office pressed Find home with this email. */
    public function run(SqidEvent $event, string $email, ?User $user = null, ?EmailLookupClient $client = null): SqidEmailLookup
    {
        $email = strtolower(trim($email));
        if (! in_array($email, $event->emails(), true)) {
            throw new InvalidArgumentException('That email is not in this visitor\'s record.');
        }
        $tenant = Tenant::query()->findOrFail($event->tenant_id);
        $key = self::key($tenant);
        if ($client === null && $key === null) {
            throw new InvalidArgumentException('No Tracerfy API key is saved for this company (admin > Tenants).');
        }
        $client ??= new EmailLookupClient((string) $key);

        $lookup = DB::transaction(function () use ($event, $email, $user, $client) {
            SqidEvent::withoutGlobalScopes()->whereKey($event->id)->lockForUpdate()->first(); // one press at a time per visitor
            $done = SqidEmailLookup::withoutGlobalScopes()->where('sqid_event_id', $event->id)->where('email', $email)
                ->whereIn('status', [SqidEmailLookup::FOUND, SqidEmailLookup::NOT_FOUND])->exists();
            if ($done) {
                throw new InvalidArgumentException('This email was already looked up for this visitor.');
            }

            $row = ['tenant_id' => $event->tenant_id, 'sqid_event_id' => $event->id, 'user_id' => $user?->id, 'email' => $email];
            try {
                $answer = $client->lookup($email);
            } catch (RuntimeException $e) {
                return SqidEmailLookup::withoutGlobalScopes()->create($row + ['status' => SqidEmailLookup::FAILED, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }

            $person = self::person($answer);
            $address = (array) ($person['mailing_address'] ?? []);
            $zip = self::text($address['zip'] ?? $address['postal_code'] ?? null);

            return SqidEmailLookup::withoutGlobalScopes()->create($row + [
                'status' => ($answer['hit'] ?? false) === true || $person !== null ? SqidEmailLookup::FOUND : SqidEmailLookup::NOT_FOUND,
                'credits_deducted' => is_numeric($answer['credits_deducted'] ?? null) ? (int) $answer['credits_deducted'] : null,
                'full_name' => self::cut(self::text($person['full_name'] ?? null) ?? trim(($person['first_name'] ?? '').' '.($person['last_name'] ?? '')), 255),
                'street' => self::cut(self::text($address['street'] ?? $address['street_address'] ?? null), 255),
                'city' => self::cut(self::text($address['city'] ?? null), 100),
                'state' => VisitorRecord::state($address['state'] ?? null),
                'zip' => $zip === null ? null : substr($zip, 0, 10),
                'response' => $answer,
            ]);
        });

        if ($lookup->status === SqidEmailLookup::FOUND && $lookup->street !== null) {
            $this->homes->useFoundAddress($event->refresh(), ['street' => $lookup->street, 'state' => $lookup->state, 'zip' => $lookup->zip]);
        }

        return $lookup;
    }

    /**
     * The best-ranked person with a mailing street, else the best-ranked one.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>|null
     */
    public static function person(array $answer): ?array
    {
        $people = array_values(array_filter((array) ($answer['matched_people'] ?? []), 'is_array'));
        if ($people === []) {
            return null;
        }
        usort($people, fn (array $a, array $b) => ((int) ($a['rank'] ?? PHP_INT_MAX)) <=> ((int) ($b['rank'] ?? PHP_INT_MAX)));
        foreach ($people as $p) {
            if (self::text(((array) ($p['mailing_address'] ?? []))['street'] ?? null) !== null) {
                return $p;
            }
        }

        return $people[0];
    }

    private static function text(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $v = trim((string) preg_replace('/\s+/', ' ', (string) $v));

        return $v === '' ? null : $v;
    }

    private static function cut(?string $v, int $max): ?string
    {
        return $v === null || $v === '' ? null : mb_substr($v, 0, $max);
    }
}
