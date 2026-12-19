<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Aguiar\LaravelAiDemoData\Contracts\DemoDataWorkflow;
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
        $connectionName = $run->getConnectionName() ?: DB::getDefaultConnection();
        $this->assertEnvironmentAllowed($options);
        $this->assertTrackingTablesExist($connectionName);

        if ($run->status === 'cleaned') {
            throw new UnsafeCleanupException("Demo-data run {$run->getKey()} has already been cleaned.");
        }

        if ($run->status !== 'completed') {
            throw new UnsafeCleanupException("Only completed demo-data runs can be cleaned. Current status: {$run->status}.");
        }

        DB::connection($connectionName)->transaction(function () use ($run, $connectionName): void {
            // Restore changes made to pre-existing records before deleting rows
            // that were created as part of the run.
            $workflowClasses = (array) ($run->metadata['workflow_classes'] ?? []);
            foreach (array_reverse($workflowClasses, true) as $scope => $workflowClass) {
                if (! is_string($workflowClass) || ! class_exists($workflowClass)
                    || ! is_subclass_of($workflowClass, DemoDataWorkflow::class)) {
                    throw new UnsafeCleanupException(
                        "Recorded demo-data workflow '{$workflowClass}' is unavailable or no longer implements ".DemoDataWorkflow::class.". Cleanup stopped before deleting records.",
                    );
                }

                $context = new DemoDataRunContext($run, $connectionName, (string) $scope);
                app($workflowClass)->cleanup($context);
            }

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

            // Items are recorded in dependency order; delete in reverse order.
            foreach ($run->items()->orderByDesc('id')->get() as $item) {
                $modelClass = $item->model_class;
                $this->assertModelClass($modelClass);

                $model = (new $modelClass())->setConnection($connectionName)
                    ->newQueryWithoutScopes()
                    ->find($item->model_id);

                if (! $model) {
                    continue;
                }

                $this->assertNoExternalForeignKeyReferences($model);

                if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
                    $model->forceDelete();
                } else {
                    $model->delete();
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
