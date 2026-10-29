<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use CodexRuntime\Router\CurlHttpClient;

$reflection = new ReflectionClass(CurlHttpClient::class);

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '%s: expected %s, got %s',
            $label,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

assertSameValue(15, $reflection->getConstant('CONNECT_TIMEOUT_SECONDS'), 'Router connect timeout');
assertSameValue(40, $reflection->getConstant('REQUEST_TIMEOUT_SECONDS'), 'Router request timeout');

fwrite(STDOUT, "Router HTTP timeouts smoke: OK\n");
