<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One SQID webhook delivery (a website visitor SQID identified), kept whole
 * (Postgres jsonb, so key order may differ), and what became of the visitor's
 * home (outcome).
 */
class SqidEvent extends Model
{
    use BelongsToTenant, HasUlids;

    // Outcomes. Only ADDED puts a home in a Target Area.
    public const ADDED = 'added';

    public const ALREADY_LISTED = 'already_listed';

    public const TEST_SAMPLE = 'test_sample';

    public const SANDBOX = 'sandbox';

    public const NO_VISITOR_ID = 'no_visitor_id';

    public const NO_ADDRESS = 'no_address';

    public const LOOKUP_FAILED = 'lookup_failed';

    public const NO_HOME = 'no_home';

    public const JOBY_CUSTOMER = 'joby_customer';

    public const NOT_MAILABLE = 'not_mailable';

    public const NO_BRAND = 'no_brand';

    /** @var array<string, string> */
    public const OUTCOMES = [
        self::ADDED => 'Added to a Target Area',
        self::ALREADY_LISTED => 'Home already in this month\'s area',
        self::TEST_SAMPLE => 'SQID test sample',
        self::SANDBOX => 'Sandbox (not used)',
        self::NO_VISITOR_ID => 'No visitor id',
        self::NO_ADDRESS => 'No home address',
        self::LOOKUP_FAILED => 'SQID lookup failed',
        self::NO_HOME => 'Home not found',
        self::JOBY_CUSTOMER => 'Joby customer',
        self::NOT_MAILABLE => 'Can\'t mail now',
        self::NO_BRAND => 'No brand',
    ];

    /** Outcomes where SQID gave no usable home address (listed in admin). */
    public const NO_USABLE_ADDRESS = [self::NO_VISITOR_ID, self::NO_ADDRESS, self::LOOKUP_FAILED, self::NO_HOME];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'identity' => 'array',
            'sandbox' => 'boolean',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<TargetArea, $this> the visitor's look-alike neighbors */
    public function lookalikeArea(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class, 'lookalike_area_id')->withoutGlobalScopes();
    }

    /** @return HasMany<SqidEmailLookup, $this> */
    public function emailLookups(): HasMany
    {
        return $this->hasMany(SqidEmailLookup::class)->withoutGlobalScopes()->latest();
    }

    /**
     * Every email address in the delivery and the identity lookup (SQID's
     * field names for emails aren't documented, so every value that looks
     * like one), personal mailboxes first: those are likelier to lead home.
     *
     * @return list<string>
     */
    public function emails(): array
    {
        $found = [];
        $data = [(array) $this->payload, (array) $this->identity];
        array_walk_recursive($data, function ($v) use (&$found) {
            if (is_string($v) && strlen($v) <= 254 && preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', trim($v))) {
                $found[strtolower(trim($v))] = true;
            }
        });
        $emails = array_keys($found);
        usort($emails, fn (string $a, string $b) => [self::isWorkEmail($a), $a] <=> [self::isWorkEmail($b), $b]);

        return $emails;
    }

    /** Not one of the common personal mailbox domains. */
    public static function isWorkEmail(string $email): bool
    {
        $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));

        return ! in_array($domain, self::PERSONAL_DOMAINS, true);
    }

    /** @var list<string> */
    public const PERSONAL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'ymail.com', 'hotmail.com', 'outlook.com', 'live.com', 'msn.com',
        'aol.com', 'icloud.com', 'me.com', 'mac.com', 'comcast.net', 'verizon.net', 'optonline.net', 'att.net',
        'sbcglobal.net', 'protonmail.com', 'proton.me', 'cox.net', 'charter.net', 'earthlink.net',
    ];

    /** @return BelongsTo<TargetArea, $this> */
    public function targetArea(): BelongsTo
    {
        return $this->belongsTo(TargetArea::class)->withoutGlobalScopes();
    }

    /**
     * SQID's "Send test" sample: always the same made-up person (profile id
     * "squid_uuid", traits id "my-custom-id"), never a real visitor.
     */
    public function isTestSample(): bool
    {
        $data = (array) ($this->payload['data'] ?? []);

        return ($data['profile']['id'] ?? null) === 'squid_uuid' || ($data['traits']['id'] ?? null) === 'my-custom-id';
    }
}
