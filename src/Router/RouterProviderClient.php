<?php

declare(strict_types=1);

namespace CodexRuntime\Router;

use CodexRuntime\Mcp\ProviderRouterClientInterface;
use RuntimeException;

final class RouterProviderClient implements ProviderRouterClientInterface
{
    public function __construct(private ApiClient $api)
    {
    }

    public function listProviders(): array
    {
        $providers = $this->api->getJson('/api/v1/core/providers')['providers'] ?? null;
        if (!is_array($providers) || !array_is_list($providers)) {
            throw new RuntimeException('Router returned invalid providers response');
        }

        return $providers;
    }

    public function call(array $payload): string
    {
        $response = $this->api->postJsonWithStatus('/api/v1/core/provider-call', $payload);
        if ($response['status_code'] === 200 && ($response['body']['accepted'] ?? null) === true) {
            return 'accepted';
        }
        if ($response['status_code'] === 409 && ($response['body']['reason'] ?? null) === 'provider_offline') {
            return 'provider_offline';
        }

        throw new RuntimeException(
            'Router provider-call failed with HTTP ' . $response['status_code'] . ': '
            . json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }
}
