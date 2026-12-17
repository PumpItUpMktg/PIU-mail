<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company (e.g. Pump It Up Marketing). Global record: not itself scoped.
 */
class Tenant extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = ['name', 'slug', 'joby_api_key', 'joby_default_brand_id', 'joby_brand_map',
        'joby_synced_until', 'joby_last_sync_at', 'joby_last_error', 'tracerfy_api_key', 'zerobounce_api_key', 'twilio_api_key', 'twilio_api_secret', 'twilio_reassigned',
        'sms_number', 'sms_sender', 'sms_keywords', 'sms_forward_email', 'twilio_auth_token', 'sqid_lookalikes', 'sqid_radius_m'];

    /** The Joby, Tracerfy, ZeroBounce and Twilio keys are encrypted at rest and never serialized. */
    protected $hidden = ['joby_api_key', 'tracerfy_api_key', 'zerobounce_api_key', 'twilio_api_key', 'twilio_api_secret', 'twilio_auth_token'];

    /** A new company gets automatic Target Areas for jobs finished from now on (same rule as the migration). */
    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant): void {
            $tenant->auto_areas_since ??= now();
        });
    }

    protected function casts(): array
    {
        return [
            'joby_api_key' => 'encrypted',
            'auto_areas_since' => 'datetime',
            'tracerfy_api_key' => 'encrypted',
            'zerobounce_api_key' => 'encrypted',
            'twilio_api_key' => 'encrypted',
            'twilio_api_secret' => 'encrypted',
            'twilio_reassigned' => 'boolean',
            'sqid_lookalikes' => 'integer',
            'sqid_radius_m' => 'integer',
            'twilio_auth_token' => 'encrypted',
            'joby_brand_map' => 'array',
            'joby_synced_until' => 'datetime',
            'joby_last_sync_at' => 'datetime',
        ];
    }

    /**
     * This company's Joby key. JOBY_API_KEY in the environment is a temporary
     * fallback for ONE company only (JOBY_FALLBACK_TENANT, default PIU), so a
     * shared key can never leak into another tenant.
     */
    public function jobyKey(): ?string
    {
        if (filled($this->joby_api_key)) {
            return $this->joby_api_key;
        }

        $fallback = (string) config('piu.joby.key');

        return $fallback !== '' && $this->slug === config('piu.joby.fallback_tenant') ? $fallback : null;
    }

    /** This company's Tracerfy key; TRACERFY_API_KEY only for TRACERFY_FALLBACK_TENANT (same rule as Joby). */
    public function tracerfyKey(): ?string
    {
        if (filled($this->tracerfy_api_key)) {
            return $this->tracerfy_api_key;
        }

        $fallback = (string) config('piu.tracerfy.key');

        return $fallback !== '' && $this->slug === config('piu.tracerfy.fallback_tenant') ? $fallback : null;
    }

    /** This company's ZeroBounce key; ZEROBOUNCE_API_KEY only for ZEROBOUNCE_FALLBACK_TENANT (same rule as Joby). */
    public function zerobounceKey(): ?string
    {
        if (filled($this->zerobounce_api_key)) {
            return $this->zerobounce_api_key;
        }

        $fallback = (string) config('piu.zerobounce.key');

        return $fallback !== '' && $this->slug === config('piu.zerobounce.fallback_tenant') ? $fallback : null;
    }

    /**
     * This company's Twilio key SID and secret (an Account SID and Auth Token
     * work the same way), or null unless both are saved. TWILIO_API_KEY and
     * TWILIO_API_SECRET only for TWILIO_FALLBACK_TENANT (same rule as Joby).
     *
     * @return array{0: string, 1: string}|null
     */
    public function twilioCredentials(): ?array
    {
        if (filled($this->twilio_api_key) && filled($this->twilio_api_secret)) {
            return [(string) $this->twilio_api_key, (string) $this->twilio_api_secret];
        }
        $key = (string) config('piu.phone_checks.twilio_key');
        $secret = (string) config('piu.phone_checks.twilio_secret');

        return $key !== '' && $secret !== '' && $this->slug === config('piu.phone_checks.fallback_tenant') ? [$key, $secret] : null;
    }

    /**
     * Twilio's Reassigned Number lookup is on: the admin switch, or
     * TWILIO_REASSIGNED for TWILIO_FALLBACK_TENANT. Twilio must approve the
     * account first, so it is off until someone turns it on.
     */
    public function twilioReassigned(): bool
    {
        if ($this->twilioCredentials() === null) {
            return false;
        }

        return (bool) $this->twilio_reassigned
            || ((bool) config('piu.phone_checks.reassigned') && $this->slug === config('piu.phone_checks.fallback_tenant'));
    }

    /**
     * The Auth Token that checks Twilio's signature on incoming texts: the one
     * saved in admin, else the secret when the saved Twilio key is an Account
     * SID (AC…), else TWILIO_AUTH_TOKEN for TWILIO_FALLBACK_TENANT only.
     */
    public function twilioAuthToken(): ?string
    {
        if (filled($this->twilio_auth_token)) {
            return (string) $this->twilio_auth_token;
        }
        if (str_starts_with((string) $this->twilio_api_key, 'AC') && filled($this->twilio_api_secret)) {
            return (string) $this->twilio_api_secret;
        }
        $fallback = (string) config('piu.sms.auth_token');

        return $fallback !== '' && $this->slug === config('piu.phone_checks.fallback_tenant') ? $fallback : null;
    }

    /** @return list<string> keywords that sign a phone up, upper case (blank = PUMP) */
    public function smsKeywords(): array
    {
        $words = array_values(array_filter(array_map(fn ($w) => strtoupper(trim($w)), explode(',', (string) $this->sms_keywords))));

        return $words !== [] ? $words : (array) config('piu.sms.keywords');
    }

    /** The name every reply starts with (carriers require it): the sender set in admin, else the company name. */
    public function smsSender(): string
    {
        return filled($this->sms_sender) ? trim((string) $this->sms_sender) : (string) $this->name;
    }

    /** @return HasMany<Brand, $this> */
    public function brands(): HasMany
    {
        return $this->hasMany(Brand::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** Look-alike neighbors kept around each website visitor's home: 25, 50 or 100 (admin > Tenants). */
    public function sqidLookalikes(): int
    {
        $n = (int) $this->sqid_lookalikes;

        return in_array($n, self::SQID_LOOKALIKE_COUNTS, true) ? $n : 50;
    }

    /** How far from a website visitor's home look-alikes are searched, in meters (50 to 5,000). */
    public function sqidRadiusM(): int
    {
        return max(50, min(5000, (int) ($this->sqid_radius_m ?: 800)));
    }

    public const SQID_LOOKALIKE_COUNTS = [25, 50, 100];
}
