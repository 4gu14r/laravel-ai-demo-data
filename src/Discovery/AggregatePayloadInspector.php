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
     * Find a stable, non-sensitive natural key for linking generated records
     * before database primary keys exist.
     *
     * @param array<string, mixed> $profile
     * @return array{field: string, price_field: string|null}|null
     */
    private function referenceDefinition(array $profile, string $relatedClass): ?array
    {
        $settings = $profile['models'][$relatedClass] ?? null;
        if (! is_array($settings)
            || ! ($settings['enabled'] ?? false)
            || ($settings['generation_mode'] ?? 'direct') !== 'direct') {
            return null;
        }

        $factory = $this->factories->inspect($relatedClass, $settings);
        if (! ($factory['available'] ?? false)) {
            return null;
        }

        $priceField = null;
        $relatedFactory = $factory['attributes'] ?? [];
        foreach (['sale_price', 'retail_price', 'selling_price', 'price'] as $candidate) {
            if (is_array($relatedFactory[$candidate] ?? null)
                && in_array($relatedFactory[$candidate]['type'] ?? null, ['integer', 'number'], true)) {
                $priceField = $candidate;
                break;
            }
        }

        foreach (['sku', 'code', 'reference', 'slug', 'name', 'title'] as $candidate) {
            $field = $factory['attributes'][$candidate] ?? null;
            if (is_array($field) && ($field['type'] ?? null) === 'string') {
                return ['field' => $candidate, 'price_field' => $priceField];
            }
        }

        return null;
    }

    /**
     * A recursive belongs-to relation is not a catalog dependency when its
     * foreign key is nullable. The Laravel factory remains responsible for
     * its default value (normally null).
     */
    private function isNullableForeignKey(string $modelClass, string $foreignKey): bool
    {
        $model = new $modelClass();
        $schema = $model->getConnection()->getSchemaBuilder();

        if (! method_exists($schema, 'getColumns')) {
            return false;
        }

        foreach ($schema->getColumns($model->getTable()) as $column) {
            if (($column['name'] ?? null) === $foreignKey) {
                return (bool) ($column['nullable'] ?? false);
            }
        }

        return false;
    }

    /**
     * An operation-selected parent is created through its application workflow.
     * Its nested children must not also be synthesized as Factory aggregates.
     *
     * @param array<string, mixed> $profile
     */
    private function isProducedBySelectedDomainOperation(array $profile, string $modelClass): bool
    {
        if (! (bool) config('demo-data.generation.domain_workflows', false)) {
            return false;
        }

        $analysis = (array) ($profile['workflow_analysis'] ?? []);
        $operations = (array) data_get($analysis, 'domain_understanding.operations', []);
        $steps = (array) data_get($analysis, 'scenario_plan.steps', []);

        if ($operations === [] || $steps === []) {
            return false;
        }

        $selectedNames = array_fill_keys(array_filter(array_map(
            static fn (array $step): string => is_string($step['operation'] ?? null) ? $step['operation'] : '',
            $steps,
        )), true);

        foreach ($operations as $operation) {
            if (! is_array($operation)
                || ! isset($selectedNames[$operation['name'] ?? ''])) {
                continue;
            }

            if (in_array($modelClass, (array) ($operation['produces_models'] ?? []), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build safe scalar payload fields for an aggregate child.
     *
     * A child without a Factory can still be created through its verified
     * HasOneOrMany relationship. In that case, database columns and Eloquent
     * casts are the source of field types; identifiers and foreign keys remain
     * relationship-managed and are never exposed to Gemini.
     *
     * @param array<string, mixed> $childSettings
     * @param array<string, mixed> $childFactory
     * @return array<string, array<string, mixed>>
     */
    private function aggregateChildFields(array $childSettings, array $childFactory): array
    {
        if (($childFactory['available'] ?? false) === true) {
            return is_array($childFactory['attributes'] ?? null)
                ? $childFactory['attributes']
                : [];
        }

        $foreignKeyColumns = [];
        foreach ((array) ($childSettings['discovered_foreign_keys'] ?? []) as $foreignKey) {
            foreach ((array) ($foreignKey['columns'] ?? []) as $column) {
                if (is_string($column)) {
                    $foreignKeyColumns[$column] = true;
                }
            }
        }

        $casts = (array) ($childSettings['discovered_casts'] ?? []);
        $fields = [];

        foreach ((array) ($childSettings['discovered_columns'] ?? []) as $name => $column) {
            if (! is_string($name) || ! is_array($column)) {
                continue;
            }

            if (($column['excluded_reason'] ?? null) !== null
                || isset($foreignKeyColumns[$name])
                || $name === 'id'
                || str_ends_with(strtolower($name), '_id')
                || in_array($name, ['created_at', 'updated_at', 'deleted_at'], true)) {
                continue;
            }

            $type = match ($column['generation_type'] ?? null) {
                'integer' => 'integer',
                'number' => 'number',
                'string' => 'string',
                'boolean' => 'boolean',
                'date' => 'date',
                'date-time' => 'date-time',
                default => null,
            };

            if ($type === null) {
                continue;
            }

            $fields[$name] = [
                'type' => $type,
                'database_type' => (string) ($column['database_type'] ?? 'unknown'),
                'factory_value_type' => match ($type) {
                    'integer' => 'int',
                    'number' => 'float',
                    'boolean' => 'bool',
                    default => 'string',
                },
                'model_cast' => isset($casts[$name]) && is_string($casts[$name]) ? $casts[$name] : null,
                'column_comment' => '',
                'nullable' => (bool) ($column['nullable'] ?? false),
                'has_default' => (bool) ($column['has_default'] ?? false),
                'description' => "Infer a realistic value for {$name} from its name, database type, model cast, and the parent application's business context.",
                ...(! empty($column['max_length']) && is_int($column['max_length'])
                    ? ['max_length' => $column['max_length']]
                    : []),
            ];
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed>|null $parentFactory
     * @return array{
     *     payload_schema: array<string, array<string, mixed>>,
     *     relationships: array<string, array<string, mixed>>,
     *     derived_fields: array<string, array<string, string>>
     * }
     */
    public function inspect(
        array $profile,
        string $parentClass,
        ?array $parentFactory = null,
        array $relatedRecords = [],
        array $excludedRelationships = [],
    ): array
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

        if ($this->isProducedBySelectedDomainOperation($profile, $parentClass)) {
            // A selected operation creates this parent through the real business
            // lifecycle, which also owns its nested child creation.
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
            if (in_array($name, $excludedRelationships, true)) {
                continue;
            }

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
            $childFactoryAvailable = (bool) ($childFactory['available'] ?? false);

            if (($childFactory['payload_schema'] ?? []) !== []
                || ($childFactory['workflow_class'] ?? null) !== null) {
                continue;
            }

            $childFields = $this->aggregateChildFields($childSettings, $childFactory);
            if ($childFields === []) {
                continue;
            }

            if (array_key_exists($name, $parentFactory['attributes'] ?? [])
                || array_key_exists($name, $parentFactory['payload_schema'] ?? [])) {
                throw new InvalidArgumentException(
                    "The aggregate relationship '{$parentClass}::{$name}' conflicts with a factory or workflow payload field.",
                );
            }

            $properties = [];
            $references = [];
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

            foreach (($childSettings['discovered_relationships'] ?? []) as $childRelationship) {
                if (! is_array($childRelationship)
                    || ($childRelationship['type'] ?? null) !== 'belongs_to'
                    || ! is_string($childRelationship['name'] ?? null)
                    || ! is_string($childRelationship['related_model'] ?? null)) {
                    continue;
                }

                $childRelationName = $childRelationship['name'];
                $relatedClass = $childRelationship['related_model'];
                // Skip only the belongs-to relation that owns the parent FK.
                // A second belongs-to relation may legitimately target the same
                // model class (for example, a combo and its component are both Products).
                if (($childRelationship['foreign_key'] ?? null) === ($relationship['foreign_key'] ?? null)) {
                    continue;
                }

                if ($relatedClass === $childClass) {
                    $foreignKey = $childRelationship['foreign_key'] ?? null;

                    if (is_string($foreignKey) && $this->isNullableForeignKey($childClass, $foreignKey)) {
                        continue;
                    }

                    throw new InvalidArgumentException(
                        "Cannot generate {$parentClass}::{$name} automatically because {$childClass}::{$childRelationName} is a required self-referential relationship without a safe generated reference. Make its foreign key nullable or use an application-owned workflow.",
                    );
                }

                $reference = $this->referenceDefinition($profile, $relatedClass);
                if ($reference === null) {
                    throw new InvalidArgumentException(
                        "Cannot generate {$parentClass}::{$name} automatically because {$childClass}::{$childRelationName} has no safe generated catalog reference. Use an application-owned workflow or enable a factory-backed related model with a unique string reference field.",
                    );
                }

                $referenceField = $reference['field'];
                $payloadField = $childRelationName.'_reference';
                $references[$childRelationName] = [
                    'related_model' => $relatedClass,
                    'reference_field' => $referenceField,
                    'payload_field' => $payloadField,
                    'foreign_key' => $childRelationship['foreign_key'] ?? null,
                    'owner_key' => $childRelationship['local_key'] ?? null,
                    'price_field' => $reference['price_field'],
                ];

                $referenceContext = $relatedRecords[$name][$childRelationName] ?? null;
                if (! is_array($referenceContext) || ! is_array($referenceContext['records'] ?? null) || $referenceContext['records'] === []) {
                    continue;
                }

                $allowedReferences = array_values(array_unique(array_map(
                    static fn (array $record): string => (string) ($record[$referenceField] ?? ''),
                    $referenceContext['records'],
                )));

                if (in_array('', $allowedReferences, true)
                    || count($allowedReferences) !== count($referenceContext['records'])) {
                    throw new InvalidArgumentException(
                        "Generated {$relatedClass} records must have unique, non-empty '{$referenceField}' values before they can be referenced by {$childClass}.",
                    );
                }

                if (array_key_exists($payloadField, $properties)) {
                    throw new InvalidArgumentException("The aggregate payload field '{$payloadField}' conflicts with a child factory attribute.");
                }

                $referenceDescriptions = array_map(
                    static function (array $record) use ($referenceField): array {
                        return array_filter(
                            $record,
                            static fn (mixed $value, string|int $key): bool => is_scalar($value)
                                && in_array((string) $key, [$referenceField, 'name', 'sale_price', 'price'], true),
                            ARRAY_FILTER_USE_BOTH,
                        );
                    },
                    $referenceContext['records'],
                );

                $properties[$payloadField] = [
                    'type' => 'string',
                    'description' => "Choose the exact {$referenceField} of the related {$relatedClass} record. Available catalog records and their relevant values: ".json_encode($referenceDescriptions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'allowed_values' => $allowedReferences,
                ];

                if (isset($properties['unit_price'])) {
                    $properties['unit_price']['description'] = trim(
                        (string) ($properties['unit_price']['description'] ?? '')
                        ." Keep unit_price commercially consistent with the selected catalog record's price shown above; do not use an amount an order of magnitude above its catalog price.",
                    );
                }

                $required[] = $payloadField;
                $references[$childRelationName]['catalog_records'] = $referenceContext['records'];
            }

            $conditionalRule = null;
            foreach ((array) data_get($profile, 'workflow_analysis.conditional_relationships', []) as $candidateRule) {
                if (is_array($candidateRule)
                    && ($candidateRule['parent_model'] ?? null) === $parentClass
                    && ($candidateRule['aggregate_relationship'] ?? null) === $parentClass.'::'.$name
                    && ($candidateRule['verified_source_rule'] ?? false) === true) {
                    $conditionalRule = $candidateRule;
                    break;
                }
            }

            $minimumItems = $conditionalRule === null
                ? max(1, (int) config('demo-data.generation.aggregate_min_items', 1))
                : 0;
            $schema[$name] = [
                'type' => 'array',
                'description' => "Child records created through the {$name} relationship."
                    .($conditionalRule !== null
                        ? ' This relationship is conditional: generate child records only when the locally supplied parent condition matches; return an empty array otherwise. PHP validates the condition before persistence.'
                        : ' Each entry must represent one coherent line belonging to this parent record.'),
                'min_items' => $minimumItems,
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
                'factory_available' => $childFactoryAvailable,
                'fields' => array_keys($childFields),
                'field_definitions' => $childFields,
                'references' => $references,
                ...($conditionalRule !== null ? ['conditional_rule' => $conditionalRule] : []),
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
                        || ! in_array(strtolower($field), ['subtotal', 'sub_total'], true)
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
