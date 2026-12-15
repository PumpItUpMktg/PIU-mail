<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One text a neighbor sent to the company's number, kept word for word with our answer. */
class SmsMessage extends Model
{
    use BelongsToTenant, HasUlids;

    public const OPT_IN = 'opt_in';

    public const OPT_OUT = 'opt_out';

    public const HELP = 'help';

    public const REPLY = 'reply';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'forwarded_at' => 'datetime'];
    }

    /** @return BelongsTo<SmsConsent, $this> */
    public function consent(): BelongsTo
    {
        return $this->belongsTo(SmsConsent::class, 'sms_consent_id');
    }
}
