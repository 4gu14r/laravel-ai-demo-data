<?php

declare(strict_types=1);

namespace Tests\Feature;

use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PackageConsumerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_clean_laravel_application_can_generate_and_safely_clean_faker_data(): void
    {
        config()->set('demo-data.provider', 'faker');
        config()->set('demo-data.faker.seed', 20261219);

        $originalCategory = Category::factory()->create();

        $this->artisan('demo-data:install', ['--provider' => 'faker'])
            ->assertSuccessful();

        $this->artisan('demo-data:discover')
            ->assertSuccessful();

        $profile = [
            'name' => 'consumer-catalog',
            'context' => 'A disposable consumer application integration test.',
            'models' => [
                Category::class => [
                    'count' => 3,
                    'fields' => [
                        'name' => ['type' => 'string', 'faker' => 'word', 'max_length' => 80],
                    ],
                    'fixed' => [],
                    'exclude' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
                Product::class => [
                    'count' => 5,
                    'fields' => [
                        'name' => ['type' => 'string', 'faker' => 'product_name', 'max_length' => 120],
                    ],
                    'fixed' => [],
                    'exclude' => [],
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
        $this->artisan('demo-data:generate')->assertSuccessful();

        $firstRun = DemoDataRun::query()->latest('id')->firstOrFail();

        $this->assertSame('completed', $firstRun->status);
        $this->assertSame(3, Category::query()->count() - 1);
        $this->assertSame(5, Product::query()->count());

        foreach (Product::query()->get() as $product) {
            $this->assertNotNull($product->category);
        }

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
}
