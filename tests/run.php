<?php

// Plain checks, so the SDK has no dependencies: php tests/run.php

declare(strict_types=1);

use Sooquna\{Action, ApiError, App, Client, Plugin, Signature};

spl_autoload_register(static fn (string $c) => str_starts_with($c, 'Sooquna\\') && require __DIR__ . '/../src/' . substr($c, 8) . '.php');
ini_set('error_log', '/dev/null');

$failed = 0;
$done = 0;
function check(bool $ok, string $what): void
{
    global $failed, $done;
    $done++;
    if (!$ok) {
        $failed++;
        fwrite(STDERR, "FAIL: $what\n");
    }
}
function fails(callable $f): ?ApiError
{
    try {
        $f();
    } catch (ApiError $e) {
        return $e;
    }
    return null;
}

// Signatures match the platform's (the shared contract).
$file = __DIR__ . '/../../contract/cases.json';
if (is_file($file)) {
    $c = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    check(in_array(Client::API_VERSION, $c['api_versions'], true), 'API version');
    foreach ($c['calls'] as $x) {
        check(Signature::call($x['body'], $x['header'], $c['secret'], $x['now']) === $x['valid'], "call: {$x['name']}");
    }
    foreach ($c['webhooks'] as $x) {
        check(Signature::webhook($x['body'], $x['header'], $c['secret']) === $x['valid'], "webhook: {$x['name']}");
    }
    foreach ($c['session_tokens'] as $x) {
        $s = (new App($c['client_id'], $c['secret']))->session($x['token'], $x['now']);
        check(($s !== null) === $x['valid'] && ($s['store'] ?? null) === ($x['store'] ?? null), "session token: {$x['name']}");
    }
}

// The client.
$seen = [];
$fake = static function (array ...$answers) use (&$seen): Client {
    $seen = [];
    $send = static function (string $m, string $u, array $h, ?string $b) use (&$seen, $answers): array {
        $seen[] = [$m, $u, $h, $b];
        $a = $answers[min(count($seen), count($answers)) - 1];
        return [$a[0], isset($a[1]) ? json_encode($a[1]) : '', $a[2] ?? []];
    };
    return new Client('t', send: $send, sleep: static function (int $ms): void {});
};
check($fake([503], [429], [200, ['ok' => true]])->get('/products', ['limit' => 2, 'vendor' => null]) === ['ok' => true], 'a read is retried');
check(count($seen) === 3 && $seen[0][1] === 'https://api.sooquna.com/admin/api/2026-10/products?limit=2' && in_array('X-Sooquna-Access-Token: t', $seen[0][2], true), 'the request');
$api = $fake([503]);
check(fails(fn () => $api->post('/products', ['title' => 'Mug']))?->status === 503 && count($seen) === 1, 'a POST is sent once');
check(fails(fn () => $api->post('/orders', [], 'k1')) !== null && count($seen) === 5 && in_array('Idempotency-Key: k1', $seen[4][2], true), 'with a key it is retried');
$e = fails(fn () => $fake([422, ['code' => 'validation_failed', 'detail' => 'Check.', 'errors' => [['field' => 'title', 'message' => 'Enter a title.']]]])->put('/products/1', []));
check($e?->errorCode === 'validation_failed' && $e->errors[0]['field'] === 'title' && !$e->throttled(), 'errors carry the fields');
$slow = ['errors' => [['message' => 'slow', 'extensions' => ['code' => 'THROTTLED']]]];
check($fake([200, $slow], [200, ['data' => ['shop' => ['name' => 'Oasis']]]])->graphql('{ shop { name } }')['shop']['name'] === 'Oasis', 'a query');
check($seen[0][3] === '{"query":"{ shop { name } }","variables":{}}', 'no variables is an object');
$api = $fake([503]);
check(fails(fn () => $api->graphql("# make one\nmutation { bookingCreate { booking { id } } }")) !== null && count($seen) === 1, 'a mutation is sent once');
$list = iterator_to_array($fake([200, ['data' => [1, 2], 'page_info' => ['has_next_page' => true, 'end_cursor' => 'c2']]], [200, ['data' => [3], 'page_info' => ['has_next_page' => false]]])->list('/orders'), false);
check($list === [1, 2, 3] && str_contains($seen[1][1], 'after=c2'), 'a list, page by page');
$ok = new App('c', 's', send: static fn () => [200, '{"access_token":"at","store":"oasis"}', []]);
check($ok->exchangeCode('x')['access_token'] === 'at', 'a code becomes a token');
$bad = new App('c', 's', send: static fn () => [400, '{"error":"invalid_grant","error_description":"Used."}', []]);
check(fails(fn () => $bad->exchangeCode('x'))?->errorCode === 'invalid_grant', 'a used code');

// The plugin.
$hook = null;
$p = (new Plugin('s'))
    ->hook('booking.before_confirm', static fn (array $c) => $c['data']['party']['adult'] > 4 ? Action::block('Call us for groups.') : null)
    ->hook('bags', static fn () => [Action::addLine('Bag', '0.50'), Action::notice('Hi')])
    ->screen('points', static fn (array $c) => ['title' => 'Points', 'body' => [['type' => 'text', 'text' => $c['locale'] === 'ar' ? 'نقاط' : 'Points']]])
    ->webhook('orders/create', static function (array $o, string $id) use (&$hook): void { $hook = [$o, $id]; });
$call = static function (array $body) use ($p): array {
    $raw = json_encode($body);
    $t = time();
    return $p->handle($raw, ['X-Sooquna-Signature' => "t=$t,v1=" . hash_hmac('sha256', "$t.$raw", 's')]);
};
check($call(['event' => 'booking.before_confirm', 'hook' => 'id', 'data' => ['party' => ['adult' => 5]]]) === [200, '{"actions":[{"type":"block","message":"Call us for groups."}]}'], 'a block');
check($call(['event' => 'booking.before_confirm', 'hook' => 'id', 'data' => ['party' => ['adult' => 1]]]) === [200, '{"actions":[]}'], 'nothing to say');
check(count(json_decode($call(['event' => 'x', 'hook' => 'bags'])[1], true)['actions']) === 2, 'two actions');
check(str_contains($call(['screen' => 'points', 'locale' => 'ar'])[1], 'نقاط'), 'a screen');
check($call(['event' => 'x', 'hook' => 'x'])[0] === 404, 'an unknown hook');
check((new Plugin('s'))->hook('x', static fn () => throw new \LogicException('no'))->handle('{}', [])[0] === 401, 'unsigned');
$raw = '{"id":"o1"}';
$w = ['x-sooquna-topic' => ['orders/create'], 'x-sooquna-webhook-id' => ['w1'], 'x-sooquna-hmac-sha256' => [base64_encode(hash_hmac('sha256', $raw, 's', true))]];
check($p->handle($raw, $w) === [200, '{}'] && $hook === [['id' => 'o1'], 'w1'], 'a webhook');

echo $failed ? "$failed of $done checks failed\n" : "$done checks passed\n";
exit($failed ? 1 : 0);
