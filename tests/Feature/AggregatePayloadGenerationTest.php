<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\AggregatePayloadInspector;
use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Aguiar\LaravelAiDemoData\Exceptions\UnsafeCleanupException;
use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Models\DemoDataRunItem;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrder;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrderLineDirectionEnum;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrderType;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateOrderLine;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateProductComponent;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate\AggregateStock;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class AggregatePayloadGenerationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        class_exists(AggregateCategory::class);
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

        $schema->create('aggregate_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
        });

        $schema->create('aggregate_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->decimal('sale_price', 10, 2);
            $table->foreignId('category_id')->nullable()->constrained('aggregate_categories');
        });

        $schema->create('aggregate_product_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('aggregate_products');
            $table->foreignId('component_id')->constrained('aggregate_products');
            $table->unsignedInteger('quantity')->default(1);
            $table->unique(['product_id', 'component_id']);
        });

        $schema->create('aggregate_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->string('type');
            $table->decimal('subtotal', 10, 2)->default(0);
        });

        $schema->create('aggregate_stocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('aggregate_products');
            $table->integer('quantity')->default(0);
            $table->timestamps();
        });

        $schema->create('aggregate_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('aggregate_orders');
            $table->foreignId('product_id')->constrained('aggregate_products');
            $table->foreignId('parent_line_id')->nullable()->constrained('aggregate_order_lines');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 10, 2);
            $table->string('direction');
        });

        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);

        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.batch_size', 10);
        config()->set('demo-data.generation.max_retries', 0);
    }

    public function test_it_generates_and_persists_factoryless_aggregate_children_with_same_model_catalog_references(): void
    {
        $createdEvents = 0;
        Event::listen('eloquent.created: '.AggregateProductComponent::class, function () use (&$createdEvents): void {
            $createdEvents++;
        });

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            if (isset($properties['sale_price'])) {
                $records = [
                    ['name' => 'Combo Pack', 'sale_price' => 25.00],
                    ['name' => 'Cola 350ml', 'sale_price' => 5.00],
                ];
            } else {
                $records = [
                    [
                        '__demo_data_parent_reference' => 'Combo Pack',
                        'components' => [[
                            'quantity' => 4,
                            'component_reference' => 'Cola 350ml',
                        ]],
                    ],
                    [
                        '__demo_data_parent_reference' => 'Cola 350ml',
                        'components' => [[
                            'quantity' => 1,
                            'component_reference' => 'Combo Pack',
                        ]],
                    ],
                ];
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $profile = $this->profileWithFactorylessProductComponents();

        $plan = app(DataGenerationService::class)->generateProfile($profile);
        $products = $plan['payloads'][AggregateProduct::class];

        $this->assertCount(2, $products);
        $this->assertSame('Cola 350ml', $products[0]['components'][0]['component_reference']);
        $this->assertSame(4, $products[0]['components'][0]['quantity']);
        $this->assertSame('Combo Pack', $products[1]['components'][0]['component_reference']);
        $this->assertSame(1, $products[1]['components'][0]['quantity']);

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $componentProperties = $properties['components']['items']['properties'] ?? [];
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return isset($properties['__demo_data_parent_reference'])
                && ($componentProperties['component_reference']['enum'] ?? null) === ['Combo Pack', 'Cola 350ml']
                && isset($componentProperties['quantity'])
                && ! isset($componentProperties['product_id'])
                && ! isset($componentProperties['component_id'])
                && str_contains($prompt, 'SECOND-PHASE AGGREGATE-ONLY TASK')
                && str_contains($prompt, 'A parent must never be selected as its own component');
        });

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, AggregateProduct::query()->count());
        $this->assertSame(2, AggregateProductComponent::query()->count());
        $this->assertSame(2, $createdEvents);

        $comboId = AggregateProduct::query()->where('name', 'Combo Pack')->value('id');
        $colaId = AggregateProduct::query()->where('name', 'Cola 350ml')->value('id');

        $this->assertDatabaseHas('aggregate_product_components', [
            'product_id' => $comboId,
            'component_id' => $colaId,
            'quantity' => 4,
        ], 'sqlite');
        $this->assertDatabaseHas('aggregate_product_components', [
            'product_id' => $colaId,
            'component_id' => $comboId,
            'quantity' => 1,
        ], 'sqlite');

        $this->assertSame(
            2,
            $run->items()->where('model_class', AggregateProductComponent::class)->count(),
        );

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $run->fresh()->status);
        $this->assertSame(0, AggregateProduct::query()->count());
        $this->assertSame(0, AggregateProductComponent::query()->count());
    }

    public function test_it_generates_and_persists_children_only_when_a_discovered_belongs_to_condition_matches(): void
    {
        $profile = $this->profileWithConditionalFactorylessChildren();

        $fakeGemini = static function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            if (isset($properties['__demo_data_parent_reference'])) {
                $records = [
                    [
                        '__demo_data_parent_reference' => 'Assembly parent',
                        'components' => [[
                            'quantity' => 2,
                            'component_reference' => 'Regular item',
                        ]],
                    ],
                    [
                        '__demo_data_parent_reference' => 'Regular item',
                        'components' => [],
                    ],
                ];
            } elseif (isset($properties['sale_price'])) {
                $records = [
                    ['name' => 'Assembly parent', 'sale_price' => 20.00],
                    ['name' => 'Regular item', 'sale_price' => 5.00],
                ];
            } else {
                $records = [
                    ['name' => 'Assembly'],
                    ['name' => 'Standard'],
                ];
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        };

        Http::fake($fakeGemini);

        $plan = app(DataGenerationService::class)->generateProfile($profile);
        $products = $plan['payloads'][AggregateProduct::class];

        $this->assertCount(2, $products);
        $this->assertCount(1, $products[0]['components']);
        $this->assertSame('Regular item', $products[0]['components'][0]['component_reference']);
        $this->assertSame([], $products[1]['components']);

        Http::assertSentCount(3);
        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'SECOND-PHASE AGGREGATE-ONLY TASK')
                && str_contains($prompt, '"matches":true')
                && str_contains($prompt, '"matches":false');
        });

        Http::fake($fakeGemini);

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, AggregateCategory::query()->count());
        $this->assertSame(2, AggregateProduct::query()->count());
        $this->assertSame(1, AggregateProductComponent::query()->count());

        $assembly = AggregateProduct::query()->where('name', 'Assembly parent')->firstOrFail();
        $regular = AggregateProduct::query()->where('name', 'Regular item')->firstOrFail();

        $this->assertSame('Assembly', $assembly->category->name);
        $this->assertSame('Standard', $regular->category->name);
        $this->assertDatabaseHas('aggregate_product_components', [
            'product_id' => $assembly->getKey(),
            'component_id' => $regular->getKey(),
            'quantity' => 2,
        ], 'sqlite');
        $this->assertDatabaseMissing('aggregate_product_components', [
            'product_id' => $regular->getKey(),
        ], 'sqlite');
        $this->assertSame(1, $run->items()->where('model_class', AggregateProductComponent::class)->count());

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame(0, AggregateCategory::query()->count());
        $this->assertSame(0, AggregateProduct::query()->count());
        $this->assertSame(0, AggregateProductComponent::query()->count());
    }

    public function test_it_rejects_children_when_the_discovered_condition_does_not_match(): void
    {
        $profile = $this->profileWithConditionalFactorylessChildren();

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            if (isset($properties['__demo_data_parent_reference'])) {
                $records = [
                    [
                        '__demo_data_parent_reference' => 'Assembly parent',
                        'components' => [[
                            'quantity' => 1,
                            'component_reference' => 'Regular item',
                        ]],
                    ],
                    [
                        '__demo_data_parent_reference' => 'Regular item',
                        'components' => [[
                            'quantity' => 1,
                            'component_reference' => 'Assembly parent',
                        ]],
                    ],
                ];
            } elseif (isset($properties['sale_price'])) {
                $records = [
                    ['name' => 'Assembly parent', 'sale_price' => 20.00],
                    ['name' => 'Regular item', 'sale_price' => 5.00],
                ];
            } else {
                $records = [
                    ['name' => 'Assembly'],
                    ['name' => 'Standard'],
                ];
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('its discovered condition does not match');

        try {
            app(DataGenerationService::class)->generateProfile($profile);
        } finally {
            $this->assertSame(0, AggregateCategory::query()->count());
            $this->assertSame(0, AggregateProduct::query()->count());
            $this->assertSame(0, AggregateProductComponent::query()->count());
        }
    }

    public function test_it_rejects_required_self_referential_aggregate_child_relationships(): void
    {
        $schema = Schema::connection('sqlite');
        $schema->drop('aggregate_order_lines');
        $schema->create('aggregate_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('aggregate_orders');
            $table->foreignId('product_id')->constrained('aggregate_products');
            $table->foreignId('parent_line_id')->constrained('aggregate_order_lines');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 10, 2);
            $table->string('direction');
        });

        $profile = $this->profile();
        $parentFactory = app(FactoryDefinitionInspector::class)->inspect(
            AggregateOrder::class,
            $profile['models'][AggregateOrder::class],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('required self-referential relationship');

        app(AggregatePayloadInspector::class)->inspect(
            $profile,
            AggregateOrder::class,
            $parentFactory,
        );
    }

    public function test_it_generates_aggregate_items_with_real_catalog_references_and_derives_the_parent_total(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [
                    [
                        'reference' => 'ORDER-SALE',
                        'type' => 'SALE',
                        'lines' => [['quantity' => 3, 'unit_price' => 89.50, 'direction' => 'IN', 'product_reference' => 'Cordless Drill']],
                    ],
                    [
                        'reference' => 'ORDER-ADJUST-OUT',
                        'type' => 'ADJUSTMENT',
                        'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']],
                    ],
                    [
                        'reference' => 'ORDER-PURCHASE',
                        'type' => 'PURCHASE',
                        'lines' => [['quantity' => 5, 'unit_price' => 29.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']],
                    ],
                    [
                        'reference' => 'ORDER-ADJUST-IN',
                        'type' => 'ADJUSTMENT',
                        'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'IN', 'product_reference' => 'Cordless Drill']],
                    ],
                ];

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
        $plan = app(DataGenerationService::class)->generateProfile($profile);
        $products = $plan['payloads'][AggregateProduct::class];
        $orders = $plan['payloads'][AggregateOrder::class];

        $this->assertSame('Cordless Drill', $products[0]['name']);
        $this->assertSame('PURCHASE', $orders[0]['type']);
        $this->assertSame('ADJUSTMENT', $orders[1]['type']);
        $this->assertSame('SALE', $orders[2]['type']);
        $this->assertSame('ADJUSTMENT', $orders[3]['type']);
        $this->assertSame('Cordless Drill', $orders[0]['lines'][0]['product_reference']);
        $this->assertSame(147.5, $orders[0]['subtotal']);
        $this->assertSame(89.5, $orders[1]['subtotal']);
        $this->assertSame(268.5, $orders[2]['subtotal']);
        $this->assertSame(-89.5, $orders[3]['subtotal']);
        $this->assertSame(5, $orders[0]['lines'][0]['quantity']);
        $this->assertSame('IN', $orders[0]['lines'][0]['direction']);
        $this->assertSame('OUT', $orders[2]['lines'][0]['direction']);
        $this->assertSame('IN', $orders[1]['lines'][0]['direction']);
        $this->assertSame('OUT', $orders[3]['lines'][0]['direction']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            $lineProperties = $properties['lines']['items']['properties'] ?? [];
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return isset($properties['lines'])
                && ! array_key_exists('subtotal', $properties)
                && ! array_key_exists('parent_reference', $lineProperties)
                && ! array_key_exists('minItems', $properties['lines'])
                && ! array_key_exists('maxItems', $properties['lines'])
                && ! array_key_exists('minItems', $request['generationConfig']['responseSchema']['properties']['records'])
                && ! array_key_exists('maxItems', $request['generationConfig']['responseSchema']['properties']['records'])
                && ($lineProperties['product_reference']['enum'] ?? null) === ['Cordless Drill']
                && array_key_exists('quantity', $lineProperties)
                && array_key_exists('unit_price', $lineProperties)
                && str_contains($prompt, "parent enum field 'type'")
                && str_contains($prompt, "child direction 'IN'")
                && str_contains($prompt, "child direction 'OUT'");
        });

        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_orders')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('aggregate_order_lines')->count());
    }

    public function test_it_retries_catalog_generation_when_reference_values_are_empty_or_duplicated_across_batches(): void
    {
        config()->set('demo-data.generation.batch_size', 1);
        config()->set('demo-data.generation.aggregate_reference_retries', 2);

        $productNames = [
            'Cordless Drill',
            'Cordless Drill',
            '',
            'Impact Driver',
            'Cordless Drill',
            'Impact Driver',
        ];
        $productAttempts = 0;

        Http::fake(function (Request $request) use (&$productAttempts, $productNames) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            if (isset($properties['sale_price'])) {
                $name = $productNames[$productAttempts] ?? 'Unexpected Product';
                $productAttempts++;
                $records = [['name' => $name, 'sale_price' => 89.50]];
            } else {
                $records = [[
                    'reference' => 'ORDER-PURCHASE',
                    'type' => 'PURCHASE',
                    'lines' => [[
                        'quantity' => 1,
                        'unit_price' => 29.50,
                        'direction' => 'IN',
                        'product_reference' => 'Cordless Drill',
                    ]],
                ]];
            }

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
        $profile['models'][AggregateProduct::class]['count'] = 2;
        $profile['models'][AggregateOrder::class]['count'] = 1;

        $plan = app(DataGenerationService::class)->generateProfile($profile);

        $this->assertSame(6, $productAttempts);
        $this->assertSame(
            ['Cordless Drill', 'Impact Driver'],
            array_column($plan['payloads'][AggregateProduct::class], 'name'),
        );
        $this->assertCount(1, $plan['payloads'][AggregateOrder::class]);

        Http::assertSentCount(7);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'Unique catalog reference requirements:')
                && str_contains($prompt, 'every value must be a non-empty string and unique');
        });

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'Do not reuse values already assigned in earlier batches:')
                && str_contains($prompt, 'Cordless Drill');
        });

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'previous complete catalog generation was rejected by local reference validation:')
                && str_contains($prompt, 'duplicate values at record(s) 2');
        });

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'empty values at record(s) 1');
        });
    }

    public function test_nested_aggregate_array_cardinality_is_still_validated_locally(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [[
                    'reference' => 'EMPTY-LINES',
                    'type' => 'PURCHASE',
                    'lines' => [],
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
        $profile['models'][AggregateOrder::class]['count'] = 1;

        try {
            app(DataGenerationService::class)->generateProfile($profile);
            $this->fail('An aggregate with fewer than the configured minimum child items must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString("invalid item count for 'lines'", $exception->getMessage());
        }

        Http::assertSent(function (Request $request): bool {
            $schema = $request['generationConfig']['responseSchema'];
            $properties = $schema['properties']['records']['items']['properties'] ?? [];

            if (! array_key_exists('lines', $properties)) {
                return false;
            }

            return ! array_key_exists('minItems', $schema['properties']['records'])
                && ! array_key_exists('maxItems', $schema['properties']['records'])
                && ! array_key_exists('minItems', $properties['lines'])
                && ! array_key_exists('maxItems', $properties['lines']);
        });
    }

    public function test_artisan_dry_run_uses_the_complete_aggregate_plan_without_writing_records_or_runs(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [
                    [
                        'reference' => 'DRY-SALE',
                        'type' => 'SALE',
                        'lines' => [[
                            'quantity' => 3,
                            'unit_price' => 89.50,
                            'direction' => 'IN',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'DRY-ADJUST-OUT',
                        'type' => 'ADJUSTMENT',
                        'lines' => [[
                            'quantity' => 1,
                            'unit_price' => 89.50,
                            'direction' => 'OUT',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'DRY-PURCHASE',
                        'type' => 'PURCHASE',
                        'lines' => [[
                            'quantity' => 5,
                            'unit_price' => 29.50,
                            'direction' => 'OUT',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'DRY-ADJUST-IN',
                        'type' => 'ADJUSTMENT',
                        'lines' => [[
                            'quantity' => 1,
                            'unit_price' => 89.50,
                            'direction' => 'IN',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                ];

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $path = storage_path('framework/testing/aggregate-dry-run-profile.php');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '<?php'.PHP_EOL.'return '.var_export($this->profile(), true).';');

        try {
            $this->artisan('demo-data:generate', [
                '--profile' => $path,
                '--dry-run' => true,
                '--refresh-ai' => true,
            ])
                ->expectsOutputToContain('Dry run successful.')
                ->expectsOutputToContain('AggregateOrderLine: 4 nested record(s) validated; not saved.')
                ->assertExitCode(0);

            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_products')->count());
            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_orders')->count());
            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_order_lines')->count());
            $this->assertSame(0, DemoDataRun::query()->count());
        } finally {
            File::delete($path);
        }
    }

    public function test_artisan_dry_run_rejects_an_only_selection_that_omits_a_required_catalog_dependency(): void
    {
        $path = storage_path('framework/testing/aggregate-dry-run-only-profile.php');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '<?php'.PHP_EOL.'return '.var_export($this->profile(), true).';');

        try {
            $this->artisan('demo-data:generate', [
                '--profile' => $path,
                '--only' => AggregateOrder::class,
                '--dry-run' => true,
            ])
                ->expectsOutputToContain('omitted required aggregate catalog dependency')
                ->assertExitCode(1);

            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_products')->count());
            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_orders')->count());
            $this->assertSame(0, DB::connection('sqlite')->table('aggregate_order_lines')->count());
        } finally {
            File::delete($path);
        }
    }

    public function test_persister_creates_aggregate_items_and_tracks_observer_derived_stock_for_cleanup(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [
                    [
                        'reference' => 'PERSIST-SALE',
                        'type' => 'SALE',
                        'lines' => [[
                            'quantity' => 3,
                            'unit_price' => 89.50,
                            'direction' => 'IN',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'PERSIST-ADJUST-OUT',
                        'type' => 'ADJUSTMENT',
                        'lines' => [[
                            'quantity' => 1,
                            'unit_price' => 89.50,
                            'direction' => 'OUT',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'PERSIST-PURCHASE',
                        'type' => 'PURCHASE',
                        'lines' => [[
                            'quantity' => 5,
                            'unit_price' => 29.50,
                            'direction' => 'OUT',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                    [
                        'reference' => 'PERSIST-ADJUST-IN',
                        'type' => 'ADJUSTMENT',
                        'lines' => [[
                            'quantity' => 1,
                            'unit_price' => 89.50,
                            'direction' => 'IN',
                            'product_reference' => 'Cordless Drill',
                        ]],
                    ],
                ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR)]]]]]]);
        });

        Event::listen('eloquent.created: '.AggregateOrderLine::class, function (AggregateOrderLine $line): void {
            $stock = AggregateStock::query()->firstOrNew(['product_id' => $line->product_id]);
            $stock->quantity = (int) ($stock->quantity ?? 0);
            $isInbound = $line->order->type === AggregateOrderType::PURCHASE
                || ($line->order->type === AggregateOrderType::ADJUSTMENT && $line->direction === AggregateOrderLineDirectionEnum::IN->value);
            $stock->quantity += $isInbound ? (int) $line->quantity : -(int) $line->quantity;
            $stock->save();
        });

        $run = app(DemoDataPersister::class)->generate($this->profile());

        $this->assertSame('completed', $run->status);
        $this->assertSame(1, AggregateProduct::query()->count());
        $this->assertSame(4, AggregateOrder::query()->count());
        $this->assertSame(4, AggregateOrderLine::query()->count());
        $this->assertSame(1, AggregateStock::query()->count());
        $this->assertSame(2, (int) AggregateStock::query()->value('quantity'));
        $this->assertSame(10, $run->items()->count());
        $this->assertSame(4, $run->items()->where('model_class', AggregateOrderLine::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', AggregateStock::class)->count());
        $this->assertDatabaseHas('aggregate_order_lines', [
            'product_id' => AggregateProduct::query()->value('id'),
            'order_id' => AggregateOrder::query()->where('reference', 'PERSIST-PURCHASE')->value('id'),
            'quantity' => 5,
            'unit_price' => 29.50,
            'direction' => 'IN',
        ], 'sqlite');
        $this->assertDatabaseHas('aggregate_order_lines', [
            'product_id' => AggregateProduct::query()->value('id'),
            'order_id' => AggregateOrder::query()->where('reference', 'PERSIST-SALE')->value('id'),
            'quantity' => 3,
            'direction' => 'OUT',
        ], 'sqlite');
        $this->assertDatabaseHas('aggregate_order_lines', [
            'product_id' => AggregateProduct::query()->value('id'),
            'order_id' => AggregateOrder::query()->where('reference', 'PERSIST-ADJUST-OUT')->value('id'),
            'quantity' => 1,
            'direction' => 'OUT',
        ], 'sqlite');
        $this->assertDatabaseHas('aggregate_order_lines', [
            'product_id' => AggregateProduct::query()->value('id'),
            'order_id' => AggregateOrder::query()->where('reference', 'PERSIST-ADJUST-IN')->value('id'),
            'quantity' => 1,
            'direction' => 'IN',
        ], 'sqlite');

        // Simulate a legacy run created before observer-derived rows were tracked.
        $run->items()->where('model_class', AggregateStock::class)->delete();
        $this->assertSame(0, $run->items()->where('model_class', AggregateStock::class)->count());

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $run->fresh()->status);
        $this->assertSame(0, AggregateProduct::query()->count());
        $this->assertSame(0, AggregateOrder::query()->count());
        $this->assertSame(0, AggregateOrderLine::query()->count());
        $this->assertSame(0, AggregateStock::query()->count());
    }

    public function test_it_preserves_derived_rows_created_before_a_run_when_legacy_tracking_is_missing(): void
    {
        $now = now();

        $product = AggregateProduct::query()->create([
            'name' => 'Pre-existing related stock product',
            'sale_price' => 50,
        ]);

        $stock = new AggregateStock();
        $stock->product_id = $product->getKey();
        $stock->quantity = 12;
        $stock->created_at = $now->copy()->subDay();
        $stock->updated_at = $stock->created_at;
        $stock->save();

        $run = DemoDataRun::query()->create([
            'profile_name' => 'legacy-cleanup-test',
            'provider' => 'gemini',
            'environment' => 'testing',
            'status' => 'completed',
            'metadata' => [
                'workflow_analysis' => [
                    'derived_models' => [
                        AggregateStock::class => [
                            'sources' => [AggregateOrderLine::class],
                            'reason' => 'Stock is maintained by the application order-line observer.',
                        ],
                    ],
                ],
            ],
            'started_at' => $now->copy()->subHour(),
            'completed_at' => $now,
        ]);

        DemoDataRunItem::query()->create([
            'run_id' => $run->getKey(),
            'model_class' => AggregateProduct::class,
            'model_id' => (string) $product->getKey(),
        ]);
        DemoDataRunItem::query()->create([
            'run_id' => $run->getKey(),
            'model_class' => AggregateOrderLine::class,
            'model_id' => '999999',
        ]);

        try {
            app(DemoDataCleanupService::class)->cleanup($run);
            $this->fail('Cleanup should refuse to remove a related row created before the selected run.');
        } catch (UnsafeCleanupException $exception) {
            $this->assertStringContainsString('aggregate_stocks', $exception->getMessage());
        }

        $this->assertDatabaseHas('aggregate_products', ['id' => $product->getKey()]);
        $this->assertDatabaseHas('aggregate_stocks', [
            'id' => $stock->getKey(),
            'product_id' => $product->getKey(),
            'quantity' => 12,
        ]);
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_it_refuses_legacy_cleanup_when_run_timestamp_evidence_is_incomplete(): void
    {
        $now = now();

        $product = AggregateProduct::query()->create([
            'name' => 'Missing run timestamp product',
            'sale_price' => 50,
        ]);

        $stock = new AggregateStock();
        $stock->product_id = $product->getKey();
        $stock->quantity = 7;
        $stock->created_at = $now;
        $stock->updated_at = $now;
        $stock->save();

        $run = DemoDataRun::query()->create([
            'profile_name' => 'legacy-cleanup-without-timestamps',
            'provider' => 'gemini',
            'environment' => 'testing',
            'status' => 'completed',
            'metadata' => [
                'workflow_analysis' => [
                    'derived_models' => [
                        AggregateStock::class => [
                            'sources' => [AggregateOrderLine::class],
                            'reason' => 'Stock is maintained by the application order-line observer.',
                        ],
                    ],
                ],
            ],
            'started_at' => null,
            'completed_at' => $now,
        ]);

        DemoDataRunItem::query()->create([
            'run_id' => $run->getKey(),
            'model_class' => AggregateProduct::class,
            'model_id' => (string) $product->getKey(),
        ]);
        // The source class is represented in this run, but the historical source
        // row is already absent. Missing run timestamps still prevent auto-cleanup.
        DemoDataRunItem::query()->create([
            'run_id' => $run->getKey(),
            'model_class' => AggregateOrderLine::class,
            'model_id' => '999999',
        ]);

        try {
            app(DemoDataCleanupService::class)->cleanup($run);
            $this->fail('Cleanup should refuse automatic deletion without a complete run time window.');
        } catch (UnsafeCleanupException $exception) {
            $this->assertStringContainsString('aggregate_stocks', $exception->getMessage());
        }

        $this->assertDatabaseHas('aggregate_products', ['id' => $product->getKey()]);
        $this->assertDatabaseHas('aggregate_stocks', [
            'id' => $stock->getKey(),
            'product_id' => $product->getKey(),
            'quantity' => 7,
        ]);
        $this->assertSame('completed', $run->fresh()->status);
    }

    public function test_it_rejects_an_aggregate_item_that_references_a_nonexistent_catalog_record(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [[
                    'reference' => 'ORDER-1002',
                    'type' => 'PURCHASE',
                    'lines' => [[
                        'quantity' => 1,
                        'unit_price' => 30.00,
                        'direction' => 'IN',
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
        $profile['models'][AggregateOrder::class]['count'] = 1;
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

    public function test_it_retries_inventory_inconsistent_aggregate_generation_with_validation_feedback(): void
    {
        $aggregateAttempts = 0;

        Http::fake(function (Request $request) use (&$aggregateAttempts) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            if (isset($properties['sale_price'])) {
                $records = [['name' => 'Cordless Drill', 'sale_price' => 89.50]];
            } else {
                $aggregateAttempts++;

                $records = $aggregateAttempts === 1
                    ? [
                        ['reference' => 'ORDER-SALE-1', 'type' => 'SALE', 'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']]],
                        ['reference' => 'ORDER-SALE-2', 'type' => 'SALE', 'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']]],
                    ]
                    : [
                        ['reference' => 'ORDER-PURCHASE', 'type' => 'PURCHASE', 'lines' => [['quantity' => 2, 'unit_price' => 29.50, 'direction' => 'IN', 'product_reference' => 'Cordless Drill']]],
                        ['reference' => 'ORDER-SALE', 'type' => 'SALE', 'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']]],
                    ];
            }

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
        $profile['models'][AggregateOrder::class]['count'] = 2;
        $products = app(DataGenerationService::class)->generate($profile, AggregateProduct::class);

        $orders = app(DataGenerationService::class)->generate(
            $profile,
            AggregateOrder::class,
            ['aggregate_references' => ['lines' => ['product' => ['records' => $products]]]],
        );

        $this->assertCount(2, $orders);
        $this->assertSame(2, $aggregateAttempts);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'complete inventory ledger');
        });

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'previous complete attempt was rejected by PHP inventory-balance validation')
                && str_contains($prompt, 'Do not assume opening stock');
        });
    }

    public function test_it_rejects_sales_that_exceed_the_quantity_purchased_in_the_same_scenario(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [
                    ['reference' => 'ORDER-SALE', 'type' => 'SALE', 'lines' => [['quantity' => 3, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']]],
                    ['reference' => 'ORDER-PURCHASE', 'type' => 'PURCHASE', 'lines' => [['quantity' => 2, 'unit_price' => 29.50, 'direction' => 'IN', 'product_reference' => 'Cordless Drill']]],
                ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR)]]]]]]);
        });

        $profile = $this->profile();
        $profile['models'][AggregateOrder::class]['count'] = 2;
        $products = app(DataGenerationService::class)->generate($profile, AggregateProduct::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("requests 3 units, but only 2 units were purchased");

        app(DataGenerationService::class)->generate($profile, AggregateOrder::class, [
            'aggregate_references' => ['lines' => ['product' => ['records' => $products]]],
        ]);
    }

    public function test_it_rejects_purchase_prices_that_are_an_order_of_magnitude_above_catalog_price(): void
    {
        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $records = isset($properties['sale_price'])
                ? [['name' => 'Cordless Drill', 'sale_price' => 89.50]]
                : [
                    ['reference' => 'ORDER-SALE', 'type' => 'SALE', 'lines' => [['quantity' => 1, 'unit_price' => 89.50, 'direction' => 'OUT', 'product_reference' => 'Cordless Drill']]],
                    ['reference' => 'ORDER-PURCHASE', 'type' => 'PURCHASE', 'lines' => [['quantity' => 2, 'unit_price' => 1250.00, 'direction' => 'IN', 'product_reference' => 'Cordless Drill']]],
                ];

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR)]]]]]]);
        });

        $profile = $this->profile();
        $profile['models'][AggregateOrder::class]['count'] = 2;
        $products = app(DataGenerationService::class)->generate($profile, AggregateProduct::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('more than 10 times its discovered catalog price');

        app(DataGenerationService::class)->generate($profile, AggregateOrder::class, [
            'aggregate_references' => ['lines' => ['product' => ['records' => $products]]],
        ]);
    }

    /**
     * A business-neutral fixture: aggregate children exist only when the
     * parent's generated belongs-to category matches an exact literal value.
     *
     * @return array<string, mixed>
     */
    private function profileWithConditionalFactorylessChildren(): array
    {
        $profile = $this->profileWithFactorylessProductComponents();

        $profile['models'][AggregateCategory::class] = [
            'enabled' => true,
            'count' => 2,
            'generation_mode' => 'direct',
            'fixed' => [],
            'exclude' => [],
            'factory_states' => [],
            'relationships' => [],
            'discovered_relationships' => [],
        ];

        $profile['models'][AggregateProduct::class]['relationships']['category'] = [
            'type' => 'belongs_to',
            'model' => AggregateCategory::class,
            'strategy' => 'generated',
            'required' => true,
        ];
        $profile['models'][AggregateProduct::class]['discovered_relationships'] = [
            [
                'name' => 'category',
                'type' => 'belongs_to',
                'related_model' => AggregateCategory::class,
                'foreign_key' => 'category_id',
                'local_key' => 'id',
            ],
            [
                'name' => 'components',
                'type' => 'has_many',
                'related_model' => AggregateProductComponent::class,
                'foreign_key' => 'product_id',
                'local_key' => 'id',
            ],
        ];

        $profile['workflow_analysis']['conditional_relationships'] = [[
            'parent_model' => AggregateProduct::class,
            'aggregate_relationship' => AggregateProduct::class.'::components',
            'child_model' => AggregateProductComponent::class,
            'condition' => [
                'relation' => 'category',
                'related_model' => AggregateCategory::class,
                'field' => 'name',
                'operator' => 'in',
                'values' => ['assembly'],
                'normalizer' => 'lower-trim',
            ],
            'evidence_ids' => ['fixture-evidence'],
            'confidence' => 'high',
            'verified_source_rule' => true,
        ]];

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function profileWithFactorylessProductComponents(): array
    {
        $profile = $this->profile();

        $profile['models'][AggregateProduct::class]['count'] = 2;
        $profile['models'][AggregateProduct::class]['discovered_relationships'] = [[
            'name' => 'components',
            'type' => 'has_many',
            'related_model' => AggregateProductComponent::class,
            'foreign_key' => 'product_id',
            'local_key' => 'id',
        ]];

        $profile['models'][AggregateOrder::class]['enabled'] = false;
        $profile['models'][AggregateOrder::class]['count'] = 0;

        $profile['workflow_analysis']['aggregate_children'][AggregateProductComponent::class] = [
            'parents' => [[
                'model' => AggregateProduct::class,
                'relationship' => 'components',
                'type' => 'has_many',
                'foreign_key' => 'product_id',
            ]],
            'reason' => 'Combo components are created through the parent product relationship.',
        ];

        $profile['models'][AggregateProductComponent::class] = [
            'enabled' => false,
            'count' => 0,
            'generation_mode' => 'aggregate_child',
            'fixed' => [],
            'exclude' => [],
            'factory_states' => [],
            'relationships' => [],
            'discovered_factory' => null,
            'discovered_attributes' => [],
            'discovered_casts' => ['quantity' => 'integer'],
            'discovered_foreign_keys' => [
                ['columns' => ['product_id'], 'foreign_table' => 'aggregate_products', 'foreign_columns' => ['id']],
                ['columns' => ['component_id'], 'foreign_table' => 'aggregate_products', 'foreign_columns' => ['id']],
            ],
            'discovered_columns' => [
                'id' => [
                    'database_type' => 'integer',
                    'generation_type' => 'integer',
                    'nullable' => false,
                    'has_default' => false,
                    'excluded_reason' => 'database identifier',
                ],
                'product_id' => [
                    'database_type' => 'integer',
                    'generation_type' => 'integer',
                    'nullable' => false,
                    'has_default' => false,
                    'excluded_reason' => 'database identifier or foreign key',
                ],
                'component_id' => [
                    'database_type' => 'integer',
                    'generation_type' => 'integer',
                    'nullable' => false,
                    'has_default' => false,
                    'excluded_reason' => 'database identifier or foreign key',
                ],
                'quantity' => [
                    'database_type' => 'integer',
                    'generation_type' => 'integer',
                    'nullable' => false,
                    'has_default' => true,
                    'excluded_reason' => null,
                ],
            ],
            'discovered_relationships' => [
                [
                    'name' => 'combo',
                    'type' => 'belongs_to',
                    'related_model' => AggregateProduct::class,
                    'foreign_key' => 'product_id',
                    'local_key' => 'id',
                ],
                [
                    'name' => 'component',
                    'type' => 'belongs_to',
                    'related_model' => AggregateProduct::class,
                    'foreign_key' => 'component_id',
                    'local_key' => 'id',
                ],
            ],
            'aggregate_parents' => [[
                'model' => AggregateProduct::class,
                'relationship' => 'components',
                'type' => 'has_many',
                'foreign_key' => 'product_id',
            ]],
        ];

        return $profile;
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
                'derived_models' => [
                    AggregateStock::class => [
                        'sources' => [AggregateOrderLine::class],
                        'reason' => 'Stock is maintained by the application order-line observer.',
                    ],
                ],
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
                    'count' => 4,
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
                AggregateStock::class => [
                    'enabled' => false,
                    'count' => 0,
                    'generation_mode' => 'derived',
                    'fixed' => [],
                    'exclude' => [],
                    'factory_states' => [],
                    'relationships' => [],
                    'discovered_relationships' => [],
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
                            'name' => 'parent',
                            'type' => 'belongs_to',
                            'related_model' => AggregateOrderLine::class,
                            'foreign_key' => 'parent_line_id',
                            'local_key' => 'id',
                        ],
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
