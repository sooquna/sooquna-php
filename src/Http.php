<?php

declare(strict_types=1);

namespace Sooquna;

/** @internal */
final class Http
{
    /**
     * @param list<string> $headers
     * @return array{int, string, array<string, string>}
     */
    public static function send(string $method, string $url, array $headers, ?string $body): array
    {
        $got = [];
        $c = curl_init($url);
        // Redirects aren't followed: they would carry the token along.
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$got): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $got[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($c);
        if (!is_string($out)) {
            throw new ApiError(0, 'unreachable', "Couldn't reach Sooquna: " . curl_error($c));
        }
        return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $out, $got];
    }

    public static function problem(int $status, string $raw): ApiError
    {
        $p = json_decode($raw, true);
        $p = is_array($p) ? $p : [];
        $first = $p['errors'][0] ?? [];
        return new ApiError($status, $p['code'] ?? $first['extensions']['code'] ?? 'error', $p['detail'] ?? $p['title'] ?? $first['message'] ?? "HTTP $status", $p['errors'] ?? []);
    }
}
