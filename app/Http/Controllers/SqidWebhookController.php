<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSqidVisitor;
use App\Models\SqidEvent;
use App\Models\Tenant;
use App\Support\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * POST /webhooks/sqid: SQID's webhook (console > Webhooks, event "Visitor
 * identified", visitor.identification.created). SQID's only check
 * is HTTP Basic auth with the username and password set on the endpoint, so
 * SQID_WEBHOOK_USERNAME / SQID_WEBHOOK_PASSWORD must both be set and match.
 * Each delivery is kept as sent (sqid_events) for SQID_TENANT, then
 * ProcessSqidVisitor finds the visitor's home (part 2). Nothing is mailed or
 * pushed to Joby from here.
 */
class SqidWebhookController extends Controller
{
    public const LAST_EVENT_KEY = 'sqid:webhook:last_event';

    public function __invoke(Request $request, CurrentTenant $current): JsonResponse
    {
        $username = (string) config('piu.sqid.webhook_username');
        $password = (string) config('piu.sqid.webhook_password');
        if ($username === '' || $password === '') {
            return response()->json(['message' => 'SQID webhooks are not set up (SQID_WEBHOOK_USERNAME, SQID_WEBHOOK_PASSWORD).'], 503);
        }

        [$user, $pass] = self::basicAuth($request);
        if (! hash_equals($username, $user) || ! hash_equals($password, $pass)) {
            return response()->json(['message' => 'Unauthorized.'], 401, ['WWW-Authenticate' => 'Basic realm="sqid"']);
        }

        $tenant = Tenant::query()->where('slug', (string) config('piu.sqid.tenant'))->first();
        if ($tenant === null) {
            return response()->json(['message' => 'SQID_TENANT names no company.'], 503);
        }

        $raw = $request->getContent();
        if (strlen($raw) > (int) config('piu.sqid.max_body_kb') * 1024) {
            return response()->json(['message' => 'Too large.'], 413);
        }
        $body = json_decode($raw, true);
        if (! is_array($body) || ! is_string($body['type'] ?? null) || $body['type'] === '' || strlen($body['type']) > 80) {
            return response()->json(['message' => 'Expected JSON with a "type".'], 422);
        }

        $event = $current->withoutScope(fn () => SqidEvent::query()->firstOrCreate(
            ['tenant_id' => $tenant->id, 'payload_hash' => hash('sha256', $raw)],
            ['type' => $body['type'], 'sandbox' => ($body['sandbox'] ?? false) === true, 'payload' => $body, 'received_at' => now()],
        ));
        Cache::forever(self::LAST_EVENT_KEY, now()->toIso8601String());
        if ($event->wasRecentlyCreated) {
            ProcessSqidVisitor::dispatch($event->id);
        }

        return response()->json(['ok' => true, 'duplicate' => ! $event->wasRecentlyCreated]);
    }

    /**
     * The Basic auth pair from the Authorization header, read directly so it
     * works whether or not the web server passed PHP_AUTH_USER along.
     *
     * @return array{string, string}
     */
    private static function basicAuth(Request $request): array
    {
        $header = (string) $request->header('Authorization');
        if (! preg_match('/^Basic\s+(\S+)$/i', $header, $m)) {
            return ['', ''];
        }
        $decoded = base64_decode($m[1], true);
        if ($decoded === false || ! str_contains($decoded, ':')) {
            return ['', ''];
        }
        [$user, $pass] = explode(':', $decoded, 2);

        return [$user, $pass];
    }
}
