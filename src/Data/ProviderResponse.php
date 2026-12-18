<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Data;

final readonly class ProviderResponse
{
    /**
     * @param array<string, mixed>|array<int, mixed> $data
     * @param array<string, int|null> $usage
     */
    public function __construct(
        public array $data,
        public string $model,
        public array $usage = [],
    ) {}
}
