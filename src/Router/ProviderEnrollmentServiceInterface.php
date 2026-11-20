<?php

declare(strict_types=1);

namespace CodexRuntime\Router;

interface ProviderEnrollmentServiceInterface
{
    /** @return array{enrollment_code:string,expires_at:string} */
    public function createCode(): array;
}
