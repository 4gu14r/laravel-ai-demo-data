<?php

declare(strict_types=1);

namespace Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use App\Models\Category;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\ReservationTimeline;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Venue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DomainWorkflowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $profilePath;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('demo-data.generation.domain_workflows', true);
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.gemini.model', 'gemini-consumer-test');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.max_retries', 0);
        config()->set('demo-data.analysis.max_evidence_methods', 100);
        config()->set('demo-data.analysis.max_total_chars', 90000);

        $this->profilePath = 'config/domain-workflow-profile.php';
        config()->set('demo-data.profile_path', $this->profilePath);
    }

    protected function tearDown(): void
    {
        $path = base_path($this->profilePath);
        if (is_file($path)) {
            File::delete($path);
        }

        parent::tearDown();
    }

    public function test_commerce_scenario_executes_a_real_service_creates_factory_free_children_and_tracks_observer_effects(): void
    {
        $existingCategory = Category::factory()->create(['name' => 'Existing category']);
        $existingProduct = Product::factory()->create([
            'category_id' => $existingCategory->getKey(),
            'name' => 'Existing product for sales',
        ]);
        $existingBalance = InventoryBalance::query()->create([
            'product_id' => $existingProduct->getKey(),
            'quantity' => 10,
        ]);

        [$discovery, $evidence] = $this->discoverApplication();
        $operation = $this->commerceOperation($evidence);
        $this->fakeGemini($discovery, [$operation], [
            ['operation' => $operation['name'], 'rationale' => 'Create one order through the real commerce service.'],
        ], [Category::class, Product::class, SalesOrder::class]);

        $this->configureAndDryRun();

        $this->generateAndAssertSuccess();

        $run = DemoDataRun::query()->latest('id')->firstOrFail();
        $order = SalesOrder::query()->firstOrFail();

        $this->assertSame('completed', $run->status);
        $this->assertSame([], (array) ($run->metadata['workflow_classes'] ?? []));
        $this->assertStringStartsWith('Generated reference ', $order->reference);
        $this->assertSame(1, SalesOrder::query()->count());
        $this->assertSame(1, SalesOrderItem::query()->count());
        $this->assertSame(1, InventoryBalance::query()->count());
        $this->assertSame(14, $existingBalance->fresh()->quantity);
        $this->assertSame(1, $run->items()->where('model_class', SalesOrder::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', SalesOrderItem::class)->count());
        $this->assertSame(0, $run->items()->where('model_class', InventoryBalance::class)->count(), 'The pre-existing inventory balance must be snapshotted and restored, not tracked as a new row.');
        $this->assertDatabaseHas('sales_order_items', [
            'sales_order_id' => $order->getKey(),
            'product_id' => $existingProduct->getKey(),
            'quantity' => 4,
        ]);

        $this->clearAndAssertSuccess($run->getKey());
        $this->clearAndAssertSuccess($run->getKey());

        $this->assertSame(0, SalesOrder::query()->count());
        $this->assertSame(0, SalesOrderItem::query()->count());
        $this->assertSame(1, InventoryBalance::query()->count());
        $this->assertSame(1, Product::query()->count());
        $this->assertSame(1, Category::query()->count());
        $this->assertSame(10, $existingBalance->fresh()->quantity);
        $this->assertDatabaseHas('products', ['id' => $existingProduct->getKey()]);
        $this->assertDatabaseHas('categories', ['id' => $existingCategory->getKey()]);
        $this->assertSame('cleaned', $run->fresh()->status);
    }

    public function test_commerce_observer_creates_a_derived_inventory_row_when_no_balance_exists(): void
    {
        $category = Category::factory()->create(['name' => 'Existing category']);
        $product = Product::factory()->create([
            'category_id' => $category->getKey(),
            'name' => 'Product without inventory',
        ]);

        [$discovery, $evidence] = $this->discoverApplication();
        $operation = $this->commerceOperation($evidence);
        $this->fakeGemini($discovery, [$operation], [
            ['operation' => $operation['name'], 'rationale' => 'Create a sales order through the real service.'],
        ], [Category::class, Product::class, SalesOrder::class]);

        $this->configureAndDryRun();

        $this->assertSame(0, InventoryBalance::query()->count(), 'Dry run must not create observer-derived rows.');
        $this->generateAndAssertSuccess();

        $run = DemoDataRun::query()->latest('id')->firstOrFail();
        $balance = InventoryBalance::query()->where('product_id', $product->getKey())->firstOrFail();

        $this->assertSame(4, $balance->quantity);
        $this->assertSame(1, $run->items()->where('model_class', SalesOrderItem::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', InventoryBalance::class)->count());
        $this->assertSame([], (array) ($run->metadata['workflow_classes'] ?? []));

        $this->clearAndAssertSuccess($run->getKey());

        $this->assertSame(0, InventoryBalance::query()->count());
        $this->assertSame(0, SalesOrderItem::query()->count());
        $this->assertSame(0, SalesOrder::query()->count());
        $this->assertDatabaseHas('products', ['id' => $product->getKey()]);
        $this->assertDatabaseHas('categories', ['id' => $category->getKey()]);
    }

    public function test_reservation_scenario_resolves_a_model_from_an_earlier_step_and_tracks_lifecycle_observers(): void
    {
        [$discovery, $evidence] = $this->discoverApplication();
        $operations = $this->reservationOperations($evidence);
        $steps = [
            ['operation' => 'Reserve venue', 'rationale' => 'Create a pending reservation at the generated venue.'],
            ['operation' => 'Confirm reservation', 'rationale' => 'Confirm the reservation returned by the previous step.'],
        ];
        $this->fakeGemini($discovery, $operations, $steps, [Venue::class, Reservation::class]);

        $this->configureAndDryRun();

        $this->generateAndAssertSuccess();

        $run = DemoDataRun::query()->latest('id')->firstOrFail();
        $reservation = Reservation::query()->firstOrFail();

        $this->assertSame('completed', $run->status);
        $this->assertSame([], (array) ($run->metadata['workflow_classes'] ?? []));
        $this->assertSame('confirmed', $reservation->status);
        $this->assertSame(1, Venue::query()->count());
        $this->assertSame(1, Reservation::query()->count());
        $this->assertSame(
            ['created:pending', 'updated:confirmed'],
            ReservationTimeline::query()->orderBy('id')->pluck('event')->all(),
        );
        $this->assertSame(2, $run->items()->where('model_class', ReservationTimeline::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', Reservation::class)->count());

        $this->clearAndAssertSuccess($run->getKey());

        $this->assertSame(0, ReservationTimeline::query()->count());
        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, Venue::query()->count());
    }

    public function test_a_mid_workflow_exception_rolls_back_all_generated_business_and_observer_records(): void
    {
        [$discovery, $evidence] = $this->discoverApplication();
        $operations = $this->reservationOperations($evidence);
        $steps = [
            ['operation' => 'Reserve venue', 'rationale' => 'Create the pending reservation first.'],
            ['operation' => 'Confirm reservation', 'rationale' => 'The confirmation step is intentionally configured to fail.'],
        ];
        $this->fakeGemini($discovery, $operations, $steps, [Venue::class, Reservation::class]);
        $this->configureAndDryRun();

        config()->set('app.fail_reservation_confirmation', true);

        $exitCode = Artisan::call('demo-data:generate');
        $output = Artisan::output();

        $this->assertSame(1, $exitCode, "Expected the reservation workflow to fail:
".$output);
        $this->assertStringContainsString('Synthetic reservation confirmation failure.', $output);

        $this->assertSame(0, Venue::query()->count());
        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, ReservationTimeline::query()->count());

        $failedRun = DemoDataRun::query()->latest('id')->firstOrFail();
        $this->assertSame('failed', $failedRun->status);
        $this->assertSame(0, $failedRun->items()->count());
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, array<string, mixed>>}
     */
    private function discoverApplication(): array
    {
        $discovery = app(ModelDiscovery::class)->discover();
        $discovery['workflow'] = app(ApplicationWorkflowDiscovery::class)->discover($discovery['models']);

        $safeEnumTokens = [];
        foreach ($discovery['models'] as $metadata) {
            foreach (($metadata['factory']['attributes'] ?? []) as $attribute) {
                foreach (($attribute['allowed_values'] ?? []) as $value) {
                    if (is_string($value)) {
                        $safeEnumTokens[] = $value;
                    }
                }
            }
            foreach (($metadata['columns'] ?? []) as $column) {
                foreach (($column['allowed_values'] ?? []) as $value) {
                    if (is_string($value)) {
                        $safeEnumTokens[] = $value;
                    }
                }
            }
        }

        $evidence = app(ApplicationCodeEvidenceCollector::class)->collect(
            $discovery['workflow']['code_graph'],
            array_values(array_unique($safeEnumTokens)),
        );

        $bySymbol = [];
        foreach ($evidence['evidence'] as $item) {
            $bySymbol[$item['symbol']] = $item;
        }

        return [$discovery, $bySymbol];
    }

    private function commerceOperation(array $evidence): array
    {
        $symbol = 'App\\Services\\SalesOrderService::create';
        $source = $evidence[$symbol] ?? null;
        $this->assertIsArray($source, "Missing discovered evidence for {$symbol}.");

        return [
            'name' => 'Create sales order',
            'purpose' => 'Create a sales order and its item through the application service.',
            'entrypoint_evidence_id' => $source['id'],
            'evidence_ids' => [$source['id']],
            'depends_on' => [],
            'preconditions' => ['An existing catalog product is available.'],
            'produces_models' => [SalesOrder::class],
            'modifies_models' => [InventoryBalance::class],
            'side_effects' => ['SalesOrderItemObserver updates the inventory balance after an order item is created.'],
            'invariants' => ['The order item references a generated product and has a positive quantity.'],
            'state_transitions' => [],
        ];
    }

    private function reservationOperations(array $evidence): array
    {
        $reserveSymbol = 'App\\Services\\ReservationService::reserve';
        $confirmSymbol = 'App\\Services\\ReservationService::confirm';
        $reserve = $evidence[$reserveSymbol] ?? null;
        $confirm = $evidence[$confirmSymbol] ?? null;
        $this->assertIsArray($reserve, "Missing discovered evidence for {$reserveSymbol}.");
        $this->assertIsArray($confirm, "Missing discovered evidence for {$confirmSymbol}.");

        return [
            [
                'name' => 'Reserve venue',
                'purpose' => 'Create a pending venue reservation through the application service.',
                'entrypoint_evidence_id' => $reserve['id'],
                'evidence_ids' => [$reserve['id']],
                'depends_on' => [],
                'preconditions' => ['A generated venue is available.'],
                'produces_models' => [Reservation::class],
                'modifies_models' => [],
                'side_effects' => ['ReservationObserver writes a reservation timeline entry.'],
                'invariants' => ['The new reservation starts in pending state.'],
                'state_transitions' => [],
            ],
            [
                'name' => 'Confirm reservation',
                'purpose' => 'Confirm a reservation created by the previous scenario step.',
                'entrypoint_evidence_id' => $confirm['id'],
                'evidence_ids' => [$confirm['id']],
                'depends_on' => ['Reserve venue'],
                'preconditions' => ['A pending reservation was created in this scenario.'],
                'produces_models' => [],
                'modifies_models' => [Reservation::class],
                'side_effects' => ['ReservationObserver writes a timeline entry after the status update.'],
                'invariants' => ['Only the reservation created in this scenario is confirmed.'],
                'state_transitions' => [[
                    'model' => Reservation::class,
                    'from_state' => 'pending',
                    'to_state' => 'confirmed',
                    'evidence_ids' => [$confirm['id']],
                ]],
            ],
        ];
    }

    private function clearAndAssertSuccess(int|string $runId): void
    {
        $exitCode = Artisan::call('demo-data:clear', ['--run' => $runId]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "demo-data:clear failed:\n".$output);
    }

    private function generateAndAssertSuccess(): void
    {
        $exitCode = Artisan::call('demo-data:generate');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "demo-data:generate failed:\n".$output);
    }

    private function configureAndDryRun(): void
    {
        $exitCode = Artisan::call('demo-data:configure', ['--force' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "demo-data:configure failed:
".$output);
        $this->assertStringContainsString('Source-grounded business operations identified:', $output);

        $this->artisan('demo-data:validate-profile')->assertSuccessful();

        $exitCode = Artisan::call('demo-data:generate', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, "demo-data:generate dry run failed:\n".$output);
        $this->assertStringContainsString('Validated business scenario:', $output);
    }

    /**
     * @param array<string, mixed> $discovery
     * @param array<int, array<string, mixed>> $operations
     * @param array<int, array<string, string>> $steps
     * @param array<int, class-string> $enabledModels
     */
    private function fakeGemini(array $discovery, array $operations, array $steps, array $enabledModels): void
    {
        $factoryModels = [];
        foreach ($discovery['models'] as $class => $metadata) {
            if (! ($metadata['factory']['available'] ?? false)) {
                continue;
            }

            $className = class_basename($class);
            $enabled = in_array($class, $enabledModels, true);

            $factoryModels[] = [
                'class' => $class,
                'enabled' => $enabled,
                'count' => $enabled ? 1 : 0,
                'context' => "Fictitious test data for {$className}.",
                'relationships' => [],
            ];
        }

        Http::fake(function (Request $request) use ($factoryModels, $operations, $steps) {
            $schema = (array) ($request['generationConfig']['responseSchema'] ?? []);
            $properties = (array) ($schema['properties'] ?? []);
            $prompt = (string) ($request['contents'][0]['parts'][0]['text'] ?? '');

            if (isset($properties['scenario_name'])) {
                return $this->geminiResponse([
                    'scenario_name' => 'Verified consumer business lifecycle',
                    'goal' => 'Run the selected application business operations using real Laravel services and observers.',
                    'steps' => $steps,
                ]);
            }

            if (isset($properties['project_understanding'])) {
                $data = [
                    'project_context' => 'A consumer application with independent commerce and reservation workflows.',
                    'project_understanding' => [
                        'summary' => 'A consumer application with commerce and reservation business processes.',
                        'domain_identity' => [
                            'industry' => 'Commerce and hospitality',
                            'application_purpose' => 'Manage commerce orders and reservations.',
                            'business_model' => 'Catalog sales and venue reservations.',
                            'primary_entities' => ['Products', 'Sales orders', 'Reservations'],
                            'domain_vocabulary' => ['product', 'order', 'reservation'],
                            'evidence_ids' => [],
                            'confidence' => 'low',
                        ],
                        'business_rules' => [],
                        'model_guidance' => [],
                        'conditional_relationships' => [],
                        'uncertainties' => [],
                    ],
                ];

                if (isset($properties['domain_understanding'])) {
                    $data['domain_understanding'] = ['operations' => $operations];
                }

                return $this->geminiResponse($data);
            }

            if (isset($properties['models'])) {
                $allowed = (array) data_get($schema, 'properties.models.items.properties.class.enum', []);
                $models = array_values(array_map(
                    static fn (array $model): array => [
                        'class' => $model['class'],
                        'enabled' => $model['enabled'],
                        'count' => $model['count'],
                        'context' => $model['context'],
                    ],
                    array_filter(
                        $factoryModels,
                        static fn (array $model): bool => in_array($model['class'], $allowed, true),
                    ),
                ));

                return $this->geminiResponse(['models' => $models]);
            }

            if (isset($properties['relationships'])) {
                return $this->geminiResponse(['relationships' => []]);
            }

            if (isset($properties['records'])) {
                $recordProperties = (array) data_get($properties, 'records.items.properties', []);
                $count = 1;
                if (preg_match('/Generate exactly (\\d+)/', $prompt, $matches) === 1) {
                    $count = max(1, (int) $matches[1]);
                }

                $records = [];
                for ($index = 0; $index < $count; $index++) {
                    $record = [];
                    foreach ($recordProperties as $name => $definition) {
                        $record[$name] = $this->valueForSchema((string) $name, (array) $definition, $index);
                    }
                    $records[] = $record;
                }

                return $this->geminiResponse(['records' => $records]);
            }

            throw new \RuntimeException('Unexpected Gemini request in domain workflow integration test. Schema keys: '.implode(', ', array_keys($properties)));
        });
    }

    private function valueForSchema(string $name, array $definition, int $index): mixed
    {
        $enum = $definition['enum'] ?? null;
        if (is_array($enum) && $enum !== []) {
            return $enum[0];
        }

        return match ($definition['type'] ?? 'STRING') {
            'INTEGER' => $name === 'quantity' ? 4 : 1 + $index,
            'NUMBER' => 12.50 + $index,
            'BOOLEAN' => true,
            'OBJECT' => $this->objectForSchema((array) ($definition['properties'] ?? []), $index),
            default => str_contains(strtolower($name), 'reference')
                ? 'Generated reference '.($index + 1)
                : 'Fictitious '.$name.' '.($index + 1),
        };
    }

    private function objectForSchema(array $properties, int $index): array
    {
        $record = [];
        foreach ($properties as $name => $definition) {
            $record[$name] = $this->valueForSchema((string) $name, (array) $definition, $index);
        }

        return $record;
    }

    private function geminiResponse(array $data)
    {
        return Http::response([
            'modelVersion' => 'gemini-consumer-test',
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [[
                        'text' => json_encode($data, JSON_THROW_ON_ERROR),
                    ]],
                ],
            ]],
        ]);
    }
}
