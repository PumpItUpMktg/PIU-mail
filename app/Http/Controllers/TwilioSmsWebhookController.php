<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Sms\TextIn;
use App\Sms\TwilioSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * POST /webhooks/twilio/sms: Twilio's "A message comes in" webhook for each
 * company's toll-free number (text-in opt-in, owner decision 2026-12-15). The
 * company is the one whose admin SMS number was texted; the request must carry
 * Twilio's signature made with that company's Auth Token. Answers TwiML: the
 * confirmation text for a keyword, nothing otherwise.
 */
class TwilioSmsWebhookController extends Controller
{
    public function __invoke(Request $request, TextIn $textIn): Response
    {
        // The raw form, not $request->post(): Laravel trims fields and turns "" into null, which would break
        // the signature and the word-for-word copy of the text.
        parse_str($request->getContent(), $post);
        $to = TextIn::e164((string) ($post['To'] ?? ''));
        $tenant = $to === '' ? null : Tenant::query()->where('sms_number', $to)->first();
        if ($tenant === null) {
            return self::twiml(null, 404);
        }
        $token = $tenant->twilioAuthToken();
        if ($token === null) {
            return self::twiml(null, 503);
        }
        $url = $request->fullUrl();
        $urls = [(string) config('piu.sms.webhook_url'), $url, Str::replaceFirst('http://', 'https://', $url)];
        if (! TwilioSignature::valid($urls, $post, $token, (string) $request->header('X-Twilio-Signature'))) {
            return self::twiml(null, 403);
        }

        return self::twiml($textIn->receive($tenant, $post));
    }

    private static function twiml(?string $reply, int $status = 200): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><Response>'
            .($reply !== null ? '<Message>'.htmlspecialchars($reply, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</Message>' : '')
            .'</Response>';

        return response($xml, $status, ['Content-Type' => 'text/xml']);
    }
}
