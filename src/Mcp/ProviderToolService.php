<?php

declare(strict_types=1);

namespace CodexRuntime\Mcp;

use CodexRuntime\Logger;
use RuntimeException;
use Throwable;

final class ProviderToolService
{
    /** @var array<int, array<string, mixed>> */
    private array $tools = [];
    /** @var array<string, array{provider_id:string,name:string}> */
    private array $routes = [];
    private bool $warmed = false;

    public function __construct(
        private TransportToolStore $store,
        private ProviderRouterClientInterface $client,
        private Logger $logger,
        private string $runtime_session_id,
        private float $call_timeout_seconds
    ) {
        if ($this->call_timeout_seconds <= 0) {
            throw new RuntimeException('Provider tool call timeout must be positive');
        }
    }

    /**
     * @param list<string> $taken_names local and transport tool names
     * @return array<int, array<string, mixed>>
     */
    public function warmup(array $taken_names): array
    {
        if ($this->warmed) {
            return $this->tools;
        }
        $this->warmed = true;

        try {
            $providers = $this->client->listProviders();
        } catch (Throwable $e) {
            $this->logger->error('Provider tool list failed', [
                'runtime_session_id' => $this->runtime_session_id,
                'error' => $e->getMessage(),
            ]);
            return $this->tools = [];
        }

        $taken = array_fill_keys($taken_names, true);
        foreach ($providers as $provider) {
            try {
                [$tools, $routes] = $this->providerTools($provider, $taken);
            } catch (RuntimeException $e) {
                $this->logger->error('Provider tool list rejected', [
                    'runtime_session_id' => $this->runtime_session_id,
                    'provider' => is_array($provider) ? ($provider['name'] ?? null) : null,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
            foreach ($routes as $name => $route) {
                $taken[$name] = true;
                $this->routes[$name] = $route;
            }
            array_push($this->tools, ...$tools);
        }

        return $this->tools;
    }

    public function hasTool(string $name): bool
    {
        return isset($this->routes[$name]);
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    public function call(string $name, array $arguments): array
    {
        $route = $this->routes[$name] ?? null;
        if ($route === null) {
            throw new RuntimeException('Unknown MCP tool');
        }

        $request_id = $this->store->register($this->runtime_session_id, 'call', $this->call_timeout_seconds);
        try {
            $status = $this->client->call([
                'runtime_session_id' => $this->runtime_session_id,
                'provider_id' => $route['provider_id'],
                'request_id' => $request_id,
                'name' => $route['name'],
                'arguments' => $arguments === [] ? (object) [] : $arguments,
                'timeout_seconds' => (int) ceil($this->call_timeout_seconds),
            ]);
        } catch (Throwable $e) {
            $this->store->cancel($request_id);
            $this->logger->error('Provider tool call failed', ['request_id' => $request_id, 'name' => $name, 'error' => $e->getMessage()]);
            return $this->errorResult(['code' => 'provider_call_failed', 'message' => $e->getMessage()]);
        }
        if ($status === 'provider_offline') {
            $this->store->cancel($request_id);
            return $this->errorResult(['code' => 'provider_offline', 'message' => 'MCP provider is offline']);
        }

        $response = $this->store->await($request_id, $this->call_timeout_seconds);
        if ($response === null) {
            $this->logger->error('Provider tool call timed out', ['request_id' => $request_id, 'name' => $name]);
            return $this->errorResult(['code' => 'provider_timeout', 'message' => 'MCP provider did not answer in time']);
        }
        if ((string) ($response['request_id'] ?? '') !== $request_id) {
            throw new RuntimeException('Provider tool response request_id mismatch');
        }
        $type = (string) ($response['type'] ?? '');
        if ($type === 'result'
            && is_array($response['result'] ?? null)
            && is_array($response['result']['content'] ?? null)
            && (!isset($response['result']['isError']) || is_bool($response['result']['isError']))) {
            return $response['result'];
        }
        if ($type === 'error'
            && is_array($response['error'] ?? null)
            && is_string($response['error']['code'] ?? null)
            && is_string($response['error']['message'] ?? null)) {
            return $this->errorResult($response['error']);
        }
        throw new RuntimeException('Invalid provider tool call response');
    }

    /**
     * @param array<string, true> $taken
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array{provider_id:string,name:string}>}
     */
    private function providerTools(mixed $provider, array $taken): array
    {
        if (!is_array($provider)
            || !is_string($provider['provider_id'] ?? null)
            || !is_string($provider['name'] ?? null)
            || !is_array($provider['tools'] ?? null)) {
            throw new RuntimeException('Invalid provider in Router list');
        }

        $tools = [];
        $routes = [];
        foreach ($provider['tools'] as $tool) {
            if (!is_array($tool)
                || trim((string) ($tool['name'] ?? '')) === ''
                || !is_string($tool['description'] ?? null)
                || !is_array($tool['inputSchema'] ?? null)) {
                throw new RuntimeException('Invalid MCP Tool in provider list');
            }
            $name = $provider['name'] . '__' . $tool['name'];
            if (isset($taken[$name]) || isset($routes[$name])) {
                throw new RuntimeException("Provider tool name collision: {$name}");
            }
            if (($tool['inputSchema']['type'] ?? null) === 'object') {
                $properties = $tool['inputSchema']['properties'] ?? [];
                if ($properties === []) {
                    $tool['inputSchema']['properties'] = (object) [];
                } elseif (!is_array($properties) || array_is_list($properties)) {
                    throw new RuntimeException("Provider tool properties must be an object: {$name}");
                }
            }
            $routes[$name] = ['provider_id' => $provider['provider_id'], 'name' => $tool['name']];
            $tool['name'] = $name;
            $tools[] = $tool;
        }

        return [$tools, $routes];
    }

    /** @param array<string, mixed> $error @return array<string, mixed> */
    private function errorResult(array $error): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($error, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
            'isError' => true,
        ];
    }
}
