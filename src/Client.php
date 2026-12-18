<?php

declare(strict_types=1);

namespace Sooquna;

/**
 * The Admin API for one store: GraphQL and REST. Only requests that are safe
 * to send twice are retried: reads, and writes with an idempotency key.
 */
final class Client
{
    public const API_VERSION = '2026-10';
    public const API_URL = 'https://api.sooquna.com';

    /** @var \Closure(string, string, list<string>, ?string): array{int, string, array<string, string>} */
    private \Closure $send;
    /** @var \Closure(int): void */
    private \Closure $sleep;

    /**
     * @param string $token the store's access token, from App::exchangeCode
     * @param int $retries tries after the first, for requests safe to repeat
     * @param ?\Closure $send (method, url, headers, body) => [status, body, headers]; curl by default
     * @param ?\Closure $sleep (milliseconds) => void
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $version = self::API_VERSION,
        private readonly string $baseUrl = self::API_URL,
        private readonly int $retries = 3,
        ?\Closure $send = null,
        ?\Closure $sleep = null,
    ) {
        $this->send = $send ?? Http::send(...);
        $this->sleep = $sleep ?? static fn (int $ms) => usleep($ms * 1000);
    }

    /**
     * Runs a GraphQL query or mutation and returns its data. Queries are
     * retried, mutations aren't.
     *
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    public function graphql(string $query, array $variables = []): array
    {
        $plain = preg_replace('/#[^\n]*|"(?:\\\\.|[^"\\\\])*"/', '', $query) ?? $query;
        $safe = !preg_match('/(^|[\s}])(mutation|subscription)\b/', $plain);
        for ($attempt = 0; ; $attempt++) {
            $r = $this->run('POST', '/graphql.json', [], ['query' => $query, 'variables' => (object) $variables], null, $safe) ?? [];
            if (empty($r['errors'])) {
                return $r['data'] ?? [];
            }
            $err = new ApiError(200, $r['errors'][0]['extensions']['code'] ?? 'GRAPHQL', implode('; ', array_column($r['errors'], 'message')), $r['errors'], $r['data'] ?? null);
            if (!$safe || !$err->throttled() || $attempt >= $this->retries) {
                throw $err;
            }
            ($this->sleep)(1000 * 2 ** $attempt);
        }
    }

    /** @param array<string, scalar|null> $params */
    public function get(string $path, array $params = []): mixed
    {
        return $this->run('GET', $path, $params, null, null, true);
    }

    /** With an idempotency key of yours the API runs it once, however often it's sent, so it's retried. */
    public function post(string $path, mixed $body = null, ?string $idempotencyKey = null): mixed
    {
        return $this->run('POST', $path, [], $body, $idempotencyKey, $idempotencyKey !== null);
    }

    public function put(string $path, mixed $body = null): mixed
    {
        return $this->run('PUT', $path, [], $body, null, true);
    }

    public function patch(string $path, mixed $body = null): mixed
    {
        return $this->run('PATCH', $path, [], $body, null, false);
    }

    public function delete(string $path): mixed
    {
        return $this->run('DELETE', $path, [], null, null, true);
    }

    /**
     * Every item of a REST list, page by page.
     *
     * @param array<string, scalar|null> $params
     * @return \Generator<int, mixed>
     */
    public function list(string $path, array $params = []): \Generator
    {
        while (true) {
            $page = $this->get($path, $params);
            foreach ($page['data'] ?? [] as $item) {
                yield $item;
            }
            $next = $page['page_info']['end_cursor'] ?? null;
            if (empty($page['page_info']['has_next_page']) || !$next || $next === ($params['after'] ?? null)) {
                return;
            }
            $params['after'] = $next;
        }
    }

    /** @param array<string, scalar|null> $params */
    private function run(string $method, string $path, array $params, mixed $body, ?string $key, bool $safe): mixed
    {
        $url = rtrim($this->baseUrl, '/') . '/admin/api/' . $this->version . '/' . ltrim($path, '/');
        $params = array_map(static fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : $v, array_filter($params, static fn ($v) => $v !== null));
        if ($params) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Accept: application/json', 'X-Sooquna-Access-Token: ' . $this->token, 'User-Agent: sooquna-php/0.1.0'];
        $raw = null;
        if ($body !== null) {
            $raw = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        if ($key !== null) {
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        for ($attempt = 0; ; $attempt++) {
            $wait = 250 * 2 ** $attempt + random_int(0, 250);
            try {
                [$status, $answer, $got] = ($this->send)($method, $url, $headers, $raw);
                if ($status >= 200 && $status < 300) {
                    return $answer === '' ? null : json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
                }
                $err = Http::problem($status, $answer);
                if ((int) ($got['retry-after'] ?? 0) > 0) {
                    $wait = min((int) $got['retry-after'], 60) * 1000;
                }
            } catch (ApiError $e) {
                $err = $e;
            }
            if (!$safe || !in_array($err->status, [0, 429, 502, 503, 504], true) || $attempt >= $this->retries) {
                throw $err;
            }
            ($this->sleep)($wait);
        }
    }
}
