#!/usr/bin/env php
<?php

declare(strict_types=1);

use CodexRuntime\ActiveTurnRegistry;
use CodexRuntime\CodexSessionCatalog;
use CodexRuntime\Config;
use CodexRuntime\Contracts\ClockInterface;
use CodexRuntime\Contracts\RateLimitsProviderInterface;
use CodexRuntime\Contracts\TransportClientInterface;
use CodexRuntime\ControlQueue\CommandRepository;
use CodexRuntime\ControlWatcher;
use CodexRuntime\JsonFileStore;
use CodexRuntime\LimitMonitor;
use CodexRuntime\Logger;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\Router\ApiClient;
use CodexRuntime\Router\HttpClientInterface;
use CodexRuntime\Router\ProviderEnrollmentServiceInterface;
use CodexRuntime\Router\RouterProviderEnrollmentService;
use CodexRuntime\RuntimePaths;
use CodexRuntime\TransportMessageIngress;
use CodexRuntime\Voice\VoiceCommandServiceInterface;
use CodexRuntime\WorkerShutdownFlag;

require_once __DIR__ . '/../src/bootstrap.php';

$tmp_root = sys_get_temp_dir() . '/mcp-enrollment-command-' . bin2hex(random_bytes(4));
mkdir($tmp_root, 0775, true);

try {
    $config = new Config(['storage' => ['root' => $tmp_root . '/var']]);
    $paths = new RuntimePaths($config);
    $transport = new class implements TransportClientInterface {
        public array $messages = [];
        public function sendMessage(int|string $chatId, string $text, ?int $replyToMessageId = null, ?string $parseMode = null, bool $disableNotification = false): array { return []; }
        public function sendTranscript(int|string $chatId, string $text): array { return []; }
        public function sendWarning(int|string $chatId, string $text): array { return []; }
        public function sendSystem(int|string $chatId, string $text): array { $this->messages[] = $text; return []; }
        public function sendChatAction(int|string $chatId, string $action = 'typing'): void {}
    };
    $enrollment = new class implements ProviderEnrollmentServiceInterface {
        public int $calls = 0;
        public function createCode(): array
        {
            $this->calls++;
            return ['enrollment_code' => '7KQW-9MTR-X5NP-3YZA', 'expires_at' => '2030-01-01T13:00:00+00:00'];
        }
    };
    $limits = new class implements RateLimitsProviderInterface { public function read(): array { return []; } };
    $clock = new class implements ClockInterface { public function now(): int { return 0; } };
    $voice = new class implements VoiceCommandServiceInterface { public function handle(string $runtime_session_id, string $command): string { return ''; } };
    $watcher = new ControlWatcher(
        $config, new Logger($paths->logFile()), new CommandRepository($config),
        new ActiveTurnRegistry($paths->activeTurnFile()), new JsonFileStore($paths->managerStateFile()),
        $transport, new TransportMessageIngress(new EventRepository($config)), new CodexSessionCatalog(),
        new WorkerShutdownFlag($config, 'control_queue', 'shutdown_flag', $paths->workerShutdownFlagFile('control_watcher')),
        new LimitMonitor($config, $limits, $transport, $clock), $voice,
        null, null, null, null, null, $enrollment
    );
    $method = new ReflectionMethod(ControlWatcher::class, 'processTransportCommand');
    $run = static fn (string $text, string $chat_type): array => $method->invoke($watcher, [
        'type' => 'transport_command',
        'text' => $text,
        'channel_id' => 'session-1',
        'session_id' => 'session-1',
        'meta' => ['chat_type' => $chat_type],
    ]);

    $result = $run('/mcp', 'private');
    assertSame(true, $result['ok'] ?? null, 'private command result');
    assertSame(1, $enrollment->calls, 'Router enrollment call count');
    assertSame([
        "Код подключения MCP provider: `7KQW-9MTR-X5NP-3YZA`\n\nВведите его в настройках provider (например, расширения «Гоша Chrome»). Код действует до 16:00:00 01.01.2030 (МСК).",
    ], $transport->messages, 'private response');

    $transport->messages = [];
    $result = $run('/mcp now', 'private');
    assertSame(false, $result['ok'] ?? null, 'argument form result');
    assertSame(['Команда /mcp не принимает аргументов.'], $transport->messages, 'argument form response');

    $transport->messages = [];
    $result = $run('/mcp', 'supergroup');
    assertSame(false, $result['ok'] ?? null, 'group result');
    assertSame(['Команда /mcp работает только в личном чате.'], $transport->messages, 'group response');

    $http = new class implements HttpClientInterface {
        public array $requests = [];
        public function request(string $method, string $url, array $headers, ?string $body = null): array
        {
            $this->requests[] = [$method, $url, $body];
            return ['status_code' => 200, 'body' => '{"accepted":true,"enrollment_code":"7KQW-9MTR-X5NP-3YZA","expires_at":"2030-01-01T13:00:00+00:00"}'];
        }
    };
    $service_result = (new RouterProviderEnrollmentService(new ApiClient('https://router.example', 'core-token', $http)))->createCode();
    assertSame([['POST', 'https://router.example/api/v1/core/provider-enrollment-code', '{}']], $http->requests, 'Router provider enrollment request');
    assertSame(['enrollment_code' => '7KQW-9MTR-X5NP-3YZA', 'expires_at' => '2030-01-01T13:00:00+00:00'], $service_result, 'Router provider enrollment result');

    fwrite(STDOUT, "MCP enrollment command smoke: OK\n");
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, "MCP enrollment command smoke failed: {$e->getMessage()}\n");
    exit(1);
} finally {
    deleteTree($tmp_root);
}

function assertSame(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) throw new RuntimeException("Assertion failed for {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function deleteTree(string $path): void
{
    if (!is_dir($path)) return;
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $item_path = $path . '/' . $item;
        is_dir($item_path) ? deleteTree($item_path) : unlink($item_path);
    }
    rmdir($path);
}
