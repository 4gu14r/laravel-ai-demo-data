<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Profiles;

use Aguiar\LaravelAiDemoData\Support\DemoDataWorkflowInspector;
use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionMethod;
use Throwable;
use InvalidArgumentException;

class ProfileManager
{
    private const RELATION_TYPES = ['belongs_to', 'has_one', 'has_many', 'belongs_to_many', 'morph_to', 'morph_one', 'morph_many'];

    public function __construct(private readonly FactoryDefinitionInspector $factories) {}

    /**
     * @param array<string, mixed> $discovery
     * @return array<string, mixed>
     */
    public function fromDiscovery(array $discovery): array
    {
        $models = [];
        $withoutFactory = [];
        $workflow = is_array($discovery['workflow'] ?? null) ? $discovery['workflow'] : [];
        $derivedModels = is_array($workflow['derived_models'] ?? null) ? $workflow['derived_models'] : [];
        $aggregateChildren = is_array($workflow['aggregate_children'] ?? null) ? $workflow['aggregate_children'] : [];

        foreach (($discovery['models'] ?? []) as $class => $metadata) {
            $factory = $metadata['factory'] ?? [];
            $factoryAvailable = (bool) ($factory['available'] ?? false);
            $derivedEvidence = $derivedModels[$class] ?? null;
            $aggregateEvidence = $aggregateChildren[$class] ?? null;
            $isDerived = is_array($derivedEvidence);
            $isAggregateChild = is_array($aggregateEvidence);

            if (! $factoryAvailable && ! $isAggregateChild) {
                $withoutFactory[$class] = (string) ($factory['error'] ?? 'No usable Laravel factory was discovered.');
                continue;
            }

            $isDirectTarget = $factoryAvailable && ! $isDerived && ! $isAggregateChild;
            if (! $factoryAvailable && $isAggregateChild) {
                $parentNames = array_map(
                    static fn (array $parent): string => class_basename((string) ($parent['model'] ?? 'Unknown')).'::'.(string) ($parent['relationship'] ?? 'relationship'),
                    (array) ($aggregateEvidence['parents'] ?? []),
                );
                $withoutFactory[$class] = 'No Laravel factory is available. Discovered as an aggregate child via '
                    .implode(', ', $parentNames)
                    .'; this is not an independent generation target and is created through its parent Eloquent relationship.';
            }

            $excludedFields = array_values(array_unique(array_merge(
                array_keys($metadata['excluded_fields'] ?? []),
                array_keys($factory['skipped_attributes'] ?? []),
            )));

            $models[$class] = [
                'enabled' => $isDirectTarget,
                'count' => $isDirectTarget ? 1 : 0,
                'generation_mode' => $isDerived ? 'derived' : ($isAggregateChild ? 'aggregate_child' : 'direct'),
                'context' => '',
                'fixed' => [],
                'field_instructions' => [],
                'exclude' => $excludedFields,
                'factory_states' => [],
                'relationships' => [],
                'workflow' => $factory['workflow_class'] ?? null,
                'discovered_factory' => $factory['class'] ?? null,
                'discovered_attributes' => array_keys($factory['attributes'] ?? []),
                'discovered_columns' => $metadata['columns'] ?? [],
                'discovered_foreign_keys' => $metadata['foreign_keys'] ?? [],
                'discovered_casts' => $metadata['casts'] ?? [],
                'discovered_relationships' => $metadata['relationships'] ?? [],
                ...($isDerived ? [
                    'derived_from' => $derivedEvidence['sources'] ?? [],
                    'generation_reason' => $derivedEvidence['reason'] ?? 'This model is written by an application observer and must not be generated independently.',
                ] : []),
                ...($isAggregateChild ? [
                    'aggregate_parents' => $aggregateEvidence['parents'] ?? [],
                    'generation_reason' => $aggregateEvidence['reason'] ?? 'This model is owned by a parent aggregate and must be created through the parent Eloquent relationship.',
                ] : []),
            ];
        }

        ksort($models);
        ksort($withoutFactory);

        return [
            'name' => 'demo-data',
            'models' => $models,
            'workflow_analysis' => [
                'observers' => $workflow['observers'] ?? [],
                'derived_models' => $derivedModels,
                'aggregate_children' => $workflow['aggregate_children'] ?? [],
            ],
            '_discovered_without_factory' => $withoutFactory,
        ];
    }

    /**
     * @param array<string, mixed> $profile
     */
    public function toPhp(array $profile): string
    {
        $withoutFactory = $profile['_discovered_without_factory'] ?? [];
        unset($profile['_discovered_without_factory']);

        $comments = '';

        if (is_array($withoutFactory) && $withoutFactory !== []) {
            $comments = "/*\n"
                ." |--------------------------------------------------------------------------\n"
                ." | Discovered models without a usable Laravel factory\n"
                ." |--------------------------------------------------------------------------\n"
                ." | These entries are comments, not active configuration. A Laravel Factory is\n"
                ." | required for independent generation; owned aggregate children may\n"
                ." | instead be created through their verified parent Eloquent relation.\n"
                ." */\n\n";

            foreach ($withoutFactory as $class => $reason) {
                $safeReason = str_replace(["*/", "\r", "\n"], ['* /', ' ', ' '], (string) $reason);
                $classLiteral = '\\'.ltrim((string) $class, '\\').'::class';
                $comments .= "// {$classLiteral} => [\n";
                $comments .= "//     'enabled' => false,\n";
                $comments .= "//     'count' => 0,\n";
                $comments .= "//     'reason' => ".var_export($safeReason, true).",\n";
                $comments .= "// ],\n\n";
            }
        }

        return "<?php\n\ndeclare(strict_types=1);\n\n"
            ."// Review model selection, counts, and relationships before generating records.\n"
            ."// Eligible attributes are inferred from existing Laravel Factory definitions.\n"
            ."// No hand-maintained field list is required.\n\n"
            .$comments
            ."return ".var_export($profile, true).";\n";
    }

    /**
     * Validate configured models, columns, and relationship hints, then return creation order.
     *
     * @param array<string, mixed> $profile
     * @return array<int, string>
     */
    public function validate(array $profile): array
    {
        $models = $profile['models'] ?? null;
        if (! is_array($models) || $models === []) {
            throw new InvalidArgumentException('The profile must contain a non-empty models array.');
        }

        $errors = [];
        $activeModels = [];

        foreach ($models as $class => $settings) {
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                $errors[] = "Model '{$class}' must be an existing Eloquent model class.";
                continue;
            }

            if (! is_array($settings)) {
                $errors[] = "Configuration for {$class} must be an array.";
                continue;
            }

            $model = new $class();

            try {
                $schema = $model->getConnection()->getSchemaBuilder();
                $table = $model->getTable();

                if (! $schema->hasTable($table)) {
                    $errors[] = "Table '{$table}' for {$class} does not exist.";
                    continue;
                }

                $columns = $schema->getColumnListing($table);
            } catch (Throwable $exception) {
                $errors[] = "Could not inspect table for {$class}: {$exception->getMessage()}";
                continue;
            }

            $count = $settings['count'] ?? null;
            if (! is_int($count) || $count < 0) {
                $errors[] = "{$class}: count must be a non-negative integer.";
            }

            $enabled = $settings['enabled'] ?? true;
            if (! is_bool($enabled)) {
                $errors[] = "{$class}: enabled must be a boolean.";
                $enabled = false;
            }

            $generationMode = $settings['generation_mode'] ?? 'direct';
            if (! is_string($generationMode) || ! in_array($generationMode, ['direct', 'derived', 'aggregate_child'], true)) {
                $errors[] = "{$class}: generation_mode must be direct, derived, or aggregate_child.";
                $generationMode = 'direct';
            }

            $derivedEvidence = $profile['workflow_analysis']['derived_models'][$class] ?? null;
            $isDiscoveredAsDerived = is_array($derivedEvidence);
            $aggregateEvidence = $profile['workflow_analysis']['aggregate_children'][$class] ?? null;
            $isDiscoveredAsAggregateChild = is_array($aggregateEvidence);

            if ($isDiscoveredAsDerived
                && ($generationMode !== 'derived' || $enabled || $count !== 0)) {
                $errors[] = "{$class}: workflow analysis marks this model as observer-derived; it must remain generation_mode=derived, enabled=false, and count=0.";
            }

            if ($isDiscoveredAsAggregateChild
                && ($generationMode !== 'aggregate_child' || $enabled || $count !== 0)) {
                $errors[] = "{$class}: workflow analysis marks this model as an aggregate child; it must remain generation_mode=aggregate_child, enabled=false, and count=0.";
            }

            if ($generationMode === 'derived' && ! $isDiscoveredAsDerived) {
                $errors[] = "{$class}: generation_mode=derived requires matching observer-derived workflow evidence.";
            }

            if ($generationMode === 'aggregate_child' && ! $isDiscoveredAsAggregateChild) {
                $errors[] = "{$class}: generation_mode=aggregate_child requires matching aggregate relationship evidence.";
            }

            if ($generationMode !== 'direct' && ($enabled || $count !== 0)) {
                $errors[] = "{$class}: {$generationMode} models must have enabled=false and count=0; they cannot be generated directly.";
            }

            if (! $enabled || ! is_int($count) || $count === 0) {
                continue;
            }

            $activeModels[$class] = $settings;
            $factory = $this->factories->inspect($model, $settings);

            if (! $factory['available']) {
                $errors[] = $factory['error'] ?? "{$class}: a working Laravel factory is required.";
                continue;
            }

            $workflowClass = $settings['workflow'] ?? ($factory['workflow_class'] ?? null);
            if ($workflowClass !== null && ! DemoDataWorkflowInspector::supports($workflowClass)) {
                $errors[] = "{$class}: workflow must be instantiable and expose public persist(array, context) and cleanup(context) methods, or implement the package workflow contract.";
            }

            if (($factory['payload_schema'] ?? []) !== [] && $workflowClass === null) {
                $errors[] = "{$class}: a factory structured payload requires an application workflow.";
            }

            $fieldInstructions = $settings['field_instructions'] ?? [];
            if (! is_array($fieldInstructions)) {
                $errors[] = "{$class}: field_instructions must be an associative array of attribute names and instructions.";
            } else {
                foreach ($fieldInstructions as $name => $instruction) {
                    if (! is_string($name) || ! isset($factory['attributes'][$name])) {
                        $errors[] = "{$class}: field instruction '{$name}' does not match an eligible attribute in the Laravel factory definition.";
                    } elseif (! is_string($instruction)) {
                        $errors[] = "{$class}: field instruction for '{$name}' must be a string.";
                    }
                }
            }

            $context = $settings['context'] ?? '';
            if (! is_string($context)) {
                $errors[] = "{$class}: context must be a string.";
            }

            $fixed = $settings['fixed'] ?? [];
            if (! is_array($fixed)) {
                $errors[] = "{$class}: fixed must be an associative array.";
            } else {
                foreach ($fixed as $name => $value) {
                    if (! is_string($name) || ! in_array($name, $columns, true)) {
                        $errors[] = "{$class}: fixed field '{$name}' is not a table column.";
                    } elseif ($this->isCredentialField($name)) {
                        $errors[] = "{$class}: credential field '{$name}' cannot be populated by this package.";
                    } elseif ($this->isManagedField($name)) {
                        $errors[] = "{$class}: managed field '{$name}' must be handled by Eloquent or a relationship hint.";
                    } else {
                        $fieldConstraints = $factory['field_constraints'][$name] ?? [];
                        $allowedValues = $fieldConstraints['allowed_values'] ?? null;

                        if (is_array($allowedValues) && ! in_array($value, $allowedValues, true)) {
                            $errors[] = "{$class}: fixed value for '{$name}' is outside the allowed database, model enum, or Factory values.";
                        }

                        $maximumLength = $fieldConstraints['max_length'] ?? null;
                        if (is_string($value) && is_int($maximumLength) && mb_strlen($value) > $maximumLength) {
                            $errors[] = "{$class}: fixed value for '{$name}' exceeds the database maximum length of {$maximumLength} characters.";
                        }
                    }
                }
            }

            $excluded = $settings['exclude'] ?? [];
            if (! is_array($excluded)) {
                $errors[] = "{$class}: exclude must be an array.";
            } else {
                foreach ($excluded as $name) {
                    if (! is_string($name) || ! in_array($name, $columns, true)) {
                        $errors[] = "{$class}: excluded field '{$name}' is not a table column.";
                    }
                }
            }

            $states = $settings['factory_states'] ?? [];
            if (! is_array($states)) {
                $errors[] = "{$class}: factory_states must be an array.";
            } else {
                foreach ($states as $state) {
                    if (! is_string($state) || ! preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $state)) {
                        $errors[] = "{$class}: factory state names must be valid PHP method names.";
                    }
                }
            }

            $this->validateRelationshipHints($class, $model, $settings['relationships'] ?? [], $errors);
        }

        if ($errors !== []) {
            throw new InvalidArgumentException("The demo-data profile is invalid:\n- ".implode("\n- ", $errors));
        }

        if ($activeModels === []) {
            throw new InvalidArgumentException('The profile must contain at least one enabled model with a positive count.');
        }

        return $this->resolveDependencies($activeModels);
    }

    /**
     * @param mixed $hints
     * @param array<int, string> $errors
     */
    private function validateRelationshipHints(string $class, Model $model, mixed $hints, array &$errors): void
    {
        if (! is_array($hints)) {
            $errors[] = "{$class}: relationships must be an associative array.";
            return;
        }

        $discovered = [];
        foreach ((new \ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->getNumberOfRequiredParameters() > 0
                || $method->getDeclaringClass()->getName() !== $model::class) {
                continue;
            }

            try {
                $relation = $method->invoke($model);
            } catch (Throwable) {
                continue;
            }

            if ($relation instanceof Relation) {
                $discovered[$method->getName()] = $relation;
            }
        }

        foreach ($hints as $name => $hint) {
            if (! is_string($name) || ! is_array($hint) || ! isset($discovered[$name])) {
                $errors[] = "{$class}: relationship '{$name}' could not be discovered; add a valid relationship method and explicit hint.";
                continue;
            }

            $relation = $discovered[$name];
            $detectedType = $this->relationType($relation);
            $type = $hint['type'] ?? $detectedType;

            if (! is_string($type) || ! in_array($type, self::RELATION_TYPES, true)
                || ($detectedType !== 'unknown' && $detectedType !== $type)) {
                $errors[] = "{$class}: relationship '{$name}' has an invalid or conflicting type hint.";
                continue;
            }

            $related = $hint['model'] ?? ($relation instanceof MorphTo ? null : $relation->getRelated()::class);

            if (! is_string($related) || ! class_exists($related) || ! is_subclass_of($related, Model::class)) {
                $errors[] = "{$class}: relationship '{$name}' needs an explicit valid Eloquent model hint.";
                continue;
            }

            if (! $relation instanceof MorphTo && $relation->getRelated()::class !== $related) {
                $errors[] = "{$class}: relationship '{$name}' does not target {$related}.";
            }

            $strategy = $hint['strategy'] ?? 'auto';
            if (! is_string($strategy) || ! in_array($strategy, ['auto', 'generated', 'existing'], true)) {
                $errors[] = "{$class}: relationship '{$name}' strategy must be auto, generated, or existing.";
            }

            if (isset($hint['count']) && (! is_int($hint['count']) || $hint['count'] < 1 || $hint['count'] > 100)) {
                $errors[] = "{$class}: relationship '{$name}' count must be an integer between 1 and 100.";
            }

            if (isset($hint['required']) && ! is_bool($hint['required'])) {
                $errors[] = "{$class}: relationship '{$name}' required must be a boolean.";
            }
        }
    }

    private function relationType(Relation $relation): string
    {
        return match (true) {
            $relation instanceof MorphTo => 'morph_to',
            $relation instanceof MorphOne => 'morph_one',
            $relation instanceof MorphMany => 'morph_many',
            $relation instanceof BelongsTo => 'belongs_to',
            $relation instanceof HasOne => 'has_one',
            $relation instanceof HasMany => 'has_many',
            $relation instanceof BelongsToMany => 'belongs_to_many',
            default => 'unknown',
        };
    }

    private function sensitiveFieldReason(string $field, string $modelClass): ?string
    {
        $field = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $field));
        $field = trim(preg_replace('/[^a-z0-9]+/', '_', $field) ?? '', '_');

        if ($this->isCredentialField($field)) {
            return 'credential or authentication field';
        }

        if ($this->isManagedField($field)) {
            return 'database identifier, foreign key, or framework-managed field';
        }

        if (preg_match('/(^|_)(email|phone|telephone|mobile|cpf|cnpj|ssn|birth|address|postal_code|zip_code|ip_address)(_|$)/', $field) === 1) {
            return 'personal or contact information';
        }

        if (class_basename($modelClass) === 'User' && in_array($field, ['name', 'first_name', 'last_name', 'username'], true)) {
            return 'personal user information';
        }

        return null;
    }

    private function isCredentialField(string $field): bool
    {
        $field = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $field));

        return preg_match('/(^|_)(password|token|secret|credential|api_key|private_key)(_|$)/', $field) === 1;
    }

    private function isManagedField(string $field): bool
    {
        $field = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $field));

        return $field === 'id'
            || str_ends_with($field, '_id')
            || in_array($field, ['created_at', 'updated_at', 'deleted_at'], true);
    }

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<int, string>
     */
    private function resolveDependencies(array $models): array
    {
        $known = array_fill_keys(array_keys($models), true);
        $edges = [];
        $inDegree = array_fill_keys(array_keys($models), 0);

        foreach ($models as $source => $settings) {
            foreach (($settings['relationships'] ?? []) as $hint) {
                if (! is_array($hint)) {
                    continue;
                }

                $target = $hint['model'] ?? null;
                $type = $hint['type'] ?? null;

                if (! is_string($target) || ! isset($known[$target]) || ! is_string($type)) {
                    continue;
                }

                [$from, $to] = match ($type) {
                    'belongs_to', 'morph_to' => [$target, $source],
                    'has_one', 'has_many', 'morph_one', 'morph_many' => [$source, $target],
                    'belongs_to_many' => [null, null],
                    default => [null, null],
                };

                if ($from === null || $to === null || $from === $to || isset($edges[$from][$to])) {
                    continue;
                }

                $edges[$from][$to] = true;
                $inDegree[$to]++;
            }
        }

        $queue = [];
        foreach ($inDegree as $model => $degree) {
            if ($degree === 0) {
                $queue[] = $model;
            }
        }
        sort($queue);

        $ordered = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            $ordered[] = $current;

            foreach (array_keys($edges[$current] ?? []) as $dependent) {
                $inDegree[$dependent]--;

                if ($inDegree[$dependent] === 0) {
                    $queue[] = $dependent;
                    sort($queue);
                }
            }
        }

        if (count($ordered) !== count($models)) {
            $cycles = array_keys(array_filter($inDegree, static fn (int $degree): bool => $degree > 0));
            throw new InvalidArgumentException('Circular model dependencies detected: '.implode(', ', $cycles));
        }

        return $ordered;
    }
}
