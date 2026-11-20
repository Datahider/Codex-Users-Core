<?php

declare(strict_types=1);

namespace CodexRuntime\Mcp;

interface ProviderRouterClientInterface
{
    /** @return list<array<string, mixed>> online providers of the tenant */
    public function listProviders(): array;

    /**
     * @param array{runtime_session_id:string,provider_id:string,request_id:string,name:string,arguments:array<string,mixed>|object,timeout_seconds:int} $payload
     * @return 'accepted'|'provider_offline'
     */
    public function call(array $payload): string;
}
