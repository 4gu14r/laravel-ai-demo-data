<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrder;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrderLine;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateProduct;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class AggregatePayloadGenerationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        class_exists(AggregateProduct::class);
        class_exists(AggregateOrder::class);
        class_exists(AggregateOrderLine::class);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');

        $schema = Schema::connection('sqlite');

        $schema->create('aggregate_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('sale_price', 10, 2);
        });

        $schema->create('aggregate_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->decimal('subtotal', 10, 2)->default(0);
        });

        $schema->create('aggregate_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('aggregate_orders');
            $table->foreignId('product_id')->constrained('aggregate_products');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 10, 2);
        });

        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.batch_size', 10);
        config()->set('demo-data.generation.max_retries', 0);
    }

    public function test_it_generates_aggregate_items_with_real_catalog_references_and_derives_the_parent_total(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [[
                    'reference' => 'ORDER-1001',
                    'lines' => [[
                        'quantity' => 2,
                        'unit_price' => 29.50,
                        'product_reference' => 'Cordless Drill',
                    ]],
                ]];

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $profile = $this->profile();
        $products = app(DataGenerationService::class)->generate($profile, AggregateProduct::class);

        $orders = app(DataGenerationService::class)->generate(
            $profile,
            AggregateOrder::class,
            [
                'aggregate_references' => [
                    'lines' => [
                        'product' => [
                            'records' => $products,
                        ],
                    ],
                ],
            ],
        );

        $this->assertSame('Cordless Drill', $products[0]['name']);
        $this->assertSame('Cordless Drill', $orders[0]['lines'][0]['product_reference']);
        $this->assertSame(59.0, $orders[0]['subtotal']);
        $this->assertSame(2, $orders[0]['lines'][0]['quantity']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            $lineProperties = $properties['lines']['items']['properties'] ?? [];

            return ! array_key_exists('subtotal', $properties)
                && ($lineProperties['product_reference']['enum'] ?? null) === ['Cordless Drill']
                && array_key_exists('quantity', $lineProperties)
                && array_key_exists('unit_price', $lineProperties);
        });

        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_orders')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_order_lines')->count());
    }

    public function test_it_rejects_an_aggregate_item_that_references_a_nonexistent_catalog_record(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [[
                    'reference' => 'ORDER-1002',
                    'lines' => [[
                        'quantity' => 1,
                        'unit_price' => 30.00,
                        'product_reference' => 'Unknown Product',
                    ]],
                ]];

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $profile = $this->profile();
        $products = app(DataGenerationService::class)->generate($profile, AggregateProduct::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("outside the allowed values for 'lines[0].product_reference'");

        app(DataGenerationService::class)->generate(
            $profile,
            AggregateOrder::class,
            [
                'aggregate_references' => [
                    'lines' => [
                        'product' => [
                            'records' => $products,
                        ],
                    ],
                ],
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(): array
    {
        return [
            'name' => 'aggregate-test',
            'context' => 'A fictitious retail inventory application.',
            'workflow_analysis' => [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [
                    AggregateOrderLine::class => [
                        'parents' => [[
                            'model' => AggregateOrder::class,
                            'relationship' => 'lines',
                            'type' => 'has_many',
                            'foreign_key' => 'order_id',
                        ]],
                    ],
                ],
            ],
            'models' => [
                AggregateProduct::class => [
                    'enabled' => true,
                    'count' => 1,
                    'generation_mode' => 'direct',
                    'fixed' => [],
                    'exclude' => [],
                    'factory_states' => [],
                    'relationships' => [],
                    'discovered_relationships' => [],
                ],
                AggregateOrder::class => [
                    'enabled' => true,
                    'count' => 1,
                    'generation_mode' => 'direct',
                    'fixed' => [],
                    'exclude' => [],
                    'factory_states' => [],
                    'relationships' => [],
                    'discovered_relationships' => [[
                        'name' => 'lines',
                        'type' => 'has_many',
                        'related_model' => AggregateOrderLine::class,
                        'foreign_key' => 'order_id',
                        'local_key' => 'id',
                    ]],
                ],
                AggregateOrderLine::class => [
                    'enabled' => false,
                    'count' => 0,
                    'generation_mode' => 'aggregate_child',
                    'fixed' => [],
                    'exclude' => [],
                    'factory_states' => [],
                    'relationships' => [],
                    'discovered_relationships' => [
                        [
                            'name' => 'order',
                            'type' => 'belongs_to',
                            'related_model' => AggregateOrder::class,
                            'foreign_key' => 'order_id',
                            'local_key' => 'id',
                        ],
                        [
                            'name' => 'product',
                            'type' => 'belongs_to',
                            'related_model' => AggregateProduct::class,
                            'foreign_key' => 'product_id',
                            'local_key' => 'id',
                        ],
                    ],
                    'aggregate_parents' => [[
                        'model' => AggregateOrder::class,
                        'relationship' => 'lines',
                        'type' => 'has_many',
                        'foreign_key' => 'order_id',
                    ]],
                ],
            ],
        ];
    }
}
