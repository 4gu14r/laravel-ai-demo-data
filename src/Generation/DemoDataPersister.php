<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Aguiar\LaravelAiDemoData\Exceptions\DuplicateDemoDataRunException;
use Aguiar\LaravelAiDemoData\Discovery\AggregatePayloadInspector;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Support\DemoDataWorkflowInspector;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use Throwable;

class DemoDataPersister
{
    public function __construct(
        private readonly DataGenerationService $generator,
        private readonly ProfileManager $profiles,
        private readonly ModelDiscovery $models,
        private readonly ApplicationWorkflowDiscovery $workflows,
        private readonly AggregatePayloadInspector $aggregates,
        private readonly ApplicationOperationExecutor $operationExecutor,
    ) {}

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $options
     */
    public function generate(array $profile, array $options = []): DemoDataRun
    {
        $profile = $this->applyCurrentWorkflowSafety($profile);
        $order = $this->profiles->validate($profile);
        $aggregateDefinitions = [];

        foreach ($order as $modelClass) {
            $aggregateDefinitions[$modelClass] = $this->aggregates->inspect($profile, $modelClass);
        }

        $aggregateParents = array_keys(array_filter(
            $aggregateDefinitions,
            static fn (array $definition): bool => ($definition['relationships'] ?? []) !== [],
        ));

        // Catalog records must exist before Gemini creates aggregate children
        // that refer to them. Keep the validated dependency order within each group.
        $order = array_merge(
            array_values(array_diff($order, $aggregateParents)),
            array_values(array_intersect($order, $aggregateParents)),
        );

        $this->assertEnvironmentAllowed($options);

        $connectionName = DB::getDefaultConnection();
        $this->assertSingleConnection($order, $connectionName);
        $this->assertTrackingTablesExist($connectionName);

        $workflowClasses = [];

        foreach ($order as $modelClass) {
            $settings = $profile['models'][$modelClass] ?? [];
            $workflowClass = $settings['workflow'] ?? null;

            if ($workflowClass === null) {
                $factory = $this->makeFactory($modelClass, $settings['factory_states'] ?? []);
                if (method_exists($factory, 'demoDataWorkflow')) {
                    $workflowClass = $factory->demoDataWorkflow();
                }
            }

            if (is_string($workflowClass) && $workflowClass !== '') {
                $workflowClasses[$modelClass] = $workflowClass;
            }
        }

        $profileName = (string) ($profile['name'] ?? 'demo-data');
        $provider = 'gemini';

        try {
            $profileHash = hash('sha256', json_encode(
                $profile,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Could not calculate the demo-data profile fingerprint.', 0, $exception);
        }

        if (! (bool) ($options['new_run'] ?? false)) {
            $existingRun = DemoDataRun::on($connectionName)
                ->where('profile_name', $profileName)
                ->where('provider', $provider)
                ->where('status', 'completed')
                ->orderByDesc('id')
                ->get()
                ->first(fn (DemoDataRun $candidate): bool => ($candidate->metadata['profile_hash'] ?? null) === $profileHash);

            if ($existingRun) {
                throw new DuplicateDemoDataRunException(
                    "This profile already has completed run #{$existingRun->getKey()}. Use --new-run to intentionally create another copy.",
                );
            }
        }

        $run = new DemoDataRun();
        $run->setConnection($connectionName);
        $run->forceFill([
            'profile_name' => $profileName,
            'provider' => $provider,
            'environment' => app()->environment(),
            'status' => 'generating',
            'metadata' => [
                'model_order' => $order,
                'profile_hash' => $profileHash,
                'workflow_classes' => $workflowClasses,
                'workflow_analysis' => $profile['workflow_analysis'] ?? [],
            ],
            'started_at' => now(),
        ])->save();

        try {
            // External AI calls happen before the database transaction.
            $generationOptions = array_diff_key($options, array_flip([
                'force',
                'new_run',
                'dry_run',
                'only',
            ]));

            $generationPlan = $this->generator->generateProfile($profile, $generationOptions);
            $order = $generationPlan['order'];
            $aggregateDefinitions = $generationPlan['aggregate_definitions'];
            $payloads = $generationPlan['payloads'];
            $domainWorkflowsEnabled = (bool) config('demo-data.generation.domain_workflows', false);
            $preparedOperations = $domainWorkflowsEnabled
                ? $this->operationExecutor->prepare($profile, $payloads)
                : ['enabled' => false, 'steps' => [], 'graph' => [], 'models' => []];

            $managedOutputModels = [];
            if ($domainWorkflowsEnabled) {
                foreach (($profile['workflow_analysis']['scenario_plan']['steps'] ?? []) as $scenarioStep) {
                    foreach (($scenarioStep['produces_models'] ?? []) as $modelClass) {
                        if (is_string($modelClass)) {
                            $managedOutputModels[$modelClass] = true;
                        }
                    }
                }
            }

            // Derived models are not generated directly, but records newly created
            // by application observers belong to this run and must be tracked for cleanup.
            // Existing derived rows are only updated, so the created-event listener will
            // not register or delete those pre-existing records.
            $context = new DemoDataRunContext($run, $connectionName);
            app()->instance(DemoDataRunContext::class, $context);

            try {
                DB::connection($connectionName)->transaction(function () use ($run, $profile, $order, $payloads, $connectionName, $context, $workflowClasses, $aggregateDefinitions, $preparedOperations, $managedOutputModels, $domainWorkflowsEnabled): void {
                    $run->forceFill(['status' => 'persisting'])->save();

                    /** @var array<string, array<int, Model>> $created */
                    $created = [];
                    $createdReferences = [];
                    $pendingSelfAggregateChildren = [];

                    foreach ($order as $modelClass) {
                        $created[$modelClass] = [];
                        $settings = $profile['models'][$modelClass];

                        if (isset($managedOutputModels[$modelClass])) {
                            if (isset($workflowClasses[$modelClass])) {
                                throw new InvalidArgumentException("Model {$modelClass} cannot use both an automatic domain operation and an explicit Factory workflow. Choose one execution path.");
                            }

                            // The real application operation owns this model. Its Factory
                            // payload was used only as a schema-aware source of input values.
                            continue;
                        }

                        foreach ($payloads[$modelClass] as $payload) {
                            $context->scope($modelClass);
                            $workflowClass = $workflowClasses[$modelClass] ?? null;

                            if (is_string($workflowClass) && $workflowClass !== '') {
                                $workflow = app($workflowClass);

                                if (! DemoDataWorkflowInspector::supports($workflow::class)) {
                                    throw new InvalidArgumentException(
                                        "Workflow {$workflowClass} must expose public persist(array, context) and cleanup(context) methods or implement the package workflow contract.",
                                    );
                                }

                                $instanceReference = $payload['__demo_data_instance_ref'] ?? null;
                                $workflowRelationReferences = (array) ($payload['__demo_data_relationship_references'] ?? []);
                                if ($workflowRelationReferences !== []) {
                                    throw new InvalidArgumentException(
                                        "Model {$modelClass} uses an explicit Factory workflow and also has generated belongs-to selections. Resolve those relationships inside the application workflow instead of relying on package-managed Factory persistence.",
                                    );
                                }

                                $trackedBefore = array_map(
                                    static fn (Model $tracked): string => (string) $tracked->getKey(),
                                    $context->createdModels($modelClass),
                                );
                                unset(
                                    $payload['__demo_data_instance_ref'],
                                    $payload['__demo_data_relationship_references'],
                                    $payload['__demo_data_conditional_relations'],
                                    $payload['__demo_data_conditional_context'],
                                );
                                $workflow->persist($payload, $context);
                                $created = $this->mergeTrackedModels($created, $context);

                                if (is_string($instanceReference) && $instanceReference !== '') {
                                    $newWorkflowModels = array_values(array_filter(
                                        $context->createdModels($modelClass),
                                        static fn (Model $tracked): bool => ! in_array((string) $tracked->getKey(), $trackedBefore, true),
                                    ));

                                    if (count($newWorkflowModels) !== 1) {
                                        throw new InvalidArgumentException(
                                            "Explicit workflow for {$modelClass} must create exactly one tracked model per generated catalog entry so related models can reference it safely.",
                                        );
                                    }

                                    $createdReferences[$modelClass][$instanceReference] = $newWorkflowModels[0];
                                }

                                continue;
                            }

                            $conditionalRelationReferences = (array) ($payload['__demo_data_conditional_relations'] ?? []);
                            $generatedRelationReferences = (array) ($payload['__demo_data_relationship_references'] ?? []);
                            $instanceReference = $payload['__demo_data_instance_ref'] ?? null;
                            unset(
                                $payload['__demo_data_conditional_relations'],
                                $payload['__demo_data_conditional_context'],
                                $payload['__demo_data_relationship_references'],
                                $payload['__demo_data_instance_ref'],
                            );

                            $aggregateItems = [];
                            foreach (($aggregateDefinitions[$modelClass]['relationships'] ?? []) as $relationshipName => $definition) {
                                $aggregateItems[$relationshipName] = $payload[$relationshipName] ?? [];
                                unset($payload[$relationshipName]);
                            }

                            $attributes = $this->resolveBelongsToAttributes(
                                $modelClass,
                                $payload,
                                $settings['relationships'] ?? [],
                                $created,
                                $connectionName,
                                $conditionalRelationReferences,
                                $generatedRelationReferences,
                                $createdReferences,
                            );

                            $attributes = $this->resolveHasManyParentAttributes(
                                $modelClass,
                                $attributes,
                                $profile['models'] ?? [],
                                $created,
                                $connectionName,
                            );

                            // Generated attributes override factory defaults. Laravel
                            // still executes the complete Factory/Eloquent lifecycle.
                            $factory = $this->makeFactory($modelClass, $settings['factory_states'] ?? []);
                            $model = $factory->connection($connectionName)->create($attributes);

                            if (! $model instanceof Model) {
                                throw new InvalidArgumentException("The factory for {$modelClass} did not produce an Eloquent model.");
                            }

                            $created[$modelClass][] = $model;
                            if (is_string($instanceReference) && $instanceReference !== '') {
                                if (isset($createdReferences[$modelClass][$instanceReference])) {
                                    throw new InvalidArgumentException("Duplicate internal catalog reference '{$instanceReference}' for {$modelClass}.");
                                }

                                $createdReferences[$modelClass][$instanceReference] = $model;
                            }
                            $created = $this->mergeTrackedModels($created, $context);
                            $hasSelfCatalogReference = false;
                            foreach (($aggregateDefinitions[$modelClass]['relationships'] ?? []) as $definition) {
                                foreach (($definition['references'] ?? []) as $reference) {
                                    if (($reference['related_model'] ?? null) === $modelClass) {
                                        $hasSelfCatalogReference = true;
                                        break 2;
                                    }
                                }
                            }

                            if ($hasSelfCatalogReference) {
                                // Self-referencing aggregates need the complete
                                // parent catalog before child belongs-to IDs can
                                // be resolved. Persist them after all parents exist.
                                $pendingSelfAggregateChildren[] = [
                                    'parent' => $model,
                                    'items' => $aggregateItems,
                                    'definitions' => $aggregateDefinitions[$modelClass]['relationships'] ?? [],
                                ];
                            } else {
                                $this->persistAggregateChildren(
                                    $model,
                                    $aggregateItems,
                                    $aggregateDefinitions[$modelClass]['relationships'] ?? [],
                                    $created,
                                    $connectionName,
                                    $context,
                                );
                                $created = $this->mergeTrackedModels($created, $context);
                            }
                        }
                    }

                    foreach ($pendingSelfAggregateChildren as $pending) {
                        /** @var Model $parent */
                        $parent = $pending['parent'];
                        $context->scope($parent::class);
                        $this->persistAggregateChildren(
                            $parent,
                            $pending['items'],
                            $pending['definitions'],
                            $created,
                            $connectionName,
                            $context,
                        );
                        $created = $this->mergeTrackedModels($created, $context);
                    }

                    // Application controller/service operations are an explicit opt-in.
                    // The default path persists generated values through Laravel
                    // factories and lets the normal Eloquent lifecycle run.
                    if ($domainWorkflowsEnabled) {
                        $created = $this->operationExecutor->execute($preparedOperations, $profile, $context, $created);
                        $created = $this->mergeTrackedModels($created, $context);
                    }
                    $this->attachManyToManyRelationships($profile['models'] ?? [], $created, $connectionName, $context);

                    $run->forceFill([
                        'status' => 'completed',
                        'completed_at' => now(),
                        'metadata' => array_merge($run->metadata ?? [], [
                            'model_counts' => array_map('count', $created),
                        ]),
                    ])->save();
                }, 3);
            } finally {
                app()->forgetInstance(DemoDataRunContext::class);
            }
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 2000),
            ])->save();

            throw $exception;
        }

        return $run->fresh(['items', 'relations']);
    }

    /**
     * Persist factory-backed aggregate children after their parent exists.
     * Related catalog references are resolved to models already created by this run.
     *
     * @param array<string, mixed> $itemsByRelationship
     * @param array<string, array<string, mixed>> $definitions
     * @param array<string, array<int, Model>> $created
     */
    private function persistAggregateChildren(
        Model $parent,
        array $itemsByRelationship,
        array $definitions,
        array &$created,
        string $connectionName,
        DemoDataRunContext $context,
    ): void {
        foreach ($definitions as $relationshipName => $definition) {
            $items = $itemsByRelationship[$relationshipName] ?? [];
            if (! is_array($items)) {
                throw new InvalidArgumentException("Aggregate payload '{$relationshipName}' must be an array.");
            }

            $conditionalRule = $definition['conditional_rule'] ?? null;
            if (is_array($conditionalRule)) {
                $parentClass = $parent::class;
                $matches = $this->evaluatePersistedCondition($parent, (array) ($conditionalRule['condition'] ?? []));
                if ($matches && $items === []) {
                    throw new InvalidArgumentException(
                        "The persisted parent {$parentClass} satisfies the discovered condition for {$relationshipName}, but no aggregate children were generated.",
                    );
                }
                if (! $matches && $items !== []) {
                    throw new InvalidArgumentException(
                        "The persisted parent {$parentClass} does not satisfy the discovered condition for {$relationshipName}, but aggregate children were generated.",
                    );
                }
            }

            $relation = $parent->{$relationshipName}();
            if (! $relation instanceof HasOneOrMany
                || $relation->getRelated()::class !== ($definition['child_model'] ?? null)) {
                $parentClass = $parent::class;
                throw new InvalidArgumentException("Discovered aggregate relationship {$parentClass}::{$relationshipName} no longer matches its Eloquent model relationship.");
            }

            $childClass = $definition['child_model'];
            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new InvalidArgumentException("Aggregate item {$relationshipName}[{$index}] must be an object.");
                }

                $attributes = $item;
                foreach (($definition['references'] ?? []) as $childRelationship => $reference) {
                    $payloadField = $reference['payload_field'];
                    $referenceValue = $attributes[$payloadField] ?? null;
                    unset($attributes[$payloadField]);

                    if (! is_string($referenceValue)) {
                        throw new InvalidArgumentException("Aggregate item {$relationshipName}[{$index}] is missing reference '{$payloadField}'.");
                    }

                    $candidates = array_values(array_filter(
                        $created[$reference['related_model']] ?? [],
                        static fn (Model $candidate): bool => (string) $candidate->getAttribute($reference['reference_field']) === $referenceValue,
                    ));

                    if (count($candidates) !== 1) {
                        throw new InvalidArgumentException("Aggregate item {$relationshipName}[{$index}] reference '{$referenceValue}' did not resolve to exactly one {$reference['related_model']} model.");
                    }

                    $related = $candidates[0];
                    $childInstance = new $childClass();
                    $childInstance->setConnection($connectionName);
                    $childBelongsTo = $childInstance->{$childRelationship}();

                    if (! $childBelongsTo instanceof BelongsTo
                        || $childBelongsTo->getRelated()::class !== $reference['related_model']) {
                        throw new InvalidArgumentException("Aggregate item relationship {$childClass}::{$childRelationship} is no longer a compatible belongs-to relation.");
                    }

                    $attributes[$childBelongsTo->getForeignKeyName()] = $related->getAttribute($childBelongsTo->getOwnerKeyName());
                }

                $attributes[$relation->getForeignKeyName()] = $parent->getAttribute($relation->getLocalKeyName());

                if (($definition['factory_available'] ?? true) === true) {
                    $factory = $this->makeFactory($childClass, $definition['factory_states'] ?? []);
                    $child = $factory->connection($connectionName)->create($attributes);

                    if (! $child instanceof Model || $child::class !== $childClass) {
                        throw new InvalidArgumentException("The factory for aggregate child {$childClass} did not produce the expected Eloquent model.");
                    }
                } else {
                    // A verified parent Eloquent relationship is sufficient for
                    // owned children without a Factory. This still runs casts,
                    // mutators, events, and observers; it never uses raw inserts.
                    $child = $relation->create($attributes);

                    if (! $child instanceof Model || $child::class !== $childClass) {
                        $parentClass = $parent::class;
                        throw new InvalidArgumentException("The Eloquent relationship {$parentClass}::{$relationshipName} did not create the expected aggregate child model.");
                    }
                }

                $context->track($child);
                $created[$childClass] ??= [];
                $created[$childClass][] = $child;
            }
        }
    }

    /**
     * Refresh observer-derived model evidence before generation. This keeps older
     * profiles safe and does not execute application observers or workflows.
     *
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function applyCurrentWorkflowSafety(array $profile): array
    {
        $discovery = $this->models->discover();
        $workflow = $this->workflows->discover($discovery['models'] ?? []);
        $analysis = [
            'observers' => $workflow['observers'] ?? [],
            'derived_models' => $workflow['derived_models'] ?? [],
            'aggregate_children' => $workflow['aggregate_children'] ?? [],
        ];
        $existingAnalysis = is_array($profile['workflow_analysis'] ?? null) ? $profile['workflow_analysis'] : [];
        foreach (['observers', 'derived_models', 'aggregate_children'] as $key) {
            if (($analysis[$key] ?? []) === [] && is_array($existingAnalysis[$key] ?? null)) {
                $analysis[$key] = $existingAnalysis[$key];
            }
        }

        // Refresh safety metadata without discarding the source-grounded domain
        // model, scenario plan, and evidence references saved by configuration.
        $profile['workflow_analysis'] = array_merge($existingAnalysis, $analysis);
        $derivedModels = $analysis['derived_models'] ?? [];
        $aggregateChildren = $analysis['aggregate_children'] ?? [];

        foreach ($derivedModels as $class => $evidence) {
            if (isset($profile['models'][$class]) && is_array($profile['models'][$class])) {
                $profile['models'][$class]['enabled'] = false;
                $profile['models'][$class]['count'] = 0;
                $profile['models'][$class]['generation_mode'] = 'derived';
                $profile['models'][$class]['derived_from'] = $evidence['sources'] ?? [];
                $profile['models'][$class]['generation_reason'] = $evidence['reason']
                    ?? 'This model is written by an application observer and must not be generated independently.';
                $profile['models'][$class]['relationships'] = [];
            }
        }

        foreach ($aggregateChildren as $class => $evidence) {
            if (isset($profile['models'][$class]) && is_array($profile['models'][$class])) {
                $profile['models'][$class]['enabled'] = false;
                $profile['models'][$class]['count'] = 0;
                $profile['models'][$class]['generation_mode'] = 'aggregate_child';
                $profile['models'][$class]['aggregate_parents'] = $evidence['parents'] ?? [];
                $profile['models'][$class]['generation_reason'] = $evidence['reason']
                    ?? 'This model is owned by a parent aggregate and must not be generated independently.';
                $profile['models'][$class]['relationships'] = [];
            }
        }

        $protectedClasses = array_values(array_unique(array_merge(
            array_keys($derivedModels),
            array_keys($aggregateChildren),
        )));
        foreach ($profile['models'] as &$settings) {
            if (! is_array($settings) || ! is_array($settings['relationships'] ?? null)) {
                continue;
            }
            foreach ($settings['relationships'] as $name => $hint) {
                if (is_array($hint) && in_array($hint['model'] ?? null, $protectedClasses, true)) {
                    unset($settings['relationships'][$name]);
                }
            }
        }
        unset($settings);

        return $profile;
    }

    /**
     * Include every model created during this run's Factory callbacks, observers,
     * and custom workflows in dependency-aware relationship pools.
     *
     * @param array<string, array<int, Model>> $created
     * @return array<string, array<int, Model>>
     */
    private function mergeTrackedModels(array $created, DemoDataRunContext $context): array
    {
        foreach ($context->createdModels() as $model) {
            $class = $model::class;
            $alreadyPresent = collect($created[$class] ?? [])
                ->contains(fn (Model $existing): bool => (string) $existing->getKey() === (string) $model->getKey());

            if (! $alreadyPresent) {
                $created[$class][] = $model;
            }
        }

        return $created;
    }

    /**
     * Shared safety check used by both dry-run and persistence commands.
     *
     * @param array<string, mixed> $options
     */
    public function assertEnvironmentAllowed(array $options = []): void
    {
        $environment = app()->environment();
        $allowed = (array) config('demo-data.safety.allowed_environments', ['local', 'testing']);

        if (in_array($environment, $allowed, true)) {
            return;
        }

        $productionOptIn = (bool) config('demo-data.safety.allow_production', false);
        $force = (bool) ($options['force'] ?? false);

        if (! $productionOptIn || ! $force) {
            throw new \Aguiar\LaravelAiDemoData\Exceptions\UnsafeEnvironmentException(
                "Demo-data generation is disabled in the '{$environment}' environment. Use an allowed environment or explicitly enable DEMO_DATA_ALLOW_PRODUCTION and pass --force.",
            );
        }
    }

    /**
     * @param array<int, string> $order
     */
    private function assertSingleConnection(array $order, string $connectionName): void
    {
        foreach ($order as $modelClass) {
            $model = new $modelClass();
            $modelConnection = $model->getConnectionName() ?: DB::getDefaultConnection();

            if ($modelConnection !== $connectionName) {
                throw new InvalidArgumentException(
                    "All models in one demo-data run must use the default database connection '{$connectionName}'. {$modelClass} uses '{$modelConnection}'.",
                );
            }
        }
    }

    private function assertTrackingTablesExist(string $connectionName): void
    {
        $schema = DB::connection($connectionName)->getSchemaBuilder();

        foreach (['demo_data_runs', 'demo_data_run_items', 'demo_data_run_relations'] as $table) {
            if (! $schema->hasTable($table)) {
                throw new InvalidArgumentException(
                    "Demo-data tracking table '{$table}' is missing. Run php artisan migrate before generating data.",
                );
            }
        }
    }

    /**
     * Use the model's own factory() method so custom newFactory() implementations are respected.
     *
     * @param array<int, string> $states
     */
    private function makeFactory(string $modelClass, array $states): Factory
    {
        if (! method_exists($modelClass, 'factory')) {
            throw new InvalidArgumentException(
                "{$modelClass} must use Laravel's HasFactory trait and provide a factory before it can be generated.",
            );
        }

        $factory = $modelClass::factory();

        if (! $factory instanceof Factory) {
            throw new InvalidArgumentException("The factory() method on {$modelClass} did not return a Laravel factory.");
        }

        foreach ($states as $state) {
            if (! is_string($state) || ! method_exists($factory, $state)) {
                throw new InvalidArgumentException("Factory state '{$state}' does not exist on the factory for {$modelClass}.");
            }

            $factory = $factory->{$state}();
            if (! $factory instanceof Factory) {
                throw new InvalidArgumentException("Factory state '{$state}' for {$modelClass} must return a Laravel factory.");
            }
        }

        return $factory;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $hints
     * @param array<string, array<int, Model>> $created
     * @return array<string, mixed>
     */
    private function resolveBelongsToAttributes(
        string $modelClass,
        array $attributes,
        array $hints,
        array $created,
        string $connectionName,
        array $conditionalRelationReferences = [],
        array $generatedRelationReferences = [],
        array $createdReferences = [],
    ): array {
        $model = new $modelClass();
        $model->setConnection($connectionName);

        foreach ($hints as $name => $hint) {
            if (! is_array($hint)) {
                continue;
            }

            $type = $hint['type'] ?? null;
            if (! in_array($type, ['belongs_to', 'morph_to'], true)) {
                continue;
            }

            $relation = $model->{$name}();
            if (! $relation instanceof BelongsTo) {
                throw new InvalidArgumentException("Relationship {$modelClass}::{$name} is not a supported belongs-to relation.");
            }

            $relatedClass = (string) ($hint['model'] ?? $relation->getRelated()::class);
            $generatedReference = $generatedRelationReferences[$name] ?? null;
            $conditionalReference = $conditionalRelationReferences[$name] ?? null;

            if (is_string($generatedReference) && $generatedReference !== '') {
                $related = $createdReferences[$relatedClass][$generatedReference] ?? null;
                if (! $related instanceof Model) {
                    throw new InvalidArgumentException(
                        "The semantic catalog reference for {$modelClass}::{$name} did not resolve to an exact generated {$relatedClass} record.",
                    );
                }
            } elseif (is_array($conditionalReference)) {
                if (($conditionalReference['related_model'] ?? null) !== $relatedClass
                    || ! is_string($conditionalReference['field'] ?? null)
                    || ! array_key_exists('value', $conditionalReference)) {
                    throw new InvalidArgumentException("Conditional belongs-to reference for {$modelClass}::{$name} does not match its discovered relationship.");
                }

                $referenceCondition = (array) ($conditionalReference['condition'] ?? []);
                $referenceValue = $conditionalReference['value'];
                $candidates = array_values(array_filter(
                    $created[$relatedClass] ?? [],
                    fn (Model $candidate): bool => $this->normalizeConditionValue(
                        $candidate->getAttribute($conditionalReference['field']),
                        (string) ($referenceCondition['normalizer'] ?? 'none'),
                    ) === $this->normalizeConditionValue(
                        $referenceValue,
                        (string) ($referenceCondition['normalizer'] ?? 'none'),
                    ),
                ));

                if (count($candidates) !== 1) {
                    throw new InvalidArgumentException(
                        "The conditional catalog value for {$modelClass}::{$name} resolved to ".count($candidates)." generated {$relatedClass} records; exactly one is required.",
                    );
                }

                // The selected related row must equal the exact generated catalog
                // value. It may intentionally be non-matching: the parent record's
                // condition is enforced independently before aggregate persistence.
                $related = $candidates[0];
            } elseif ($type === 'belongs_to' && ($hint['strategy'] ?? 'auto') === 'generated') {
                throw new InvalidArgumentException(
                    "Generated belongs-to relationship {$modelClass}::{$name} is missing its exact semantic catalog reference. Random relationship fallback is not allowed.",
                );
            } else {
                $related = $this->chooseRelatedModel(
                    $relatedClass,
                    (string) ($hint['strategy'] ?? 'auto'),
                    $created,
                    $connectionName,
                );
            }

            if (! $related instanceof Model) {
                if (($hint['required'] ?? true) === false) {
                    continue;
                }

                throw new InvalidArgumentException("No related {$relatedClass} record is available for {$modelClass}::{$name}.");
            }

            $attributes[$relation->getForeignKeyName()] = $related->getAttribute($relation->getOwnerKeyName());

            if ($relation instanceof MorphTo) {
                $attributes[$relation->getMorphType()] = $related->getMorphClass();
            }
        }

        return $attributes;
    }

    /**
     * Re-evaluate a verified scalar condition using the actual persisted parent
     * or belongs-to catalog record. Query-builder reads avoid firing retrieved
     * events during this safety check.
     *
     * @param array<string, mixed> $condition
     */
    private function evaluatePersistedCondition(Model $parent, array $condition): bool
    {
        $parentClass = $parent::class;
        $field = $condition['field'] ?? null;
        if (! is_string($field) || $field === '') {
            throw new InvalidArgumentException('A persisted conditional aggregate has no valid condition field.');
        }

        $relationName = $condition['relation'] ?? null;
        if ($relationName === null) {
            $actualValue = $parent->getAttribute($field);
        } else {
            if (! is_string($relationName)) {
                throw new InvalidArgumentException('A persisted conditional aggregate has an invalid belongs-to relation name.');
            }

            $relation = $parent->{$relationName}();
            if (! $relation instanceof BelongsTo) {
                throw new InvalidArgumentException("Conditional relation {$parentClass}::{$relationName} is no longer a belongs-to relation.");
            }

            $foreignValue = $parent->getAttribute($relation->getForeignKeyName());
            if ($foreignValue === null) {
                return false;
            }

            $relatedClass = $condition['related_model'] ?? null;
            if (! is_string($relatedClass) || $relation->getRelated()::class !== $relatedClass) {
                throw new InvalidArgumentException("Conditional relation {$parentClass}::{$relationName} no longer matches its discovered model.");
            }

            $actualValue = $parent->getConnection()
                ->table($relation->getRelated()->getTable())
                ->where($relation->getOwnerKeyName(), $foreignValue)
                ->value($field);
        }

        return $this->conditionMatchesValue($actualValue, $condition);
    }

    private function conditionMatchesValue(mixed $actualValue, array $condition): bool
    {
        if (! is_scalar($actualValue)) {
            return false;
        }

        $normalizer = (string) ($condition['normalizer'] ?? 'none');
        $actual = $this->normalizeConditionValue($actualValue, $normalizer);
        $values = array_values(array_filter((array) ($condition['values'] ?? []), 'is_scalar'));
        $normalizedValues = array_map(
            fn (mixed $value): string => $this->normalizeConditionValue($value, $normalizer),
            $values,
        );
        $contains = in_array($actual, $normalizedValues, true);

        return match ($condition['operator'] ?? 'in') {
            'in', 'equals' => $contains,
            'not_in', 'not_equals' => ! $contains,
            default => false,
        };
    }

    private function normalizeConditionValue(mixed $value, string $normalizer): string
    {
        $string = (string) $value;

        return match ($normalizer) {
            'lower-trim' => mb_strtolower(trim($string)),
            'ascii-lower-trim' => mb_strtolower(Str::ascii(trim($string))),
            default => $string,
        };
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, array<string, mixed>> $modelSettings
     * @param array<string, array<int, Model>> $created
     * @return array<string, mixed>
     */
    private function resolveHasManyParentAttributes(
        string $childClass,
        array $attributes,
        array $modelSettings,
        array $created,
        string $connectionName,
    ): array {
        foreach ($modelSettings as $ownerClass => $settings) {
            foreach (($settings['relationships'] ?? []) as $name => $hint) {
                if (! is_array($hint)
                    || ($hint['model'] ?? null) !== $childClass
                    || ! in_array($hint['type'] ?? null, ['has_one', 'has_many', 'morph_one', 'morph_many'], true)) {
                    continue;
                }

                $owners = $created[$ownerClass] ?? [];
                if ($owners === []) {
                    $owner = $this->chooseRelatedModel(
                        $ownerClass,
                        (string) ($hint['strategy'] ?? 'auto'),
                        $created,
                        $connectionName,
                    );

                    if (! $owner instanceof Model) {
                        if (($hint['required'] ?? true) === false) {
                            continue;
                        }

                        throw new InvalidArgumentException("No parent {$ownerClass} record is available for {$childClass}::{$name}.");
                    }
                } else {
                    $owner = Arr::random($owners);
                }

                $relation = $owner->{$name}();
                if (! $relation instanceof HasOneOrMany) {
                    throw new InvalidArgumentException("Relationship {$ownerClass}::{$name} is not a supported has-one/has-many relation.");
                }

                $attributes[$relation->getForeignKeyName()] = $owner->getAttribute($relation->getLocalKeyName());

                if (method_exists($relation, 'getMorphType')) {
                    $attributes[$relation->getMorphType()] = $owner->getMorphClass();
                }
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, array<int, Model>> $created
     */
    private function chooseRelatedModel(
        string $relatedClass,
        string $strategy,
        array $created,
        string $connectionName,
    ): ?Model {
        if (! in_array($strategy, ['auto', 'generated', 'existing'], true)) {
            throw new InvalidArgumentException("Unsupported relationship strategy '{$strategy}'.");
        }

        $generated = $created[$relatedClass] ?? [];

        if ($strategy !== 'existing' && $generated !== []) {
            return Arr::random($generated);
        }

        if ($strategy === 'generated') {
            return null;
        }

        return (new $relatedClass())->setConnection($connectionName)
            ->newQuery()
            ->inRandomOrder()
            ->first();
    }

    /**
     * @param array<string, array<string, mixed>> $modelSettings
     * @param array<string, array<int, Model>> $created
     */
    private function attachManyToManyRelationships(
        array $modelSettings,
        array $created,
        string $connectionName,
        DemoDataRunContext $context,
    ): void {
        foreach ($modelSettings as $ownerClass => $settings) {
            foreach (($settings['relationships'] ?? []) as $name => $hint) {
                if (! is_array($hint) || ($hint['type'] ?? null) !== 'belongs_to_many') {
                    continue;
                }

                $relatedClass = (string) ($hint['model'] ?? '');
                $strategy = (string) ($hint['strategy'] ?? 'auto');
                $count = max(1, min(100, (int) ($hint['count'] ?? 1)));

                foreach ($created[$ownerClass] ?? [] as $owner) {
                    $relation = $owner->{$name}();
                    if (! $relation instanceof BelongsToMany) {
                        throw new InvalidArgumentException("Relationship {$ownerClass}::{$name} is not a belongs-to-many relation.");
                    }

                    $relatedPool = $strategy === 'existing' ? [] : ($created[$relatedClass] ?? []);
                    if ($relatedPool === []) {
                        if ($strategy === 'generated') {
                            throw new InvalidArgumentException("No generated {$relatedClass} records are available for {$ownerClass}::{$name}.");
                        }

                        $query = (new $relatedClass())->setConnection($connectionName)->newQuery();
                        $relatedPool = $query->inRandomOrder()->limit($count)->get()->all();
                    }

                    if ($relatedPool === []) {
                        if (($hint['required'] ?? true) === false) {
                            continue;
                        }

                        throw new InvalidArgumentException("No related {$relatedClass} records are available for {$ownerClass}::{$name}.");
                    }

                    $selected = collect($relatedPool)->shuffle()->take($count);
                    $existingIds = $relation->allRelatedIds()->map(fn ($id) => (string) $id)->all();

                    foreach ($selected as $related) {
                        $relatedId = (string) $related->getKey();

                        if (in_array($relatedId, $existingIds, true)) {
                            continue;
                        }

                        $relation->attach($related->getKey());

                        $context->trackRelation($owner, (string) $name, $related);
                    }
                }
            }
        }
    }
}
