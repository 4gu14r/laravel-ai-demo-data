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
        $this->assertArrayHasKey('name', $product['suggested_fields']);
        $this->assertArrayNotHasKey('password', $product['suggested_fields']);
        $this->assertArrayNotHasKey('email', $product['suggested_fields']);
        $this->assertSame('credential or authentication field', $product['excluded_fields']['password']);
        $this->assertSame('personal or contact information', $product['excluded_fields']['email']);
        $this->assertContains('category_id', $product['foreign_keys'][0]['columns'] ?? []);
        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('demo_categories')->count());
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

    public function test_discovery_profile_does_not_enable_any_ai_fields_by_default(): void
    {
        $discovery = app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures',
            'Aguiar\LaravelAiDemoData\Tests\Fixtures',
        );

        $profile = app(ProfileManager::class)->fromDiscovery($discovery);
        $product = $profile['models'][DemoProduct::class];

        $this->assertSame(0, $product['count']);
        $this->assertSame([], $product['fields']);
        $this->assertArrayHasKey('name', $product['suggested_fields']);
        $this->assertContains('password', $product['exclude']);
    }

    public function test_profile_validation_accepts_fields_and_orders_belongs_to_dependencies(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 10,
                    'fields' => ['name' => ['type' => 'string', 'description' => 'Product name.']],
                    'relationships' => [
                        'category' => ['type' => 'belongs_to', 'model' => DemoCategory::class],
                    ],
                ],
                DemoCategory::class => [
                    'count' => 4,
                    'fields' => ['name' => ['type' => 'string', 'description' => 'Category name.']],
                ],
            ],
        ];

        $order = app(ProfileManager::class)->validate($profile);

        $this->assertSame([DemoCategory::class, DemoProduct::class], $order);
    }

    public function test_profile_validation_requires_an_explicit_target_for_morph_to_relations(): void
    {
        $profile = [
            'models' => [
                DemoComment::class => [
                    'count' => 2,
                    'fields' => ['content' => ['type' => 'string', 'description' => 'Comment body.']],
                    'relationships' => [
                        'commentable' => ['type' => 'morph_to', 'model' => DemoProduct::class],
                    ],
                ],
            ],
        ];

        $this->assertSame([DemoComment::class], app(ProfileManager::class)->validate($profile));
    }

    public function test_profile_validation_rejects_unknown_and_sensitive_ai_fields(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 1,
                    'fields' => [
                        'not_a_column' => ['type' => 'string'],
                        'password' => ['type' => 'string'],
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

    public function test_profile_validation_rejects_circular_model_dependencies(): void
    {
        $profile = [
            'models' => [
                DemoProduct::class => [
                    'count' => 1,
                    'fields' => [],
                    'relationships' => [
                        'category' => ['type' => 'belongs_to', 'model' => DemoCategory::class],
                    ],
                ],
                DemoCategory::class => [
                    'count' => 1,
                    'fields' => [],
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
