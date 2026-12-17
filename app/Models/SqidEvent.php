<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
