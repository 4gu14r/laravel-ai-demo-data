<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Providers\AiProviderResolver;
use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use JsonException;
use Throwable;

class DataGenerationService
{
    public function __construct(
        private readonly AiProviderResolver $providers,
        private readonly ProfileManager $profiles,
        private readonly FactoryDefinitionInspector $factories,
    ) {}

    /**
     * Generate preview attributes from the model's Laravel factory definition.
     * This method never writes to the database.
     *
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $options
     * @return array<int, array<string, mixed>>
     */
    public function generate(array $profile, string $modelClass, array $options = []): array
    {
        $this->profiles->validate($profile);

        $settings = $profile['models'][$modelClass] ?? null;
        if (! is_array($settings)) {
            throw new InvalidArgumentException("Model {$modelClass} is not configured in this demo-data profile.");
        }

        $count = (int) ($settings['count'] ?? 0);
        if ($count === 0) {
            return [];
        }

        $fixed = $settings['fixed'] ?? [];
        if (! is_array($fixed)) {
            throw new InvalidArgumentException("The fixed settings for {$modelClass} must be an array.");
        }

        $factory = $this->factories->inspect($modelClass, $settings);
        if (! $factory['available']) {
            throw new InvalidArgumentException((string) ($factory['error'] ?? "A Laravel factory is required for {$modelClass}."));
        }

        $fields = $factory['attributes'];
        if ($fields === []) {
            if ($fixed !== []) {
                return array_fill(0, $count, $fixed);
            }

            throw new InvalidArgumentException(
                "No eligible scalar attributes were found in the Laravel factory for {$modelClass}. "
                ."Add the fields you want Gemini to generate to the factory definition(), or provide fixed values in the profile.",
            );
        }

        $batchSize = max(1, min(100, (int) config('demo-data.generation.batch_size', 10)));
        $providerName = 'gemini';
        $provider = $this->providers->resolve();
        $generated = [];
        $offset = 0;
        $batchIndex = 0;

        while ($offset < $count) {
            $currentBatchSize = min($batchSize, $count - $offset);
            $schema = $this->buildSchema($fields, $currentBatchSize);
            $prompt = $this->buildPrompt(
                $profile,
                $modelClass,
                $settings,
                $fields,
                $factory,
                $currentBatchSize,
                $batchIndex,
            );

            $providerOptions = array_merge($options, [
                'record_count' => $currentBatchSize,
                'factory_class' => $factory['factory_class'],
            ]);
            unset($providerOptions['force'], $providerOptions['new_run'], $providerOptions['dry_run'], $providerOptions['only']);

            $data = $this->getPayload(
                $providerName,
                $modelClass,
                $prompt,
                $schema,
                $providerOptions,
                fn () => $provider->generateStructured($prompt, $schema, $providerOptions)->data,
            );

            $records = $this->validatePayload($data, $fields, $currentBatchSize);

            foreach ($records as $record) {
                $generated[] = array_merge($record, $fixed);
            }

            $offset += $currentBatchSize;
            $batchIndex++;
        }

        return $generated;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function buildSchema(array $fields, int $count): array
    {
        $properties = [];
        $required = [];

        foreach ($fields as $name => $definition) {
            $type = match ($definition['type']) {
                'string', 'date', 'date-time' => 'STRING',
                'integer' => 'INTEGER',
                'number' => 'NUMBER',
                'boolean' => 'BOOLEAN',
                default => throw new InvalidArgumentException("Unsupported generation type for factory attribute {$name}."),
            };

            $description = (string) ($definition['description'] ?? '');
            if ($description === '') {
                $description = "Infer the business meaning of {$name} from its model and factory context. Generate a realistic fictitious value.";
            }

            $property = [
                'type' => $type,
                'description' => $description,
            ];

            if ($definition['type'] === 'date') {
                $property['format'] = 'date';
            } elseif ($definition['type'] === 'date-time') {
                $property['format'] = 'date-time';
            }

            $properties[$name] = $property;
            $required[] = $name;
        }

        return [
            'type' => 'OBJECT',
            'properties' => [
                'records' => [
                    'type' => 'ARRAY',
                    'minItems' => $count,
                    'maxItems' => $count,
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => $properties,
                        'required' => $required,
                    ],
                ],
            ],
            'required' => ['records'],
        ];
    }

    /**
     * @param array<string, mixed> $profile
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $factory
     */
    private function buildPrompt(
        array $profile,
        string $modelClass,
        array $settings,
        array $fields,
        array $factory,
        int $count,
        int $batchIndex,
    ): string {
        $instructions = [];

        foreach ($fields as $name => $definition) {
            $details = [
                "type: {$definition['type']}",
                "database type: {$definition['database_type']}",
                "factory default PHP type: {$definition['factory_value_type']}",
                'nullable: '.((bool) ($definition['nullable'] ?? false) ? 'yes' : 'no'),
                'has database default: '.((bool) ($definition['has_default'] ?? false) ? 'yes' : 'no'),
            ];

            if (is_string($definition['model_cast'] ?? null) && $definition['model_cast'] !== '') {
                $details[] = "Eloquent cast: {$definition['model_cast']}";
            }

            if (is_string($definition['column_comment'] ?? null) && $definition['column_comment'] !== '') {
                $details[] = "database column comment: {$definition['column_comment']}";
            }

            $description = (string) ($definition['description'] ?? '');
            $instructions[] = "- {$name} (".implode('; ', $details).')'
                .($description !== '' ? ": {$description}" : ': infer its business meaning from the attribute name and model context.');
        }

        $model = new $modelClass();
        $context = trim((string) ($settings['context'] ?? $profile['context'] ?? ''));
        $modelName = class_basename($modelClass);
        $table = $model->getTable();
        $factoryClass = (string) ($factory['factory_class'] ?? 'unknown');

        return "Generate exactly {$count} realistic, coherent, fictitious demo records for the Laravel Eloquent model {$modelClass}. This is batch ".($batchIndex + 1).".\n"
            ."The database table is {$table}. The Laravel factory used by the application is {$factoryClass}.\n"
            ."Interpret the meaning of every listed factory attribute using its name, database type, PHP default type, model name, and project context. You are responsible for deciding what kind of business value belongs in each field; do not return generic placeholder text.\n"
            ."Generate values that are plausible for the same application domain and internally consistent across the records. Use Brazilian Portuguese content when the context indicates a Brazilian application.\n"
            ."Return only JSON and follow the response schema exactly. Do not include keys outside the schema.\n"
            ."All generated content must be fictitious. Never use real people's personal data, real credentials, real payment data, or real account identifiers.\n"
            ."Do not generate primary keys, foreign keys, relationship IDs, credentials, contact details, or framework-managed timestamps; those are managed by the application and are not included in the schema.\n"
            ."Fixed profile values are added after generation and must not be invented or altered.\n"
            .($context !== '' ? "Project context: {$context}\n" : '')
            ."Model attributes inferred from its Laravel factory definition:\n".implode("\n", $instructions);
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $options
     * @param callable(): array<string, mixed> $callback
     * @return array<string, mixed>
     */
    private function getPayload(
        string $providerName,
        string $modelClass,
        string $prompt,
        array $schema,
        array $options,
        callable $callback,
    ): array {
        if (! (bool) config('demo-data.generation.cache', true) || (bool) ($options['refresh_ai'] ?? false)) {
            return $callback();
        }

        try {
            $keyData = json_encode([
                'provider' => $providerName,
                'model' => config('demo-data.gemini.model'),
                'class' => $modelClass,
                'prompt' => $prompt,
                'schema' => $schema,
                'options' => $options,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Could not build a cache key for generated demo data.', 0, $exception);
        }

        $prefix = (string) config('demo-data.generation.cache_prefix', 'laravel-ai-demo-data');
        $key = $prefix.':'.hash('sha256', $keyData);
        $store = (string) (config('demo-data.generation.cache_store') ?: 'file');
        $ttl = max(1, (int) config('demo-data.generation.cache_ttl', 86400));

        return Cache::store($store)->remember($key, now()->addSeconds($ttl), $callback);
    }

    /**
     * @param mixed $data
     * @param array<string, mixed> $fields
     * @return array<int, array<string, mixed>>
     */
    private function validatePayload(mixed $data, array $fields, int $expectedCount): array
    {
        if (! is_array($data) || ! isset($data['records']) || ! is_array($data['records'])) {
            throw new InvalidArgumentException('Generated data must contain a records array.');
        }

        if (count($data['records']) !== $expectedCount) {
            throw new InvalidArgumentException("The provider returned ".count($data['records'])." records; {$expectedCount} were requested.");
        }

        $validated = [];

        foreach ($data['records'] as $index => $record) {
            if (! is_array($record)) {
                throw new InvalidArgumentException("Generated record {$index} must be a JSON object.");
            }

            $unknown = array_diff(array_keys($record), array_keys($fields));
            if ($unknown !== []) {
                throw new InvalidArgumentException("Generated record {$index} contains unknown fields: ".implode(', ', $unknown));
            }

            foreach ($fields as $name => $definition) {
                if (! array_key_exists($name, $record)) {
                    throw new InvalidArgumentException("Generated record {$index} is missing required field '{$name}'.");
                }

                $this->validateFieldValue($name, $record[$name], $definition, $index);
            }

            $validated[] = $record;
        }

        return $validated;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function validateFieldValue(string $name, mixed $value, array $definition, int $recordIndex): void
    {
        $type = $definition['type'];

        $valid = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => (is_int($value) || is_float($value)) && is_finite((float) $value),
            'boolean' => is_bool($value),
            'date' => $this->isValidDate($value),
            'date-time' => $this->isValidDateTime($value),
            default => false,
        };

        if (! $valid) {
            throw new InvalidArgumentException("Generated record {$recordIndex} has an invalid {$type} value for '{$name}'.");
        }
    }

    private function isValidDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function isValidDateTime(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        try {
            new DateTimeImmutable($value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
