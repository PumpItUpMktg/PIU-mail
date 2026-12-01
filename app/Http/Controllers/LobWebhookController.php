<?php

namespace App\Http\Controllers;

use App\Lob\LobTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * POST /webhooks/lob. Lob signs each delivery: Lob-Signature = hex
 * HMAC-SHA256 of "{Lob-Signature-Timestamp}.{raw body}" with the webhook
 * secret (LOB_WEBHOOK_SECRET). Unsigned, wrongly signed or stale (> 5 min)
 * requests are refused.
 */
class LobWebhookController extends Controller
{
    public const TOLERANCE_SECONDS = 300;

    public const LAST_EVENT_KEY = 'lob:webhook:last_event';

    public function __invoke(Request $request, LobTracking $tracking): JsonResponse
    {
        $secret = (string) config('piu.lob.webhook_secret');
        if ($secret === '') {
            return response()->json(['message' => 'Lob webhooks are not set up (LOB_WEBHOOK_SECRET).'], 503);
        }

        $timestamp = (string) $request->header('Lob-Signature-Timestamp');
        $signature = (string) $request->header('Lob-Signature');
        $raw = $request->getContent();
        $expected = hash_hmac('sha256', $timestamp.'.'.$raw, $secret);

        if ($timestamp === '' || $signature === '' || ! hash_equals($expected, strtolower($signature))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }
        $sent = is_numeric($timestamp) ? (int) $timestamp : (strtotime($timestamp) ?: 0);
        if ($sent > 9999999999) {
            $sent = intdiv($sent, 1000); // milliseconds
        }
        if (abs(time() - $sent) > self::TOLERANCE_SECONDS) {
            return response()->json(['message' => 'Stale request.'], 401);
        }

        $result = $tracking->apply((array) json_decode($raw, true));
        Cache::forever(self::LAST_EVENT_KEY, now()->toIso8601String());

        return response()->json(['result' => $result]);
    }
}
