<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Providers\Faker;

use Aguiar\LaravelAiDemoData\Contracts\AiProvider;
use Aguiar\LaravelAiDemoData\Data\ProviderResponse;
use Faker\Factory as FakerFactory;
use Faker\Generator;
use InvalidArgumentException;

class FakerProvider implements AiProvider
{
    /**
     * Generate schema-shaped data without making an external API request.
     *
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $options
     */
    public function generateStructured(string $prompt, array $schema, array $options = []): ProviderResponse
    {
        $recordSchema = $schema['properties']['records'] ?? null;
        $properties = $recordSchema['items']['properties'] ?? null;

        if (! is_array($properties)) {
            throw new InvalidArgumentException('Faker provider requires a records array with object properties in the response schema.');
        }

        $count = (int) ($options['record_count'] ?? $recordSchema['maxItems'] ?? $recordSchema['minItems'] ?? 1);
        if ($count < 1 || $count > 1000) {
            throw new InvalidArgumentException('Faker record_count must be between 1 and 1000.');
        }

        $locale = (string) ($options['locale'] ?? config('demo-data.faker.locale', 'pt_BR'));
        $faker = FakerFactory::create($locale);

        $seed = $options['seed'] ?? config('demo-data.faker.seed');
        if ($seed !== null && $seed !== '') {
            $faker->seed((int) $seed);
        }

        $definitions = is_array($options['field_definitions'] ?? null)
            ? $options['field_definitions']
            : [];

        $records = [];

        for ($index = 0; $index < $count; $index++) {
            $record = [];

            foreach ($properties as $field => $fieldSchema) {
                $definition = is_array($definitions[$field] ?? null) ? $definitions[$field] : [];
                $record[$field] = $this->makeValue($faker, (string) $field, $fieldSchema, $definition);
            }

            $records[] = $record;
        }

        return new ProviderResponse(
            data: ['records' => $records],
            model: 'faker',
            usage: [],
        );
    }

    /**
     * @param array<string, mixed> $fieldSchema
     * @param array<string, mixed> $definition
     */
    private function makeValue(Generator $faker, string $field, array $fieldSchema, array $definition): mixed
    {
        $allowedValues = $definition['enum'] ?? $definition['allowed_values'] ?? $fieldSchema['enum'] ?? [];
        if (is_array($allowedValues) && $allowedValues !== []) {
            return $faker->randomElement($allowedValues);
        }

        $type = strtoupper((string) ($fieldSchema['type'] ?? 'STRING'));
        $fakerType = strtolower((string) ($definition['faker'] ?? ''));
        $minimum = $definition['minimum'] ?? $definition['min'] ?? $fieldSchema['minimum'] ?? 0;
        $maximum = $definition['maximum'] ?? $definition['max'] ?? $fieldSchema['maximum'] ?? 1000;

        $value = match ($fakerType) {
            'product_name' => $faker->words(3, true),
            'company' => $faker->company(),
            'person' => $faker->name(),
            'sentence' => $faker->sentence(6),
            'word' => $faker->word(),
            'uuid' => $faker->uuid(),
            'sku' => strtoupper($faker->bothify('???-#####')),
            default => match ($type) {
                'INTEGER' => $faker->numberBetween((int) $minimum, (int) $maximum),
                'NUMBER' => $faker->randomFloat(2, (float) $minimum, (float) $maximum),
                'BOOLEAN' => $faker->boolean(),
                'DATE' => $faker->date('Y-m-d'),
                'DATE-TIME' => $faker->dateTime()->format(DATE_ATOM),
                default => $this->makeString($faker, $field, $definition),
            },
        };

        if (is_string($value)) {
            $maximumLength = $definition['max_length'] ?? null;
            if (is_int($maximumLength) && $maximumLength > 0 && mb_strlen($value) > $maximumLength) {
                $value = mb_substr($value, 0, $maximumLength);
            }

            $minimumLength = $definition['min_length'] ?? null;
            if (is_int($minimumLength) && $minimumLength > mb_strlen($value)) {
                $value = str_pad($value, $minimumLength, 'x');
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function makeString(Generator $faker, string $field, array $definition): string
    {
        $field = strtolower($field);

        $value = match (true) {
            in_array($field, ['name', 'title', 'label'], true) => $faker->words(2, true),
            in_array($field, ['description', 'notes', 'details'], true) => $faker->text(180),
            in_array($field, ['brand', 'company', 'supplier_name'], true) => $faker->company(),
            in_array($field, ['email', 'contact_email'], true) => $faker->safeEmail(),
            in_array($field, ['phone', 'mobile', 'telephone'], true) => $faker->phoneNumber(),
            in_array($field, ['sku', 'code', 'barcode'], true) => strtoupper($faker->bothify('???-#####')),
            default => $faker->words(2, true),
        };

        $maximumLength = $definition['max_length'] ?? null;

        return is_int($maximumLength) && $maximumLength > 0
            ? mb_substr($value, 0, $maximumLength)
            : $value;
    }
}
