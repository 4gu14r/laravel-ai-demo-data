<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Contracts;

use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;

/**
 * Application-owned business workflow for one generated payload.
 *
 * Implementations should call the application's existing services, builders,
 * actions, and domain APIs. The package deliberately does not recreate those
 * business rules.
 */
interface DemoDataWorkflow
{
    /**
     * Persist one generated payload through the application's real workflow.
     *
     * All Eloquent models created during this method are automatically tracked
     * when they use the run's database connection.
     *
     * @param array<string, mixed> $payload
     */
    public function persist(array $payload, DemoDataRunContext $context): void;

    /**
     * Reverse changes made to pre-existing records during persist().
     *
     * Tracked models created by this run are deleted by the package after this
     * method completes. Use the context to restore snapshots of existing rows
     * or other reversible business side effects.
     */
    public function cleanup(DemoDataRunContext $context): void;
}
