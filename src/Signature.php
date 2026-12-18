<?php

declare(strict_types=1);

namespace Sooquna;

/** Is this really from Sooquna? Give these the body exactly as it arrived. */
final class Signature
{
    /** A webhook delivery: the X-Sooquna-Hmac-Sha256 header. */
    public static function webhook(string $body, ?string $header, #[\SensitiveParameter] string $secret): bool
    {
        return (string) $header !== '' && hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), (string) $header);
    }

    /** A rule or a screen asking your server: the X-Sooquna-Signature header, at most 5 minutes old. */
    public static function call(string $body, ?string $header, #[\SensitiveParameter] string $secret, ?int $now = null): bool
    {
        $t = '';
        $given = [];
        foreach (explode(',', (string) $header) as $part) {
            [$k, $v] = explode('=', trim($part), 2) + ['', ''];
            if ($k === 't') {
                $t = $v;
            } elseif ($k === 'v1') {
                $given[] = $v;
            }
        }
        if (!ctype_digit($t) || abs(($now ?? time()) - (int) $t) > 300) {
            return false;
        }
        $want = hash_hmac('sha256', "$t.$body", $secret);
        foreach ($given as $g) {
            if (hash_equals($want, $g)) {
                return true;
            }
        }
        return false;
    }
}
