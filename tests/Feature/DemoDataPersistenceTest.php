<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Exceptions\UnsafeCleanupException;
use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoStock;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTag;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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

        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.max_retries', 0);

        Http::fake(function (Request $request) {
            $properties = $request['generationConfig']['responseSchema']['properties']['records']['items']['properties'] ?? [];
            $prompt = (string) $request['contents'][0]['parts'][0]['text'];
            $count = preg_match('/Generate exactly (\\d+) realistic/', $prompt, $matches) === 1
                ? (int) $matches[1]
                : 1;
            $records = [];

            for ($index = 0; $index < $count; $index++) {
                $record = [];

                foreach ($properties as $name => $definition) {
                    if (str_starts_with($name, '__demo_data_relation_')
                        && is_array($definition['enum'] ?? null)) {
                        $allowedReferences = array_values(array_filter(
                            $definition['enum'],
                            static fn (mixed $value): bool => is_string($value) && $value !== '__NO_MATCH__',
                        ));
                        $record[$name] = $allowedReferences[0] ?? '__NO_MATCH__';
                        continue;
                    }

                    $record[$name] = match ($definition['type'] ?? 'STRING') {
                        'INTEGER' => $index + 1,
                        'NUMBER' => 12.50 + $index,
                        'BOOLEAN' => true,
                        default => $name === 'name'
                            ? 'Gemini generated item '.$index
                            : 'Generated '.$name.' '.$index,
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
    }

    public function test_it_persists_gemini_factory_records_tracks_them_and_preserves_existing_data_on_cleanup(): void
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
        $this->assertSame('gemini', $run->provider);
        $this->assertSame(5, $run->items()->count());
        $this->assertSame(3, DemoCategory::query()->count());
        $this->assertSame(4, DemoProduct::query()->count());
        $this->assertSame(3, $createdEvents);

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame('cleaned', $run->fresh()->status);
        $staleRun = $run->fresh();
        $cleanedAt = $staleRun->cleaned_at;

        $again = app(DemoDataCleanupService::class)->cleanup($staleRun);

        $this->assertSame('cleaned', $again->status);
        $this->assertEquals($cleanedAt, $again->cleaned_at);
        $this->assertSame(5, $again->items()->count());
        $this->assertDatabaseHas('demo_categories', ['id' => $existingCategory->id, 'name' => 'Existing category'], 'sqlite');
        $this->assertDatabaseHas('demo_products', ['id' => $existingProduct->id, 'name' => 'Existing product'], 'sqlite');
        $this->assertSame(1, DemoCategory::query()->count());
        $this->assertSame(1, DemoProduct::query()->count());
    }

    public function test_gemini_values_override_factory_defaults_and_after_creating_callbacks_run(): void
    {
        $profile = $this->profile();
        $profile['models'][DemoProduct::class]['field_instructions'] = [
            'name' => 'A fictitious product name for a Brazilian beverage catalog.',
        ];
        $profile['models'][DemoProduct::class]['factory_states'] = ['appendAfterCreatingMarker'];

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame(3, DemoProduct::query()
            ->where('name', 'like', 'Gemini generated item% [afterCreating]')
            ->count());
        $this->assertSame(3, $run->items()
            ->where('model_class', DemoProduct::class)
            ->count());

        app(DemoDataCleanupService::class)->cleanup($run);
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

    public function test_cleanup_restores_preexisting_rows_modified_without_eloquent_events(): void
    {
        $product = DemoProduct::factory()->create(['name' => 'Existing inventory product']);
        $stock = DemoStock::factory()->create([
            'product_id' => $product->getKey(),
            'quantity' => 8,
        ]);

        $run = DemoDataRun::query()->create([
            'profile_name' => 'snapshot-test',
            'provider' => 'test',
            'environment' => 'testing',
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);

        $retrievedEvents = 0;
        Event::listen('eloquent.retrieved: '.DemoStock::class, function () use (&$retrievedEvents): void {
            $retrievedEvents++;
        });

        $context = new DemoDataRunContext($run, 'sqlite');
        $context->snapshotExistingModelRows(DemoStock::class);
        $this->assertSame(0, $retrievedEvents, 'Snapshotting must not dispatch Eloquent retrieved events.');

        // Query-builder increments bypass model updating/saved events.
        DB::connection('sqlite')->table('demo_stocks')
            ->where('id', $stock->getKey())
            ->increment('quantity', 17);

        $this->assertDatabaseHas('demo_stocks', [
            'id' => $stock->getKey(),
            'quantity' => 25,
        ], 'sqlite');

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertDatabaseHas('demo_stocks', [
            'id' => $stock->getKey(),
            'quantity' => 8,
        ], 'sqlite');
        $this->assertSame('cleaned', $run->fresh()->status);
        $this->assertArrayNotHasKey('workflow_model_snapshots', $run->fresh()->metadata ?? []);
    }

    public function test_sensitive_factory_attributes_cannot_be_enabled_with_field_instructions(): void
    {
        $profile = $this->profile();
        $profile['models'][DemoProduct::class]['field_instructions'] = [
            'email' => 'Generate an email address.',
        ];

        try {
            app(DemoDataPersister::class)->generate($profile);
            $this->fail('Expected validation to reject a sensitive factory attribute.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('email', $exception->getMessage());
        }

        $this->assertSame(0, DemoProduct::query()->count());
    }

    public function test_models_created_inside_factory_callbacks_are_tracked_and_removed_with_the_run(): void
    {
        $profile = $this->profile();
        $profile['models'][DemoCategory::class]['count'] = 0;
        $profile['models'][DemoProduct::class]['count'] = 1;
        $profile['models'][DemoProduct::class]['relationships'] = [];
        $profile['models'][DemoProduct::class]['factory_states'] = ['createStockAfterCreating'];

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame(1, DemoProduct::query()->count());
        $this->assertSame(1, DemoStock::query()->count());
        $this->assertSame(1, $run->items()->where('model_class', DemoProduct::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', DemoStock::class)->count());

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame(0, DemoProduct::query()->count());
        $this->assertSame(0, DemoStock::query()->count());
    }

    public function test_factory_only_models_can_run_without_any_gemini_generated_scalar_fields(): void
    {
        $profile = [
            'name' => 'factory-only-lifecycle',
            'models' => [
                DemoStock::class => [
                    'enabled' => true,
                    'count' => 1,
                    'fixed' => [],
                    'exclude' => ['quantity'],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];

        $run = app(DemoDataPersister::class)->generate($profile);

        $this->assertSame(1, DemoStock::query()->count());
        $this->assertSame(1, DemoProduct::query()->count(), 'The nested factory relationship must still execute.');
        $this->assertSame(1, $run->items()->where('model_class', DemoStock::class)->count());
        $this->assertSame(1, $run->items()->where('model_class', DemoProduct::class)->count());
        Http::assertNothingSent();

        app(DemoDataCleanupService::class)->cleanup($run);

        $this->assertSame(0, DemoStock::query()->count());
        $this->assertSame(0, DemoProduct::query()->count());
    }

    private function profile(): array
    {
        return [
            'name' => 'persistence-tests',
            'context' => 'A fictitious product catalog for automated tests.',
            'models' => [
                DemoCategory::class => [
                    'count' => 2,
                    'context' => 'Product category.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                DemoProduct::class => [
                    'count' => 3,
                    'context' => 'Retail products.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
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
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ];
    }
}
