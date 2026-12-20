<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Contracts;

/**
 * Optional Factory contract for fields with stricter domain constraints than
 * their underlying database scalar type can express.
 */
interface ProvidesDemoDataFieldConstraints
{
    /**
     * Return rules keyed by a real model column.
     *
     * allowed_values is a non-empty scalar list. generated=false keeps a
     * calculated/application-owned field out of AI output. Explicit values
     * are intersected with any PHP backed-enum cast.
     *
     * @return array<string, array<string, mixed>>
     */
    public function demoDataFieldConstraints(): array;
}
