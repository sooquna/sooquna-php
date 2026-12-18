<?php

declare(strict_types=1);

namespace Sooquna;

/**
 * Your server's side of an app, at one address: rules asked before something
 * happens, screens in the admin and the till, and webhooks.
 *
 *     (new Plugin($secret))
 *         ->hook('booking.before_confirm', fn (array $c) => array_sum($c['data']['party']) > 10 ? Action::block('Call us.') : null)
 *         ->serve();
 *
 * In Laravel: [$status, $body] = $plugin->handle($request->getContent(), $request->headers->all());
 */
final class Plugin
{
    /** @var array<string, callable> */
    private array $hooks = [];
    /** @var array<string, callable> */
    private array $screens = [];
    /** @var array<string, callable> */
    private array $webhooks = [];

    public function __construct(#[\SensitiveParameter] private readonly string $secret)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException("Plugin needs the app's client secret.");
        }
    }

    /** By event, or by the handle in your manifest. Return an action, a list of them, or null to let it go on. */
    public function hook(string $name, callable $run): self
    {
        $this->hooks[$name] = $run;
        return $this;
    }

    /** By the handle in your manifest. Return ['title' => , 'body' => [components], 'state' => , 'actions' => ]. */
    public function screen(string $handle, callable $run): self
    {
        $this->screens[$handle] = $run;
        return $this;
    }

    /** By topic: ($payload, $id, $storeId). The same delivery can come twice: use $id to notice. */
    public function webhook(string $topic, callable $run): self
    {
        $this->webhooks[$topic] = $run;
        return $this;
    }

    /**
     * @param string $raw the body exactly as it arrived
     * @param array<string, string|list<string|null>> $headers
     * @return array{int, string} the status and the JSON to answer with
     */
    public function handle(string $raw, array $headers): array
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower((string) $k)] = (string) (is_array($v) ? ($v[0] ?? '') : $v);
        }
        $topic = $h['x-sooquna-topic'] ?? '';
        $real = $topic !== '' ? Signature::webhook($raw, $h['x-sooquna-hmac-sha256'] ?? '', $this->secret) : Signature::call($raw, $h['x-sooquna-signature'] ?? '', $this->secret);
        if (!$real) {
            return self::json(401, ['error' => "The signature isn't valid."]);
        }
        try {
            $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if ($topic !== '') {
                if (isset($this->webhooks[$topic])) {
                    ($this->webhooks[$topic])($body, $h['x-sooquna-webhook-id'] ?? '', $h['x-sooquna-store-id'] ?? '');
                }
                return self::json(200, new \stdClass());
            }
            if (isset($body['screen'])) {
                $run = $this->screens[$body['screen']] ?? null;
                return $run ? self::json(200, $run($body)) : self::json(404, ['error' => 'The app has no such screen.']);
            }
            $run = $this->hooks[$body['hook'] ?? ''] ?? $this->hooks[$body['event'] ?? ''] ?? null;
            if (!$run) {
                return self::json(404, ['error' => 'The app has no such hook.']);
            }
            $out = $run($body) ?? [];
            return self::json(200, ['actions' => isset($out['type']) ? [$out] : array_values($out)]);
        } catch (\Throwable $e) {
            error_log('sooquna plugin: ' . $e);
            return self::json(500, ['error' => 'The app failed.']);
        }
    }

    /** Answers the current request (plain PHP). */
    public function serve(): void
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($k, 5))] = (string) $v;
            }
        }
        [$status, $body] = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $this->handle((string) file_get_contents('php://input'), $headers) : self::json(405, ['error' => 'Send a POST.']);
        http_response_code($status);
        header('Content-Type: application/json');
        echo $body;
    }

    /** @return array{int, string} */
    private static function json(int $status, mixed $body): array
    {
        return [$status, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }
}
