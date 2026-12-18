<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoStock;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTag;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Aguiar\LaravelAiDemoData\Exceptions\UnsafeCleanupException;
use InvalidArgumentException;

class DemoDataPersistenceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
            $table->decimal('sale_price', 10, 2)->default(0);
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->foreignId('category_id')->nullable()->constrained('demo_categories');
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

        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])->assertExitCode(0);

        config()->set('demo-data.provider', 'faker');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.faker.locale', 'pt_BR');
    }

    public function test_it_persists_factory_records_tracks_them_and_preserves_existing_data_on_cleanup(): void
    {
        $existingCategory = DemoCategory::factory()->create(['name' => 'Existing category']);
        $existingProduct = DemoProduct::factory()->create([
            'name' => 'Existing product',
            'category_id' => $existingCategory->id,
        ]);

        $createdEvents = 0;
        Event::listen('eloquent.created: '.DemoProduct::class, function () use (&$createdEvents): void {
            $createdEvents++;
        });

        $run = app(DemoDataPersister::class)->generate($this->profile());

        $this->assertSame('completed', $run->status);
        $this->assertSame(5, $run->items()->count());
        $this->assertSame(3, DemoCategory::query()->count());
        $this->assertSame(4, DemoProduct::query()->count());
        $this->assertSame(3, $createdEvents);

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $run->fresh()->status);
        $this->assertDatabaseHas('demo_categories', ['id' => $existingCategory->id, 'name' => 'Existing category'], 'sqlite');
        $this->assertDatabaseHas('demo_products', ['id' => $existingProduct->id, 'name' => 'Existing product'], 'sqlite');
        $this->assertSame(1, DemoCategory::query()->count());
        $this->assertSame(1, DemoProduct::query()->count());
    }

    public function test_cleanup_detaches_only_pivot_links_created_by_the_run(): void
    {
        $existingTag = DemoTag::factory()->create(['name' => 'Existing tag']);

        $profile = $this->profile();
        $profile['models'][DemoProduct::class]['relationships']['tags'] = [
            'type' => 'belongs_to_many',
            'model' => DemoTag::class,
            'strategy' => 'existing',
            'count' => 1,
        ];

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame(3, $run->relations()->count());
        $this->assertSame(3, DB::connection('sqlite')->table('demo_product_tag')->count());

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame(0, DB::connection('sqlite')->table('demo_product_tag')->count());
        $this->assertDatabaseHas('demo_tags', ['id' => $existingTag->id], 'sqlite');
    }

    public function test_cleanup_refuses_to_delete_a_generated_model_still_referenced_by_external_data(): void
    {
        $run = app(DemoDataPersister::class)->generate($this->profile());

        $generatedProductId = $run->items()
            ->where('model_class', DemoProduct::class)
            ->value('model_id');

        DemoStock::factory()->create([
            'product_id' => $generatedProductId,
            'quantity' => 7,
        ]);

        try {
            app(DemoDataCleanupService::class)->cleanup($run);
            $this->fail('Expected cleanup to refuse external references.');
        } catch (UnsafeCleanupException $exception) {
            $this->assertStringContainsString('still references demo_products', $exception->getMessage());
        }

        $this->assertSame('completed', $run->fresh()->status);
        $this->assertDatabaseHas('demo_products', ['id' => $generatedProductId], 'sqlite');
    }

    public function test_a_failed_generation_does_not_create_business_records_or_leave_a_successful_run(): void
    {
        $profile = $this->profile();
        $profile['models'][DemoProduct::class]['fields']['email'] = [
            'type' => 'string',
            'description' => 'A sample email.',
        ];

        try {
            app(DemoDataPersister::class)->generate($profile);
            $this->fail('Expected sensitive field validation to fail.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
        }

        $this->assertSame(0, DemoProduct::query()->count());
    }

    private function profile(): array
    {
        return [
            'name' => 'persistence-tests',
            'models' => [
                DemoCategory::class => [
                    'count' => 2,
                    'fields' => [
                        'name' => ['type' => 'string', 'description' => 'A fictitious product category.'],
                    ],
                ],
                DemoProduct::class => [
                    'count' => 3,
                    'fields' => [
                        'name' => ['type' => 'string', 'description' => 'A fictitious product name.'],
                        'sale_price' => ['type' => 'number', 'minimum' => 1, 'maximum' => 50],
                    ],
                    'relationships' => [
                        'category' => [
                            'type' => 'belongs_to',
                            'model' => DemoCategory::class,
                            'strategy' => 'generated',
                        ],
                    ],
                ],
                DemoTag::class => [
                    'count' => 0,
                    'fields' => [],
                ],
            ],
        ];
    }
}
