<?php

declare(strict_types=1);

namespace CodexRuntime\Router;

use RuntimeException;

final class CurlHttpClient implements HttpClientInterface
{
    public const CONNECT_TIMEOUT_SECONDS = 15;
    public const REQUEST_TIMEOUT_SECONDS = 40;

    public function __construct(private float $request_timeout_seconds = self::REQUEST_TIMEOUT_SECONDS)
    {
        if ($this->request_timeout_seconds <= 0) {
            throw new RuntimeException('Router HTTP request timeout must be positive');
        }
    }

    public function request(string $method, string $url, array $headers, ?string $body = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException("Cannot initialize cURL for {$url}");
        }

        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = $name . ': ' . $value;
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil(min(self::CONNECT_TIMEOUT_SECONDS, $this->request_timeout_seconds) * 1000),
            CURLOPT_TIMEOUT_MS => (int) ceil($this->request_timeout_seconds * 1000),
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $raw = curl_exec($ch);
        if (!is_string($raw)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Router HTTP request failed: ' . $error);
        }

        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status_code' => $statusCode,
            'body' => $raw,
        ];
    }
}
