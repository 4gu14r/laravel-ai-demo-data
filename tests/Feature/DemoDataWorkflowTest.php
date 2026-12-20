<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Support\DemoDataWorkflowInspector;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoOrder;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoOrderItem;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoOrderWorkflow;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoDerivedStock;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoRecord;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoLine;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoWorkflow;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoWorkflowCategory;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class DemoDataWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        class_exists(DemoOrder::class);
        class_exists(ConventionDemoRecord::class);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');

        $schema = Schema::connection('sqlite');

        $schema->create('demo_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference');
        });

        $schema->create('demo_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('demo_orders');
            $table->string('sku');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 10, 2);
        });

        $schema->create('demo_workflow_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        $schema->create('demo_derived_stocks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->integer('quantity');
        });

        $schema->create('demo_convention_records', function (Blueprint $table): void {
            $table->id();
            $table->string('reference');
            $table->string('status');
            $table->decimal('subtotal', 10, 2)->default(0);
        });

        $schema->create('demo_convention_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('record_id')->constrained('demo_convention_records');
            $table->string('sku');
            $table->unsignedInteger('quantity');
        });

        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])
            ->assertExitCode(0);

        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.max_retries', 0);
    }


    public function test_interface_free_workflow_convention_validates_runtime_parameter_types(): void
    {
        $this->assertTrue(DemoDataWorkflowInspector::supports(ConventionDemoWorkflow::class));
        $this->assertFalse(DemoDataWorkflowInspector::supports(\\Aguiar\\LaravelAiDemoData\\Tests\\Fixtures\\ConventionDemoInvalidWorkflow::class));
    }

    public function test_interface_free_workflow_convention_validates_runtime_parameter_types(): void
    {
        $this->assertTrue(DemoDataWorkflowInspector::supports(ConventionDemoWorkflow::class));
        $this->assertFalse(DemoDataWorkflowInspector::supports(ConventionDemoInvalidWorkflow::class));
    }

    public function test_factory_declared_nested_payload_runs_the_application_workflow_and_is_fully_tracked_for_cleanup(): void
    {
        $category = DemoWorkflowCategory::query()->create(['name' => 'Original category']);

        Http::fake(function (Request $request) {
            $schema = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'records' => [[
                                'reference' => 'ORD-0001',
                                'line_items' => [
                                    ['sku' => 'BEV-001', 'quantity' => 2, 'unit_price' => 4.50],
                                    ['sku' => 'BEV-002', 'quantity' => 1, 'unit_price' => 8.75],
                                ],
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $run = app(DemoDataPersister::class)->generate($this->profile());

        $this->assertSame('completed', $run->status);
        $this->assertDatabaseHas('demo_orders', ['reference' => 'ORD-0001'], 'sqlite');
        $this->assertSame(2, DemoOrderItem::query()->count());
        $this->assertSame('Temporarily updated by demo workflow', $category->fresh()->name);

        $this->assertSame(1, $run->items()->where('model_class', DemoOrder::class)->count());
        $this->assertSame(2, $run->items()->where('model_class', DemoOrderItem::class)->count());

        Http::assertSent(function (Request $request): bool {
            $schema = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $lineItems = $schema['line_items'] ?? [];

            return isset($schema['reference'])
                && ($lineItems['type'] ?? null) === 'ARRAY'
                && ($lineItems['items']['type'] ?? null) === 'OBJECT'
                && isset($lineItems['items']['properties']['quantity']);
        });

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $run->fresh()->status);
        $this->assertSame(0, DemoOrder::query()->count());
        $this->assertSame(0, DemoOrderItem::query()->count());
        $this->assertSame('Original category', $category->fresh()->name);
    }

    public function test_nested_workflow_payload_is_validated_before_the_application_workflow_runs(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'records' => [[
                                'reference' => 'ORD-0002',
                                'line_items' => [
                                    ['sku' => 'BEV-001', 'quantity' => 'two', 'unit_price' => 4.50],
                                ],
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]),
        ]);

        try {
            app(DemoDataPersister::class)->generate($this->profile());
            $this->fail('Expected malformed nested data to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('invalid integer value for', $exception->getMessage());
        }

        $this->assertSame(0, DemoOrder::query()->count());
        $this->assertSame(0, DemoOrderItem::query()->count());
        $this->assertSame('failed', DemoDataRun::query()->latest('id')->value('status'));
    }

    public function test_interface_free_workflow_persists_and_cleans_a_factory_payload(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'records' => [[
                                'reference' => 'CONV-1001',
                                'status' => 'open',
                                'lines' => [
                                    ['sku' => 'SKU-001', 'quantity' => 2],
                                    ['sku' => 'SKU-002', 'quantity' => 1],
                                ],
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]),
        ]);

        $profile = [
            'name' => 'interface-free-workflow-tests',
            'context' => 'A fictitious catalogue application.',
            'models' => [
                ConventionDemoRecord::class => [
                    'enabled' => true,
                    'count' => 1,
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                ConventionDemoLine::class => [
                    'enabled' => true,
                    'count' => 1,
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
            'workflow_analysis' => [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [
                    ConventionDemoLine::class => [
                        'parents' => [[
                            'model' => ConventionDemoRecord::class,
                            'relationship' => 'lines',
                            'type' => 'has_many',
                            'foreign_key' => 'record_id',
                        ]],
                        'reason' => 'This model is owned by a parent aggregate and must be created through its parent workflow.',
                    ],
                ],
            ],
        ];

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame('completed', $run->status);
        $this->assertDatabaseHas('demo_convention_records', [
            'reference' => 'CONV-1001',
            'status' => 'open',
        ], 'sqlite');
        $this->assertDatabaseCount('demo_convention_lines', 2, 'sqlite');
        $this->assertSame(1, $run->items()->where('model_class', ConventionDemoRecord::class)->count());
        $this->assertSame(2, $run->items()->where('model_class', ConventionDemoLine::class)->count());

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            return ($properties['status']['enum'] ?? null) === ['open', 'closed']
                && isset($properties['lines']['items']['properties']['quantity'])
                && ! isset($properties['subtotal']);
        });
        // The legacy profile tried to generate the aggregate child directly.
        // Runtime workflow safety must suppress that second generation request.
        Http::assertSentCount(1);

        $cleaned = app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $cleaned->status);
        $this->assertDatabaseCount('demo_convention_records', 0, 'sqlite');
        $this->assertDatabaseCount('demo_convention_lines', 0, 'sqlite');
    }

    public function test_observer_derived_models_can_be_excluded_from_run_tracking(): void
    {
        $run = new DemoDataRun();
        $run->setConnection('sqlite');
        $run->forceFill([
            'profile_name' => 'derived-model-tracking',
            'provider' => 'gemini',
            'environment' => 'testing',
            'status' => 'generating',
            'metadata' => [],
            'started_at' => now(),
        ])->save();

        $stock = DemoDerivedStock::query()->create(['product_id' => 10, 'quantity' => 12]);
        $context = new DemoDataRunContext($run, 'sqlite', 'default', [DemoDerivedStock::class]);
        $context->track($stock);

        $this->assertDatabaseMissing('demo_data_run_items', [
            'run_id' => $run->getKey(),
            'model_class' => DemoDerivedStock::class,
        ], 'sqlite');
    }

    private function profile(): array
    {
        return [
            'name' => 'workflow-tests',
            'context' => 'A fictitious sales application.',
            'models' => [
                DemoOrder::class => [
                    'enabled' => true,
                    'count' => 1,
                    'workflow' => DemoOrderWorkflow::class,
                    'factory_states' => [],
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }
}
