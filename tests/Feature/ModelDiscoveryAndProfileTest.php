<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoRecord;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoStatus;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\ConventionDemoWorkflow;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoComment;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ModelDiscoveryAndProfileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DemoProduct.php declares all related fixture models.
        class_exists(DemoProduct::class);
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

        $schema->create('demo_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('owner_product_id')->nullable();
        });

        $schema->create('demo_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->foreignId('category_id')->nullable()->constrained('demo_categories');
            $table->timestamps();
        });

        $schema->create('demo_stocks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('demo_products');
            $table->integer('quantity');
        });

        $schema->create('demo_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });

        $schema->create('demo_product_tag', function (Blueprint $table): void {
            $table->foreignId('product_id')->constrained('demo_products');
            $table->foreignId('tag_id')->constrained('demo_tags');
        });

        $schema->create('demo_comments', function (Blueprint $table): void {
            $table->id();
            $table->morphs('commentable');
            $table->text('content');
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
    }

    public function test_interface_free_factory_conventions_are_discovered_and_validated(): void
    {
        $factory = app(FactoryDefinitionInspector::class)->inspect(ConventionDemoRecord::class);

        $this->assertTrue($factory['available'], $factory['error'] ?? 'Factory inspection failed.');
        $this->assertSame(ConventionDemoWorkflow::class, $factory['workflow_class']);
        $this->assertSame([
            ConventionDemoStatus::OPEN->value,
            ConventionDemoStatus::CLOSED->value,
        ], $factory['attributes']['status']['allowed_values']);
        $this->assertArrayNotHasKey('subtotal', $factory['attributes']);
        $this->assertSame('marked as an application-calculated field by its factory', $factory['skipped_attributes']['subtotal']);
        $this->assertArrayHasKey('lines', $factory['payload_schema']);

        $order = app(ProfileManager::class)->validate([
            'models' => [
                ConventionDemoRecord::class => [
                    'enabled' => true,
                    'count' => 1,
                    'relationships' => [],
                ],
            ],
        ]);

        $this->assertSame([ConventionDemoRecord::class], $order);
    }

    public function test_discovery_reads_models_columns_foreign_keys_and_relationships_without_inserting_data(): void
    {
        $result = app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures',
            'Aguiar\LaravelAiDemoData\Tests\Fixtures',
        );

        $product = $result['models'][DemoProduct::class];

        $this->assertSame('demo_products', $product['table']);
        $this->assertTrue($product['factory']['available']);
        $this->assertArrayHasKey('name', $product['factory']['attributes']);
        $this->assertArrayNotHasKey('password', $product['factory']['attributes']);
        $this->assertArrayNotHasKey('email', $product['factory']['attributes']);
        $this->assertSame('credential or authentication field', $product['excluded_fields']['password']);
        $this->assertSame('personal or contact information', $product['excluded_fields']['email']);
        $this->assertContains('category_id', $product['foreign_keys'][0]['columns'] ?? []);
        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('demo_categories')->count(), 'Discovery must not expand or persist nested factories.');
    }

    public function test_discovery_identifies_belongs_to_has_many_and_many_to_many_relations(): void
    {
        $result = app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures',
            'Aguiar\LaravelAiDemoData\Tests\Fixtures',
        );

        $relationships = collect($result['models'][DemoProduct::class]['relationships'])->keyBy('name');

        $this->assertSame('belongs_to', $relationships['category']['type']);
        $this->assertSame('has_many', $relationships['stocks']['type']);
        $this->assertSame('belongs_to_many', $relationships['tags']['type']);
    }

    public function test_discovery_profile_enables_factory_models_and_comments_models_without_factories(): void
    {
        $discovery = app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures',
            'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures',
        );

        $manager = app(ProfileManager::class);
        $profile = $manager->fromDiscovery($discovery);
        $product = $profile['models'][DemoProduct::class];

        $this->assertTrue($product['enabled']);
        $this->assertSame(1, $product['count']);
        $this->assertArrayNotHasKey('fields', $product);
        $this->assertContains('name', $product['discovered_attributes']);
        $this->assertContains('password', $product['exclude']);
        $this->assertArrayNotHasKey(DemoComment::class, $profile['models']);
        $this->assertArrayHasKey(DemoComment::class, $profile['_discovered_without_factory']);

        $generatedPhp = $manager->toPhp($profile);
        $this->assertStringContainsString('DemoComment::class => [', $generatedPhp);
        $this->assertStringContainsString("'enabled' => false", $generatedPhp);
        $this->assertStringNotContainsString('_discovered_without_factory', $generatedPhp);
        $this->assertSame(0, DB::connection('sqlite')->table('demo_categories')->count(), 'Building the starter profile must not create factory relationships.');
    }

    public function test_profile_validation_uses_factories_and_orders_belongs_to_dependencies(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 10,
                    'relationships' => [
                        'category' => ['type' => 'belongs_to', 'model' => DemoCategory::class],
                    ],
                ],
                DemoCategory::class => [
                    'count' => 4,
                ],
            ],
        ];

        $order = app(ProfileManager::class)->validate($profile);

        $this->assertSame([DemoCategory::class, DemoProduct::class], $order);
    }

    public function test_disabled_models_are_not_included_in_the_generation_order(): void
    {
        $profile = [
            'models' => [
                DemoComment::class => [
                    'enabled' => false,
                    'count' => 0,
                    'relationships' => [
                        'commentable' => ['type' => 'morph_to', 'model' => DemoProduct::class],
                    ],
                ],
                DemoCategory::class => [
                    'enabled' => true,
                    'count' => 1,
                ],
            ],
        ];

        $this->assertSame([DemoCategory::class], app(ProfileManager::class)->validate($profile));
    }

    public function test_profile_validation_rejects_unknown_and_sensitive_factory_instructions(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 1,
                    'field_instructions' => [
                        'not_a_column' => 'Unknown attribute.',
                        'password' => 'Sensitive attribute.',
                    ],
                ],
            ],
        ];

        try {
            app(ProfileManager::class)->validate($profile);
            $this->fail('Expected an invalid profile exception.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('not_a_column', $exception->getMessage());
            $this->assertStringContainsString('password', $exception->getMessage());
        }
    }

    public function test_profile_validation_requires_a_factory_for_selected_models(): void
    {
        $profile = [
            'models' => [
                DemoComment::class => [
                    'count' => 2,
                ],
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must use Laravel\'s HasFactory trait');

        app(ProfileManager::class)->validate($profile);
    }

    public function test_profile_validation_rejects_circular_model_dependencies(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 1,
                    'relationships' => [
                        'category' => ['type' => 'belongs_to', 'model' => DemoCategory::class],
                    ],
                ],
                DemoCategory::class => [
                    'count' => 1,
                    'relationships' => [
                        'owner' => ['type' => 'belongs_to', 'model' => DemoProduct::class],
                    ],
                ],
            ],
        ];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular model dependencies detected');

        app(ProfileManager::class)->validate($profile);
    }
}
