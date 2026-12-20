<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\DatabaseConstraintInspector;
use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCaseMovement;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCaseMovementType;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoConstrainedMovement;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoMovement;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoMovementType;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoSelectableMovement;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTransitionItem;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTransitionItemDirectionEnum;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoLimitedLabel;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use ReflectionMethod;

class DataGenerationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        class_exists(DemoProduct::class);
        class_exists(DemoMovement::class);
        class_exists(DemoCaseMovement::class);
        class_exists(DemoTransitionItem::class);
        class_exists(DemoLimitedLabel::class);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('demo_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->decimal('sale_price', 10, 2)->default(0);
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
        });

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reference VARCHAR NOT NULL,
                type VARCHAR NOT NULL CHECK (type IN ('PURCHASE', 'SALE')),
                subtotal DECIMAL(10, 2) NOT NULL DEFAULT 0
            )
        SQL);

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_constrained_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reference VARCHAR NOT NULL,
                type VARCHAR NOT NULL CHECK (type IN ('PURCHASE', 'SALE', 'ADJUSTMENT'))
            )
        SQL);

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_case_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reference VARCHAR NOT NULL,
                type VARCHAR NOT NULL CHECK (type IN ('PURCHASE', 'SALE'))
            )
        SQL);

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_selectable_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reference VARCHAR NOT NULL,
                type VARCHAR NOT NULL CHECK (type IN ('PURCHASE', 'SALE', 'RETURN', 'TRANSFER', 'ADJUSTMENT'))
            )
        SQL);

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_transition_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                reference VARCHAR NOT NULL,
                direction VARCHAR(3) NOT NULL
            )
        SQL);

        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_limited_labels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                label VARCHAR(3) NOT NULL
            )
        SQL);

        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.batch_size', 2);
        config()->set('demo-data.generation.max_retries', 0);
    }

    public function test_gemini_generates_attributes_from_factory_metadata_without_manual_fields_or_database_writes(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Amstel 269ml lata","sale_price":4.25}]}',
                    ]]],
                ]],
            ]),
        ]);

        $records = app(DataGenerationService::class)->generate($this->profile(count: 1), DemoProduct::class);

        $this->assertSame([
            ['name' => 'Amstel 269ml lata', 'sale_price' => 4.25],
        ], $records);

        Http::assertSent(function (Request $request): bool {
            $schema = $request['generationConfig']['responseSchema'];
            $attributes = $schema['properties']['records']['items']['properties'];
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return array_keys($attributes) === ['name', 'sale_price']
                && ! array_key_exists('email', $attributes)
                && ! array_key_exists('password', $attributes)
                && ! array_key_exists('category_id', $attributes)
                && str_contains($prompt, DemoProduct::class)
                && str_contains($prompt, 'DemoProductFactory')
                && str_contains($prompt, 'sale_price')
                && str_contains($prompt, 'factory default PHP type');
        });

        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
    }

    public function test_gemini_payloads_are_cached_outside_the_database(): void
    {
        config()->set('demo-data.generation.cache', true);
        config()->set('demo-data.generation.cache_store', 'array');
        Cache::store('array')->flush();

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Amstel 269ml lata","sale_price":4.00}]}',
                    ]]],
                ]],
            ]),
        ]);

        $profile = $this->profile(count: 1);
        $service = app(DataGenerationService::class);

        $first = $service->generate($profile, DemoProduct::class);
        $second = $service->generate($profile, DemoProduct::class);

        $this->assertSame($first, $second);
        Http::assertSentCount(1);
        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
    }

    public function test_unknown_fields_from_gemini_are_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Amstel","sale_price":4.00,"unexpected":"no"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown fields');

        app(DataGenerationService::class)->generate($this->profile(count: 1), DemoProduct::class);
    }

    public function test_missing_factory_attributes_in_gemini_response_are_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Amstel"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("missing required field 'sale_price'");

        app(DataGenerationService::class)->generate($this->profile(count: 1), DemoProduct::class);
    }

    public function test_provider_responses_are_split_into_configured_batch_sizes(): void
    {
        config()->set('demo-data.generation.batch_size', 2);

        Http::fake(function (Request $request) {
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $count = str_contains($prompt, 'Generate exactly 2 realistic') ? 2 : 1;
            $records = [];

            for ($i = 0; $i < $count; $i++) {
                $records[] = ['name' => 'Product '.$i, 'sale_price' => 4.50];
            }

            return Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => json_encode(['records' => $records], JSON_THROW_ON_ERROR)]]],
                ]],
            ]);
        });

        $records = app(DataGenerationService::class)->generate($this->profile(count: 3), DemoProduct::class);

        $this->assertCount(3, $records);
        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            $recordsSchema = $request['generationConfig']['responseSchema']['properties']['records'];

            return ! array_key_exists('minItems', $recordsSchema)
                && ! array_key_exists('maxItems', $recordsSchema);
        });
    }

    public function test_provider_batch_record_count_is_still_enforced_locally(): void
    {
        config()->set('demo-data.generation.batch_size', 2);

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Only one","sale_price":4.50}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The provider returned 1 records; 2 were requested.');

        app(DataGenerationService::class)->generate($this->profile(count: 2), DemoProduct::class);
    }

    public function test_fixed_values_override_gemini_generated_values(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"sale_price":8.50}]}',
                    ]]],
                ]],
            ]),
        ]);

        $profile = $this->profile(count: 1);
        $profile['models'][DemoProduct::class]['fixed'] = ['name' => 'Fixed catalog item'];

        $records = app(DataGenerationService::class)->generate($profile, DemoProduct::class);

        $this->assertSame('Fixed catalog item', $records[0]['name']);
        $this->assertSame(8.5, $records[0]['sale_price']);
        Http::assertSent(function (Request $request): bool {
            $attributes = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];

            return ! array_key_exists('name', $attributes) && array_key_exists('sale_price', $attributes);
        });
    }

    public function test_database_check_constraints_are_sent_to_gemini_as_a_strict_enum_without_model_or_factory_hints(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-DB-1001","type":"SALE"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $records = app(DataGenerationService::class)->generate(
            $this->constrainedMovementProfile(),
            DemoConstrainedMovement::class,
        );

        $this->assertSame('SALE', $records[0]['type']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return ($properties['type']['enum'] ?? null) === ['PURCHASE', 'SALE', 'ADJUSTMENT']
                && str_contains($prompt, 'allowed values (strict enum)')
                && str_contains($prompt, 'PURCHASE')
                && str_contains($prompt, 'ADJUSTMENT');
        });

        $this->assertSame(0, DB::connection('sqlite')->table('demo_constrained_movements')->count());
    }

    public function test_database_check_constraint_values_are_validated_before_any_persistence(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-DB-1002","type":"compra_insumos"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("outside the allowed values for 'type'");

        try {
            app(DataGenerationService::class)->generate(
                $this->constrainedMovementProfile(),
                DemoConstrainedMovement::class,
            );
        } finally {
            $this->assertSame(0, DB::connection('sqlite')->table('demo_constrained_movements')->count());
        }
    }

    public function test_fixed_values_outside_database_check_constraints_are_rejected_during_profile_validation(): void
    {
        $profile = $this->constrainedMovementProfile();
        $profile['models'][DemoConstrainedMovement::class]['fixed'] = [
            'type' => 'compra_insumos',
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("fixed value for 'type' is outside the allowed database, model enum, or Factory values");

        app(DataGenerationService::class)->generate($profile, DemoConstrainedMovement::class);
    }

    public function test_factory_selectable_enum_values_are_discovered_without_executing_the_enum_method(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-SEL-1001","type":"SALE"}]}',
                    ]]],
                ]],
            ]),
        ]);

        app(DataGenerationService::class)->generate(
            $this->selectableMovementProfile(),
            DemoSelectableMovement::class,
        );

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];

            return ($properties['type']['enum'] ?? null) === ['PURCHASE', 'SALE', 'ADJUSTMENT'];
        });
    }

    public function test_backed_enum_and_factory_constraints_are_sent_as_a_strict_structured_enum(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-1001","type":"PURCHASE"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $records = app(DataGenerationService::class)->generate($this->movementProfile(), DemoMovement::class);
        $this->assertSame('PURCHASE', $records[0]['type']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return ($properties['type']['enum'] ?? null) === [
                DemoMovementType::PURCHASE->value,
                DemoMovementType::SALE->value,
            ]
                && ! array_key_exists('subtotal', $properties)
                && str_contains($prompt, 'allowed values (strict enum)');
        });
    }

    public function test_generated_values_outside_the_factory_enum_allowlist_are_rejected(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-1002","type":"entrada"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("outside the allowed values for 'type'");

        app(DataGenerationService::class)->generate($this->movementProfile(), DemoMovement::class);
    }

    public function test_postgres_check_array_definitions_are_parsed_as_strict_allowed_values(): void
    {
        $inspector = app(DatabaseConstraintInspector::class);
        $method = new ReflectionMethod($inspector, 'valuesFromCheck');
        $method->setAccessible(true);

        $definition = "CHECK (((type)::text = ANY ((ARRAY['PURCHASE'::character varying, 'SALE'::character varying, 'ADJUSTMENT'::character varying])::text[])))";

        $this->assertSame(
            ['PURCHASE', 'SALE', 'ADJUSTMENT'],
            $method->invoke($inspector, $definition, 'type'),
        );
    }

    public function test_composite_and_logical_check_expressions_are_not_misread_as_finite_enums(): void
    {
        $inspector = app(DatabaseConstraintInspector::class);
        $method = new ReflectionMethod($inspector, 'valuesFromCheck');
        $method->setAccessible(true);

        $this->assertNull($method->invoke(
            $inspector,
            "CHECK ((type IN ('PURCHASE', 'SALE') AND reference <> ''))",
            'type',
        ));

        $this->assertNull($method->invoke(
            $inspector,
            "CHECK ((type IN ('PURCHASE', 'SALE') OR type = 'RETURN'))",
            'type',
        ));

        $this->assertNull($method->invoke(
            $inspector,
            "CHECK (type NOT IN ('PURCHASE', 'SALE'))",
            'type',
        ));
    }

    public function test_multiple_simple_database_checks_are_intersected_strictly(): void
    {
        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_intersection_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type VARCHAR NOT NULL,
                CHECK (type IN ('PURCHASE', 'SALE', 'ADJUSTMENT')),
                CHECK (type IN ('PURCHASE', 'SALE'))
            )
        SQL);

        $model = new DemoConstrainedMovement();
        $model->setTable('demo_intersection_movements');

        $this->assertSame(
            ['PURCHASE', 'SALE'],
            app(DatabaseConstraintInspector::class)->allowedValues($model)['type'],
        );
    }

    public function test_composite_database_check_does_not_create_an_incomplete_allowlist(): void
    {
        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_composite_check_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type VARCHAR NOT NULL,
                reference VARCHAR NOT NULL,
                CHECK (type IN ('PURCHASE', 'SALE') AND reference <> '')
            )
        SQL);

        $model = new DemoConstrainedMovement();
        $model->setTable('demo_composite_check_movements');

        $this->assertSame(
            [],
            app(DatabaseConstraintInspector::class)->allowedValues($model),
        );
    }

    public function test_schema_qualified_sqlite_tables_are_discovered(): void
    {
        $model = new DemoConstrainedMovement();
        $model->setTable('main.demo_constrained_movements');

        $this->assertSame(
            ['PURCHASE', 'SALE', 'ADJUSTMENT'],
            app(DatabaseConstraintInspector::class)->allowedValues($model)['type'] ?? [],
        );
    }

    public function test_contradictory_database_checks_fail_closed(): void
    {
        DB::connection('sqlite')->statement(<<<'SQL'
            CREATE TABLE demo_conflicting_check_movements (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                type VARCHAR NOT NULL,
                CHECK (type IN ('PURCHASE')),
                CHECK (type IN ('SALE'))
            )
        SQL);

        $model = new DemoConstrainedMovement();
        $model->setTable('demo_conflicting_check_movements');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Conflicting finite database constraints were found for column 'type'.");

        app(DatabaseConstraintInspector::class)->allowedValues($model);
    }

    public function test_factory_random_element_of_backed_enum_cases_is_sent_as_a_strict_enum(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-CASE-1001","type":"SALE"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $records = app(DataGenerationService::class)->generate(
            $this->caseMovementProfile(),
            DemoCaseMovement::class,
        );

        $this->assertSame('SALE', $records[0]['type']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];

            return ($properties['type']['enum'] ?? null) === [
                DemoCaseMovementType::PURCHASE->value,
                DemoCaseMovementType::SALE->value,
            ];
        });
    }

    public function test_conventional_model_field_enum_is_discovered_without_an_eloquent_cast_or_factory_contract(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-DIRECTION-1001","direction":"OUT"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $records = app(DataGenerationService::class)->generate(
            $this->transitionItemProfile(),
            DemoTransitionItem::class,
        );

        $this->assertSame('OUT', $records[0]['direction']);

        Http::assertSent(function (Request $request): bool {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'];
            $prompt = $request['contents'][0]['parts'][0]['text'];

            return ($properties['direction']['enum'] ?? null) === [
                DemoTransitionItemDirectionEnum::IN->value,
                DemoTransitionItemDirectionEnum::OUT->value,
            ]
                && str_contains($prompt, 'allowed values (strict enum)');
        });
    }

    public function test_generated_values_outside_a_conventional_model_field_enum_are_rejected_before_persistence(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"reference":"MOV-DIRECTION-1002","direction":"saida"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("outside the allowed values for 'direction'");

        try {
            app(DataGenerationService::class)->generate(
                $this->transitionItemProfile(),
                DemoTransitionItem::class,
            );
        } finally {
            $this->assertSame(0, DB::connection('sqlite')->table('demo_transition_items')->count());
        }
    }

    public function test_database_string_maximum_length_is_passed_to_gemini_and_validated_before_persistence(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"label":"TOOLONG"}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("maximum length of 3 characters for 'label'");

        try {
            app(DataGenerationService::class)->generate(
                $this->limitedLabelProfile(),
                DemoLimitedLabel::class,
            );
        } finally {
            $this->assertSame(0, DB::connection('sqlite')->table('demo_limited_labels')->count());
        }
    }

    private function constrainedMovementProfile(): array
    {
        return [
            'name' => 'database-check-constraint-tests',
            'context' => 'A Brazilian inventory application.',
            'models' => [
                DemoConstrainedMovement::class => [
                    'count' => 1,
                    'context' => 'Inventory movements.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function transitionItemProfile(): array
    {
        return [
            'name' => 'conventional-model-field-enum-tests',
            'context' => 'Inventory movements.',
            'models' => [
                DemoTransitionItem::class => [
                    'count' => 1,
                    'context' => 'Inventory movement items.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function limitedLabelProfile(): array
    {
        return [
            'name' => 'database-string-length-tests',
            'context' => 'A catalog application.',
            'models' => [
                DemoLimitedLabel::class => [
                    'count' => 1,
                    'context' => 'Short category labels.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function caseMovementProfile(): array
    {
        return [
            'name' => 'factory-backed-enum-cases-tests',
            'context' => 'An inventory application.',
            'models' => [
                DemoCaseMovement::class => [
                    'count' => 1,
                    'context' => 'Inventory movements.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function selectableMovementProfile(): array
    {
        return [
            'name' => 'factory-selectable-enum-tests',
            'context' => 'A Brazilian inventory application.',
            'models' => [
                DemoSelectableMovement::class => [
                    'count' => 1,
                    'context' => 'Inventory movements.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function movementProfile(): array
    {
        return [
            'name' => 'movement-enum-tests',
            'context' => 'A Brazilian inventory application.',
            'models' => [
                DemoMovement::class => [
                    'count' => 1,
                    'context' => 'Inventory movements.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }

    private function profile(int $count): array
    {
        return [
            'name' => 'demo-tests',
            'context' => 'A Brazilian beverage catalog for testing.',
            'models' => [
                DemoProduct::class => [
                    'count' => $count,
                    'context' => 'Products sold in a Brazilian beverage store.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [
                        'sale_price' => 'A fictitious sale price in Brazilian reais.',
                    ],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }
}
