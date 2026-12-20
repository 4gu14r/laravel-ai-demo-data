<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Aguiar\LaravelAiDemoData\Support\DemoDataWorkflowInspector;
use Aguiar\LaravelAiDemoData\Exceptions\UnsafeCleanupException;
use Aguiar\LaravelAiDemoData\Exceptions\UnsafeEnvironmentException;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class DemoDataCleanupService
{
    /**
     * Remove only model rows and pivot associations recorded for the selected run.
     *
     * @param array<string, mixed> $options
     */
    public function cleanup(DemoDataRun|int $run, array $options = []): DemoDataRun
    {
        $run = $run instanceof DemoDataRun ? $run : DemoDataRun::query()->findOrFail($run);
        $run->refresh();
        $connectionName = $run->getConnectionName() ?: DB::getDefaultConnection();
        $this->assertEnvironmentAllowed($options);
        $this->assertTrackingTablesExist($connectionName);

        if ($run->status === 'cleaned') {
            return $run->load(['items', 'relations']);
        }

        if ($run->status !== 'completed') {
            throw new UnsafeCleanupException("Only completed demo-data runs can be cleaned. Current status: {$run->status}.");
        }

        DB::connection($connectionName)->transaction(function () use ($run, $connectionName): void {
            // Restore changes made to pre-existing records before deleting rows
            // that were created as part of the run.
            $workflowClasses = (array) ($run->metadata['workflow_classes'] ?? []);
            foreach (array_reverse($workflowClasses, true) as $scope => $workflowClass) {
                if (! DemoDataWorkflowInspector::supports($workflowClass)) {
                    throw new UnsafeCleanupException(
                        "Recorded demo-data workflow '{$workflowClass}' is unavailable or no longer exposes the required public persist/cleanup methods. Cleanup stopped before deleting records.",
                    );
                }

                $context = new DemoDataRunContext($run, $connectionName, (string) $scope);
                app($workflowClass)->cleanup($context);
            }

            $this->restoreExistingModelSnapshots($run, $connectionName);

            $relations = $run->relations()->orderByDesc('id')->get();

            foreach ($relations as $tracked) {
                $ownerClass = $tracked->owner_model;
                $relatedClass = $tracked->related_model;

                $this->assertModelClass($ownerClass);
                $this->assertModelClass($relatedClass);

                $owner = (new $ownerClass())->setConnection($connectionName)
                    ->newQueryWithoutScopes()
                    ->find($tracked->owner_id);

                if (! $owner) {
                    continue;
                }

                $relation = $owner->{$tracked->relation_name}();
                if (! $relation instanceof BelongsToMany || $relation->getRelated()::class !== $relatedClass) {
                    throw new UnsafeCleanupException(
                        "Tracked relationship {$ownerClass}::{$tracked->relation_name} no longer matches the original belongs-to-many relation.",
                    );
                }

                $relation->detach($tracked->related_id);
            }

            // Observer-created rows may be tracked before or after their source
            // model, so insertion order is not a reliable deletion order. Repeatedly
            // delete only rows that have no remaining run-tracked FK dependents.
            $remainingItems = $run->items()->orderByDesc('id')->get()->keyBy('id');

            while ($remainingItems->isNotEmpty()) {
                $madeProgress = false;

                foreach ($remainingItems as $itemId => $item) {
                    $modelClass = $item->model_class;
                    $this->assertModelClass($modelClass);

                    $model = (new $modelClass())->setConnection($connectionName)
                        ->newQueryWithoutScopes()
                        ->find($item->model_id);

                    if (! $model) {
                        unset($remainingItems[$itemId]);
                        $madeProgress = true;
                        continue;
                    }

                    if ($this->hasTrackedForeignKeyDependents($model, $item, $remainingItems, $connectionName)) {
                        continue;
                    }

                    $this->cleanupLegacyDerivedRowsReferencing($model, $run, $connectionName);
                    $this->assertNoExternalForeignKeyReferences($model);

                    if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
                        $model->forceDelete();
                    } else {
                        $model->delete();
                    }

                    unset($remainingItems[$itemId]);
                    $madeProgress = true;
                }

                if (! $madeProgress) {
                    $pending = $remainingItems
                        ->map(fn ($item): string => $item->model_class.'#'.$item->model_id)
                        ->implode(', ');

                    throw new UnsafeCleanupException(
                        "Cleanup could not determine a safe child-before-parent deletion order for the remaining run records: {$pending}. No further records were deleted.",
                    );
                }
            }

            $run->forceFill([
                'status' => 'cleaned',
                'cleaned_at' => now(),
            ])->save();
        }, 3);

        return $run->fresh(['items', 'relations']);
    }

    /**
     * Return true when another still-existing record tracked by this run has a
     * real foreign key pointing at the model being considered for deletion.
     *
     * This makes cleanup independent of Eloquent observer/event registration
     * order while preserving the external-reference safety check.
     *
     * @param \Illuminate\Database\Eloquent\Collection<int, \Aguiar\LaravelAiDemoData\Models\DemoDataRunItem> $remainingItems
     */
    private function hasTrackedForeignKeyDependents(
        Model $target,
        object $targetItem,
        $remainingItems,
        string $connectionName,
    ): bool {
        $connection = DB::connection($connectionName);
        $schema = $connection->getSchemaBuilder();

        if (! method_exists($schema, 'getTables') || ! method_exists($schema, 'getForeignKeys')) {
            throw new UnsafeCleanupException(
                'This database driver does not expose foreign-key metadata required for dependency-safe cleanup. No records were deleted.',
            );
        }

        $targetTable = $target->getTable();
        $targetKey = $target->getKeyName();
        $targetId = (string) $target->getKey();

        foreach ($schema->getTables() as $tableMetadata) {
            $table = (string) ($tableMetadata['name'] ?? '');
            if ($table === '') {
                continue;
            }

            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                $foreignTable = (string) ($foreignKey['foreign_table'] ?? '');
                if (str_contains($foreignTable, '.')) {
                    $foreignTable = substr($foreignTable, strrpos($foreignTable, '.') + 1);
                }

                if ($foreignTable !== $targetTable) {
                    continue;
                }

                $columns = $foreignKey['columns'] ?? [];
                $foreignColumns = $foreignKey['foreign_columns'] ?? [];

                if (count($columns) !== 1
                    || count($foreignColumns) !== 1
                    || $foreignColumns[0] !== $targetKey) {
                    throw new UnsafeCleanupException(
                        "Cleanup cannot safely order the composite foreign key from '{$table}' to '{$targetTable}'. No records were deleted.",
                    );
                }

                foreach ($remainingItems as $remainingItem) {
                    if ($remainingItem->model_class === $targetItem->model_class
                        && (string) $remainingItem->model_id === (string) $targetItem->model_id) {
                        continue;
                    }

                    $childClass = $remainingItem->model_class;
                    $this->assertModelClass($childClass);
                    $child = (new $childClass())->setConnection($connectionName);

                    if ($child->getTable() !== $table) {
                        continue;
                    }

                    $exists = $connection->table($table)
                        ->where($columns[0], $targetId)
                        ->where($child->getKeyName(), $remainingItem->model_id)
                        ->exists();

                    if ($exists) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Restore changed columns on pre-existing rows before removing run-created
     * records. Values are written through the query builder to avoid triggering
     * application observers a second time during cleanup.
     */
    private function restoreExistingModelSnapshots(DemoDataRun $run, string $connectionName): void
    {
        $metadata = $run->metadata ?? [];
        $snapshots = $metadata['workflow_model_snapshots'] ?? [];

        if (! is_array($snapshots) || $snapshots === []) {
            return;
        }

        foreach (array_reverse($snapshots, true) as $snapshot) {
            if (! is_array($snapshot)
                || ! is_string($snapshot['model_class'] ?? null)
                || ! is_string($snapshot['model_id'] ?? null)
                || ! is_array($snapshot['attributes'] ?? null)
                || $snapshot['attributes'] === []) {
                throw new UnsafeCleanupException('The automatic workflow state snapshot is invalid. Cleanup stopped before deleting run records.');
            }

            $modelClass = $snapshot['model_class'];
            $this->assertModelClass($modelClass);

            $model = (new $modelClass())->setConnection($connectionName);
            if ($model->getConnection()->getName() !== $connectionName) {
                throw new UnsafeCleanupException("Snapshot model {$modelClass} uses a different database connection.");
            }

            $table = $model->getTable();
            $schema = $model->getConnection()->getSchemaBuilder();
            if (! $schema->hasTable($table)) {
                throw new UnsafeCleanupException("Snapshot table '{$table}' for {$modelClass} no longer exists.");
            }

            $attributes = [];
            foreach ($snapshot['attributes'] as $attribute => $value) {
                if (! is_string($attribute)
                    || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $attribute) !== 1
                    || ! $schema->hasColumn($table, $attribute)
                    || ($value !== null && ! is_scalar($value))) {
                    throw new UnsafeCleanupException("Snapshot for {$modelClass} contains an unsupported column or value.");
                }

                $attributes[$attribute] = $value;
            }

            $query = $model->newQueryWithoutScopes()
                ->where($model->getKeyName(), $snapshot['model_id']);

            if (! $query->exists()) {
                continue;
            }

            $model->getConnection()
                ->table($table)
                ->where($model->getKeyName(), $snapshot['model_id'])
                ->update($attributes);
        }

        unset($metadata['workflow_model_snapshots']);
        $run->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * @param array<string, mixed> $options
     */
    private function assertEnvironmentAllowed(array $options): void
    {
        $environment = app()->environment();
        $allowed = (array) config('demo-data.safety.allowed_environments', ['local', 'testing']);

        if (in_array($environment, $allowed, true)) {
            return;
        }

        if (! (bool) config('demo-data.safety.allow_production', false) || ! (bool) ($options['force'] ?? false)) {
            throw new UnsafeEnvironmentException(
                "Demo-data cleanup is disabled in the '{$environment}' environment. Explicitly enable DEMO_DATA_ALLOW_PRODUCTION and pass --force to proceed.",
            );
        }
    }

    private function assertTrackingTablesExist(string $connectionName): void
    {
        $schema = DB::connection($connectionName)->getSchemaBuilder();

        foreach (['demo_data_runs', 'demo_data_run_items', 'demo_data_run_relations'] as $table) {
            if (! $schema->hasTable($table)) {
                throw new UnsafeCleanupException("Tracking table '{$table}' is missing. Run migrations first.");
            }
        }
    }

    private function assertModelClass(string $class): void
    {
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new UnsafeCleanupException("Tracked model class '{$class}' is not an available Eloquent model.");
        }
    }

    /**
     * Remove legacy observer-derived rows that an older package version did not
     * register in the run tracker. Cleanup requires independent evidence from
     * run metadata, source tracking, a real foreign key, and creation timestamps.
     *
     * @throws UnsafeCleanupException When discovered metadata is ambiguous.
     */
    private function cleanupLegacyDerivedRowsReferencing(
        Model $source,
        DemoDataRun $run,
        string $connectionName,
    ): void {
        $workflowAnalysis = $run->metadata['workflow_analysis'] ?? [];
        $derivedModels = $workflowAnalysis['derived_models'] ?? [];

        if (! is_array($derivedModels) || $derivedModels === []) {
            return;
        }

        if (! $run->started_at || ! $run->completed_at) {
            return;
        }

        $trackedClasses = $run->items()
            ->distinct()
            ->pluck('model_class')
            ->filter(fn (mixed $class): bool => is_string($class) && $class !== '')
            ->values()
            ->all();

        if ($trackedClasses === []) {
            return;
        }

        $connection = DB::connection($connectionName);
        $schema = $connection->getSchemaBuilder();

        if (! method_exists($schema, 'hasColumn') || ! method_exists($schema, 'getForeignKeys')) {
            return;
        }

        foreach ($derivedModels as $derivedClass => $evidence) {
            if (! is_string($derivedClass)
                || ! class_exists($derivedClass)
                || ! is_subclass_of($derivedClass, Model::class)
                || ! is_array($evidence)) {
                continue;
            }

            $sourceClasses = $evidence['sources'] ?? [];
            if (! is_array($sourceClasses)) {
                continue;
            }

            $trackedSources = array_values(array_intersect(
                array_filter($sourceClasses, 'is_string'),
                $trackedClasses,
            ));

            if ($trackedSources === []) {
                continue;
            }

            // All tracked source records must already have been removed. This
            // prevents deleting a derived row while another source can still
            // legitimately update it later in the cleanup order.
            $sourcesAreCleaned = true;

            foreach ($trackedSources as $sourceClass) {
                $this->assertModelClass($sourceClass);

                $sourceModel = (new $sourceClass())->setConnection($connectionName);
                $sourceIds = $run->items()
                    ->where('model_class', $sourceClass)
                    ->pluck('model_id')
                    ->all();

                if ($sourceIds !== [] && $sourceModel->newQueryWithoutScopes()
                    ->whereIn($sourceModel->getKeyName(), $sourceIds)
                    ->exists()) {
                    $sourcesAreCleaned = false;
                    break;
                }
            }

            if (! $sourcesAreCleaned) {
                continue;
            }

            $derived = (new $derivedClass())->setConnection($connectionName);
            $derivedTable = $derived->getTable();

            // A creation timestamp is required to distinguish rows created by
            // this run from older application data that an observer may update.
            if (! $schema->hasTable($derivedTable) || ! $schema->hasColumn($derivedTable, 'created_at')) {
                continue;
            }

            $matchingForeignKeys = [];

            foreach ($schema->getForeignKeys($derivedTable) as $foreignKey) {
                $foreignTable = (string) ($foreignKey['foreign_table'] ?? '');
                if (str_contains($foreignTable, '.')) {
                    $foreignTable = substr($foreignTable, strrpos($foreignTable, '.') + 1);
                }

                if ($foreignTable !== $source->getTable()) {
                    continue;
                }

                $columns = $foreignKey['columns'] ?? [];
                $foreignColumns = $foreignKey['foreign_columns'] ?? [];

                if (count($columns) !== 1
                    || count($foreignColumns) !== 1
                    || $foreignColumns[0] !== $source->getKeyName()) {
                    throw new UnsafeCleanupException(
                        "Legacy cleanup cannot safely identify the foreign key from '{$derivedTable}' to '{$source->getTable()}'. No records were deleted.",
                    );
                }

                $matchingForeignKeys[] = $columns[0];
            }

            if (count($matchingForeignKeys) > 1) {
                throw new UnsafeCleanupException(
                    "Legacy cleanup found multiple foreign keys from '{$derivedTable}' to '{$source->getTable()}'. No records were deleted.",
                );
            }

            if ($matchingForeignKeys === []) {
                continue;
            }

            $candidates = $derived->newQueryWithoutScopes()
                ->where($matchingForeignKeys[0], $source->getKey())
                ->whereBetween('created_at', [$run->started_at, $run->completed_at])
                ->get();

            foreach ($candidates as $candidate) {
                $alreadyTracked = $run->items()
                    ->where('model_class', $derivedClass)
                    ->where('model_id', (string) $candidate->getKey())
                    ->exists();

                if ($alreadyTracked) {
                    // Normal run-item cleanup owns this row. Never double-delete it.
                    continue;
                }

                $this->assertNoExternalForeignKeyReferences($candidate);

                if (in_array(SoftDeletes::class, class_uses_recursive($derivedClass), true)) {
                    $candidate->forceDelete();
                } else {
                    $candidate->delete();
                }
            }
        }
    }

    /**
     * Refuse deletion if any row outside the already-cleaned run still references this record.
     * This includes self-referencing foreign keys, where deleting a parent could cascade into
     * an untracked child in the same table.
     */
    private function assertNoExternalForeignKeyReferences(Model $model): void
    {
        $connection = $model->getConnection();
        $schema = $connection->getSchemaBuilder();
        $targetTable = $model->getTable();
        $targetKey = $model->getKeyName();
        $targetValue = $model->getKey();

        if (! method_exists($schema, 'getTables') || ! method_exists($schema, 'getForeignKeys')) {
            throw new UnsafeCleanupException(
                'This database driver does not expose foreign-key metadata required for safe cleanup. No records were deleted.',
            );
        }

        foreach ($schema->getTables() as $tableMetadata) {
            $table = (string) ($tableMetadata['name'] ?? '');
            if ($table === '') {
                continue;
            }

            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                $foreignTable = (string) ($foreignKey['foreign_table'] ?? '');
                if (str_contains($foreignTable, '.')) {
                    $foreignTable = substr($foreignTable, strrpos($foreignTable, '.') + 1);
                }

                if ($foreignTable !== $targetTable) {
                    continue;
                }

                $columns = $foreignKey['columns'] ?? [];
                $foreignColumns = $foreignKey['foreign_columns'] ?? [];
                if (count($columns) !== 1 || count($foreignColumns) !== 1 || $foreignColumns[0] !== $targetKey) {
                    throw new UnsafeCleanupException(
                        "Cleanup cannot safely inspect the composite foreign key from '{$table}' to '{$targetTable}'. No records were deleted.",
                    );
                }

                if ($connection->table($table)->where($columns[0], $targetValue)->exists()) {
                    throw new UnsafeCleanupException(
                        "Cleanup stopped because '{$table}' still references {$targetTable} #{$targetValue}. The referenced data was not created by this cleanup operation or is still in use.",
                    );
                }
            }
        }
    }
}
