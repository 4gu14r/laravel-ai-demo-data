<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Contracts;

/**
 * Optional contract implemented by a Laravel factory when its demo-data
 * payload includes structured values that are not database columns.
 *
 * The factory remains the source of truth for the extra AI schema and the
 * application workflow responsible for persisting that payload.
 */
interface ProvidesDemoDataPayload
{
    /**
     * Return a JSON-schema-like definition keyed by generated payload name.
     *
     * Supported types: string, integer, number, boolean, date, date-time,
     * object, and array. Object definitions use "properties" and "required";
     * array definitions use "items", "min_items", and "max_items".
     *
     * @return array<string, array<string, mixed>>
     */
    public function demoDataPayloadSchema(): array;

    /**
     * Return the application workflow class that persists this payload.
     *
     * @return class-string
     */
    public function demoDataWorkflow(): string;
}
