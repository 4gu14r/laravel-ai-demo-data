<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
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
