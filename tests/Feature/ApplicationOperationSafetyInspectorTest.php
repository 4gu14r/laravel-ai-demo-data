<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Generation\ApplicationOperationSafetyInspector;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCustomMethodProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProductStoreRequest;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoScopedCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoAttributeScopedCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTraitScopedCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoStock;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use InvalidArgumentException;

class ApplicationOperationSafetyInspectorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Model discovery loads consumer models before safety inspection. Mirror
        // that here so reflection can verify inherited Laravel implementations.
        class_exists(DemoProduct::class);

        if (! class_exists('App\\Models\\Product', false)) {
            class_alias(DemoProduct::class, 'App\\Models\\Product');
        }

        if (! class_exists('App\\Models\\Stock', false)) {
            class_alias(DemoStock::class, 'App\\Models\\Stock');
        }
    }

    public function test_it_allows_a_source_verified_factory_replacement_through_eloquent(): void
    {
        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $this->graph([
                'App\\Services\\ProductService' => [
                    'file' => 'app/Services/ProductService.php',
                    'methods' => [
                        'create' => [
                            'source_hash' => 'source-hash',
                            'visibility' => 'public',
                            'static' => false,
                            'calls' => [[
                                'to' => 'App\\Models\\Product::create',
                                'method' => 'create',
                                'kind' => 'static_call',
                                'confidence' => 'high',
                                'line' => 10,
                            ]],
                        ],
                    ],
                ],
            ]),
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_resolves_framework_owned_inherited_eloquent_methods_without_a_per_method_allowlist(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [
                            [
                                'to' => DemoProduct::class.'::all',
                                'method' => 'all',
                                'kind' => 'static_call',
                                'confidence' => 'high',
                            ],
                            [
                                'to' => DemoProduct::class.'::where',
                                'method' => 'where',
                                'kind' => 'static_call',
                                'confidence' => 'high',
                            ],
                            [
                                'to' => DemoProduct::class.'::first',
                                'method' => 'first',
                                'kind' => 'static_call',
                                'confidence' => 'high',
                            ],
                            [
                                'to' => DemoProduct::class.'::firstOrCreate',
                                'method' => 'firstOrCreate',
                                'kind' => 'static_call',
                                'confidence' => 'high',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoProduct::class => []],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_allows_read_only_accessors_inherited_from_laravel_form_request(): void
    {
        class_exists(DemoProductStoreRequest::class);

        $requestClass = DemoProductStoreRequest::class;
        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $this->graph([
                'App\\Services\\ProductService' => [
                    'file' => 'app/Services/ProductService.php',
                    'methods' => [
                        'create' => [
                            'source_hash' => 'source-hash',
                            'visibility' => 'public',
                            'static' => false,
                            'calls' => [[
                                'to' => $requestClass.'::validated',
                                'method' => 'validated',
                                'kind' => 'method_call',
                                'confidence' => 'high',
                            ]],
                        ],
                    ],
                ],
            ]),
            $this->sourceEvidence(),
            [],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_does_not_allow_form_request_lifecycle_methods_just_because_they_are_inherited(): void
    {
        class_exists(DemoProductStoreRequest::class);

        $requestClass = DemoProductStoreRequest::class;
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => $requestClass.'::validateResolved',
                            'method' => 'validateResolved',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unverified dependency');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [],
        );
    }

    public function test_it_inspects_inherited_application_request_methods_instead_of_trusting_them(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Http\\Requests\\Product\\StoreProductRequest::validated',
                            'method' => 'validated',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'App\\Http\\Requests\\Product\\StoreProductRequest' => [
                'file' => 'app/Http/Requests/Product/StoreProductRequest.php',
                'extends' => 'App\\Http\\Requests\\BaseProductRequest',
                'traits' => [],
                'methods' => [],
            ],
            'App\\Http\\Requests\\BaseProductRequest' => [
                'file' => 'app/Http/Requests/BaseProductRequest.php',
                'extends' => 'Illuminate\\Foundation\\Http\\FormRequest',
                'traits' => [],
                'methods' => [
                    'validated' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Support\\Facades\\Mail::send',
                            'method' => 'send',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [],
        );
    }

    public function test_it_resolves_legacy_local_scopes_to_their_source_method(): void
    {
        class_exists(DemoScopedCategory::class);

        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => DemoScopedCategory::class.'::filter',
                            'method' => 'filter',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            DemoScopedCategory::class => [
                'file' => 'app/Models/Category.php',
                'methods' => [
                    'scopeFilter' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Database\\Eloquent\\Builder::where',
                            'method' => 'where',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoScopedCategory::class => []],
        );

        $this->assertContains(
            DemoScopedCategory::class.'::scopeFilter',
            $result['checked_methods'],
        );
    }

    public function test_it_resolves_inherited_attribute_based_local_scopes_to_the_declaring_source(): void
    {
        class_exists(DemoScopedCategory::class);
        class_exists(DemoAttributeScopedCategory::class);

        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => DemoAttributeScopedCategory::class.'::featured',
                            'method' => 'featured',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures\\DemoAttributeScopedCategoryBase' => [
                'file' => 'app/Models/BaseCategory.php',
                'methods' => [
                    'featured' => [
                        'visibility' => 'protected',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Database\\Eloquent\\Builder::where',
                            'method' => 'where',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoAttributeScopedCategory::class => []],
        );

        $this->assertContains(
            'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures\\DemoAttributeScopedCategoryBase::featured',
            $result['checked_methods'],
        );
    }

    public function test_it_resolves_local_scopes_composed_through_application_traits(): void
    {
        class_exists(DemoScopedCategory::class);
        class_exists(DemoTraitScopedCategory::class);

        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => DemoTraitScopedCategory::class.'::byName',
                            'method' => 'byName',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            DemoTraitScopedCategory::class => [
                'file' => 'app/Models/Category.php',
                'traits' => ['App\\Models\\Traits\\CategoryFilterScope'],
                'methods' => [],
            ],
            'App\\Models\\Traits\\CategoryFilterScope' => [
                'file' => 'app/Models/Traits/CategoryFilterScope.php',
                'kind' => 'trait',
                'methods' => [
                    'scopeByName' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Database\\Eloquent\\Builder::where',
                            'method' => 'where',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoTraitScopedCategory::class => []],
        );

        $this->assertContains(
            'App\\Models\\Traits\\CategoryFilterScope::scopeByName',
            $result['checked_methods'],
        );
    }

    public function test_it_inspects_the_body_of_a_resolved_local_scope_and_blocks_external_effects(): void
    {
        class_exists(DemoScopedCategory::class);

        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => DemoScopedCategory::class.'::filter',
                            'method' => 'filter',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            DemoScopedCategory::class => [
                'file' => 'app/Models/Category.php',
                'methods' => [
                    'scopeFilter' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Support\\Facades\\Mail::send',
                            'method' => 'send',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoScopedCategory::class => []],
        );
    }

    public function test_it_does_not_trust_an_application_defined_method_just_because_it_uses_an_eloquent_name(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => DemoCustomMethodProduct::class.'::firstOrCreate',
                            'method' => 'firstOrCreate',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unverified dependency');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [DemoCustomMethodProduct::class => []],
        );
    }

    public function test_it_allows_the_verified_laravel_redirect_helper_chain(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [
                            [
                                'to' => 'redirect',
                                'method' => 'redirect',
                                'kind' => 'function_call',
                                'confidence' => 'high',
                            ],
                            [
                                'to' => 'Illuminate\\Routing\\Redirector::route',
                                'method' => 'route',
                                'kind' => 'method_call',
                                'confidence' => 'high',
                            ],
                            [
                                'to' => 'Illuminate\\Http\\RedirectResponse::with',
                                'method' => 'with',
                                'kind' => 'method_call',
                                'confidence' => 'high',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_does_not_allow_unmapped_redirect_response_methods(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Http\\RedirectResponse::unverifiedOperation',
                            'method' => 'unverifiedOperation',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unverified dependency');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );
    }

    public function test_it_checks_observers_for_children_created_through_a_local_eloquent_relationship(): void
    {
        $graph = $this->graph([
            'App\\Services\\OrderService' => [
                'file' => 'app/Services/OrderService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'local_variables' => [
                            'order' => ['App\\Models\\Order'],
                        ],
                        'calls' => [[
                            'to' => null,
                            'method' => 'create',
                            'receiver' => '$order->items()',
                            'kind' => 'method_call',
                            'confidence' => 'unresolved',
                        ]],
                    ],
                ],
            ],
            'App\\Models\\Order' => [
                'file' => 'app/Models/Order.php',
                'methods' => [
                    'items' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Order::hasMany',
                            'method' => 'hasMany',
                            'kind' => 'method_call',
                            'receiver' => '$this',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'App\\Observers\\OrderItemObserver' => [
                'file' => 'app/Observers/OrderItemObserver.php',
                'methods' => [
                    'created' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Stock::firstOrCreate',
                            'method' => 'firstOrCreate',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $operation = [
            'name' => 'Create order',
            'entrypoint' => [
                'class' => 'App\\Services\\OrderService',
                'method' => 'create',
                'evidence_id' => 'ev_order_create',
            ],
        ];

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $operation,
            $graph,
            [[
                'id' => 'ev_order_create',
                'symbol' => 'App\\Services\\OrderService::create',
                'source_hash' => 'source-hash',
            ]],
            [
                'App\\Models\\Product' => [],
                'App\\Models\\Order' => [
                    'relationships' => [[
                        'name' => 'items',
                        'type' => 'has_many',
                        'related_model' => 'App\\Models\\OrderItem',
                    ]],
                ],
                'App\\Models\\OrderItem' => [],
                'App\\Models\\Stock' => [],
            ],
            [[
                'source_model' => 'App\\Models\\OrderItem',
                'observer_class' => 'App\\Observers\\OrderItemObserver',
                'events' => ['created'],
                'effects' => [['model' => 'App\\Models\\Stock', 'operations' => ['firstOrCreate']]],
            ]],
        );

        $this->assertContains('App\\Observers\\OrderItemObserver::created', $result['checked_methods']);
    }

    public function test_it_allows_delete_only_on_a_verified_parent_scoped_has_many_relationship(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'parameters' => [[
                            'name' => 'product',
                            'type' => 'App\\Models\\Product',
                        ]],
                        'calls' => [[
                            'to' => null,
                            'method' => 'delete',
                            'receiver' => '$product->components()',
                            'kind' => 'method_call',
                            'confidence' => 'unresolved',
                        ]],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [
                'App\\Models\\Product' => [
                    'relationships' => [[
                        'name' => 'components',
                        'type' => 'has_many',
                        'related_model' => 'App\\Models\\ProductComponent',
                    ]],
                ],
                'App\\Models\\ProductComponent' => [],
            ],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_blocks_delete_on_many_to_many_relationships(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'parameters' => [[
                            'name' => 'product',
                            'type' => 'App\\Models\\Product',
                        ]],
                        'calls' => [[
                            'to' => null,
                            'method' => 'delete',
                            'receiver' => '$product->components()',
                            'kind' => 'method_call',
                            'confidence' => 'unresolved',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unresolved dynamic call');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [
                'App\\Models\\Product' => [
                    'relationships' => [[
                        'name' => 'components',
                        'type' => 'belongs_to_many',
                        'related_model' => 'App\\Models\\ProductComponent',
                    ]],
                ],
                'App\\Models\\ProductComponent' => [],
            ],
        );
    }

    public function test_it_keeps_direct_model_deletes_blocked(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Product::delete',
                            'method' => 'delete',
                            'receiver' => '$product',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );
    }

    public function test_it_discovers_and_checks_observer_side_effects_for_model_creation(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Product::create',
                            'method' => 'create',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'App\\Observers\\ProductObserver' => [
                'file' => 'app/Observers/ProductObserver.php',
                'methods' => [
                    'created' => [
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Stock::firstOrCreate',
                            'method' => 'firstOrCreate',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [
                'App\\Models\\Product' => [],
                'App\\Models\\Stock' => [],
            ],
            [[
                'source_model' => 'App\\Models\\Product',
                'observer_class' => 'App\\Observers\\ProductObserver',
                'events' => ['created'],
                'effects' => [['model' => 'App\\Models\\Stock', 'operations' => ['firstOrCreate']]],
            ]],
        );

        $this->assertContains('App\\Observers\\ProductObserver::created', $result['checked_methods']);
    }

    public function test_it_inspects_overridden_model_methods_instead_of_trusting_eloquent_allowlists(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Product::create',
                            'method' => 'create',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'App\\Models\\Product' => [
                'file' => 'app/Models/Product.php',
                'methods' => [
                    'create' => [
                        'visibility' => 'public',
                        'static' => true,
                        'calls' => [[
                            'to' => 'Illuminate\\Support\\Facades\\Mail::send',
                            'method' => 'send',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );
    }

    public function test_it_inspects_an_application_override_of_a_framework_model_method(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Models\\Product::all',
                            'method' => 'all',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
            'App\\Models\\Product' => [
                'file' => 'app/Models/Product.php',
                'methods' => [
                    'all' => [
                        'visibility' => 'public',
                        'static' => true,
                        'calls' => [[
                            'to' => 'Illuminate\\Support\\Facades\\Mail::send',
                            'method' => 'send',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );
    }

    public function test_it_allows_laravel_gate_authorization_decision_methods(): void
    {
        $methods = [
            'authorize',
            'allows',
            'denies',
            'check',
            'any',
            'none',
            'inspect',
        ];

        $calls = array_map(
            static fn (string $method): array => [
                'to' => 'Illuminate\\Support\\Facades\\Gate::'.$method,
                'method' => $method,
                'kind' => 'static_call',
                'confidence' => 'high',
            ],
            $methods,
        );

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $this->graph([
                'App\\Services\\ProductService' => [
                    'file' => 'app/Services/ProductService.php',
                    'methods' => [
                        'create' => [
                            'source_hash' => 'source-hash',
                            'visibility' => 'public',
                            'static' => false,
                            'calls' => $calls,
                        ],
                    ],
                ],
            ]),
            $this->sourceEvidence(),
            [],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_keeps_payment_gateway_authorization_blocked(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'App\\Services\\PaymentGateway::authorize',
                            'method' => 'authorize',
                            'kind' => 'method_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('blocked side effect');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [],
        );
    }

    public function test_it_does_not_allow_gate_policy_registration_as_a_read_only_check(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => 'Illuminate\\Support\\Facades\\Gate::before',
                            'method' => 'before',
                            'kind' => 'static_call',
                            'confidence' => 'high',
                        ]],
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unverified dependency');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            [],
        );
    }

    public function test_it_blocks_external_mail_and_payment_side_effects(): void
    {
        foreach ([
            ['to' => 'Illuminate\\Support\\Facades\\Mail::send', 'method' => 'send', 'kind' => 'static_call'],
            ['to' => 'App\\Services\\PaymentGateway', 'method' => '__construct', 'kind' => 'construction'],
        ] as $call) {
            $graph = $this->graph([
                'App\\Services\\ProductService' => [
                    'file' => 'app/Services/ProductService.php',
                    'methods' => [
                        'create' => [
                            'source_hash' => 'source-hash',
                            'visibility' => 'public',
                            'static' => false,
                            'calls' => [$call + ['confidence' => 'high']],
                        ],
                    ],
                ],
            ]);

            try {
                app(ApplicationOperationSafetyInspector::class)->assertExecutable(
                    $this->operation(),
                    $graph,
                    $this->sourceEvidence(),
                    ['App\\Models\\Product' => []],
                );
                $this->fail('Expected unsafe operation to be rejected.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('blocked', strtolower($exception->getMessage()));
            }
        }
    }

    public function test_it_allows_pure_multibyte_string_helpers(): void
    {
        $safeFunctions = [
            'mb_strtolower',
            'mb_strtoupper',
            'mb_convert_case',
            'mb_strlen',
            'mb_substr',
            'mb_strpos',
            'mb_stripos',
            'mb_strrpos',
            'mb_strripos',
            'mb_strstr',
            'mb_stristr',
            'mb_strwidth',
            'mb_strimwidth',
            'mb_ord',
            'mb_chr',
            'mb_scrub',
            'mb_check_encoding',
            'mb_detect_encoding',
            'mb_convert_encoding',
            'mb_encode_numericentity',
            'mb_decode_numericentity',
            'mb_encode_mimeheader',
        ];

        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => array_map(
                            static fn (string $function): array => [
                                'to' => $function,
                                'method' => $function,
                                'kind' => 'function_call',
                                'confidence' => 'high',
                            ],
                            $safeFunctions,
                        ),
                    ],
                ],
            ],
        ]);

        $result = app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );

        $this->assertSame('App\\Services\\ProductService::create', $result['entrypoint']);
    }

    public function test_it_does_not_allow_stateful_or_callback_based_multibyte_functions(): void
    {
        foreach ([
            'mb_internal_encoding',
            'mb_substitute_character',
            'mb_parse_str',
            'mb_ereg_replace_callback',
            'application_defined_helper',
        ] as $function) {
            $graph = $this->graph([
                'App\\Services\\ProductService' => [
                    'file' => 'app/Services/ProductService.php',
                    'methods' => [
                        'create' => [
                            'source_hash' => 'source-hash',
                            'visibility' => 'public',
                            'static' => false,
                            'calls' => [[
                                'to' => $function,
                                'method' => $function,
                                'kind' => 'function_call',
                                'confidence' => 'high',
                            ]],
                        ],
                    ],
                ],
            ]);

            try {
                app(ApplicationOperationSafetyInspector::class)->assertExecutable(
                    $this->operation(),
                    $graph,
                    $this->sourceEvidence(),
                    ['App\\Models\\Product' => []],
                );
                $this->fail("Expected {$function}() to remain unverified.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('unverified function '.$function.'()', $exception->getMessage());
            }
        }
    }

    public function test_it_blocks_unresolved_dynamic_calls_and_stale_source_evidence(): void
    {
        $graph = $this->graph([
            'App\\Services\\ProductService' => [
                'file' => 'app/Services/ProductService.php',
                'methods' => [
                    'create' => [
                        'source_hash' => 'source-hash',
                        'visibility' => 'public',
                        'static' => false,
                        'calls' => [[
                            'to' => null,
                            'method' => null,
                            'kind' => 'method_call',
                            'confidence' => 'unresolved',
                        ]],
                    ],
                ],
            ],
        ]);

        try {
            app(ApplicationOperationSafetyInspector::class)->assertExecutable(
                $this->operation(),
                $graph,
                $this->sourceEvidence(),
                ['App\\Models\\Product' => []],
            );
            $this->fail('Expected unresolved dynamic call to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('unresolved dynamic call', $exception->getMessage());
        }

        $graph['symbols']['App\\Services\\ProductService']['methods']['create']['calls'] = [];
        $graph['symbols']['App\\Services\\ProductService']['methods']['create']['source_hash'] = 'changed-source';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('different source code');

        app(ApplicationOperationSafetyInspector::class)->assertExecutable(
            $this->operation(),
            $graph,
            $this->sourceEvidence(),
            ['App\\Models\\Product' => []],
        );
    }

    private function operation(): array
    {
        return [
            'name' => 'Create product',
            'entrypoint' => [
                'class' => 'App\\Services\\ProductService',
                'method' => 'create',
                'evidence_id' => 'ev_product_create',
            ],
        ];
    }

    private function sourceEvidence(): array
    {
        return [[
            'id' => 'ev_product_create',
            'symbol' => 'App\\Services\\ProductService::create',
            'source_hash' => 'source-hash',
        ]];
    }

    private function graph(array $symbols): array
    {
        return [
            'symbols' => $symbols,
            'edges' => [],
        ];
    }
}
