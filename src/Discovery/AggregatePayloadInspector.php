<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use InvalidArgumentException;

/**
 * Builds safe structured payloads for conventional factory-backed aggregate
 * children. This class only uses discovered Eloquent relationship metadata and
 * Factory definitions; it never executes application services or observers.
 */
class AggregatePayloadInspector
{
    public function __construct(
        private readonly FactoryDefinitionInspector $factories,
    ) {}

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed>|null $parentFactory
     * @return array{
     *     payload_schema: array<string, array<string, mixed>>,
     *     relationships: array<string, array<string, mixed>>,
     *     derived_fields: array<string, array<string, string>>
     * }
     */
    public function inspect(array $profile, string $parentClass, ?array $parentFactory = null): array
    {
        $empty = [
            'payload_schema' => [],
            'relationships' => [],
            'derived_fields' => [],
        ];

        $parentSettings = $profile['models'][$parentClass] ?? null;

        if (! is_array($parentSettings)) {
            return $empty;
        }

        if (($parentSettings['workflow'] ?? null) !== null
            || ($parentFactory['workflow_class'] ?? null) !== null) {
            // An explicit application workflow owns this aggregate. Do not
            // create a second, package-managed representation of its children.
            return $empty;
        }

        $aggregateChildren = $profile['workflow_analysis']['aggregate_children'] ?? [];
        if (! is_array($aggregateChildren) || $aggregateChildren === []) {
            return $empty;
        }

        $parentFactory ??= $this->factories->inspect($parentClass, $parentSettings);
        if (! ($parentFactory['available'] ?? false)) {
            return $empty;
        }

        $schema = [];
        $relations = [];
        $lineDefinitions = [];

        foreach (($parentSettings['discovered_relationships'] ?? []) as $relationship) {
            if (! is_array($relationship)
                || ($relationship['type'] ?? null) !== 'has_many'
                || ! is_string($relationship['name'] ?? null)
                || ! is_string($relationship['related_model'] ?? null)) {
                continue;
            }

            $name = $relationship['name'];
            $childClass = $relationship['related_model'];
            $childEvidence = $aggregateChildren[$childClass] ?? null;
            $childSettings = $profile['models'][$childClass] ?? null;

            if (! is_array($childEvidence) || ! is_array($childSettings)) {
                continue;
            }

            $isOwnedByParent = collect($childEvidence['parents'] ?? [])->contains(
                static fn (array $parent): bool => ($parent['model'] ?? null) === $parentClass
                    && ($parent['relationship'] ?? null) === $name,
            );

            if (! $isOwnedByParent) {
                continue;
            }

            $childFactory = $this->factories->inspect($childClass, $childSettings);

            if (! ($childFactory['available'] ?? false)
                || ($childFactory['payload_schema'] ?? []) !== []
                || ($childFactory['workflow_class'] ?? null) !== null) {
                continue;
            }

            $childFields = $childFactory['attributes'] ?? [];
            if (! is_array($childFields) || $childFields === []) {
                continue;
            }

            if (array_key_exists($name, $parentFactory['attributes'] ?? [])
                || array_key_exists($name, $parentFactory['payload_schema'] ?? [])) {
                throw new InvalidArgumentException(
                    "The aggregate relationship '{$parentClass}::{$name}' conflicts with a factory or workflow payload field.",
                );
            }

            $properties = [];
            $required = [];

            foreach ($childFields as $field => $definition) {
                $properties[$field] = [
                    'type' => $definition['type'],
                    'description' => trim(
                        (string) ($definition['description'] ?? '')
                        .(isset($definition['max_length']) ? " Maximum length: {$definition['max_length']} characters." : ''),
                    ),
                    ...(! empty($definition['allowed_values']) ? ['allowed_values' => $definition['allowed_values']] : []),
                    ...(isset($definition['max_length']) ? ['max_length' => $definition['max_length']] : []),
                ];
                $required[] = $field;
            }

            $schema[$name] = [
                'type' => 'array',
                'description' => "Child records created through the {$name} relationship. Each entry must represent one coherent line belonging to this parent record.",
                'min_items' => max(1, (int) config('demo-data.generation.aggregate_min_items', 1)),
                'max_items' => max(
                    max(1, (int) config('demo-data.generation.aggregate_min_items', 1)),
                    (int) config('demo-data.generation.aggregate_max_items', 5),
                ),
                'items' => [
                    'type' => 'object',
                    'properties' => $properties,
                    'required' => $required,
                ],
            ];

            $relations[$name] = [
                'child_model' => $childClass,
                'foreign_key' => $relationship['foreign_key'] ?? null,
                'local_key' => $relationship['local_key'] ?? null,
                'factory_states' => $childSettings['factory_states'] ?? [],
                'fields' => array_keys($childFields),
            ];

            $lineDefinitions[$name] = $childFields;
        }

        $derivedFields = [];

        // A total is inferred only when the parent has a conventional monetary
        // total field and exactly one discovered line collection exposes both
        // quantity and unit_price as numeric factory attributes.
        if (count($lineDefinitions) === 1) {
            $relationName = array_key_first($lineDefinitions);
            $lineFields = $lineDefinitions[$relationName];
            $quantity = $lineFields['quantity'] ?? null;
            $unitPrice = $lineFields['unit_price'] ?? null;

            if (is_array($quantity)
                && is_array($unitPrice)
                && in_array($quantity['type'] ?? null, ['integer', 'number'], true)
                && in_array($unitPrice['type'] ?? null, ['integer', 'number'], true)) {
                foreach (($parentFactory['attributes'] ?? []) as $field => $definition) {
                    if (! is_string($field)
                        || ! in_array(strtolower($field), ['subtotal', 'sub_total', 'total', 'grand_total', 'total_amount'], true)
                        || ! in_array($definition['type'] ?? null, ['integer', 'number'], true)) {
                        continue;
                    }

                    if (array_key_exists($field, $parentSettings['fixed'] ?? [])) {
                        throw new InvalidArgumentException(
                            "The calculated aggregate field '{$parentClass}.{$field}' cannot also be configured as a fixed profile value.",
                        );
                    }

                    $derivedFields[$field] = [
                        'relationship' => $relationName,
                        'quantity' => 'quantity',
                        'unit_price' => 'unit_price',
                    ];
                }
            }
        }

        return [
            'payload_schema' => $schema,
            'relationships' => $relations,
            'derived_fields' => $derivedFields,
        ];
    }
}
