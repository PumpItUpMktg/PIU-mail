<?php

namespace App\Sms;

/**
 * Twilio signs each webhook: X-Twilio-Signature = base64 HMAC-SHA1 of the
 * full URL it called plus every POST field (name then value, names sorted),
 * keyed with the account's Auth Token.
 */
final class TwilioSignature
{
    /** @param  array<string, mixed>  $params */
    public static function make(string $url, array $params, string $token): string
    {
        ksort($params, SORT_STRING);
        $data = $url;
        foreach ($params as $name => $value) {
            foreach ((array) $value as $v) {
                $data .= $name.$v;
            }
        }

        return base64_encode(hash_hmac('sha1', $data, $token, true));
    }

    /**
     * @param  list<string>  $urls  the URLs Twilio may have signed (as set in Twilio; behind a proxy the app may see http)
     * @param  array<string, mixed>  $params
     */
    public static function valid(array $urls, array $params, string $token, string $signature): bool
    {
        if ($signature === '' || $token === '') {
            return false;
        }
        foreach (array_unique(array_filter($urls)) as $url) {
            if (hash_equals(self::make($url, $params, $token), $signature)) {
                return true;
            }
        }

        return false;
    }
}
