<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use CodexRuntime\Config;
use CodexRuntime\Router\CurlHttpClient;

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

function assertConfigRejected(array $router, string $label): void
{
    try {
        CurlHttpClient::fromConfig(new Config(['router' => $router]));
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException("{$label}: expected configuration error");
}

$defaults = CurlHttpClient::fromConfig(new Config(['router' => []]));
assertSameValue(40.0, $defaults->requestTimeoutSeconds(), 'default request timeout');
assertSameValue(15.0, $defaults->connectTimeoutSeconds(), 'default connect timeout');

$custom = CurlHttpClient::fromConfig(new Config(['router' => [
    'request_timeout_seconds' => 12.5,
    'connect_timeout_seconds' => 3,
    'core_events_wait_seconds' => 10,
]]));
assertSameValue(12.5, $custom->requestTimeoutSeconds(), 'configured request timeout');
assertSameValue(3.0, $custom->connectTimeoutSeconds(), 'configured connect timeout');

assertConfigRejected(['request_timeout_seconds' => 0], 'zero request timeout');
assertConfigRejected(['connect_timeout_seconds' => -1], 'negative connect timeout');
assertConfigRejected(['request_timeout_seconds' => 5, 'connect_timeout_seconds' => 6], 'connect timeout above request timeout');
assertConfigRejected(['request_timeout_seconds' => 20, 'core_events_wait_seconds' => 20], 'request timeout not above long poll wait');

fwrite(STDOUT, "Router HTTP timeouts smoke: OK\n");
