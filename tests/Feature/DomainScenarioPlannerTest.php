<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Profiles\DomainScenarioPlanner;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class DomainScenarioPlannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('demo-data.gemini.api_key', 'test-gemini-key');
        config()->set('demo-data.gemini.model', 'gemini-test');
        config()->set('demo-data.generation.max_retries', 0);
        config()->set('demo-data.generation.cache', false);
    }

    public function test_it_topologically_orders_a_multi_operation_scenario_and_marks_derived_effects(): void
    {
        $operations = $this->operations();
        $this->fakeGemini([
            'scenario_name' => 'Catalog to fulfilled sale',
            'goal' => 'Create a product, receive inventory, then sell it through the real application lifecycle.',
            // Gemini suggests the dependent operation first. The planner must
            // enforce the verified prerequisite graph before showing the plan.
            'steps' => [
                [
                    'operation' => 'Record sale',
                    'rationale' => 'The available stock should be consumed after it has been received.',
                ],
                [
                    'operation' => 'Receive purchase',
                    'rationale' => 'The purchase creates the stock balance used by the sale.',
                ],
                [
                    'operation' => 'Create catalog product',
                    'rationale' => 'The product is the catalog prerequisite for its purchase and sale.',
                ],
            ],
        ]);

        $plan = app(DomainScenarioPlanner::class)->plan($operations, [
            'derived_models' => [
                'App\\Models\\Stock' => ['sources' => ['App\\Models\\TransitionItem']],
            ],
            'aggregate_children' => [
                'App\\Models\\TransitionItem' => ['parents' => []],
            ],
        ], $this->sourceEvidence(), [
            'App\\Models\\Product' => [
                'count' => 5,
                'discovered_relationships' => [[
                    'name' => 'category',
                    'type' => 'belongs_to',
                    'related_model' => 'App\\Models\\Category',
                ]],
                'relationships' => [
                    'category' => ['strategy' => 'generated', 'required' => true],
                ],
            ],
        ]);

        $this->assertSame('validated', $plan['status']);
        $this->assertSame(
            ['Create catalog product', 'Receive purchase', 'Record sale'],
            array_column($plan['steps'], 'operation'),
        );
        $this->assertSame([1, 2, 3], array_column($plan['steps'], 'sequence'));
        $this->assertSame(['Receive purchase'], $plan['steps'][2]['depends_on']);
        $this->assertSame('derived', $plan['model_roles']['App\\Models\\Stock']['generation_mode']);
        $this->assertContains('Receive purchase', $plan['model_roles']['App\\Models\\Stock']['modified_by']);
        $this->assertSame('draft', $plan['steps'][1]['state_transitions'][0]['from_state']);
        $this->assertSame('received', $plan['steps'][1]['state_transitions'][0]['to_state']);
        $this->assertSame(5, $plan['model_roles']['App\\Models\\Product']['configured_count']);
        $this->assertSame('attributes', $plan['steps'][0]['input_schema'][0]['name']);
        $this->assertSame('array', $plan['steps'][0]['input_schema'][0]['type']);
        $this->assertSame('Category', class_basename($plan['model_roles']['App\\Models\\Product']['relationships'][0]['related_model']));
        $this->assertSame('generated', $plan['model_roles']['App\\Models\\Product']['relationships'][0]['strategy']);
    }

    public function test_it_rejects_a_scenario_that_omits_a_required_prerequisite(): void
    {
        $this->fakeGemini([
            'scenario_name' => 'Sale without purchase',
            'goal' => 'Try to sell without receiving inventory.',
            'steps' => [[
                'operation' => 'Record sale',
                'rationale' => 'The scenario selected only the final sale.',
            ]],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('omitted required prerequisite Receive purchase');

        app(DomainScenarioPlanner::class)->plan($this->operations(), [], $this->sourceEvidence());
    }

    public function test_it_rejects_unknown_operations_from_gemini(): void
    {
        $this->fakeGemini([
            'scenario_name' => 'Invented operation',
            'goal' => 'This scenario references a method that does not exist.',
            'steps' => [[
                'operation' => 'Charge credit card',
                'rationale' => 'This operation was not discovered in the application.',
            ]],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown, duplicate, or invalid domain operation');

        app(DomainScenarioPlanner::class)->plan($this->operations(), [], $this->sourceEvidence());
    }

    public function test_it_rejects_circular_dependencies_before_calling_gemini(): void
    {
        $operations = $this->operations();
        $operations[0]['depends_on'] = ['Record sale'];

        Http::fake();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular domain workflow dependencies');

        app(DomainScenarioPlanner::class)->plan($operations, [], $this->sourceEvidence());
    }

    public function test_it_revalidates_a_saved_plan_and_its_dependency_order_before_dry_run(): void
    {
        $operations = $this->operations();

        $plan = [
            'status' => 'validated',
            'scenario_name' => 'Catalog to fulfilled sale',
            'goal' => 'Create, receive, and sell a product.',
            'steps' => [
                [
                    'sequence' => 1,
                    'operation' => 'Receive purchase',
                    'rationale' => 'Receive stock before a sale.',
                ],
                [
                    'sequence' => 2,
                    'operation' => 'Create catalog product',
                    'rationale' => 'Create the catalog first.',
                ],
                [
                    'sequence' => 3,
                    'operation' => 'Record sale',
                    'rationale' => 'Consume the received stock.',
                ],
            ],
        ];

        $validated = app(DomainScenarioPlanner::class)->validateStoredPlan(
            $operations,
            ['source_evidence' => $this->sourceEvidence()],
            $plan,
        );

        $this->assertSame(
            ['Create catalog product', 'Receive purchase', 'Record sale'],
            array_column($validated['steps'], 'operation'),
        );
    }

    public function test_it_returns_a_compatible_empty_plan_when_no_business_operations_were_discovered(): void
    {
        Http::fake();

        $plan = app(DomainScenarioPlanner::class)->plan([]);

        $this->assertSame('not_available', $plan['status']);
        $this->assertSame([], $plan['steps']);
        Http::assertNothingSent();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function sourceEvidence(): array
    {
        return [
            [
                'id' => 'ev_product_create',
                'symbol' => 'App\\Services\\ProductService::create',
                'parameters' => [[
                    'name' => 'attributes',
                    'type' => 'array',
                    'has_default' => false,
                    'variadic' => false,
                    'by_reference' => false,
                ]],
                'return_type' => 'Product',
                'calls' => [],
            ],
            [
                'id' => 'ev_purchase_receive',
                'symbol' => 'App\\Services\\TransitionService::receivePurchase',
                'parameters' => [],
                'return_type' => 'Transition',
                'calls' => [],
            ],
            [
                'id' => 'ev_sale_record',
                'symbol' => 'App\\Services\\TransitionService::sell',
                'parameters' => [],
                'return_type' => 'Transition',
                'calls' => [],
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function operations(): array
    {
        return [
            [
                'name' => 'Create catalog product',
                'purpose' => 'Create a catalog product through the discovered product creation operation.',
                'entrypoint' => [
                    'class' => 'App\\Services\\ProductService',
                    'method' => 'create',
                    'evidence_id' => 'ev_product_create',
                ],
                'evidence_ids' => ['ev_product_create'],
                'depends_on' => [],
                'preconditions' => [],
                'produces_models' => ['App\\Models\\Product'],
                'modifies_models' => [],
                'side_effects' => [],
                'invariants' => ['The product must be available in the catalog.'],
                'state_transitions' => [],
            ],
            [
                'name' => 'Receive purchase',
                'purpose' => 'Receive a supplier purchase through the application transition service.',
                'entrypoint' => [
                    'class' => 'App\\Services\\TransitionService',
                    'method' => 'receivePurchase',
                    'evidence_id' => 'ev_purchase_receive',
                ],
                'evidence_ids' => ['ev_purchase_receive'],
                'depends_on' => ['Create catalog product'],
                'preconditions' => ['A catalog product is available.'],
                'produces_models' => ['App\\Models\\Transition'],
                'modifies_models' => ['App\\Models\\Stock'],
                'side_effects' => ['The stock observer updates the product balance.'],
                'invariants' => ['Received quantity is positive.'],
                'state_transitions' => [[
                    'model' => 'App\\Models\\Transition',
                    'from_state' => 'draft',
                    'to_state' => 'received',
                    'evidence_ids' => ['ev_purchase_receive'],
                ]],
            ],
            [
                'name' => 'Record sale',
                'purpose' => 'Record a sale through the application transition service.',
                'entrypoint' => [
                    'class' => 'App\\Services\\TransitionService',
                    'method' => 'sell',
                    'evidence_id' => 'ev_sale_record',
                ],
                'evidence_ids' => ['ev_sale_record'],
                'depends_on' => ['Receive purchase'],
                'preconditions' => ['Enough stock is available.'],
                'produces_models' => ['App\\Models\\Transition'],
                'modifies_models' => ['App\\Models\\Stock'],
                'side_effects' => ['The stock observer deducts the sold quantity.'],
                'invariants' => ['The sale cannot make stock negative.'],
                'state_transitions' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function fakeGemini(array $response): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-test',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode($response, JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ]),
        ]);
    }
}
