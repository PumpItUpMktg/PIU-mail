<?php

use App\Enums\MailingStatus;
use App\Enums\Role;
use App\Mail\TextInReplyMail;
use App\Models\Brand;
use App\Models\HomeOwner;
use App\Models\Mailing;
use App\Models\MailingRecipient;
use App\Models\SmsConsent;
use App\Models\SmsMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Sms\TextIn;
use App\Sms\TwilioSignature;
use App\Support\CurrentTenant;
use App\TargetAreas\Approval;
use App\TargetAreas\SeedResolver;
use App\TargetAreas\TargetAreaBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

const TEXT_IN_TOKEN = 'twilio_auth_token_test';
const TEXT_IN_NUMBER = '+18885550123';

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-12-15 15:00:00');
    Mail::fake();
    $this->tenant = Tenant::factory()->create();
    $this->brand = app(CurrentTenant::class)->withoutScope(fn () => Brand::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Sump Pump Gurus']));
    $this->tenant->update(['joby_api_key' => 'joby_live_SECRET', 'joby_default_brand_id' => $this->brand->id, 'sms_number' => TEXT_IN_NUMBER,
        'sms_sender' => 'Sump Pump Gurus', 'sms_forward_email' => 'office@example.com', 'twilio_auth_token' => TEXT_IN_TOKEN]);
    $tech = User::factory()->tech()->create(['tenant_id' => $this->tenant->id]);
    $office = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]);
    $attrs = ['yr_constr' => 1988, 'calc_acre' => 0.34, 'stories' => 2, 'exterior_code' => 'F', 'net_value' => 400000, 'municipality' => 'PARSIPPANY-TROY HILLS TWP'];
    $seed = makeParcel(40.86, -74.42, ['site_address' => '12 N MAIN ST'] + $attrs);
    $this->home = makeParcel(40.8604, -74.42, ['site_address' => '14 N MAIN ST'] + $attrs);
    DB::table('parcels')->update(['site_zip' => '07054']);
    $this->area = app(TargetAreaBuilder::class)->create($tech, $this->brand, app(SeedResolver::class)->seed($seed), 'Heritage Hills');
    app(Approval::class)->approve($office, $this->area);
    $this->home->refresh();
    HomeOwner::withoutGlobalScopes()->create([
        'tenant_id' => $this->tenant->id, 'parcel_id' => $this->home->id, 'first_name' => 'JANE', 'last_name' => 'DOE',
        'primary_phone' => '9735550101', 'phones' => [['number' => '9735550101', 'type' => 'Mobile'], ['number' => '9735550102', 'type' => 'Mobile']],
        'traced_at' => now(), 'review_status' => HomeOwner::APPROVED,
    ]);
    $this->mailing = app(CurrentTenant::class)->withoutScope(function () {
        $m = Mailing::create(['tenant_id' => $this->tenant->id, 'brand_id' => $this->brand->id, 'target_area_id' => $this->area->id, 'name' => 'Heritage Hills-S1',
            'sequence' => 1, 'status' => MailingStatus::Sent, 'mail_date' => '2026-12-01', 'estimated_cost' => 4.12, 'test_mode' => false]);
        MailingRecipient::create(['mailing_id' => $m->id, 'tenant_id' => $this->tenant->id, 'parcel_id' => $this->home->id, 'mail_date' => '2026-12-01',
            'status' => 'submitted', 'postal_city' => 'PARSIPPANY']);

        return $m;
    });
});

/**
 * Joby fake: GET leads?phone= answers $leadsByPhone for the +1 form only, GET
 * leads/{id} answers the lead's custom fields, POST leads makes lead_new.
 *
 * @param  array<string, list<string>>  $leadsByPhone  "+1XXXXXXXXXX" => lead ids
 */
function textInJoby(array $leadsByPhone = [], array $custom = ['lead_mailer_tech' => 'Mike']): void
{
    Http::fake(function (Request $r) use ($leadsByPhone, $custom) {
        $url = $r->url();
        if ($r->method() === 'GET' && str_contains($url, '/leads?')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            return Http::response(['data' => array_map(fn ($id) => ['id' => $id, 'first_name' => 'SENTINEL'], $leadsByPhone[$q['phone'] ?? ''] ?? [])]);
        }
        if ($r->method() === 'GET' && preg_match('#/leads/([^/?]+)#', $url)) {
            return Http::response(['data' => ['id' => 'x', 'first_name' => 'SENTINEL', 'custom_fields' => $custom]]);
        }
        if ($r->method() === 'POST' && str_ends_with($url, '/leads')) {
            return Http::response(['data' => ['id' => 'lead_new', 'custom_fields' => $r['custom_fields'] ?? []]], 201);
        }
        if ($r->method() === 'PATCH') {
            return Http::response(['data' => ['id' => 'x']]);
        }

        return Http::response(['message' => 'unexpected'], 500);
    });
}

/** Post a text to the webhook, signed as Twilio would sign it. */
function textIn(string $body, string $from = '+19735550101', array $extra = [], ?string $token = TEXT_IN_TOKEN, ?string $signUrl = null)
{
    static $n = 0;
    $params = $extra + ['MessageSid' => 'SM'.str_pad((string) ++$n, 32, '0', STR_PAD_LEFT), 'From' => $from, 'To' => TEXT_IN_NUMBER, 'Body' => $body, 'AccountSid' => 'ACtest'];
    $url = $signUrl ?? url('/webhooks/twilio/sms');

    return textInPost($params, TwilioSignature::make($url, $params, (string) $token));
}

/** POST the form as Twilio does: a raw application/x-www-form-urlencoded body. */
function textInPost(array $params, string $signature = '')
{
    return test()->call('POST', '/webhooks/twilio/sms', [], [], [], [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_TWILIO_SIGNATURE' => $signature,
    ], http_build_query($params, '', '&', PHP_QUERY_RFC3986));
}

function textInConsent(string $phone = '9735550101'): ?SmsConsent
{
    return SmsConsent::withoutGlobalScopes()->where('phone', $phone)->first();
}

it('signs up a phone that texts PUMP, answers the confirmation and makes a Joby lead at the mailed home', function () {
    textInJoby();

    $res = textIn(' pump! ');

    $res->assertOk()->assertHeader('Content-Type', 'text/xml; charset=utf-8');
    expect($res->getContent())->toContain('<Message>Sump Pump Gurus: You&apos;re signed up for texts')
        ->toContain('Reply HELP for help, STOP to cancel.');
    $c = textInConsent();
    expect($c->status)->toBe(SmsConsent::OPTED_IN)
        ->and($c->parcel_id)->toBe($this->home->id)
        ->and($c->mailing_id)->toBe($this->mailing->id)
        ->and($c->target_area_id)->toBe($this->area->id)
        ->and($c->joby_lead_id)->toBe('lead_new')
        ->and($c->joby_synced_at)->not->toBeNull();
    $m = SmsMessage::withoutGlobalScopes()->sole();
    expect($m->body)->toBe(' pump! ')->and($m->kind)->toBe(SmsMessage::OPT_IN)->and($m->reply_body)->toStartWith('Sump Pump Gurus:');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/leads')
        && $r['phone'] === '9735550101' && $r['address'] === '14 N MAIN ST' && $r['postal_code'] === '07054'
        && $r['job_source'] === 'Text-in' && $r['first_name'] === 'Jane'
        && $r['custom_fields'] === ['ok_to_text' => 'Yes', 'lead_mailer_neighbor' => 'Heritage Hills-S1', 'lead_mailer_date' => '2026-12-01']
        && str_contains($r['notes_internal'], '+18885550123'));
    Http::assertNotSent(fn (Request $r) => $r->method() === 'PATCH');   // the new lead already has the field
    Mail::assertNothingQueued();
    // Nothing Joby sends about the client is kept.
    expect(json_encode(DB::table('sms_consents')->get()))->not->toContain('SENTINEL');
});

it('marks every existing Joby lead with that phone and keeps their other fields', function () {
    textInJoby(['+19735550101' => ['lead_a', 'lead_b']]);

    textIn('PUMP')->assertOk();

    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
    foreach (['lead_a', 'lead_b'] as $id) {
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), "/leads/{$id}")
            && $r['custom_fields'] === ['lead_mailer_tech' => 'Mike', 'ok_to_text' => 'Yes']);
    }
    expect(textInConsent()->joby_lead_id)->toBe('lead_a');
});

it('records STOP, sets Joby to No and answers nothing (Twilio answers stop words)', function () {
    textInJoby(['+19735550101' => ['lead_a']]);
    textIn('PUMP');

    $res = textIn('Stop');

    expect($res->getContent())->not->toContain('<Message>');
    $c = textInConsent();
    expect($c->status)->toBe(SmsConsent::OPTED_OUT)->and($c->opted_out_at)->not->toBeNull()->and($c->opted_in_at)->not->toBeNull();
    Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && ($r['custom_fields']['ok_to_text'] ?? null) === 'No');
    Mail::assertNothingQueued();
});

it('treats a stop worded in a sentence as an opt-out and emails it', function () {
    textInJoby(['+19735550101' => ['lead_a']]);
    textIn('PUMP');

    textIn('please stop texting me');

    expect(textInConsent()->status)->toBe(SmsConsent::OPTED_OUT);
    Mail::assertQueued(TextInReplyMail::class, fn (TextInReplyMail $mail) => $mail->hasTo('office@example.com'));
    $mail = new TextInReplyMail(SmsMessage::withoutGlobalScopes()->where('body', 'please stop texting me')->value('id'));
    expect($mail->envelope()->subject)->toBe('Text opt-out from +19735550101')
        ->and($mail->render())->toContain('please stop texting me')->toContain('14 N MAIN ST, 07054')->toContain('read this as a request to stop');
});

it('emails other replies, changes nothing and answers nothing', function () {
    textInJoby();

    $res = textIn('Can someone call me about my sump pump?', '+12015550199');

    expect($res->getContent())->not->toContain('<Message>')
        ->and(SmsConsent::withoutGlobalScopes()->count())->toBe(0)
        ->and(SmsMessage::withoutGlobalScopes()->sole()->kind)->toBe(SmsMessage::REPLY);
    Mail::assertQueued(TextInReplyMail::class);
    Http::assertNothingSent();
});

it('leaves HELP to Twilio and only signs back up on START, or YES after a stop', function () {
    textInJoby();
    expect(textIn('help')->getContent())->not->toContain('<Message>')
        ->and(SmsMessage::withoutGlobalScopes()->latest('received_at')->first()->kind)->toBe(SmsMessage::HELP);

    textIn('Yes');   // never stopped: just a reply
    expect(textInConsent())->toBeNull();

    textIn('STOP');
    textIn('yes');
    expect(textInConsent()->status)->toBe(SmsConsent::OPTED_IN);
    textIn('STOP');
    textIn('START');
    expect(textInConsent()->status)->toBe(SmsConsent::OPTED_IN);
});

it('makes a phone-only lead when the phone matches no mailed home', function () {
    textInJoby();

    textIn('PUMP', '+16105550188');

    $c = textInConsent('6105550188');
    expect($c->parcel_id)->toBeNull()->and($c->status)->toBe(SmsConsent::OPTED_IN);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['phone'] === '6105550188' && ! isset($r['address'])
        && $r['custom_fields'] === ['ok_to_text' => 'Yes'] && str_contains($r['notes_internal'], 'did not match a mailed home'));
});

it('refuses texts that Twilio did not sign, and numbers that are not set up', function () {
    textInJoby();

    textIn('PUMP', token: 'wrong')->assertForbidden();
    textInPost(['MessageSid' => 'SMx', 'From' => '+19735550101', 'To' => '+18005550000', 'Body' => 'PUMP'])->assertNotFound();
    $this->tenant->update(['twilio_auth_token' => null]);
    textIn('PUMP')->assertStatus(503);

    expect(SmsMessage::withoutGlobalScopes()->count())->toBe(0);
    Http::assertNothingSent();
});

it('accepts the https URL Twilio signed when the app sees http behind its proxy, and the URL set in env', function () {
    textInJoby();
    textIn('PUMP', signUrl: str_replace('http://', 'https://', url('/webhooks/twilio/sms')))->assertOk();
    config(['piu.sms.webhook_url' => 'https://mail.example.com/webhooks/twilio/sms']);
    textIn('PUMP', signUrl: 'https://mail.example.com/webhooks/twilio/sms')->assertOk();
});

it('ignores a text Twilio sends twice', function () {
    textInJoby();
    $params = ['MessageSid' => 'SMdup', 'From' => '+19735550101', 'To' => TEXT_IN_NUMBER, 'Body' => 'PUMP'];
    $sig = TwilioSignature::make(url('/webhooks/twilio/sms'), $params, TEXT_IN_TOKEN);

    textInPost($params, $sig)->assertOk();
    $second = textInPost($params, $sig);

    expect($second->getContent())->not->toContain('<Message>')
        ->and(SmsMessage::withoutGlobalScopes()->count())->toBe(1);
    Http::assertSentCount(1 + 5);   // one search per phone format, then one new lead
});

it('keeps the Joby error on the consent and stops on a refused key', function () {
    Http::fake(['api.joby.io/*' => Http::response(['message' => 'missing scope leads:update'], 403)]);

    textIn('PUMP')->assertOk();

    expect(textInConsent()->joby_error)->toContain('Joby HTTP 403')->toContain('missing scope')->not->toContain('joby_live_SECRET')
        ->and(textInConsent()->joby_synced_at)->toBeNull();
});

it('uses the Auth Token from an Account SID key, or TWILIO_AUTH_TOKEN for the fallback company only', function () {
    $t = new Tenant(['slug' => 'other', 'twilio_api_key' => 'ACabc', 'twilio_api_secret' => 'tok1']);
    expect($t->twilioAuthToken())->toBe('tok1');
    $t = new Tenant(['slug' => 'other', 'twilio_api_key' => 'SKabc', 'twilio_api_secret' => 'sec']);
    config(['piu.sms.auth_token' => 'envtok', 'piu.phone_checks.fallback_tenant' => 'pump-it-up-marketing']);
    expect($t->twilioAuthToken())->toBeNull();
    $t->slug = 'pump-it-up-marketing';
    expect($t->twilioAuthToken())->toBe('envtok')
        ->and(TextIn::e164('(888) 555-0123'))->toBe('+18885550123')
        ->and(TextIn::tenDigits('+44 20 7946 0958'))->toBeNull();
});

it('shows texts and the Text-in settings in admin to super admins only', function () {
    textInJoby();
    textIn('Can someone call me?');
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/sms-messages')->assertOk()->assertSee('Can someone call me?');
    $this->actingAs($admin)->get("/admin/tenants/{$this->tenant->id}/edit")->assertOk()->assertSee('Text-in (SMS)')->assertDontSee(TEXT_IN_TOKEN);
    $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]))->get('/admin/sms-messages')->assertForbidden();
});
