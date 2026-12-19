<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Aguiar\LaravelAiDemoData\Contracts\DemoDataWorkflow;
use Aguiar\LaravelAiDemoData\Contracts\ProvidesDemoDataPayload;
use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class DemoOrder extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_orders';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoOrderFactory::new();
    }
}

class DemoOrderItem extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_order_items';
    public $timestamps = false;
    protected $guarded = [];
}

class DemoWorkflowCategory extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_workflow_categories';
    public $timestamps = false;
    protected $guarded = [];
}

class DemoOrderFactory extends Factory implements ProvidesDemoDataPayload
{
    protected $model = DemoOrder::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('ORD-####'),
        ];
    }

    public function demoDataPayloadSchema(): array
    {
        return [
            'line_items' => [
                'type' => 'array',
                'description' => 'The order lines that must be created by the application workflow.',
                'min_items' => 1,
                'max_items' => 5,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'sku' => [
                            'type' => 'string',
                            'description' => 'A fictitious product SKU.',
                        ],
                        'quantity' => [
                            'type' => 'integer',
                            'description' => 'A positive quantity.',
                        ],
                        'unit_price' => [
                            'type' => 'number',
                            'description' => 'A fictitious unit price in BRL.',
                        ],
                    ],
                    'required' => ['sku', 'quantity', 'unit_price'],
                ],
            ],
        ];
    }

    public function demoDataWorkflow(): string
    {
        return DemoOrderWorkflow::class;
    }
}

class DemoOrderWorkflow implements DemoDataWorkflow
{
    public function persist(array $payload, DemoDataRunContext $context): void
    {
        $order = DemoOrder::factory()
            ->connection($context->connectionName())
            ->create([
                'reference' => $payload['reference'],
            ]);

        foreach ($payload['line_items'] as $line) {
            DemoOrderItem::query()->create([
                'order_id' => $order->getKey(),
                'sku' => $line['sku'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
            ]);
        }

        $category = DemoWorkflowCategory::query()->first();
        if ($category) {
            if ($context->recalled('category_snapshot') === null) {
                $context->remember('category_snapshot', [
                    'id' => $category->getKey(),
                    'name' => $category->name,
                ]);
            }

            $category->forceFill(['name' => 'Temporarily updated by demo workflow'])->save();
        }
    }

    public function cleanup(DemoDataRunContext $context): void
    {
        $snapshot = $context->recalled('category_snapshot');

        if (! is_array($snapshot) || ! isset($snapshot['id'], $snapshot['name'])) {
            return;
        }

        DemoWorkflowCategory::query()
            ->whereKey($snapshot['id'])
            ->update(['name' => $snapshot['name']]);
    }
}
