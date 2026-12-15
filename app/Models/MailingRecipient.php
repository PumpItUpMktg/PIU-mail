<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MailingRecipient extends Model
{
    public const PENDING = 'pending';

    public const SUBMITTED = 'submitted';

    public const UNDELIVERABLE = 'undeliverable';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** Lob/USPS: no delivery to the door (PO Box-only ZIP or PO Box delivery); held, not mailed. */
    public const NO_DOOR = 'no_door_delivery';

    /** Recipients that were never mailed: they don't count toward the frequency cap. */
    public const NOT_MAILED = [self::UNDELIVERABLE, self::FAILED, self::CANCELLED, self::NO_DOOR];

    /**
     * Lob says mail here doesn't reach the door: the ZIP has PO Boxes only, or
     * the address is a PO Box or general delivery. A postcard would wait at the
     * post office (Buckingham, PA 18912 homes get door delivery as Doylestown).
     *
     * @param  array<string, string>  $check  LobClient::verify() answer
     */
    public static function noDoorDelivery(array $check): bool
    {
        return ($check['zip_code_type'] ?? '') === 'po_box'
            || in_array($check['record_type'] ?? '', ['po_box', 'general_delivery'], true)
            || in_array($check['carrier_route_type'] ?? '', ['po_box', 'general_delivery'], true);
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['mail_date' => 'date', 'expected_delivery_date' => 'date', 'attempts' => 'integer', 'tracking_at' => 'datetime'];
    }

    /** @return BelongsTo<Mailing, $this> */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(Mailing::class);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }
}
