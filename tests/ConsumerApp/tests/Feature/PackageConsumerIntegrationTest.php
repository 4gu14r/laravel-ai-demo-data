<?php

declare(strict_types=1);

namespace Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeAnalyzer;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Discovery\DatabaseConstraintInspector;
use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PackageConsumerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clean_laravel_application_generates_and_safely_cleans_gemini_factory_data(): void
    {
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.generation.cache', false);

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $count = preg_match('/Generate exactly (\\d+) realistic/', $prompt, $matches) === 1
                ? (int) $matches[1]
                : 1;
            $isCategory = str_contains($prompt, 'model '.Category::class.'.');
            $isProduct = str_contains($prompt, 'model '.Product::class.'.');
            $categoryNames = ['Alimentos', 'Bebidas', 'Produtos de Limpeza'];
            $productNames = ['Arroz Agulhinha 5kg', 'Refrigerante de Cola 2L', 'Detergente Neutro 500ml'];
            $records = [];

            for ($index = 0; $index < $count; $index++) {
                $record = [];

                foreach ($properties as $name => $definition) {
                    if (is_array($definition['enum'] ?? null) && $definition['enum'] !== []) {
                        $values = $definition['enum'];

                        if (str_starts_with($name, '__demo_data_relation_')) {
                            $catalogReferences = array_values(array_filter(
                                $values,
                                static fn (string $value): bool => $value !== '__NO_MATCH__',
                            ));
                            $record[$name] = $catalogReferences[$index % count($catalogReferences)];
                        } elseif ($name === 'direction') {
                            $record[$name] = $values[count($values) - 1];
                        } else {
                            $record[$name] = $values[0];
                        }
                        continue;
                    }

                    if ($name === 'name' && $isCategory) {
                        $record[$name] = $categoryNames[$index % count($categoryNames)];
                        continue;
                    }

                    if ($name === 'name' && $isProduct) {
                        $record[$name] = $productNames[$index % count($productNames)];
                        continue;
                    }

                    $record[$name] = match ($definition['type'] ?? 'STRING') {
                        'INTEGER' => $index + 1,
                        'NUMBER' => 19.90 + $index,
                        'BOOLEAN' => true,
                        default => 'Gemini catalog item '.$index,
                    };
                }

                $records[] = $record;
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

        $originalCategory = Category::factory()->create();

        $databaseValues = app(DatabaseConstraintInspector::class)->allowedValues(new Product());
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame(['GOODS', 'SERVICES', 'ARCHIVED'], $databaseValues['type'] ?? []);

            $qualifiedProduct = new Product();
            $qualifiedProduct->setTable('public.products');
            $qualifiedValues = app(DatabaseConstraintInspector::class)->allowedValues($qualifiedProduct);

            $this->assertSame(['GOODS', 'SERVICES', 'ARCHIVED'], $qualifiedValues['type'] ?? []);

            $qualifiedFactory = app(FactoryDefinitionInspector::class)->inspect($qualifiedProduct);
            $this->assertSame(['GOODS', 'SERVICES'], $qualifiedFactory['attributes']['type']['allowed_values'] ?? []);
        }

        $factory = app(FactoryDefinitionInspector::class)->inspect(Product::class);
        $this->assertSame(['GOODS', 'SERVICES'], $factory['attributes']['type']['allowed_values'] ?? []);
        $this->assertSame(['IN', 'OUT'], $factory['attributes']['direction']['allowed_values'] ?? []);

        // PostgreSQL enforces and reports VARCHAR(n) bounds. SQLite's type
        // affinity intentionally discards the declared length in this migration.
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->assertSame(3, $factory['attributes']['direction']['max_length'] ?? null);
        }

        $this->artisan('demo-data:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $this->artisan('demo-data:discover')
            ->assertSuccessful()
            ->expectsOutputToContain('Models with Laravel factories:');

        $this->assertSame(1, Category::query()->count(), 'Discovery must not persist nested factory relationships.');
        $this->assertSame(0, Product::query()->count());

        $profile = [
            'name' => 'consumer-catalog',
            'context' => 'A small fictitious retail catalog for a consumer application integration test.',
            'workflow_analysis' => [
                'project_understanding' => [
                    'domain_identity' => [
                        'industry' => 'Grocery retail',
                        'application_purpose' => 'Manage a small grocery product catalog.',
                        'business_model' => 'Retail product sales.',
                        'primary_entities' => ['Products', 'Categories'],
                        'domain_vocabulary' => ['groceries', 'beverages', 'cleaning products'],
                        'evidence_ids' => [],
                        'confidence' => 'high',
                    ],
                ],
            ],
            'models' => [
                Category::class => [
                    'count' => 3,
                    'context' => 'Fictitious product categories.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [
                        'name' => 'Use concise fictitious category names.',
                    ],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                Product::class => [
                    'count' => 5,
                    'context' => 'Fictitious packaged retail products.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [
                        'name' => 'Use realistic fictitious product names.',
                    ],
                    'factory_states' => [],
                    'relationships' => [
                        'category' => [
                            'type' => 'belongs_to',
                            'model' => Category::class,
                            'strategy' => 'generated',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ];

        file_put_contents(
            base_path(config('demo-data.profile_path', 'config/demo-data-profile.php')),
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($profile, true).";\n",
        );

        $this->artisan('demo-data:validate-profile')->assertSuccessful();
        $this->assertSame(1, Category::query()->count(), 'Profile validation must not persist factory relationships.');

        $this->artisan('demo-data:generate', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(1, Category::query()->count(), 'A dry run must not persist nested factory relationships.');
        $this->assertSame(0, Product::query()->count());

        $this->artisan('demo-data:generate')->assertSuccessful();

        $firstRun = DemoDataRun::query()->latest('id')->firstOrFail();

        $this->assertSame('completed', $firstRun->status);
        $this->assertSame('gemini', $firstRun->provider);
        $this->assertSame(4, Category::query()->count());
        $this->assertSame(5, Product::query()->count());
        $this->assertSame(
            ['GOODS'],
            Product::query()->distinct()->orderBy('type')->pluck('type')->all(),
        );
        $this->assertSame(
            ['OUT'],
            Product::query()->distinct()->orderBy('direction')->pluck('direction')->all(),
        );

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $relationshipField = $properties['__demo_data_relation_category'] ?? [];

            return ($properties['type']['enum'] ?? null) === ['GOODS', 'SERVICES']
                && ($properties['direction']['enum'] ?? null) === ['IN', 'OUT']
                && ($relationshipField['enum'] ?? []) !== []
                && str_contains($prompt, 'SEMANTIC RELATIONSHIP SELECTION')
                && str_contains($prompt, '"name":"Alimentos"')
                && str_contains($prompt, '"name":"Bebidas"')
                && str_contains($prompt, '"name":"Produtos de Limpeza"')
                && str_contains($prompt, 'Grocery retail')
                && ! str_contains($prompt, '"id"')
                && ! str_contains($prompt, 'category_id');
        });

        $products = Product::query()->with('category')->orderBy('id')->get();
        $this->assertSame(
            ['Alimentos', 'Bebidas', 'Produtos de Limpeza', 'Alimentos', 'Bebidas'],
            $products->map(fn (Product $product): string => $product->category->name)->all(),
            'Each product must be linked to the exact semantically selected generated category, not a random category.',
        );

        $this->artisan('demo-data:generate')->assertExitCode(1);

        $this->artisan('demo-data:generate', ['--new-run' => true])
            ->assertSuccessful();

        $secondRun = DemoDataRun::query()->latest('id')->firstOrFail();
        $this->assertNotSame($firstRun->getKey(), $secondRun->getKey());

        $trackedCategory = $firstRun->items()
            ->where('model_class', Category::class)
            ->firstOrFail();

        $externalProduct = Product::factory()->create([
            'category_id' => $trackedCategory->model_id,
        ]);
        $externalChildCategory = Category::factory()->create([
            'parent_id' => $trackedCategory->model_id,
        ]);

        $this->artisan('demo-data:clear', ['--run' => $firstRun->getKey()])
            ->assertExitCode(1);

        $this->assertDatabaseHas('products', ['id' => $externalProduct->getKey()]);
        $this->assertDatabaseHas('categories', ['id' => $externalChildCategory->getKey()]);

        $externalProduct->delete();

        $this->artisan('demo-data:clear', ['--run' => $firstRun->getKey()])
            ->assertExitCode(1);

        $this->assertDatabaseHas('categories', ['id' => $externalChildCategory->getKey()]);

        $externalChildCategory->delete();

        $this->artisan('demo-data:clear', ['--run' => $firstRun->getKey()])
            ->assertSuccessful();

        $this->assertSame('cleaned', $firstRun->fresh()->status);
        $this->assertDatabaseHas('categories', ['id' => $originalCategory->getKey()]);
        $this->assertSame(4, Category::query()->count());
        $this->assertSame(5, Product::query()->count());

        $this->artisan('demo-data:clear', ['--run' => $secondRun->getKey()])
            ->assertSuccessful();

        $this->assertSame(1, Category::query()->count());
        $this->assertSame(0, Product::query()->count());
        $this->assertDatabaseHas('categories', ['id' => $originalCategory->getKey()]);
    }

    public function test_generation_stops_when_no_generated_catalog_record_is_a_semantic_match(): void
    {
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.generation.cache', false);

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $isCategory = str_contains($prompt, 'model '.Category::class.'.');
            $records = [];

            foreach ($properties as $name => $definition) {
                if ($name === '__demo_data_relation_category') {
                    $records[0][$name] = '__NO_MATCH__';
                } elseif ($name === 'name' && $isCategory) {
                    $records[0][$name] = 'Produtos de Limpeza';
                } elseif (is_array($definition['enum'] ?? null) && $definition['enum'] !== []) {
                    $records[0][$name] = $definition['enum'][0];
                } else {
                    $records[0][$name] = match ($definition['type'] ?? 'STRING') {
                        'INTEGER' => 1,
                        'NUMBER' => 10.50,
                        'BOOLEAN' => true,
                        default => 'Fictitious product',
                    };
                }
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => [$records[0]]], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $profile = [
            'name' => 'consumer-no-semantic-category-match',
            'context' => 'A fictitious grocery retail catalog.',
            'models' => [
                Category::class => [
                    'count' => 1,
                    'context' => 'Product categories.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                Product::class => [
                    'count' => 1,
                    'context' => 'Grocery products.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [
                        'category' => [
                            'type' => 'belongs_to',
                            'model' => Category::class,
                            'strategy' => 'generated',
                            'required' => true,
                        ],
                    ],
                ],
            ],
        ];

        file_put_contents(
            base_path(config('demo-data.profile_path', 'config/demo-data-profile.php')),
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($profile, true).";\n",
        );

        $this->artisan('demo-data:generate', ['--dry-run' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain('could not find a semantically valid generated');

        $this->assertSame(0, Category::query()->count());
        $this->assertSame(0, Product::query()->count());
    }

    public function test_factory_first_mode_ignores_legacy_controller_workflow_with_form_request_parameter(): void
    {
        config()->set('demo-data.generation.domain_workflows', false);
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.analysis.max_evidence_methods', 100);
        config()->set('demo-data.analysis.max_total_chars', 100000);

        $graph = app(ApplicationCodeAnalyzer::class)->discover();
        $evidenceResult = app(ApplicationCodeEvidenceCollector::class)->collect($graph);
        $entryEvidence = null;

        foreach ($evidenceResult['evidence'] as $evidence) {
            if (($evidence['symbol'] ?? null) === \App\Http\Controllers\ProductController::class.'::store') {
                $entryEvidence = $evidence;
                break;
            }
        }

        $this->assertIsArray($entryEvidence, 'The consumer fixture controller must be discovered as application source.');
        $this->assertSame('request', $entryEvidence['parameters'][0]['name']);
        $this->assertSame(
            \App\Http\Requests\Product\StoreProductRequest::class,
            $entryEvidence['parameters'][0]['type'],
        );

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $count = preg_match('/Generate exactly (\\d+) realistic/', $prompt, $matches) === 1
                ? max(1, (int) $matches[1])
                : 1;
            $records = [];

            for ($index = 0; $index < $count; $index++) {
                $record = [];

                foreach ($properties as $field => $fieldDefinition) {
                    if (is_array($fieldDefinition['enum'] ?? null) && $fieldDefinition['enum'] !== []) {
                        $record[$field] = $fieldDefinition['enum'][0];
                        continue;
                    }

                    $record[$field] = match ($fieldDefinition['type'] ?? 'STRING') {
                        'INTEGER' => $index + 1,
                        'NUMBER' => 10.50 + $index,
                        'BOOLEAN' => true,
                        default => 'Fictitious '.$field.' '.($index + 1),
                    };
                }

                $records[] = $record;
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

        $this->artisan('demo-data:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $operation = [
            'name' => 'Cadastrar Produto',
            'purpose' => 'Create a product through the consumer application controller.',
            'entrypoint' => [
                'class' => \App\Http\Controllers\ProductController::class,
                'method' => 'store',
                'evidence_id' => $entryEvidence['id'],
            ],
            'evidence_ids' => [$entryEvidence['id']],
            'depends_on' => [],
            'preconditions' => [],
            'produces_models' => [Product::class],
            'modifies_models' => [],
            'side_effects' => [],
            'invariants' => [],
            'state_transitions' => [],
        ];

        $profile = [
            'name' => 'legacy-controller-workflow-profile',
            'context' => 'A fictitious product catalog.',
            'models' => [
                Category::class => [
                    'count' => 1,
                    'context' => 'Fictitious product categories.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                Product::class => [
                    'count' => 1,
                    'context' => 'Fictitious retail products.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [
                        'category' => [
                            'type' => 'belongs_to',
                            'model' => Category::class,
                            'strategy' => 'generated',
                            'required' => true,
                        ],
                    ],
                ],
            ],
            'workflow_analysis' => [
                'observers' => [],
                'derived_models' => [],
                'aggregate_children' => [],
                'domain_understanding' => ['operations' => [$operation]],
                'source_evidence' => [[
                    'id' => $entryEvidence['id'],
                    'symbol' => $entryEvidence['symbol'],
                    'file' => $entryEvidence['file'],
                    'start_line' => $entryEvidence['start_line'],
                    'end_line' => $entryEvidence['end_line'],
                    'source_hash' => $entryEvidence['source_hash'],
                    'parameters' => $entryEvidence['parameters'],
                    'return_type' => $entryEvidence['return_type'],
                    'calls' => $entryEvidence['calls'],
                ]],
                'scenario_plan' => [
                    'status' => 'validated',
                    'scenario_name' => 'Legacy controller scenario',
                    'goal' => 'Create one fictitious product.',
                    'steps' => [[
                        'sequence' => 1,
                        'operation' => 'Cadastrar Produto',
                        'rationale' => 'This profile was created by an older package version.',
                    ]],
                    'model_roles' => [],
                ],
            ],
        ];

        file_put_contents(
            base_path(config('demo-data.profile_path', 'config/demo-data-profile.php')),
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($profile, true).";\n",
        );

        $this->artisan('demo-data:validate-profile')->assertSuccessful();
        $this->artisan('demo-data:generate')->assertSuccessful();

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(1, Category::query()->count());
        $this->assertFalse(\App\Http\Controllers\ProductController::$called);
        $this->assertSame('completed', DemoDataRun::query()->latest('id')->value('status'));
    }

    public function test_dry_run_rejects_an_invalid_enum_value_without_writing_to_the_database(): void
    {
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.generation.cache', false);

        $this->artisan('demo-data:install', ['--no-interaction' => true])
            ->assertSuccessful();

        $profile = [
            'name' => 'consumer-invalid-enum-dry-run',
            'context' => 'A fictitious retail catalog.',
            'models' => [
                Product::class => [
                    'count' => 1,
                    'context' => 'A fictitious retail product.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];

        file_put_contents(
            base_path(config('demo-data.profile_path', 'config/demo-data-profile.php')),
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($profile, true).";\n",
        );

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $record = [];

            foreach ($properties as $name => $definition) {
                if ($name === 'direction') {
                    // Simulate a provider that ignores the structured enum schema.
                    $record[$name] = 'saida';
                    continue;
                }

                if (is_array($definition['enum'] ?? null) && $definition['enum'] !== []) {
                    $record[$name] = $definition['enum'][0];
                    continue;
                }

                $record[$name] = match ($definition['type'] ?? 'STRING') {
                    'INTEGER' => 1,
                    'NUMBER' => 1.25,
                    'BOOLEAN' => true,
                    default => 'Fictitious demo product',
                };
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => json_encode(['records' => [$record]], JSON_THROW_ON_ERROR),
                    ]]],
                ]],
            ]);
        });

        $this->artisan('demo-data:generate', ['--dry-run' => true])
            ->assertExitCode(1)
            ->expectsOutputToContain("outside the allowed values for 'direction'");

        $this->assertSame(0, Product::query()->count(), 'An invalid dry run must not write any product.');
    }
}
