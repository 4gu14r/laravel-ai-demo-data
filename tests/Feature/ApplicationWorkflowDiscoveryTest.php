<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ApplicationWorkflowDiscoveryTest extends TestCase
{
    public function test_it_discovers_observer_model_writes_without_executing_application_code(): void
    {
        $root = sys_get_temp_dir().'/demo-data-workflow-'.bin2hex(random_bytes(8));
        $provider = $root.'/app/Providers/AppServiceProvider.php';
        $observer = $root.'/app/Observers/MovementObserver.php';
        $marker = $root.'/application-code-was-executed';

        File::ensureDirectoryExists(dirname($provider));
        File::ensureDirectoryExists(dirname($observer));

        File::put($provider, <<<'PHP'
<?php

namespace App\Providers;

use App\Models\Movement;
use App\Observers\MovementObserver;

class AppServiceProvider
{
    public function boot(): void
    {
        // Example from old documentation: FakeModel::observe(FakeObserver::class).
        Movement::observe(MovementObserver::class);
        file_put_contents(__DIR__.'/../../application-code-was-executed', 'booted');
    }
}
PHP);

        File::put($observer, <<<'PHP'
<?php

namespace App\Observers;

use App\Models\Movement;
use App\Models\Stock;

class MovementObserver
{
    private const DOCUMENTATION_EXAMPLE = 'Stock::create([]);';

    public function __construct()
    {
        file_put_contents(__DIR__.'/../../application-code-was-executed', 'constructed');
    }

    public function created(Movement $movement): void
    {
        Stock::firstOrCreate(
            ['product_id' => $movement->product_id],
            ['quantity' => 0],
        );
    }

    public function updated(Movement $movement): void
    {
        Stock::query()->where('product_id', $movement->product_id)->increment('quantity', 1);
    }

    public function deleted(Movement $movement): void
    {
        Stock::query()->where('product_id', $movement->product_id)->decrement('quantity', 1);
    }
}
PHP);

        try {
            $result = app(ApplicationWorkflowDiscovery::class)->discover([
                'App\\Models\\Movement' => ['factory' => ['available' => true], 'relationships' => []],
                'App\\Models\\Stock' => ['factory' => ['available' => true], 'relationships' => []],
            ], $root);

            $this->assertCount(1, $result['observers']);
            $this->assertSame('App\\Models\\Movement', $result['observers'][0]['source_model']);
            $this->assertSame('App\\Observers\\MovementObserver', $result['observers'][0]['observer_class']);
            $this->assertSame(['created', 'deleted', 'updated'], $result['observers'][0]['events']);
            $this->assertSame('App\\Models\\Stock', $result['observers'][0]['effects'][0]['model']);
            $this->assertSame(['firstOrCreate'], $result['observers'][0]['effects'][0]['operations']);

            $this->assertSame(
                ['App\\Models\\Movement'],
                $result['derived_models']['App\\Models\\Stock']['sources'],
            );
            $this->assertFileDoesNotExist($marker);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_identifies_factory_backed_has_many_targets_as_aggregate_children(): void
    {
        $root = sys_get_temp_dir().'/demo-data-aggregate-factory-'.bin2hex(random_bytes(8));

        try {
            $models = [
                'App\\Models\\Transition' => [
                    'factory' => ['available' => true, 'class' => 'Database\\Factories\\TransitionFactory'],
                    'relationships' => [[
                        'name' => 'items',
                        'type' => 'has_many',
                        'related_model' => 'App\\Models\\TransitionItem',
                        'foreign_key' => 'transition_id',
                    ]],
                ],
                'App\\Models\\TransitionItem' => [
                    'factory' => ['available' => true, 'class' => 'Database\\Factories\\TransitionItemFactory'],
                    'relationships' => [],
                ],
            ];

            $result = app(ApplicationWorkflowDiscovery::class)->discover($models, $root);

            $this->assertArrayHasKey('App\\Models\\TransitionItem', $result['aggregate_children']);

            $profile = app(ProfileManager::class)->fromDiscovery([
                'models' => $models,
                'workflow' => $result,
            ]);

            $itemSettings = $profile['models']['App\\Models\\TransitionItem'];

            $this->assertFalse($itemSettings['enabled']);
            $this->assertSame(0, $itemSettings['count']);
            $this->assertSame('aggregate_child', $itemSettings['generation_mode']);
            $this->assertNotEmpty($itemSettings['aggregate_parents']);
            $this->assertStringContainsString('parent aggregate', $itemSettings['generation_reason']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_keeps_factory_backed_catalog_models_independent_for_ordinary_has_many_relations(): void
    {
        $root = sys_get_temp_dir().'/demo-data-catalog-relation-'.bin2hex(random_bytes(8));

        try {
            $result = app(ApplicationWorkflowDiscovery::class)->discover([
                'App\\Models\\Category' => [
                    'factory' => ['available' => true],
                    'relationships' => [[
                        'name' => 'products',
                        'type' => 'has_many',
                        'related_model' => 'App\\Models\\Product',
                        'foreign_key' => 'category_id',
                    ]],
                ],
                'App\\Models\\Product' => [
                    'factory' => ['available' => true],
                    'relationships' => [[
                        'name' => 'category',
                        'type' => 'belongs_to',
                        'related_model' => 'App\\Models\\Category',
                        'foreign_key' => 'category_id',
                    ]],
                ],
            ], $root);

            $this->assertArrayNotHasKey('App\\Models\\Product', $result['aggregate_children']);

            $profile = app(ProfileManager::class)->fromDiscovery([
                'models' => [
                    'App\\Models\\Category' => [
                        'factory' => ['available' => true, 'class' => 'Database\\Factories\\CategoryFactory'],
                        'relationships' => [],
                    ],
                    'App\\Models\\Product' => [
                        'factory' => ['available' => true, 'class' => 'Database\\Factories\\ProductFactory'],
                        'relationships' => [[
                            'name' => 'category',
                            'type' => 'belongs_to',
                            'related_model' => 'App\\Models\\Category',
                            'foreign_key' => 'category_id',
                        ]],
                    ],
                ],
                'workflow' => $result,
            ]);

            $this->assertTrue($profile['models']['App\\Models\\Product']['enabled']);
            $this->assertSame('direct', $profile['models']['App\\Models\\Product']['generation_mode']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_identifies_a_non_factory_has_many_target_as_an_aggregate_child(): void
    {
        $root = sys_get_temp_dir().'/demo-data-aggregate-'.bin2hex(random_bytes(8));

        try {
            $result = app(ApplicationWorkflowDiscovery::class)->discover([
                'App\\Models\\Product' => [
                    'factory' => ['available' => true],
                    'relationships' => [[
                        'name' => 'components',
                        'type' => 'has_many',
                        'related_model' => 'App\\Models\\ProductComponent',
                        'foreign_key' => 'product_id',
                    ]],
                ],
                'App\\Models\\ProductComponent' => [
                    'factory' => ['available' => false],
                    'relationships' => [[
                        'name' => 'component',
                        'type' => 'belongs_to',
                        'related_model' => 'App\\Models\\Product',
                        'foreign_key' => 'component_id',
                    ]],
                ],
            ], $root);

            $this->assertArrayHasKey('App\\Models\\ProductComponent', $result['aggregate_children']);
            $this->assertSame(
                'App\\Models\\Product',
                $result['aggregate_children']['App\\Models\\ProductComponent']['parents'][0]['model'],
            );
            $this->assertSame(
                'components',
                $result['aggregate_children']['App\\Models\\ProductComponent']['parents'][0]['relationship'],
            );

            $profile = app(ProfileManager::class)->fromDiscovery([
                'models' => [
                    'App\\Models\\Product' => [
                        'factory' => [
                            'available' => true,
                            'class' => 'Database\\Factories\\ProductFactory',
                            'attributes' => [],
                        ],
                        'relationships' => [[
                            'name' => 'components',
                            'type' => 'has_many',
                            'related_model' => 'App\\Models\\ProductComponent',
                            'foreign_key' => 'product_id',
                        ]],
                    ],
                    'App\\Models\\ProductComponent' => [
                        'factory' => [
                            'available' => false,
                            'error' => 'ProductComponent has no factory.',
                        ],
                        'relationships' => [],
                    ],
                ],
                'workflow' => $result,
            ]);

            $profilePhp = app(ProfileManager::class)->toPhp($profile);
            $this->assertStringContainsString('Product::components', $profilePhp);
            $this->assertStringContainsString('not an independent generation target', $profilePhp);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
