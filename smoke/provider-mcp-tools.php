#!/usr/bin/env php
<?php

declare(strict_types=1);

use CodexRuntime\Logger;
use CodexRuntime\Mcp\CoreEnvironmentToolInterface;
use CodexRuntime\Mcp\DocumentToolInterface;
use CodexRuntime\Mcp\ImageToolInterface;
use CodexRuntime\Mcp\ProviderRouterClientInterface;
use CodexRuntime\Mcp\ProviderToolService;
use CodexRuntime\Mcp\ResponseDeliveryToolInterface;
use CodexRuntime\Mcp\StdioServer;
use CodexRuntime\Mcp\TransportToolStore;
use CodexRuntime\Router\ApiClient;
use CodexRuntime\Router\HttpClientInterface;
use CodexRuntime\Router\RouterProviderClient;

require_once __DIR__ . '/../src/bootstrap.php';

$root = sys_get_temp_dir() . '/core-provider-tools-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
$logger = new Logger($root . '/runtime.log');
$store = new TransportToolStore($root . '/ipc', $logger);
$local_names = ['get_core_environment', 'send_document', 'send_image', 'set_response_delivery'];

$client = new class($store) implements ProviderRouterClientInterface {
    public array $calls = [];
    public int $list_calls = 0;
    public ?RuntimeException $list_error = null;
    public array $providers = [
        [
            'provider_id' => 'p-home',
            'name' => 'home',
            'tools' => [
                ['name' => 'getBrowserVersion', 'description' => 'Version', 'inputSchema' => ['type' => 'object', 'properties' => []], 'annotations' => ['readOnlyHint' => true]],
                ['name' => 'offline', 'description' => '', 'inputSchema' => ['type' => 'object']],
                ['name' => 'broken', 'description' => '', 'inputSchema' => ['type' => 'object']],
                ['name' => 'silent', 'description' => '', 'inputSchema' => ['type' => 'object']],
                ['name' => 'denied', 'description' => '', 'inputSchema' => ['type' => 'object']],
            ],
        ],
        [
            'provider_id' => 'p-clash',
            'name' => 'clash',
            'tools' => [
                ['name' => 'ok', 'description' => '', 'inputSchema' => ['type' => 'object']],
                ['name' => 'taken', 'description' => '', 'inputSchema' => ['type' => 'object']],
            ],
        ],
        [
            'provider_id' => 'p-invalid',
            'name' => 'invalid',
            'tools' => [
                ['name' => 'fine', 'description' => '', 'inputSchema' => ['type' => 'object']],
                ['name' => 'nodesc', 'inputSchema' => ['type' => 'object']],
            ],
        ],
        [
            'provider_id' => 'p-work',
            'name' => 'work',
            'tools' => [
                ['name' => 'getBrowserVersion', 'description' => 'Work version', 'inputSchema' => ['type' => 'object']],
            ],
        ],
    ];

    public function __construct(private TransportToolStore $store)
    {
    }

    public function listProviders(): array
    {
        $this->list_calls++;
        if ($this->list_error !== null) {
            throw $this->list_error;
        }

        return $this->providers;
    }

    public function call(array $payload): string
    {
        $this->calls[] = $payload;
        if ($payload['name'] === 'offline') {
            return 'provider_offline';
        }
        if ($payload['name'] === 'broken') {
            throw new RuntimeException('Router exploded');
        }
        if ($payload['name'] === 'getBrowserVersion') {
            $this->store->acceptResponse($payload['runtime_session_id'], [
                'type' => 'result',
                'request_id' => $payload['request_id'],
                'result' => ['content' => [['type' => 'text', 'text' => $payload['provider_id']]], 'isError' => false],
            ]);
        }
        if ($payload['name'] === 'denied') {
            $this->store->acceptResponse($payload['runtime_session_id'], [
                'type' => 'error',
                'request_id' => $payload['request_id'],
                'error' => ['code' => 'session_denied', 'message' => 'Denied'],
            ]);
        }

        return 'accepted';
    }
};

$service = new ProviderToolService($store, $client, $logger, 'session-a', 0.05);
$tools = $service->warmup(array_merge($local_names, ['clash__taken']));
assertSame(
    ['home__getBrowserVersion', 'home__offline', 'home__broken', 'home__silent', 'home__denied', 'work__getBrowserVersion'],
    array_column($tools, 'name'),
    'prefixed provider tools without collided and invalid providers'
);
assertSame(['readOnlyHint' => true], $tools[0]['annotations'] ?? null, 'opaque tool fields kept');
assertTrue(is_object($tools[0]['inputSchema']['properties'] ?? null), 'empty properties normalized to object');
assertTrue(is_object($tools[5]['inputSchema']['properties'] ?? null), 'missing properties normalized to object');
assertSame($tools, $service->warmup([]), 'warmup is computed once');
assertSame(1, $client->list_calls, 'single Router list call');
assertTrue($service->hasTool('work__getBrowserVersion'), 'hasTool published name');
assertSame(false, $service->hasTool('getBrowserVersion'), 'hasTool rejects unprefixed name');

$result = $service->call('work__getBrowserVersion', []);
assertSame('p-work', $result['content'][0]['text'] ?? null, 'routed to provider');
$payload = $client->calls[0];
assertSame('session-a', $payload['runtime_session_id'], 'call runtime session');
assertSame('p-work', $payload['provider_id'], 'call provider id');
assertSame('getBrowserVersion', $payload['name'], 'call uses original tool name');
assertTrue(is_object($payload['arguments']), 'empty arguments sent as object');
assertSame(1, $payload['timeout_seconds'], 'timeout rounded up to integer seconds');
assertTrue(preg_match('/^[a-f0-9]{32}$/', $payload['request_id']) === 1, 'request id format');

$service->call('home__getBrowserVersion', ['value' => 7]);
assertSame(['value' => 7], $client->calls[1]['arguments'], 'arguments passed through');

$started = microtime(true);
$offline = $service->call('home__offline', []);
assertSame(true, $offline['isError'] ?? null, 'offline is tool error');
assertSame('provider_offline', json_decode($offline['content'][0]['text'], true)['code'] ?? null, 'offline code');
assertTrue(microtime(true) - $started < 0.04, 'offline does not wait');

$failed = $service->call('home__broken', []);
assertSame('provider_call_failed', json_decode($failed['content'][0]['text'], true)['code'] ?? null, 'Router failure code');
assertContains('Router exploded', $failed['content'][0]['text'], 'Router failure message');

$timeout = $service->call('home__silent', []);
assertSame('provider_timeout', json_decode($timeout['content'][0]['text'], true)['code'] ?? null, 'timeout code');
$silent_request_id = $client->calls[array_key_last($client->calls)]['request_id'];
assertSame(false, $store->acceptResponse('session-a', [
    'type' => 'result',
    'request_id' => $silent_request_id,
    'result' => ['content' => []],
]), 'late provider response discarded');

$denied = $service->call('home__denied', []);
assertSame(true, $denied['isError'] ?? null, 'provider error is tool error');
assertSame('{"code":"session_denied","message":"Denied"}', $denied['content'][0]['text'] ?? null, 'provider error JSON');

assertThrows(fn () => $service->call('home__missing', []), 'Unknown MCP tool', 'unknown provider tool');

$client->list_error = new RuntimeException('Router down');
$failed_list = new ProviderToolService($store, $client, $logger, 'session-b', 0.05);
assertSame([], $failed_list->warmup($local_names), 'Router list failure leaves no provider tools');

$client->list_error = null;
$client->providers = [['provider_id' => 'p-local', 'name' => 'x', 'tools' => [
    ['name' => 'y', 'description' => '', 'inputSchema' => ['type' => 'object']],
]]];
$stdio_service = new ProviderToolService($store, $client, $logger, 'session-c', 0.05);
$tool = new class implements DocumentToolInterface, ImageToolInterface, ResponseDeliveryToolInterface, CoreEnvironmentToolInterface {
    public function sendDocument(string $path, string $caption = ''): array { throw new RuntimeException('unexpected'); }
    public function sendImage(string $path, string $caption = ''): array { throw new RuntimeException('unexpected'); }
    public function setResponseDelivery(string $mode, string $scope): array { throw new RuntimeException('unexpected'); }
    public function describe(): array { throw new RuntimeException('unexpected'); }
};
$input = fopen('php://temp', 'r+');
$output = fopen('php://temp', 'r+');
fwrite($input, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]) . "\n");
fwrite($input, json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'x__y', 'arguments' => []]]) . "\n");
rewind($input);
(new StdioServer($tool, $tool, $tool, $tool, null, $stdio_service))->run($input, $output);
rewind($output);
$responses = array_map(static fn (string $line): array => json_decode($line, true), array_values(array_filter(array_map('trim', explode("\n", stream_get_contents($output))))));
assertSame(
    ['get_core_environment', 'send_document', 'send_image', 'set_response_delivery', 'x__y'],
    array_column($responses[0]['result']['tools'] ?? [], 'name'),
    'StdioServer lists local then provider tools'
);
assertSame('provider_timeout', json_decode($responses[1]['result']['content'][0]['text'] ?? '{}', true)['code'] ?? null, 'StdioServer routes provider call');
assertSame('y', $client->calls[array_key_last($client->calls)]['name'], 'StdioServer provider call name');

$http = new class implements HttpClientInterface {
    public array $requests = [];
    public array $responses = [];

    public function request(string $method, string $url, array $headers, ?string $body = null): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];

        return array_shift($this->responses);
    }
};
$router_client = new RouterProviderClient(new ApiClient('https://router.example', 'core-token', $http));
$http->responses[] = ['status_code' => 200, 'body' => '{"providers":[{"provider_id":"p","name":"home","tools":[]}]}'];
assertSame([['provider_id' => 'p', 'name' => 'home', 'tools' => []]], $router_client->listProviders(), 'Router providers list');
assertSame(['method' => 'GET', 'url' => 'https://router.example/api/v1/core/providers', 'body' => null], $http->requests[0], 'Router providers request');
$http->responses[] = ['status_code' => 200, 'body' => '{"accepted":true}'];
$call_payload = ['runtime_session_id' => 's', 'provider_id' => 'p', 'request_id' => str_repeat('a', 32), 'name' => 'n', 'arguments' => (object) [], 'timeout_seconds' => 60];
assertSame('accepted', $router_client->call($call_payload), 'Router provider-call accepted');
assertSame('https://router.example/api/v1/core/provider-call', $http->requests[1]['url'], 'Router provider-call URL');
assertContains('"arguments":{}', (string) $http->requests[1]['body'], 'Router provider-call keeps empty object');
$http->responses[] = ['status_code' => 409, 'body' => '{"accepted":false,"reason":"provider_offline"}'];
assertSame('provider_offline', $router_client->call($call_payload), 'Router provider-call offline');
$http->responses[] = ['status_code' => 404, 'body' => '{"accepted":false,"reason":"unknown_tool"}'];
assertThrows(fn () => $router_client->call($call_payload), 'HTTP 404', 'Router provider-call other error');
$http->responses[] = ['status_code' => 200, 'body' => '{"providers":"x"}'];
assertThrows(fn () => $router_client->listProviders(), 'invalid providers', 'Router invalid providers response');

fwrite(STDOUT, "Provider MCP tools smoke: OK\n");

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException("Assertion failed for {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assertTrue(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Assertion failed for {$label}");
    }
}

function assertContains(string $needle, string $haystack, string $label): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException("Assertion failed for {$label}: missing {$needle} in {$haystack}");
    }
}

function assertThrows(callable $callback, string $message, string $label): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), $message)) {
            return;
        }
        throw new RuntimeException("Assertion failed for {$label}: unexpected exception {$e->getMessage()}");
    }
    throw new RuntimeException("Assertion failed for {$label}: no exception");
}
