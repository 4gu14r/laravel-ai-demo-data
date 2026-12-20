<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

enum ConventionDemoStatus: string
{
    case OPEN = 'open';
    case CLOSED = 'closed';
    case ARCHIVED = 'archived';
}

class ConventionDemoRecord extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_convention_records';
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = [
        'status' => ConventionDemoStatus::class,
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(ConventionDemoLine::class, 'record_id');
    }

    protected static function newFactory(): Factory
    {
        return ConventionDemoRecordFactory::new();
    }
}

class ConventionDemoLine extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_convention_lines';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return ConventionDemoLineFactory::new();
    }
}

class ConventionDemoLineFactory extends Factory
{
    protected $model = ConventionDemoLine::class;

    public function definition(): array
    {
        return [
            'record_id' => 1,
            'sku' => fake()->bothify('SKU-###'),
            'quantity' => fake()->numberBetween(1, 5),
        ];
    }
}

class ConventionDemoRecordFactory extends Factory
{
    protected $model = ConventionDemoRecord::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('CONV-####'),
            'status' => ConventionDemoStatus::OPEN->value,
            'subtotal' => '0.00',
        ];
    }

    public function demoDataFieldConstraints(): array
    {
        return [
            'status' => [
                'allowed_values' => [
                    ConventionDemoStatus::OPEN->value,
                    ConventionDemoStatus::CLOSED->value,
                ],
            ],
            'subtotal' => [
                'generated' => false,
            ],
        ];
    }

    public function demoDataPayloadSchema(): array
    {
        return [
            'lines' => [
                'type' => 'array',
                'min_items' => 1,
                'max_items' => 3,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'sku' => ['type' => 'string'],
                        'quantity' => ['type' => 'integer'],
                    ],
                    'required' => ['sku', 'quantity'],
                ],
            ],
        ];
    }

    public function demoDataWorkflow(): string
    {
        return ConventionDemoWorkflow::class;
    }
}

/**
 * Deliberately has no package interface/type imports: the package is optional
 * in production and this fixture exercises the duck-typed integration.
 */
class ConventionDemoWorkflow
{
    public function persist(array $payload, object $context): void
    {
        $record = ConventionDemoRecord::factory()
            ->connection($context->connectionName())
            ->create([
                'reference' => $payload['reference'],
                'status' => $payload['status'],
            ]);

        foreach ($payload['lines'] as $line) {
            ConventionDemoLine::query()->create([
                'record_id' => $record->getKey(),
                'sku' => $line['sku'],
                'quantity' => $line['quantity'],
            ]);
        }
    }

    public function cleanup(object $context): void
    {
        // Eloquent-created rows are tracked and removed by package cleanup.
    }
}


/**
 * Used to verify that convention discovery rejects incompatible workflow
 * signatures before a Gemini request can be made.
 */
class ConventionDemoInvalidWorkflow
{
    public function persist(array $payload, string $context): void {}

    public function cleanup(string $context): void {}
}
