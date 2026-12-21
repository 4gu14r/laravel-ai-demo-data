<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use Throwable;

class ModelDiscovery
{
    public function __construct(private readonly FactoryDefinitionInspector $factories) {}

    private const CREDENTIAL_FIELDS = ['password', 'password_confirmation', 'remember_token', 'token', 'api_key', 'access_token', 'refresh_token', 'secret', 'client_secret', 'private_key', 'credential', 'credentials'];
    private const PERSONAL_FIELDS = ['email', 'phone', 'telephone', 'mobile', 'cpf', 'cnpj', 'ssn', 'birth', 'date_of_birth', 'address', 'postal_code', 'zip_code', 'ip_address'];

    /**
     * Discover Eloquent models and schema metadata. This method is read-only.
     *
     * @return array{models: array<string, array<string, mixed>>, warnings: array<int, string>}
     */
    public function discover(?string $path = null, ?string $namespace = null): array
    {
        $configuredPath = (string) config('demo-data.discovery.model_path', 'app/Models');
        $path ??= str_starts_with($configuredPath, DIRECTORY_SEPARATOR)
            ? $configuredPath
            : base_path($configuredPath);
        $namespace = trim($namespace ?? (string) config('demo-data.discovery.model_namespace', 'App\\Models'), '\\');

        if (! is_dir($path)) {
            return ['models' => [], 'warnings' => ["Model directory does not exist: {$path}"]];
        }

        $directory = rtrim($path, DIRECTORY_SEPARATOR);
        $models = [];
        $warnings = [];

        foreach (File::allFiles($directory) as $file) {
            if (strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $relative = ltrim(substr($file->getPathname(), strlen($directory)), DIRECTORY_SEPARATOR);
            $class = $namespace.'\\'.str_replace([DIRECTORY_SEPARATOR, '/'], '\\', substr($relative, 0, -4));

            if (! class_exists($class)) {
                $warnings[] = "Could not autoload model candidate: {$class}";
                continue;
            }

            if (! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            try {
                $model = new $class();
                $schema = $model->getConnection()->getSchemaBuilder();
                $table = $model->getTable();

                if (! $schema->hasTable($table)) {
                    $warnings[] = "Table '{$table}' for {$class} does not exist; model was skipped.";
                    continue;
                }

                $rawColumns = method_exists($schema, 'getColumns')
                    ? $schema->getColumns($table)
                    : array_map(
                        static fn (string $name): array => ['name' => $name, 'type' => 'unknown'],
                        $schema->getColumnListing($table),
                    );

                $columns = [];
                $excludedFields = [];

                foreach ($rawColumns as $column) {
                    $name = (string) ($column['name'] ?? '');
                    if ($name === '') {
                        continue;
                    }

                    $databaseType = (string) ($column['type_name'] ?? $column['type'] ?? 'unknown');
                    $generationType = $this->generationType($databaseType);
                    $excludedReason = $this->excludedReason($name, $class);

                    $columns[$name] = [
                        'database_type' => $databaseType,
                        'nullable' => (bool) ($column['nullable'] ?? false),
                        'has_default' => array_key_exists('default', $column) && $column['default'] !== null,
                        'auto_increment' => (bool) ($column['auto_increment'] ?? false),
                        'generation_type' => $generationType,
                        'excluded_reason' => $excludedReason,
                        ...(isset($column['length']) && is_int($column['length']) ? ['max_length' => $column['length']] : []),
                    ];

                    if ($excludedReason !== null) {
                        $excludedFields[$name] = $excludedReason;
                        continue;
                    }

                }

                $factory = $this->factories->inspect($model);
                if (! $factory['available'] && is_string($factory['error'] ?? null)) {
                    $warnings[] = $factory['error'];
                }

                $suggestedFields = [];
                foreach (($factory['attributes'] ?? []) as $field => $definition) {
                    $suggestedFields[$field] = [
                        'type' => $definition['type'],
                        'description' => $definition['description'] !== ''
                            ? $definition['description']
                            : "Gemini will infer the meaning of {$field} from the model and factory metadata.",
                        ...(! empty($definition['allowed_values']) ? ['allowed_values' => $definition['allowed_values']] : []),
                    ];
                }

                $foreignKeys = method_exists($schema, 'getForeignKeys') ? $schema->getForeignKeys($table) : [];

                $models[$class] = [
                    'table' => $table,
                    'connection' => $model->getConnectionName(),
                    'columns' => $columns,
                    'foreign_keys' => array_map(
                        static fn (array $foreignKey): array => [
                            'columns' => $foreignKey['columns'] ?? [],
                            'foreign_table' => $foreignKey['foreign_table'] ?? null,
                            'foreign_columns' => $foreignKey['foreign_columns'] ?? [],
                        ],
                        $foreignKeys,
                    ),
                    'relationships' => $this->inspectRelationships($model),
                    'casts' => $model->getCasts(),
                    'factory' => [
                        'available' => $factory['available'],
                        'class' => $factory['factory_class'],
                        'attributes' => $factory['attributes'],
                        'payload_schema' => $factory['payload_schema'] ?? [],
                        'workflow_class' => $factory['workflow_class'] ?? null,
                        'skipped_attributes' => $factory['skipped_attributes'],
                        'error' => $factory['error'],
                    ],
                    'suggested_fields' => $suggestedFields,
                    'excluded_fields' => $excludedFields,
                ];
            } catch (Throwable $exception) {
                $warnings[] = "Could not inspect {$class}: {$exception->getMessage()}";
            }
        }

        ksort($models);

        return ['models' => $models, 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function inspectRelationships(Model $model): array
    {
        $relationships = [];

        foreach ((new \ReflectionClass($model))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()
                || $method->isConstructor()
                || $method->getNumberOfRequiredParameters() > 0
                || $method->getDeclaringClass()->getName() !== $model::class) {
                continue;
            }

            try {
                $relation = $method->invoke($model);
            } catch (Throwable) {
                continue;
            }

            if (! $relation instanceof Relation) {
                continue;
            }

            $type = $this->relationshipType($relation);
            $relatedModel = $relation instanceof MorphTo ? null : $relation->getRelated()::class;

            $metadata = [
                'name' => $method->getName(),
                'type' => $type,
                'related_model' => $relatedModel,
                'foreign_key' => null,
                'local_key' => null,
                'pivot_table' => null,
            ];

            if ($relation instanceof BelongsTo) {
                $metadata['foreign_key'] = $relation->getForeignKeyName();
                $metadata['local_key'] = $relation->getOwnerKeyName();
            } elseif ($relation instanceof HasOne || $relation instanceof HasMany || $relation instanceof MorphOne || $relation instanceof MorphMany) {
                $metadata['foreign_key'] = $relation->getForeignKeyName();
                $metadata['local_key'] = $relation->getLocalKeyName();
            } elseif ($relation instanceof BelongsToMany) {
                $metadata['pivot_table'] = $relation->getTable();
                $metadata['foreign_key'] = $relation->getForeignPivotKeyName();
                $metadata['local_key'] = $relation->getParentKeyName();
            }

            $relationships[] = $metadata;
        }

        usort($relationships, static fn (array $a, array $b): int => $a['name'] <=> $b['name']);

        return $relationships;
    }

    private function relationshipType(Relation $relation): string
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

    private function generationType(string $databaseType): ?string
    {
        $type = strtolower($databaseType);

        return match (true) {
            preg_match('/bool/', $type) === 1 => 'boolean',
            preg_match('/(tinyint|smallint|mediumint|bigint|integer|int|serial)/', $type) === 1 => 'integer',
            preg_match('/(decimal|numeric|float|double|real|money)/', $type) === 1 => 'number',
            preg_match('/(^|[^a-z])date([^a-z]|$)/', $type) === 1 => 'date',
            preg_match('/(datetime|timestamp)/', $type) === 1 => 'date-time',
            preg_match('/(char|varchar|text|string|uuid)/', $type) === 1 => 'string',
            default => null,
        };
    }

    private function excludedReason(string $field, string $modelClass): ?string
    {
        $field = strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $field));
        $field = trim(preg_replace('/[^a-z0-9]+/', '_', $field) ?? '', '_');

        if (in_array($field, self::CREDENTIAL_FIELDS, true)
            || preg_match('/(^|_)(password|token|secret|credential|api_key|private_key)(_|$)/', $field) === 1) {
            return 'credential or authentication field';
        }

        if ($field === 'id' || str_ends_with($field, '_id')) {
            return 'database identifier or foreign key';
        }

        if (in_array($field, self::PERSONAL_FIELDS, true)
            || preg_match('/(^|_)(email|phone|telephone|mobile|cpf|cnpj|ssn|birth|address|postal_code|zip_code|ip_address)(_|$)/', $field) === 1) {
            return 'personal or contact information';
        }

        if (in_array($field, ['created_at', 'updated_at', 'deleted_at'], true)) {
            return 'framework-managed timestamp';
        }

        if (class_basename($modelClass) === 'User'
            && in_array($field, ['name', 'first_name', 'last_name', 'username'], true)) {
            return 'personal user information';
        }

        return null;
    }
}
