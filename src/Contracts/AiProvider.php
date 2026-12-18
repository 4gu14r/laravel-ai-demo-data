<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Contracts;

use Aguiar\LaravelAiDemoData\Data\ProviderResponse;

interface AiProvider
{
    /**
     * Generate JSON data constrained by the supplied provider schema.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $options
     */
    public function generateStructured(string $prompt, array $schema, array $options = []): ProviderResponse;
}
