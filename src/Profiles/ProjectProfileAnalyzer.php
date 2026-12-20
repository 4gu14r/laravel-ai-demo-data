<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Profiles;

use Aguiar\LaravelAiDemoData\Providers\AiProviderResolver;
use InvalidArgumentException;

class ProjectProfileAnalyzer
{
    private const MAX_RECORDS_PER_MODEL = 20;

    public function __construct(
        private readonly AiProviderResolver $providers,
        private readonly ProfileManager $profiles,
    ) {}

    /**
     * Ask Gemini to configure a profile from read-only Laravel structure and
     * statically discovered application workflow metadata.
     *
     * No database records, factory sample values, source-code contents,
     * credentials, or excluded fields are included in the prompt.
     *
     * @param array<string, mixed> $discovery
     * @return array{profile: array<string, mixed>, warnings: array<int, string>, relationship_count: int}
     */
    public function configure(array $discovery): array
    {
        $available = array_filter(
            (array) ($discovery['models'] ?? []),
            static fn (array $model): bool => (bool) ($model['factory']['available'] ?? false),
        );

        if ($available === []) {
            throw new InvalidArgumentException(
                'No Eloquent model with a usable Laravel factory was found. The package can only generate models that expose a working factory.',
            );
        }

        $workflow = is_array($discovery['workflow'] ?? null)
            ? $discovery['workflow']
            : ['observers' => [], 'derived_models' => [], 'aggregate_children' => []];

        $catalog = $this->relationshipCatalog($available);
        $structure = $this->safeProjectStructure($available, $catalog);
        $structure['_application_workflows'] = [
            'observers' => $workflow['observers'] ?? [],
            'derived_models' => $workflow['derived_models'] ?? [],
            'aggregate_children' => $workflow['aggregate_children'] ?? [],
        ];

        $classes = array_keys($available);
        $relationshipKeys = array_keys($catalog);

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'project_context' => ['type' => 'STRING'],
                'models' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'class' => [
                                'type' => 'STRING',
                                'enum' => $classes,
                            ],
                            'enabled' => ['type' => 'BOOLEAN'],
                            'count' => ['type' => 'INTEGER'],
                            'context' => ['type' => 'STRING'],
                            'relationships' => [
                                'type' => 'ARRAY',
                                'items' => $relationshipKeys === []
                                    ? ['type' => 'STRING']
                                    : ['type' => 'STRING', 'enum' => $relationshipKeys],
                            ],
                        ],
                        'required' => ['class', 'enabled', 'count', 'context', 'relationships'],
                    ],
                ],
            ],
            'required' => ['project_context', 'models'],
        ];

        $prompt = $this->buildPrompt($structure, $classes, $catalog);
        $response = $this->providers->resolve()->generateStructured(
            $prompt,
            $schema,
            [
                'temperature' => 0.1,
                'max_output_tokens' => 8192,
            ],
        )->data;

        $recommendations = $this->validateRecommendations($response, $available, $catalog, $workflow);

        $profile = $this->profiles->fromDiscovery($discovery);
        $profile['name'] = 'ai-configured-demo-data';
        $profile['context'] = $recommendations['project_context'];
        $profile['workflow_analysis'] = [
            'observers' => $workflow['observers'] ?? [],
            'derived_models' => $workflow['derived_models'] ?? [],
            'aggregate_children' => $workflow['aggregate_children'] ?? [],
        ];

        foreach ($recommendations['models'] as $class => $recommendation) {
            $isDerived = isset($workflow['derived_models'][$class]);
            $isAggregateChild = isset($workflow['aggregate_children'][$class]);
            $isManagedByApplication = $isDerived || $isAggregateChild;

            $profile['models'][$class]['enabled'] = $isManagedByApplication ? false : $recommendation['enabled'];
            $profile['models'][$class]['count'] = $isManagedByApplication ? 0 : $recommendation['count'];
            $profile['models'][$class]['context'] = $recommendation['context'];
            $profile['models'][$class]['generation_mode'] = $isDerived
                ? 'derived'
                : ($isAggregateChild ? 'aggregate_child' : 'direct');
            $profile['models'][$class]['relationships'] = [];

            if ($isDerived) {
                $profile['models'][$class]['derived_from'] = $workflow['derived_models'][$class]['sources'] ?? [];
                $profile['models'][$class]['generation_reason'] = $workflow['derived_models'][$class]['reason']
                    ?? 'This model is written by an application observer and must not be generated independently.';
            } elseif ($isAggregateChild) {
                $profile['models'][$class]['aggregate_parents'] = $workflow['aggregate_children'][$class]['parents'] ?? [];
                $profile['models'][$class]['generation_reason'] = $workflow['aggregate_children'][$class]['reason']
                    ?? 'This model is owned by a parent aggregate and must not be generated independently.';
            }
        }

        $warnings = $recommendations['warnings'];
        $relationshipCount = 0;

        foreach ($recommendations['relationships'] as $key) {
            $relation = $catalog[$key];
            $source = $relation['source'];
            $target = $relation['target'];

            if (! $profile['models'][$source]['enabled'] || ! $profile['models'][$target]['enabled']) {
                throw new InvalidArgumentException(
                    "Gemini selected {$key}, but both related models must be enabled. Run the configuration command again to receive a consistent profile.",
                );
            }

            $hint = [
                'type' => $relation['type'],
                'model' => $target,
                'strategy' => 'generated',
                'required' => true,
            ];

            if ($relation['type'] === 'belongs_to_many') {
                $hint['count'] = 1;
            }

            $profile['models'][$source]['relationships'][$relation['name']] = $hint;

            try {
                $this->profiles->validate($profile);
                $relationshipCount++;
            } catch (InvalidArgumentException $exception) {
                unset($profile['models'][$source]['relationships'][$relation['name']]);

                if (str_contains($exception->getMessage(), 'Circular model dependencies detected')) {
                    $warnings[] = "Skipped {$key} because it would create a circular generation dependency.";
                    continue;
                }

                throw $exception;
            }
        }

        $this->profiles->validate($profile);

        return [
            'profile' => $profile,
            'warnings' => array_values(array_unique($warnings)),
            'relationship_count' => $relationshipCount,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $models
     * @return array<string, array<string, mixed>>
     */
    private function relationshipCatalog(array $models): array
    {
        $catalog = [];

        foreach ($models as $source => $metadata) {
            foreach (($metadata['relationships'] ?? []) as $relation) {
                $name = $relation['name'] ?? null;
                $target = $relation['related_model'] ?? null;
                $type = $relation['type'] ?? null;

                if (! is_string($name)
                    || ! is_string($target)
                    || ! isset($models[$target])
                    || $target === $source
                    || ! in_array($type, ['belongs_to', 'has_one', 'has_many', 'belongs_to_many', 'morph_one', 'morph_many'], true)) {
                    continue;
                }

                $key = $source.'::'.$name;
                $catalog[$key] = [
                    'source' => $source,
                    'name' => $name,
                    'target' => $target,
                    'type' => $type,
                ];
            }
        }

        ksort($catalog);

        return $catalog;
    }

    /**
     * Remove factory values and all deterministically excluded fields before sending
     * project metadata to the AI provider.
     *
     * @param array<string, array<string, mixed>> $models
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, mixed>
     */
    private function safeProjectStructure(array $models, array $catalog): array
    {
        $structure = [];

        foreach ($models as $class => $metadata) {
            $safeColumns = [];

            foreach (($metadata['columns'] ?? []) as $name => $column) {
                if (($column['excluded_reason'] ?? null) !== null) {
                    continue;
                }

                $safeColumns[$name] = [
                    'database_type' => $column['database_type'] ?? 'unknown',
                    'nullable' => (bool) ($column['nullable'] ?? false),
                    'has_default' => (bool) ($column['has_default'] ?? false),
                ];
            }

            $safeFactoryAttributes = [];

            foreach (($metadata['factory']['attributes'] ?? []) as $name => $attribute) {
                $safeFactoryAttributes[$name] = [
                    'type' => $attribute['type'] ?? 'unknown',
                    'database_type' => $attribute['database_type'] ?? 'unknown',
                    'model_cast' => $attribute['model_cast'] ?? null,
                    'column_comment' => $attribute['column_comment'] ?? '',
                    ...(! empty($attribute['allowed_values']) ? ['allowed_values' => $attribute['allowed_values']] : []),
                    ...(isset($attribute['max_length']) ? ['max_length' => $attribute['max_length']] : []),
                ];
            }

            $structure[$class] = [
                'table' => $metadata['table'] ?? '',
                'columns' => $safeColumns,
                'factory' => $metadata['factory']['class'] ?? null,
                'factory_attributes' => $safeFactoryAttributes,
                'relationships' => array_values(array_filter(
                    $catalog,
                    static fn (array $relation): bool => $relation['source'] === $class,
                )),
            ];
        }

        return $structure;
    }

    /**
     * @param array<string, mixed> $structure
     * @param array<int, string> $classes
     * @param array<string, array<string, mixed>> $catalog
     */
    private function buildPrompt(array $structure, array $classes, array $catalog): string
    {
        $modelList = implode("\n", array_map(static fn (string $class): string => "- {$class}", $classes));
        $relationshipList = $catalog === []
            ? 'No supported relationships between factory-backed models were discovered.'
            : json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $encodedStructure = json_encode(
            $structure,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return "You are configuring fictitious demo data for an existing Laravel application.\n"
            ."Analyze the supplied Laravel model, database schema, factory, Eloquent relationship, and statically discovered application workflow metadata. Infer the application's domain and data lifecycle from this structure; do not ask the developer to describe it.\n\n"
            ."Return exactly one entry for every factory-backed model in the allowlist. Do not invent model classes, fields, or relationship names.\n"
            ."Choose which business models should receive demo records. Disable technical, authentication, pivot, logging, queue, cache, session, audit, and other infrastructure models unless they are clearly essential business data.\n"
            ."IMPORTANT WORKFLOW RULES: A model listed in _application_workflows.derived_models is created or changed as a side effect of another model's observer. It MUST NOT be selected for direct generation: return enabled=false, count=0, and relationships=[]. The package enforces this rule even if your response disagrees. A model listed in aggregate_children is a child/owned record discovered through a parent has_one/has_many relationship; do not treat it as an independent factory-backed entity. It may require an application-owned workflow before it can be persisted.\n"
            ."Choose conservative counts between 1 and ".self::MAX_RECORDS_PER_MODEL." for enabled direct-generation models. Disabled models must have enabled=false and count=0. Prefer small, coherent datasets and ensure referenced catalog models have enough records for their consumers.\n"
            ."Use the project_context and per-model context to describe the inferred domain in concise language. Prefer Brazilian Portuguese business content when the application structure indicates a Brazilian business context.\n"
            ."Choose only relationships that are useful for coherent demo records, and only choose a relationship when both its source and target are enabled direct-generation models. Avoid redundant or circular relationships. Relationship keys must be copied exactly from the supplied catalog.\n"
            ."All generated records will be fictitious. Never ask for or generate real people, personal data, contact details, credentials, payment information, API keys, or account identifiers.\n"
            ."This is profile analysis only: do not return PHP code, service classes, factory definitions, SQL, or executable instructions. Return only the JSON required by the response schema.\n\n"
            ."Factory-backed model allowlist:\n{$modelList}\n\n"
            ."Discovered relationship catalog:\n{$relationshipList}\n\n"
            ."Safe project structure (field names and structural metadata only; no sample values, source-code contents, or records):\n{$encodedStructure}";
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, array<string, mixed>> $available
     * @param array<string, array<string, mixed>> $catalog
     * @param array<string, mixed> $workflow
     * @return array{project_context: string, models: array<string, array<string, mixed>>, relationships: array<int, string>, warnings: array<int, string>}
     */
    private function validateRecommendations(array $response, array $available, array $catalog, array $workflow): array
    {
        $projectContext = $response['project_context'] ?? null;
        $models = $response['models'] ?? null;

        if (! is_string($projectContext) || trim($projectContext) === '' || mb_strlen($projectContext) > 1000) {
            throw new InvalidArgumentException('Gemini returned an invalid project context. No profile was written.');
        }

        if (! is_array($models)) {
            throw new InvalidArgumentException('Gemini did not return a models array. No profile was written.');
        }

        $derivedModels = is_array($workflow['derived_models'] ?? null)
            ? $workflow['derived_models']
            : [];
        $aggregateChildren = is_array($workflow['aggregate_children'] ?? null)
            ? $workflow['aggregate_children']
            : [];
        $warnings = [];
        $validatedModels = [];

        foreach ($models as $recommendation) {
            if (! is_array($recommendation)) {
                throw new InvalidArgumentException('Gemini returned an invalid model recommendation. No profile was written.');
            }

            $class = $recommendation['class'] ?? null;
            $enabled = $recommendation['enabled'] ?? null;
            $count = $recommendation['count'] ?? null;
            $context = $recommendation['context'] ?? null;
            $relationships = $recommendation['relationships'] ?? null;

            if (! is_string($class) || ! isset($available[$class])) {
                throw new InvalidArgumentException('Gemini returned a model outside the discovered factory allowlist. No profile was written.');
            }

            if (isset($validatedModels[$class])) {
                throw new InvalidArgumentException("Gemini returned the model {$class} more than once. No profile was written.");
            }

            if (! is_bool($enabled)
                || ! is_int($count)
                || $count < 0
                || $count > self::MAX_RECORDS_PER_MODEL
                || ! is_string($context)
                || mb_strlen($context) > 500
                || ! is_array($relationships)) {
                throw new InvalidArgumentException("Gemini returned invalid settings for {$class}. No profile was written.");
            }

            if (($enabled && $count < 1) || (! $enabled && $count !== 0)) {
                throw new InvalidArgumentException("Gemini returned an inconsistent enabled/count combination for {$class}. No profile was written.");
            }

            $validatedRelationships = [];

            foreach ($relationships as $key) {
                if (! is_string($key)
                    || ! isset($catalog[$key])
                    || $catalog[$key]['source'] !== $class
                    || in_array($key, $validatedRelationships, true)) {
                    throw new InvalidArgumentException("Gemini returned an unknown or duplicate relationship for {$class}. No profile was written.");
                }

                $validatedRelationships[] = $key;
            }

            // Observer-derived and aggregate-owned models are controlled by the
            // application's discovered lifecycle, not Gemini's recommendation.
            if (isset($derivedModels[$class])) {
                if ($enabled || $count > 0) {
                    $warnings[] = 'Disabled direct generation for '.class_basename($class)
                        .' because a registered observer writes to this model.';
                }

                $enabled = false;
                $count = 0;
                $validatedRelationships = [];
            } elseif (isset($aggregateChildren[$class])) {
                if ($enabled || $count > 0) {
                    $warnings[] = 'Disabled direct generation for '.class_basename($class)
                        .' because it is owned by a parent aggregate.';
                }

                $enabled = false;
                $count = 0;
                $validatedRelationships = [];
            }

            if (! $enabled && $validatedRelationships !== []) {
                throw new InvalidArgumentException("Gemini selected relationships for disabled model {$class}. No profile was written.");
            }

            $validatedModels[$class] = [
                'enabled' => $enabled,
                'count' => $count,
                'context' => trim($context),
                'relationships' => $validatedRelationships,
            ];
        }

        $expected = array_keys($available);
        $received = array_keys($validatedModels);
        sort($expected);
        sort($received);

        if ($expected !== $received) {
            throw new InvalidArgumentException('Gemini did not return exactly one recommendation for every discovered factory-backed model. No profile was written.');
        }

        foreach ($validatedModels as $source => &$recommendation) {
            foreach ($recommendation['relationships'] as $key) {
                $target = $catalog[$key]['target'];

                if (! ($validatedModels[$target]['enabled'] ?? false)) {
                    if (isset($derivedModels[$target])) {
                        $warnings[] = "Skipped {$key} because its target is observer-derived and is not generated independently.";
                        continue;
                    }

                    if (isset($aggregateChildren[$target])) {
                        $warnings[] = "Skipped {$key} because its target belongs to a parent aggregate and is not generated independently.";
                        continue;
                    }

                    throw new InvalidArgumentException("Gemini selected {$key}, but its target model is disabled. No profile was written.");
                }
            }

            $recommendation['relationships'] = array_values(array_filter(
                $recommendation['relationships'],
                fn (string $key): bool => (bool) ($validatedModels[$catalog[$key]['target']]['enabled'] ?? false),
            ));
        }
        unset($recommendation);

        if (! collect($validatedModels)->contains(static fn (array $model): bool => $model['enabled'])) {
            throw new InvalidArgumentException('Gemini did not select any model for demo-data generation. Review the application factories and run the command again.');
        }

        $selectedRelationships = [];
        foreach ($validatedModels as $recommendation) {
            foreach ($recommendation['relationships'] as $relationship) {
                $selectedRelationships[] = $relationship;
            }
        }

        return [
            'project_context' => trim($projectContext),
            'models' => $validatedModels,
            'relationships' => $selectedRelationships,
            'warnings' => $warnings,
        ];
    }
}
