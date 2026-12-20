<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Discovery;

use Aguiar\LaravelAiDemoData\Support\DemoDataWorkflowInspector;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use ReflectionMethod;
use Throwable;

class FactoryDefinitionInspector
{
    public function __construct(
        private readonly DatabaseConstraintInspector $databaseConstraints,
        private readonly FactoryAllowedValuesInspector $factoryAllowedValues,
        private readonly ModelFieldEnumInspector $modelFieldEnums,
    ) {}

    private const CREDENTIAL_FIELDS = [
        'password', 'password_confirmation', 'remember_token', 'token',
        'api_key', 'access_token', 'refresh_token', 'secret',
        'client_secret', 'private_key', 'credential', 'credentials',
    ];

    private const PERSONAL_FIELDS = [
        'email', 'phone', 'telephone', 'mobile', 'cpf', 'cnpj', 'ssn',
        'birth', 'date_of_birth', 'address', 'postal_code', 'zip_code',
        'ip_address',
    ];

    /**
     * Inspect the model's real Laravel factory definition without persisting data.
     *
     * Factory values are inspected only for their keys and PHP value types.
     * The values themselves are never sent to Gemini or used as generated output.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function inspect(string|Model $subject, array $settings = []): array
    {
        $model = is_string($subject) ? new $subject() : $subject;
        $modelClass = $model::class;

        if (! method_exists($modelClass, 'factory')) {
            return $this->unavailable("{$modelClass} must use Laravel's HasFactory trait or define a public factory() method.");
        }

        try {
            $factory = $modelClass::factory();

            if (! $factory instanceof Factory) {
                return $this->unavailable("The factory() method on {$modelClass} did not return a Laravel factory.");
            }

            foreach ((array) ($settings['factory_states'] ?? []) as $state) {
                if (! is_string($state) || ! method_exists($factory, $state)) {
                    return $this->unavailable("Factory state '{$state}' does not exist on the factory for {$modelClass}.");
                }

                $factory = $factory->{$state}();

                if (! $factory instanceof Factory) {
                    return $this->unavailable("Factory state '{$state}' for {$modelClass} did not return a Laravel factory.");
                }
            }

            // Read the factory's merged definition and state overrides without
            // expanding nested factories. Factory::raw() expands relationships,
            // which can persist related models as a side effect.
            $rawAttributes = new ReflectionMethod($factory, 'getRawAttributes');
            $definition = $rawAttributes->invoke($factory, null);

            if (! is_array($definition)) {
                return $this->unavailable("The factory definition for {$modelClass} must return an array.");
            }

            $columns = $this->columns($model);
            $databaseAllowedValues = $this->databaseConstraints->allowedValues($model);
            $factoryMethodAllowedValues = $this->factoryAllowedValues->allowedValues($factory);
            $modelFieldEnumValues = $this->modelFieldEnums->allowedValues($model, array_keys($columns));
            $excluded = array_fill_keys(array_map('strval', (array) ($settings['exclude'] ?? [])), true);
            $fixed = array_fill_keys(array_map('strval', array_keys((array) ($settings['fixed'] ?? []))), true);
            $instructions = is_array($settings['field_instructions'] ?? null)
                ? $settings['field_instructions']
                : [];
            $fieldConstraints = method_exists($factory, 'demoDataFieldConstraints') ? $factory->demoDataFieldConstraints() : [];
            if (! is_array($fieldConstraints)) {
                throw new InvalidArgumentException("The demo-data field constraints for {$modelClass} must be an array.");
            }
            foreach ($fieldConstraints as $field => $constraint) {
                if (! is_string($field) || ! isset($columns[$field]) || ! is_array($constraint)) {
                    throw new InvalidArgumentException("The demo-data field constraint for {$modelClass} contains an unknown field or invalid definition.");
                }
                if (isset($constraint['generated']) && ! is_bool($constraint['generated'])) {
                    throw new InvalidArgumentException("The generated constraint for {$modelClass}.{$field} must be a boolean.");
                }
                if (array_key_exists('allowed_values', $constraint)
                    && (! is_array($constraint['allowed_values']) || $constraint['allowed_values'] === [] || ! array_is_list($constraint['allowed_values']))) {
                    throw new InvalidArgumentException("The allowed_values constraint for {$modelClass}.{$field} must be a non-empty list.");
                }
                foreach ($constraint['allowed_values'] ?? [] as $allowedValue) {
                    if (! is_scalar($allowedValue)) {
                        throw new InvalidArgumentException("The allowed_values constraint for {$modelClass}.{$field} must contain only scalar values.");
                    }
                }
            }

            $casts = $model->getCasts();
            $fieldRules = [];

            foreach ($columns as $name => $column) {
                $sample = $definition[$name] ?? null;
                $type = $this->generationType((string) ($column['type_name'] ?? $column['type'] ?? ''))
                    ?? $this->typeFromSample($sample);
                $constraint = $fieldConstraints[$name] ?? [];
                $allowedSources = array_values(array_filter([
                    $this->backedEnumValues($casts[$name] ?? null),
                    $modelFieldEnumValues[$name] ?? null,
                    $databaseAllowedValues[$name] ?? null,
                    $factoryMethodAllowedValues[$name] ?? null,
                    $constraint['allowed_values'] ?? null,
                ], static fn (mixed $values): bool => is_array($values)));

                $allowedValues = null;

                foreach ($allowedSources as $sourceValues) {
                    $allowedValues = $allowedValues === null
                        ? $this->uniqueStrict($sourceValues)
                        : array_values(array_filter(
                            $allowedValues,
                            static fn (string|int|float|bool $value): bool => in_array($value, $sourceValues, true),
                        ));

                    if ($allowedValues === []) {
                        throw new InvalidArgumentException(
                            "The database, model enum, and Factory constraints for {$modelClass}.{$name} do not share an allowed value.",
                        );
                    }
                }

                if ($allowedValues !== null && $type !== null) {
                    foreach ($allowedValues as $allowedValue) {
                        $matchesType = match ($type) {
                            'string', 'date', 'date-time' => is_string($allowedValue),
                            'integer' => is_int($allowedValue),
                            'number' => is_int($allowedValue) || is_float($allowedValue),
                            'boolean' => is_bool($allowedValue),
                            default => false,
                        };

                        if (! $matchesType) {
                            throw new InvalidArgumentException("An allowed value for {$modelClass}.{$name} does not match the discovered {$type} field type.");
                        }
                    }
                }

                $maximumLength = $type === 'string' ? $this->maximumStringLength($column) : null;

                if ($maximumLength !== null && $allowedValues !== null) {
                    foreach ($allowedValues as $allowedValue) {
                        if (is_string($allowedValue) && mb_strlen($allowedValue) > $maximumLength) {
                            throw new InvalidArgumentException(
                                "An allowed value for {$modelClass}.{$name} exceeds the database column length of {$maximumLength}.",
                            );
                        }
                    }
                }

                $fieldRules[$name] = [
                    'type' => $type,
                    ...($allowedValues !== null ? ['allowed_values' => $allowedValues] : []),
                    ...($maximumLength !== null ? ['max_length' => $maximumLength] : []),
                ];
            }

            // Validate literal factory defaults against every discovered database
            // and application restriction. Excluding a field from AI generation
            // does not make an invalid Factory default safe to persist.
            foreach ($definition as $name => $sample) {
                $rules = is_string($name) ? ($fieldRules[$name] ?? null) : null;

                if (! is_array($rules)) {
                    continue;
                }

                $sampleValue = $sample instanceof BackedEnum ? $sample->value : $sample;

                if (! is_scalar($sampleValue)) {
                    continue;
                }

                $allowedValues = $rules['allowed_values'] ?? null;
                if (is_array($allowedValues) && ! in_array($sampleValue, $allowedValues, true)) {
                    throw new InvalidArgumentException(
                        "Factory default for {$modelClass}.{$name} is outside the discovered database, model enum, or Factory values.",
                    );
                }

                $maximumLength = $rules['max_length'] ?? null;
                if (is_string($sampleValue) && is_int($maximumLength) && mb_strlen($sampleValue) > $maximumLength) {
                    throw new InvalidArgumentException(
                        "Factory default for {$modelClass}.{$name} exceeds the database maximum length of {$maximumLength} characters.",
                    );
                }
            }

            $attributes = [];
            $skipped = [];

            foreach ($definition as $name => $sample) {
                if (! is_string($name) || ! isset($columns[$name])) {
                    continue;
                }

                $constraint = $fieldConstraints[$name] ?? [];
                if (($constraint['generated'] ?? true) === false) {
                    $skipped[$name] = 'marked as an application-calculated field by its factory';
                    continue;
                }
                $reason = $this->excludedReason($name, $modelClass);

                if ($reason !== null) {
                    $skipped[$name] = $reason;
                    continue;
                }

                if (isset($excluded[$name])) {
                    $skipped[$name] = 'explicitly excluded by the profile';
                    continue;
                }

                if (isset($fixed[$name])) {
                    $skipped[$name] = 'provided as a fixed profile value';
                    continue;
                }

                // Relations, nested factories, closures, arrays, and objects are
                // factory-managed values, not scalar content for Gemini to invent.
                if ($sample !== null
                    && ! is_scalar($sample)
                    && ! ($sample instanceof DateTimeInterface)
                    && ! ($sample instanceof BackedEnum)) {
                    $skipped[$name] = 'non-scalar factory value; left to Laravel';
                    continue;
                }

                $column = $columns[$name];
                $type = $fieldRules[$name]['type'] ?? null;

                if ($type === null) {
                    $skipped[$name] = 'unsupported database or factory value type';
                    continue;
                }

                $allowedValues = $fieldRules[$name]['allowed_values'] ?? null;
                $maximumLength = $fieldRules[$name]['max_length'] ?? null;
                $attributes[$name] = [
                    'type' => $type,
                    'database_type' => (string) ($column['type_name'] ?? $column['type'] ?? 'unknown'),
                    'factory_value_type' => get_debug_type($sample),
                    'model_cast' => isset($casts[$name]) ? (string) $casts[$name] : null,
                    'column_comment' => isset($column['comment']) && is_string($column['comment'])
                        ? trim($column['comment'])
                        : '',
                    'nullable' => (bool) ($column['nullable'] ?? false),
                    'has_default' => array_key_exists('default', $column) && $column['default'] !== null,
                    'description' => is_string($instructions[$name] ?? null) ? trim($instructions[$name]) : '',
                    ...($allowedValues !== null ? ['allowed_values' => $allowedValues] : []),
                    ...($maximumLength !== null ? ['max_length' => $maximumLength] : []),
                ];
            }

            $payloadSchema = [];
            $workflowClass = null;

            $hasPayloadSchema = method_exists($factory, 'demoDataPayloadSchema');
            $hasWorkflowDeclaration = method_exists($factory, 'demoDataWorkflow');

            if ($hasPayloadSchema || $hasWorkflowDeclaration) {
                if (! $hasPayloadSchema || ! $hasWorkflowDeclaration) {
                    $factoryClass = $factory::class;
                    throw new InvalidArgumentException(
                        "The factory {$factoryClass} must expose both demoDataPayloadSchema() and demoDataWorkflow().",
                    );
                }

                $payloadSchema = $factory->demoDataPayloadSchema();
                $workflowClass = $factory->demoDataWorkflow();

                if (! is_array($payloadSchema)) {
                    throw new InvalidArgumentException("The demo-data payload schema for {$modelClass} must be an array.");
                }

                if (! DemoDataWorkflowInspector::supports($workflowClass)) {
                    $factoryClass = $factory::class;
                    throw new InvalidArgumentException(
                        "The demo-data workflow declared by {$factoryClass} must expose public persist(array, context) and cleanup(context) methods or implement the package workflow contract.",
                    );
                }
            }

            return [
                'available' => true,
                'factory_class' => $factory::class,
                'attributes' => $attributes,
                'field_constraints' => $fieldRules,
                'payload_schema' => $payloadSchema,
                'workflow_class' => $workflowClass,
                'skipped_attributes' => $skipped,
                'error' => null,
            ];
        } catch (Throwable $exception) {
            return $this->unavailable(
                "Could not inspect the factory definition for {$modelClass}: {$exception->getMessage()}",
            );
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columns(Model $model): array
    {
        $schema = $model->getConnection()->getSchemaBuilder();
        $table = $model->getTable();

        if (! $schema->hasTable($table)) {
            $modelClass = $model::class;
            throw new InvalidArgumentException("Table '{$table}' for {$modelClass} does not exist.");
        }

        $rawColumns = method_exists($schema, 'getColumns')
            ? $schema->getColumns($table)
            : array_map(
                static fn (string $name): array => [
                    'name' => $name,
                    'type' => $schema->getColumnType($table, $name),
                ],
                $schema->getColumnListing($table),
            );

        $columns = [];

        foreach ($rawColumns as $column) {
            $name = (string) ($column['name'] ?? '');

            if ($name !== '') {
                $columns[$name] = $column;
            }
        }

        return $columns;
    }

    /**
     * Resolve finite maximum lengths for character columns from Laravel's
     * schema metadata or a conventional SQL character type declaration.
     *
     * @param array<string, mixed> $column
     */
    private function maximumStringLength(array $column): ?int
    {
        foreach (['length', 'character_maximum_length', 'max_length'] as $key) {
            $length = $column[$key] ?? null;

            if (is_numeric($length) && (int) $length > 0) {
                return (int) $length;
            }
        }

        foreach (['type', 'type_name', 'data_type'] as $key) {
            $type = $column[$key] ?? null;

            if (is_string($type)
                && preg_match('/(?:n?varchar|n?char|character varying|character)\\s*\\(\\s*(\\d+)\\s*\\)/i', $type, $match) === 1) {
                return max(1, (int) $match[1]);
            }
        }

        return null;
    }

    /**
     * @param array<int, string|int|float|bool> $values
     * @return array<int, string|int|float|bool>
     */
    private function uniqueStrict(array $values): array
    {
        $unique = [];

        foreach ($values as $value) {
            if (! in_array($value, $unique, true)) {
                $unique[] = $value;
            }
        }

        return $unique;
    }

    /**
     * @return array<int, string|int>|null
     */
    private function backedEnumValues(mixed $cast): ?array
    {
        if (! is_string($cast) || ! enum_exists($cast) || ! is_subclass_of($cast, BackedEnum::class)) {
            return null;
        }

        return array_map(static fn (BackedEnum $case): string|int => $case->value, $cast::cases());
    }

    private function generationType(string $databaseType): ?string
    {
        $type = strtolower($databaseType);

        return match (true) {
            preg_match('/bool|tinyint\\s*\\(\\s*1\\s*\\)/', $type) === 1 => 'boolean',
            preg_match('/(tinyint|smallint|mediumint|bigint|integer|int|serial)/', $type) === 1 => 'integer',
            preg_match('/(decimal|numeric|float|double|real|money)/', $type) === 1 => 'number',
            preg_match('/(^|[^a-z])date([^a-z]|$)/', $type) === 1 => 'date',
            preg_match('/(datetime|timestamp)/', $type) === 1 => 'date-time',
            preg_match('/(char|varchar|text|string|uuid|enum)/', $type) === 1 => 'string',
            default => null,
        };
    }

    private function typeFromSample(mixed $sample): ?string
    {
        if ($sample instanceof BackedEnum) {
            return is_int($sample->value) ? 'integer' : 'string';
        }

        return match (true) {
            is_bool($sample) => 'boolean',
            is_int($sample) => 'integer',
            is_float($sample) => 'number',
            is_string($sample) => 'string',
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

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $message): array
    {
        return [
            'available' => false,
            'factory_class' => null,
            'attributes' => [],
            'field_constraints' => [],
            'payload_schema' => [],
            'workflow_class' => null,
            'skipped_attributes' => [],
            'error' => $message,
        ];
    }
}
