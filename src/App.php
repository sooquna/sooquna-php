<?php

declare(strict_types=1);

namespace Sooquna;

/** Your app's credentials, from the partner dashboard. */
final class App
{
    public function __construct(
        public readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly string $baseUrl = Client::API_URL,
        private readonly ?\Closure $send = null,
    ) {
    }

    /**
     * Turns the code from your redirect URL into the store's access token. A
     * code works once, for 10 minutes.
     *
     * @return array{access_token: string, scope: string, store_id: string, store: string}
     */
    public function exchangeCode(#[\SensitiveParameter] string $code): array
    {
        [$status, $raw] = ($this->send ?? Http::send(...))('POST', rtrim($this->baseUrl, '/') . '/admin/oauth/access_token', ['Content-Type: application/json', 'Accept: application/json'],
            json_encode(['client_id' => $this->clientId, 'client_secret' => $this->clientSecret, 'code' => $code], JSON_THROW_ON_ERROR));
        $out = json_decode($raw, true);
        if ($status !== 200 || !is_array($out)) {
            throw new ApiError($status, $out['error'] ?? 'error', $out['error_description'] ?? "HTTP $status");
        }
        return $out;
    }

    /**
     * Checks the token an embedded page gets from the admin: who opened it
     * (sub), and in which store (store, store_id). null when it isn't valid.
     *
     * @return array<string, mixed>|null
     */
    public function session(string $token, ?int $now = null): ?array
    {
        $now ??= time();
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$head, $body, $sig] = array_map(static fn (string $p) => base64_decode(strtr($p, '-_', '+/'), true), $parts);
        if ($head === false || $body === false || $sig === false || (json_decode($head, true)['alg'] ?? '') !== 'HS256'
            || !hash_equals(hash_hmac('sha256', "$parts[0].$parts[1]", $this->clientSecret, true), $sig)) {
            return null;
        }
        $c = json_decode($body, true);
        $ok = is_array($c) && ($c['aud'] ?? '') === $this->clientId && ($c['exp'] ?? 0) > $now && ($c['nbf'] ?? PHP_INT_MAX) <= $now + 5;
        return $ok ? $c : null;
    }
}
