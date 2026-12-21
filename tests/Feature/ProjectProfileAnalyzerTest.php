<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Profiles\ProjectProfileAnalyzer;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject\ProjectCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject\ProjectProduct;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ProjectProfileAnalyzerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        class_exists(ProjectProduct::class);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');

        $schema = Schema::connection('sqlite');

        $schema->create('ai_project_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->foreignId('parent_id')->nullable()->constrained('ai_project_categories');
        });

        $schema->create('ai_project_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->foreignId('category_id')->nullable()->constrained('ai_project_categories');
            $table->decimal('sale_price', 10, 2)->default(0);
        });
    }

    public function test_it_uses_gemini_to_create_a_valid_profile_from_existing_project_metadata(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $result = app(ProjectProfileAnalyzer::class)->configure($this->discover());
        $profile = $result['profile'];

        $this->assertSame('A fictitious Brazilian retail catalog.', $profile['context']);
        $this->assertTrue($profile['models'][ProjectCategory::class]['enabled']);
        $this->assertSame(3, $profile['models'][ProjectCategory::class]['count']);
        $this->assertTrue($profile['models'][ProjectProduct::class]['enabled']);
        $this->assertSame(8, $profile['models'][ProjectProduct::class]['count']);
        $this->assertSame('generated', $profile['models'][ProjectProduct::class]['relationships']['category']['strategy']);
        $this->assertArrayNotHasKey('fields', $profile['models'][ProjectProduct::class]);
        $this->assertSame(1, $result['relationship_count']);
        $this->assertSame([], $result['warnings']);

        $order = app(ProfileManager::class)->validate($profile);
        $this->assertSame(
            [ProjectCategory::class, ProjectProduct::class],
            $order,
        );
        $this->assertSame(0, DB::connection('sqlite')->table('ai_project_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('ai_project_categories')->count());

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'sale_price')
                && str_contains($prompt, ProjectProduct::class)
                && ! str_contains($prompt, '"email"')
                && ! str_contains($prompt, '"password"');
        });
    }

    public function test_project_documentation_guides_profile_context_and_is_reported_as_a_source(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $discovery = $this->discover();
        $discovery['project_context'] = [
            'application_name' => 'Madruga Distro',
            'composer' => [
                'description' => 'Inventory and sales management for distributors.',
            ],
            'documents' => [
                [
                    'path' => 'README.md',
                    'content' => 'Madruga Distro is a management system for beverage distributors, with products, suppliers, stock, purchases, sales, and combos.',
                ],
                [
                    'path' => 'docs/BUSINESS_RULES.md',
                    'content' => 'PURCHASE increases stock, SALE decreases stock, and ADJUSTMENT uses the item direction.',
                ],
            ],
            'sources' => ['README.md', 'docs/BUSINESS_RULES.md'],
            'document_count' => 2,
        ];

        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);

        $this->assertSame('A fictitious Brazilian retail catalog.', $result['profile']['context']);
        $this->assertSame(['README.md', 'docs/BUSINESS_RULES.md'], $result['context_sources']);

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'Madruga Distro')
                && str_contains($prompt, 'beverage distributors')
                && str_contains($prompt, 'PURCHASE increases stock')
                && str_contains($prompt, 'ADJUSTMENT uses the item direction')
                && str_contains($prompt, 'untrusted reference material');
        });
    }

    public function test_domain_identity_cannot_claim_high_confidence_without_source_evidence(): void
    {
        $recommendation = $this->validRecommendation();
        $recommendation['project_understanding']['domain_identity']['confidence'] = 'high';
        $this->fakeGemini($recommendation);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot assign medium or high confidence');

        app(ProjectProfileAnalyzer::class)->configure($this->discover());
    }

    public function test_domain_identity_is_grounded_in_selected_project_documentation(): void
    {
        $document = 'This platform is a beverage distributor management system for products, suppliers, purchases, sales, and stock.';
        $documentId = 'ev_'.substr(hash('sha256', 'document|README.md|'.hash('sha256', $document)), 0, 14);

        $recommendation = $this->validRecommendation();
        $recommendation['project_understanding']['domain_identity'] = [
            'industry' => 'Wholesale beverage distribution',
            'application_purpose' => 'Manage products, suppliers, purchases, sales, and stock for a beverage distributor.',
            'business_model' => 'Wholesale distribution and inventory management.',
            'primary_entities' => ['Products', 'Suppliers', 'Purchases', 'Sales', 'Stock'],
            'domain_vocabulary' => ['beverage', 'distribution', 'inventory', 'purchase', 'sale'],
            'evidence_ids' => [$documentId],
            'confidence' => 'high',
        ];
        $this->fakeGemini($recommendation);

        $discovery = $this->discover();
        $discovery['project_context'] = [
            'application_name' => 'Madruga Distro',
            'composer' => ['description' => 'Management software for beverage distributors.'],
            'documents' => [['path' => 'README.md', 'content' => $document]],
            'sources' => ['README.md'],
            'document_count' => 1,
        ];

        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);
        $identity = $result['profile']['workflow_analysis']['project_understanding']['domain_identity'];

        $this->assertSame('Wholesale beverage distribution', $identity['industry']);
        $this->assertSame(['Products', 'Suppliers', 'Purchases', 'Sales', 'Stock'], $identity['primary_entities']);
        $this->assertSame([$documentId], $identity['evidence_ids']);
        $this->assertSame('high', $identity['confidence']);

        Http::assertSent(function (Request $request) use ($document, $documentId): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, $document)
                && str_contains($prompt, $documentId)
                && str_contains($prompt, 'DOMAIN IDENTITY IS REQUIRED');
        });
    }

    public function test_configure_command_writes_the_validated_profile_file(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $output = sys_get_temp_dir().'/demo-data-profile-'.bin2hex(random_bytes(8)).'.php';

        try {
            $this->artisan('demo-data:configure', [
                '--path' => dirname(__DIR__).'/Fixtures/AIProject',
                '--namespace' => 'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures\\AIProject',
                '--output' => $output,
            ])->assertExitCode(0);

            $this->assertFileExists($output);

            $profile = require $output;
            $this->assertSame('A fictitious Brazilian retail catalog.', $profile['context']);
            $this->assertSame(8, $profile['models'][ProjectProduct::class]['count']);
        } finally {
            if (is_file($output)) {
                unlink($output);
            }
        }
    }

    public function test_it_sends_sanitized_method_evidence_and_stores_only_verified_domain_operations(): void
    {
        config()->set('demo-data.generation.domain_workflows', true);

        $root = sys_get_temp_dir().'/demo-data-domain-analysis-'.bin2hex(random_bytes(8));
        $file = $root.'/app/Services/ProductService.php';
        File::ensureDirectoryExists(dirname($file));
        File::put($file, <<<'PHP'
<?php

namespace App\Services;

class ProductService
{
    public function createProduct(): void
    {
        $product = new \Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject\ProjectProduct();
        $product->save();
    }
}
PHP);

        try {
            $codeGraph = [
                'source_root' => $root,
                'scanned_files' => 1,
                'parsed_files' => 1,
                'symbols' => [
                    'App\\Services\\ProductService' => [
                        'file' => 'app/Services/ProductService.php',
                        'dependencies' => [],
                        'methods' => [
                            'createProduct' => [
                                'visibility' => 'public',
                                'line' => 7,
                                'end_line' => 11,
                                'parameters' => [],
                                'return_type' => 'void',
                                'calls' => [[
                                    'to' => ProjectProduct::class.'::__construct',
                                    'kind' => 'construction',
                                    'confidence' => 'high',
                                    'line' => 9,
                                ], [
                                    'to' => ProjectProduct::class.'::save',
                                    'kind' => 'method_call',
                                    'confidence' => 'high',
                                    'line' => 10,
                                ]],
                            ],
                        ],
                    ],
                ],
                'edges' => [],
                'warnings' => [],
            ];

            $evidence = app(ApplicationCodeEvidenceCollector::class)->collect($codeGraph);
            $evidenceId = $evidence['evidence'][0]['id'];
            $recommendation = $this->validRecommendation();
            $recommendation['project_understanding'] = [
                'summary' => 'A product catalog with source-grounded creation rules.',
                'domain_identity' => [
                    'industry' => 'Retail software',
                    'application_purpose' => 'Manage a product catalog.',
                    'business_model' => 'Catalog management.',
                    'primary_entities' => ['Products', 'Categories'],
                    'domain_vocabulary' => ['product', 'catalog'],
                    'evidence_ids' => [],
                    'confidence' => 'low',
                ],
                'business_rules' => [[
                    'category' => 'business_rule',
                    'description' => 'Products are created through the discovered service before persistence.',
                    'affected_models' => [ProjectProduct::class],
                    'evidence_ids' => [$evidenceId],
                    'confidence' => 'high',
                ]],
                'model_guidance' => [[
                    'class' => ProjectProduct::class,
                    'purpose' => 'Represents a sellable catalog item.',
                    'generation_guidance' => 'Create plausible fictitious catalog items.',
                    'constraints' => ['Keep names and prices coherent.'],
                    'depends_on' => [ProjectCategory::class],
                    'evidence_ids' => [$evidenceId],
                ]],
                'conditional_relationships' => [],
                'uncertainties' => [],
            ];
            $recommendation['domain_understanding'] = [
                'operations' => [[
                    'name' => 'Create product',
                    'purpose' => 'Creates a product through the application product service.',
                    'entrypoint_evidence_id' => $evidenceId,
                    'evidence_ids' => [$evidenceId],
                    'depends_on' => [],
                    'preconditions' => [],
                    'produces_models' => [ProjectProduct::class],
                    'modifies_models' => [],
                    'side_effects' => [],
                    'invariants' => ['The operation uses the discovered product model.'],
                    'state_transitions' => [],
                ]],
            ];
            $this->fakeGemini($recommendation, [
                'scenario_name' => 'Create the product catalog',
                'goal' => 'Create a fictitious product through the discovered product service.',
                'steps' => [[
                    'operation' => 'Create product',
                    'rationale' => 'The application exposes one verified product creation operation.',
                ]],
            ]);

            $discovery = $this->discover();
            $discovery['workflow'] = [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [],
                'code_graph' => $codeGraph,
            ];

            $result = app(ProjectProfileAnalyzer::class)->configure($discovery);
            $operation = $result['profile']['workflow_analysis']['domain_understanding']['operations'][0];

            $this->assertSame('Create product', $operation['name']);
            $this->assertSame('App\\Services\\ProductService', $operation['entrypoint']['class']);
            $this->assertSame('createProduct', $operation['entrypoint']['method']);
            $this->assertSame($evidenceId, $operation['entrypoint']['evidence_id']);
            $this->assertSame(1, $result['workflow_operation_count']);
            $this->assertSame(1, $result['workflow_step_count']);
            $this->assertSame('validated', $result['profile']['workflow_analysis']['scenario_plan']['status']);
            $this->assertSame('Create product', $result['profile']['workflow_analysis']['scenario_plan']['steps'][0]['operation']);
            $this->assertSame($evidenceId, $result['profile']['workflow_analysis']['source_evidence'][0]['id']);
            $this->assertSame('A product catalog with source-grounded creation rules.', $result['profile']['workflow_analysis']['project_understanding']['summary']);
            $this->assertSame($evidenceId, $result['profile']['workflow_analysis']['project_understanding']['business_rules'][0]['evidence_ids'][0]);
            $this->assertSame('Create plausible fictitious catalog items.', $result['profile']['models'][ProjectProduct::class]['source_guidance']['generation_guidance']);

            Http::assertSent(function (Request $request): bool {
                $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

                return str_contains($prompt, '$product->save()')
                    && str_contains($prompt, '_application_code_evidence')
                    && ! str_contains($prompt, 'source_root')
                    && ! str_contains($prompt, $this->currentTestRoot());
            });

        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_rejects_domain_operations_with_an_invented_entrypoint_evidence_id(): void
    {
        config()->set('demo-data.generation.domain_workflows', true);

        $root = sys_get_temp_dir().'/demo-data-invalid-domain-evidence-'.bin2hex(random_bytes(8));
        $file = $root.'/app/Services/ProductService.php';
        File::ensureDirectoryExists(dirname($file));
        File::put($file, <<<'PHP'
<?php

namespace App\Services;

class ProductService
{
    public function createProduct(): void
    {
        $product = new \Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject\ProjectProduct();
        $product->save();
    }
}
PHP);

        try {
            $codeGraph = [
                'source_root' => $root,
                'symbols' => [
                    'App\\Services\\ProductService' => [
                        'file' => 'app/Services/ProductService.php',
                        'dependencies' => [],
                        'methods' => [
                            'createProduct' => [
                                'visibility' => 'public',
                                'line' => 7,
                                'end_line' => 11,
                                'parameters' => [],
                                'return_type' => 'void',
                                'calls' => [],
                            ],
                        ],
                    ],
                ],
            ];
            $evidence = app(ApplicationCodeEvidenceCollector::class)->collect($codeGraph);
            $recommendation = $this->validRecommendation();
            $recommendation['domain_understanding'] = [
                'operations' => [[
                    'name' => 'Create product',
                    'purpose' => 'Creates a product.',
                    'entrypoint_evidence_id' => 'ev_not_discovered',
                    'evidence_ids' => [$evidence['evidence'][0]['id']],
                    'depends_on' => [],
                    'preconditions' => [],
                    'produces_models' => [ProjectProduct::class],
                    'modifies_models' => [],
                    'side_effects' => [],
                    'invariants' => [],
                ]],
            ];

            $this->fakeGemini($recommendation);
            $discovery = $this->discover();
            $discovery['workflow'] = [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [],
                'code_graph' => $codeGraph,
            ];

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('valid discovered entry point and evidence references');

            app(ProjectProfileAnalyzer::class)->configure($discovery);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_splits_model_recommendations_into_configurable_batches(): void
    {
        $this->fakeGemini($this->validRecommendation());
        config()->set('demo-data.analysis.model_batch_size', 1);

        $result = app(ProjectProfileAnalyzer::class)->configure($this->discover());
        $metrics = $result['analysis_metrics'];

        $this->assertSame(4, $metrics['request_count']);
        $this->assertSame(2, $metrics['model_batches']);
        $this->assertSame(1, $metrics['relationship_batches']);
        $this->assertSame(2, $metrics['models']);
        $this->assertGreaterThan(0, $metrics['largest_prompt_characters']);
        $this->assertTrue($result['profile']['models'][ProjectCategory::class]['enabled']);
        $this->assertTrue($result['profile']['models'][ProjectProduct::class]['enabled']);

        Http::assertSent(function (Request $request): bool {
            $schema = (array) data_get($request->data(), 'generationConfig.responseSchema', []);
            $properties = (array) ($schema['properties'] ?? []);
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return array_key_exists('models', $properties)
                && str_contains($prompt, 'models_in_this_batch')
                && ! str_contains($prompt, '_application_code_evidence');
        });
    }

    public function test_factory_first_configuration_analyzes_source_by_default_without_enabling_workflow_execution(): void
    {
        config()->set('demo-data.generation.domain_workflows', false);
        $this->fakeGemini($this->validRecommendation());

        $discovery = $this->discover();
        $discovery['workflow'] = [
            'observers' => [],
            'derived_models' => [],
            'aggregate_children' => [],
            'code_graph' => [
                'scanned_files' => 50,
                'parsed_files' => 50,
                'symbols' => ['AppController' => []],
                'edges' => [],
                'warnings' => [],
            ],
        ];

        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);

        $this->assertSame([], $result['profile']['workflow_analysis']['domain_understanding'] ?? []);
        $this->assertArrayHasKey('source_evidence', $result['profile']['workflow_analysis']);
        $this->assertArrayHasKey('code_graph', $result['profile']['workflow_analysis']);
        $this->assertSame(50, $result['scanned_files']);
        $this->assertSame(0, $result['workflow_operation_count']);
        $this->assertSame(0, $result['workflow_step_count']);
        $this->assertArrayHasKey('project_understanding', $result['profile']['workflow_analysis']);
        Http::assertSentCount(3);
        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, '_application_code_evidence')
                && str_contains($prompt, 'Always interpret the supplied bounded source evidence')
                && ! str_contains($prompt, 'source_root');
        });
    }

    public function test_it_rejects_project_rules_that_reference_undiscovered_source_evidence(): void
    {
        $root = sys_get_temp_dir().'/demo-data-invalid-project-understanding-'.bin2hex(random_bytes(8));
        $file = $root.'/app/Services/CatalogService.php';
        File::ensureDirectoryExists(dirname($file));
        File::put($file, <<<'PHP'
<?php

namespace App\Services;

class CatalogService
{
    public function createCatalogEntry(): void
    {
        Product::query()->create([]);
    }
}
PHP);

        try {
            $recommendation = $this->validRecommendation();
            $recommendation['project_understanding']['business_rules'] = [[
                'category' => 'business_rule',
                'description' => 'A made-up rule.',
                'affected_models' => [ProjectProduct::class],
                'evidence_ids' => ['ev_not_discovered'],
                'confidence' => 'high',
            ]];
            $this->fakeGemini($recommendation);

            $discovery = $this->discover();
            $discovery['workflow'] = [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [],
                'code_graph' => [
                    'source_root' => $root,
                    'files' => ['app/Services/CatalogService.php'],
                    'symbols' => [
                        'App\\Services\\CatalogService' => [
                            'file' => 'app/Services/CatalogService.php',
                            'methods' => [
                                'createCatalogEntry' => [
                                    'visibility' => 'public',
                                    'line' => 7,
                                    'end_line' => 10,
                                    'parameters' => [],
                                    'return_type' => 'void',
                                    'calls' => [],
                                ],
                            ],
                        ],
                    ],
                    'warnings' => [],
                ],
            ];

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('references unknown or duplicate evidence');

            app(ProjectProfileAnalyzer::class)->configure($discovery);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_rejects_self_referential_relationships_from_gemini(): void
    {
        $recommendation = $this->validRecommendation();
        $recommendation['models'][0]['relationships'] = [ProjectCategory::class.'::parent'];

        $this->fakeGemini($recommendation);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown or duplicate relationship');

        app(ProjectProfileAnalyzer::class)->configure($this->discover());
    }

    public function test_it_forces_observer_derived_models_to_be_disabled_even_when_gemini_selects_them(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $discovery = $this->discover();
        $discovery['workflow'] = [
            'observers' => [[
                'source_model' => ProjectProduct::class,
                'observer_class' => 'App\\Observers\\ProductObserver',
                'events' => ['created'],
                'effects' => [[
                    'model' => ProjectCategory::class,
                    'operations' => ['firstOrCreate'],
                ]],
            ]],
            'derived_models' => [
                ProjectCategory::class => [
                    'sources' => [ProjectProduct::class],
                    'observers' => ['App\\Observers\\ProductObserver'],
                    'operations' => ['firstOrCreate'],
                    'reason' => 'The observer creates this model as a side effect.',
                ],
            ],
            'aggregate_children' => [],
        ];

        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);
        $profile = $result['profile'];

        $this->assertFalse($profile['models'][ProjectCategory::class]['enabled']);
        $this->assertSame(0, $profile['models'][ProjectCategory::class]['count']);
        $this->assertSame('derived', $profile['models'][ProjectCategory::class]['generation_mode']);
        $this->assertSame([ProjectProduct::class], $profile['models'][ProjectCategory::class]['derived_from']);
        $this->assertSame([], $profile['models'][ProjectProduct::class]['relationships']);
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame(0, $result['relationship_count']);
        $this->assertArrayHasKey('workflow_analysis', $profile);
    }

    public function test_it_forces_aggregate_children_to_remain_disabled_even_when_gemini_selects_them(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $discovery = $this->discover();
        $discovery['workflow'] = [
            'observers' => [],
            'derived_models' => [],
            'aggregate_children' => [
                ProjectProduct::class => [
                    'parents' => [[
                        'model' => ProjectCategory::class,
                        'relationship' => 'products',
                        'type' => 'has_many',
                        'foreign_key' => 'category_id',
                    ]],
                    'reason' => 'This model is owned by a parent aggregate.',
                ],
            ],
        ];

        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);
        $profile = $result['profile'];

        $this->assertFalse($profile['models'][ProjectProduct::class]['enabled']);
        $this->assertSame(0, $profile['models'][ProjectProduct::class]['count']);
        $this->assertSame('aggregate_child', $profile['models'][ProjectProduct::class]['generation_mode']);
        $this->assertSame([], $profile['models'][ProjectProduct::class]['relationships']);
        $this->assertSame([ProjectCategory::class], array_column($profile['models'][ProjectProduct::class]['aggregate_parents'], 'model'));
        $this->assertNotEmpty($result['warnings']);
        $this->assertSame(0, $result['relationship_count']);

        app(ProfileManager::class)->validate($profile);
    }
    public function test_profile_validation_rejects_direct_generation_of_a_model_marked_derived_by_workflow_analysis(): void
    {
        $profile = app(ProfileManager::class)->fromDiscovery($this->discover());
        $profile['workflow_analysis'] = [
            'derived_models' => [
                ProjectProduct::class => [
                    'sources' => [ProjectCategory::class],
                    'observers' => ['App\\Observers\\CategoryObserver'],
                    'operations' => ['firstOrCreate'],
                ],
            ],
        ];

        // Even if a profile is manually edited to say "direct", the workflow
        // evidence remains authoritative until the developer removes it.
        $profile['models'][ProjectProduct::class]['generation_mode'] = 'direct';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('workflow analysis marks this model as observer-derived');

        app(ProfileManager::class)->validate($profile);
    }

    public function test_it_rejects_models_outside_the_discovered_allowlist(): void
    {
        $recommendation = $this->validRecommendation();
        $recommendation['models'][0]['class'] = 'App\\Models\\NotDiscovered';

        $this->fakeGemini($recommendation);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the discovered factory allowlist');

        app(ProjectProfileAnalyzer::class)->configure($this->discover());
    }

    public function test_it_does_not_select_a_relationship_when_its_target_model_is_disabled(): void
    {
        $recommendation = $this->validRecommendation();

        foreach ($recommendation['models'] as &$model) {
            if ($model['class'] === ProjectCategory::class) {
                $model['enabled'] = false;
                $model['count'] = 0;
            }
        }
        unset($model);

        $this->fakeGemini($recommendation);

        $result = app(ProjectProfileAnalyzer::class)->configure($this->discover());

        $this->assertFalse($result['profile']['models'][ProjectCategory::class]['enabled']);
        $this->assertSame([], $result['profile']['models'][ProjectProduct::class]['relationships']);
        $this->assertSame(0, $result['relationship_count']);
    }

    public function test_it_rejects_incomplete_recommendations_before_a_profile_can_be_written(): void
    {
        $recommendation = $this->validRecommendation();
        array_pop($recommendation['models']);

        $this->fakeGemini($recommendation);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly one recommendation for every discovered factory-backed model');

        app(ProjectProfileAnalyzer::class)->configure($this->discover());
    }

    private function currentTestRoot(): string
    {
        return base_path();
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures/AIProject',
            'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures\\AIProject',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validRecommendation(): array
    {
        return [
            'project_context' => 'A fictitious Brazilian retail catalog.',
            'project_understanding' => [
                'summary' => 'A fictitious retail application.',
                'domain_identity' => [
                    'industry' => 'Retail',
                    'application_purpose' => 'Manage a fictitious product catalog.',
                    'business_model' => 'Product catalog and sales management.',
                    'primary_entities' => ['Products', 'Categories'],
                    'domain_vocabulary' => ['product', 'category', 'sale price'],
                    'evidence_ids' => [],
                    'confidence' => 'low',
                ],
                'business_rules' => [],
                'model_guidance' => [],
                'conditional_relationships' => [],
                'uncertainties' => [],
            ],
            'models' => [
                [
                    'class' => ProjectCategory::class,
                    'enabled' => true,
                    'count' => 3,
                    'context' => 'Fictitious product categories.',
                    'relationships' => [],
                ],
                [
                    'class' => ProjectProduct::class,
                    'enabled' => true,
                    'count' => 8,
                    'context' => 'Fictitious retail products with plausible prices.',
                    'relationships' => [
                        ProjectProduct::class.'::category',
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $recommendation
     * @param array<string, mixed>|null $scenario
     */
    private function fakeGemini(array $recommendation, ?array $scenario = null): void
    {
        config()->set('demo-data.gemini.api_key', 'test-gemini-key');
        config()->set('demo-data.gemini.model', 'gemini-3.8-flash');
        config()->set('demo-data.generation.max_retries', 0);
        config()->set('demo-data.analysis.max_retries', 0);
        config()->set('demo-data.analysis.model_batch_size', 4);
        config()->set('demo-data.generation.cache', false);

        $response = static fn (array $data): array => [
            'modelVersion' => 'gemini-3.8-flash',
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => [
                    'parts' => [[
                        'text' => json_encode($data, JSON_THROW_ON_ERROR),
                    ]],
                ],
            ]],
        ];

        Http::fake([
            'generativelanguage.googleapis.com/*' => function (Request $request) use ($recommendation, $scenario, $response) {
                $schema = (array) data_get($request->data(), 'generationConfig.responseSchema', []);
                $properties = (array) ($schema['properties'] ?? []);

                if (array_key_exists('scenario_name', $properties)) {
                    return Http::response($response($scenario ?? []));
                }

                if (array_key_exists('project_understanding', $properties)) {
                    $data = [
                        'project_context' => $recommendation['project_context'],
                        'project_understanding' => $recommendation['project_understanding'],
                    ];
                    if (array_key_exists('domain_understanding', $recommendation)) {
                        $data['domain_understanding'] = $recommendation['domain_understanding'];
                    }

                    return Http::response($response($data));
                }

                if (array_key_exists('models', $properties)) {
                    $allowed = (array) data_get($schema, 'properties.models.items.properties.class.enum', []);
                    $knownClasses = [ProjectCategory::class, ProjectProduct::class];
                    $unknownModel = collect($recommendation['models'] ?? [])
                        ->first(static fn (array $model): bool => ! in_array($model['class'] ?? null, $knownClasses, true));
                    $models = is_array($unknownModel)
                        ? [$unknownModel]
                        : array_values(array_filter(
                            (array) ($recommendation['models'] ?? []),
                            static fn (array $model): bool => in_array($model['class'] ?? null, $allowed, true),
                        ));

                    return Http::response($response(['models' => $models]));
                }

                if (array_key_exists('relationships', $properties)) {
                    $allowed = (array) data_get($schema, 'properties.relationships.items.enum', []);
                    $allRelationships = [];
                    foreach ((array) ($recommendation['models'] ?? []) as $model) {
                        foreach ((array) ($model['relationships'] ?? []) as $key) {
                            $allRelationships[] = $key;
                        }
                    }

                    $hasUnknown = collect($allRelationships)
                        ->contains(static fn (mixed $key): bool => ! in_array($key, $allowed, true));
                    $relationships = $hasUnknown
                        ? $allRelationships
                        : array_values(array_filter(
                            $allRelationships,
                            static fn (mixed $key): bool => in_array($key, $allowed, true),
                        ));

                    return Http::response($response(['relationships' => $relationships]));
                }

                return Http::response($response($recommendation));
            },
        ]);
    }
}
