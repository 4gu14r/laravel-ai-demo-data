<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Generation;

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
    ) {}

    /**
     * Generate preview attributes for a model. This method never writes to the database.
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

        $count = (int) $settings['count'];
        if ($count === 0) {
            return [];
        }

        $fields = $settings['fields'] ?? [];
        $fixed = $settings['fixed'] ?? [];

        if (! is_array($fields) || ! is_array($fixed)) {
            throw new InvalidArgumentException("The fields and fixed settings for {$modelClass} must be arrays.");
        }

        $overlap = array_intersect(array_keys($fields), array_keys($fixed));
        if ($overlap !== []) {
            throw new InvalidArgumentException(
                'A field cannot be both AI-generated and fixed: '.implode(', ', $overlap),
            );
        }

        if ($fields === []) {
            if ($fixed === []) {
                throw new InvalidArgumentException("No fields are enabled for {$modelClass}. Add fields to the profile before generating records.");
            }

            return array_fill(0, $count, $fixed);
        }

        $batchSize = max(1, min(100, (int) config('demo-data.generation.batch_size', 10)));
        $providerName = strtolower((string) ($options['provider'] ?? config('demo-data.provider', 'faker')));
        $provider = $this->providers->resolve($providerName);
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
                $currentBatchSize,
                $batchIndex,
            );

            $providerOptions = array_merge($options, [
                'record_count' => $currentBatchSize,
                'field_definitions' => $fields,
            ]);
            unset($providerOptions['force'], $providerOptions['new_run'], $providerOptions['dry_run'], $providerOptions['only']);

            if (array_key_exists('seed', $options) || config('demo-data.faker.seed') !== null) {
                $providerOptions['seed'] = (int) ($options['seed'] ?? config('demo-data.faker.seed')) + $offset;
            }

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
                default => throw new InvalidArgumentException("Unsupported generation type for field {$name}."),
            };

            $property = [
                'type' => $type,
                'description' => (string) ($definition['description'] ?? "Generate a realistic value for {$name}."),
            ];

            if (isset($definition['enum']) && is_array($definition['enum']) && $definition['enum'] !== []) {
                if ($type === 'STRING') {
                    $enum = array_values(array_filter($definition['enum'], static fn ($value): bool => is_string($value) && $value !== ''));
                    if ($enum !== []) {
                        $property['enum'] = $enum;
                    }
                }
            }

            foreach (['minimum', 'maximum'] as $constraint) {
                if (isset($definition[$constraint]) && in_array($type, ['INTEGER', 'NUMBER'], true)) {
                    $property[$constraint] = $definition[$constraint];
                }
            }

            if ($definition['type'] === 'date') {
                $property['format'] = 'date';
            } elseif ($definition['type'] === 'date-time') {
                $property['format'] = 'date-time';
            }

            $properties[$name] = $property;

            if (($definition['required'] ?? true) === true) {
                $required[] = $name;
            }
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
     */
    private function buildPrompt(
        array $profile,
        string $modelClass,
        array $settings,
        array $fields,
        int $count,
        int $batchIndex,
    ): string {
        $instructions = [];

        foreach ($fields as $name => $definition) {
            $description = (string) ($definition['description'] ?? "Generate a realistic value for {$name}.");
            $constraints = [];

            if (isset($definition['min_length'])) {
                $constraints[] = 'minimum length '.$definition['min_length'];
            }
            if (isset($definition['max_length'])) {
                $constraints[] = 'maximum length '.$definition['max_length'];
            }
            if (isset($definition['minimum'])) {
                $constraints[] = 'minimum '.$definition['minimum'];
            }
            if (isset($definition['maximum'])) {
                $constraints[] = 'maximum '.$definition['maximum'];
            }
            if (isset($definition['enum'])) {
                $constraints[] = 'allowed values: '.implode(', ', $definition['enum']);
            }

            $instructions[] = "- {$name} ({$definition['type']}): {$description}".($constraints !== [] ? ' Constraints: '.implode('; ', $constraints).'.' : '');
        }

        $context = (string) ($settings['context'] ?? $profile['context'] ?? '');
        $modelName = class_basename($modelClass);

        return "Generate exactly {$count} realistic but fictitious demo records for the Laravel model {$modelName}. This is batch ".($batchIndex + 1).".\n"
            ."Return only JSON and follow the response schema exactly. Do not include keys outside the schema.\n"
            ."Do not generate credentials, real personal data, identifiers, timestamps, or foreign keys. Those values are managed by the application.\n"
            ."Fixed application values are added after generation and must not be invented or altered.\n"
            .($context !== '' ? "Project context: {$context}\n" : '')
            ."Field instructions:\n".implode("\n", $instructions);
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
                'model' => $providerName === 'gemini' ? config('demo-data.gemini.model') : 'faker',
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
                    if (($definition['required'] ?? true) === true) {
                        throw new InvalidArgumentException("Generated record {$index} is missing required field '{$name}'.");
                    }

                    continue;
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

        if (is_string($value)) {
            $length = mb_strlen($value);
            if (isset($definition['min_length']) && $length < (int) $definition['min_length']) {
                throw new InvalidArgumentException("Generated field '{$name}' is shorter than min_length.");
            }
            if (isset($definition['max_length']) && $length > (int) $definition['max_length']) {
                throw new InvalidArgumentException("Generated field '{$name}' exceeds max_length.");
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($definition['minimum']) && $value < $definition['minimum']) {
                throw new InvalidArgumentException("Generated field '{$name}' is below its minimum.");
            }
            if (isset($definition['maximum']) && $value > $definition['maximum']) {
                throw new InvalidArgumentException("Generated field '{$name}' exceeds its maximum.");
            }
        }

        $allowed = $definition['enum'] ?? $definition['allowed_values'] ?? null;
        if (is_array($allowed) && $allowed !== [] && ! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("Generated field '{$name}' is not one of its allowed values.");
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
