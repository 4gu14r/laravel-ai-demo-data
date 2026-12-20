<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Aguiar\LaravelAiDemoData\Exceptions\UnsafeCleanupException;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Models\DemoDataRunItem;
use Aguiar\LaravelAiDemoData\Models\DemoDataRunRelation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use InvalidArgumentException;

/**
 * Run-scoped tracking and reversible state for application workflows.
 */
class DemoDataRunContext
{
    /** @var array<class-string<Model>, array<int, Model>> */
    private array $created = [];

    public function __construct(
        private readonly DemoDataRun $run,
        private readonly string $connectionName,
        private string $scope = 'default',
        private readonly array $ignoredModelClasses = [],
    ) {}

    public function run(): DemoDataRun
    {
        return $this->run;
    }

    public function connectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Select the model/workflow key used to namespace remembered state.
     */
    public function scope(string $scope): self
    {
        $this->scope = $scope;

        return $this;
    }

    /**
     * Register an Eloquent model created by the current workflow for cleanup.
     *
     * The automatic event listener calls this only for Eloquent "created"
     * events. Workflows may also call it explicitly after loading a record
     * they inserted through a lower-level persistence API. Only register rows
     * that were created by this run; cleanup will delete every tracked row.
     */
    public function track(Model $model): Model
    {
        if (! $model->exists || $model->getKey() === null) {
            throw new InvalidArgumentException(
                'Only persisted Eloquent models with a primary key can be tracked by a demo-data run.',
            );
        }

        $modelClass = $model::class;
        if (in_array($modelClass, $this->ignoredModelClasses, true)) {
            return $model;
        }

        if ($model->getConnection()->getName() !== $this->connectionName) {
            throw new InvalidArgumentException(
                "Tracked model {$modelClass} must use database connection '{$this->connectionName}'.",
            );
        }

        if (str_starts_with($model::class, 'Aguiar\\LaravelAiDemoData\\Models\\')) {
            return $model;
        }

        DemoDataRunItem::on($this->connectionName)->firstOrCreate([
            'run_id' => $this->run->getKey(),
            'model_class' => $model::class,
            'model_id' => (string) $model->getKey(),
        ]);

        $class = $model::class;
        $alreadyTracked = collect($this->created[$class] ?? [])
            ->contains(fn (Model $tracked): bool => (string) $tracked->getKey() === (string) $model->getKey());

        if (! $alreadyTracked) {
            $this->created[$class][] = $model;
        }

        return $model;
    }


    /**
     * Capture original scalar values before an application workflow updates a
     * pre-existing Eloquent row. Newly created rows are already tracked and
     * will be deleted, so they do not need a state snapshot.
     *
     * Sensitive fields and non-scalar values fail closed because their values
     * must not be copied into the run's cleanup metadata.
     */
    public function rememberExistingModelChanges(Model $model): void
    {
        if (! $model->exists || $model->getKey() === null
            || $model->getConnection()->getName() !== $this->connectionName
            || str_starts_with($model::class, 'Aguiar\\LaravelAiDemoData\\Models\\')) {
            return;
        }

        $alreadyCreatedByRun = DemoDataRunItem::on($this->connectionName)
            ->where('run_id', $this->run->getKey())
            ->where('model_class', $model::class)
            ->where('model_id', (string) $model->getKey())
            ->exists();

        if ($alreadyCreatedByRun) {
            return;
        }

        $dirty = $model->getDirty();
        if ($dirty === []) {
            return;
        }

        $original = [];
        foreach (array_keys($dirty) as $attribute) {
            $normalized = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $attribute));
            if (preg_match('/(^|_)(password|token|secret|credential|api_key|private_key|email|phone|cpf|cnpj|address|birth|ssn)(_|$)/', $normalized) === 1) {
                throw new UnsafeCleanupException(
                    "Automatic workflow execution cannot safely snapshot sensitive field {$model::class}.{$attribute}; use an explicit workflow that handles its cleanup.",
                );
            }

            $value = $model->getRawOriginal($attribute);
            if ($value !== null && ! is_scalar($value)) {
                throw new UnsafeCleanupException(
                    "Automatic workflow execution cannot safely snapshot non-scalar field {$model::class}.{$attribute}; use an explicit workflow that handles its cleanup.",
                );
            }

            $original[$attribute] = $value;
        }

        $metadata = $this->run->metadata ?? [];
        $snapshots = $metadata['workflow_model_snapshots'] ?? [];
        $snapshotKey = $model::class.'|'.(string) $model->getKey();
        $existing = $snapshots[$snapshotKey] ?? [
            'model_class' => $model::class,
            'model_id' => (string) $model->getKey(),
            'attributes' => [],
        ];

        foreach ($original as $attribute => $value) {
            // Preserve the value from before the first workflow update.
            if (! array_key_exists($attribute, $existing['attributes'])) {
                $existing['attributes'][$attribute] = $value;
            }
        }

        $snapshots[$snapshotKey] = $existing;
        $metadata['workflow_model_snapshots'] = $snapshots;
        $this->run->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * Track a many-to-many link that was attached by an application workflow.
     *
     * The owner must have been created in this run. The related row may be an
     * existing record; cleanup detaches only the recorded pivot association.
     */
    public function trackRelation(Model $owner, string $relationship, Model $related): void
    {
        if (! $owner->exists || ! $related->exists) {
            throw new InvalidArgumentException('Both models must be persisted before tracking a relationship.');
        }

        if ($owner->getConnection()->getName() !== $this->connectionName
            || $related->getConnection()->getName() !== $this->connectionName) {
            throw new InvalidArgumentException('Tracked relationships must use the run database connection.');
        }

        $ownerIsTracked = DemoDataRunItem::on($this->connectionName)
            ->where('run_id', $this->run->getKey())
            ->where('model_class', $owner::class)
            ->where('model_id', (string) $owner->getKey())
            ->exists();

        if (! $ownerIsTracked) {
            throw new UnsafeCleanupException('A many-to-many owner must be created and tracked by this run.');
        }

        $relation = $owner->{$relationship}();

        if (! $relation instanceof BelongsToMany || $relation->getRelated()::class !== $related::class) {
            $ownerClass = $owner::class;
            $relatedClass = $related::class;
            throw new InvalidArgumentException(
                "{$ownerClass}::{$relationship} must be a belongs-to-many relationship targeting {$relatedClass}.",
            );
        }

        if (! $relation->whereKey($related->getKey())->exists()) {
            throw new InvalidArgumentException('The many-to-many relationship must be attached before it is tracked.');
        }

        DemoDataRunRelation::on($this->connectionName)->firstOrCreate([
            'run_id' => $this->run->getKey(),
            'owner_model' => $owner::class,
            'owner_id' => (string) $owner->getKey(),
            'relation_name' => $relationship,
            'related_model' => $related::class,
            'related_id' => (string) $related->getKey(),
        ]);
    }

    /**
     * Save a snapshot/value needed by the workflow cleanup method.
     */
    public function remember(string $key, mixed $value): void
    {
        $metadata = $this->run->metadata ?? [];
        $state = $metadata['workflow_state'] ?? [];
        $scopeState = $state[$this->scope] ?? [];
        $scopeState[$key] = $value;
        $state[$this->scope] = $scopeState;
        $metadata['workflow_state'] = $state;

        $this->run->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * Retrieve a value previously stored with remember().
     */
    public function recalled(string $key, mixed $default = null): mixed
    {
        $metadata = $this->run->metadata ?? [];
        $state = $metadata['workflow_state'] ?? [];

        return $state[$this->scope][$key] ?? $default;
    }

    /**
     * Return models created in this run during the current transaction.
     *
     * @return array<int, Model>
     */
    public function createdModels(?string $modelClass = null): array
    {
        if ($modelClass !== null) {
            return $this->created[$modelClass] ?? [];
        }

        return array_merge(...array_values($this->created ?: [[]]));
    }
}
