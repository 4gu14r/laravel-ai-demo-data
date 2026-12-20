<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Profiles\ProjectProfileAnalyzer;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoStock;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoTag;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class ProjectProfileAnalyzerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DemoProduct.php declares the related fixture models and factories.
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
            $table->decimal('sale_price', 10, 2)->default(0);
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

    public function test_it_uses_gemini_to_create_a_valid_profile_from_existing_project_metadata(): void
    {
        $this->fakeGemini($this->validRecommendation());

        $discovery = $this->discover();
        $result = app(ProjectProfileAnalyzer::class)->configure($discovery);
        $profile = $result['profile'];

        $this->assertSame('A fictitious Brazilian retail catalog.', $profile['context']);
        $this->assertTrue($profile['models'][DemoCategory::class]['enabled']);
        $this->assertSame(3, $profile['models'][DemoCategory::class]['count']);
        $this->assertTrue($profile['models'][DemoProduct::class]['enabled']);
        $this->assertSame(8, $profile['models'][DemoProduct::class]['count']);
        $this->assertSame('generated', $profile['models'][DemoProduct::class]['relationships']['category']['strategy']);
        $this->assertSame('generated', $profile['models'][DemoProduct::class]['relationships']['stocks']['strategy']);
        $this->assertSame('generated', $profile['models'][DemoProduct::class]['relationships']['tags']['strategy']);
        $this->assertFalse($profile['models'][DemoStock::class]['enabled']);
        $this->assertSame(0, $profile['models'][DemoStock::class]['count']);
        $this->assertArrayNotHasKey('fields', $profile['models'][DemoProduct::class]);
        $this->assertArrayNotHasKey(DemoTag::class.'::owner', $profile['models']);
        $this->assertSame(3, $result['relationship_count']);
        $this->assertSame([], $result['warnings']);

        $order = app(ProfileManager::class)->validate($profile);
        $this->assertContains(DemoCategory::class, $order);
        $this->assertContains(DemoProduct::class, $order);
        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
        $this->assertSame(0, DB::connection('sqlite')->table('demo_categories')->count());

        Http::assertSent(function (Request $request): bool {
            $prompt = (string) data_get($request->data(), 'contents.0.parts.0.text');

            return str_contains($prompt, 'sale_price')
                && str_contains($prompt, DemoProduct::class)
                && ! str_contains($prompt, '"email"')
                && ! str_contains($prompt, '"password"');
        });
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

    public function test_it_rejects_a_relationship_when_its_target_model_is_disabled(): void
    {
        $recommendation = $this->validRecommendation();

        foreach ($recommendation['models'] as &$model) {
            if ($model['class'] === DemoCategory::class) {
                $model['enabled'] = false;
                $model['count'] = 0;
            }
        }
        unset($model);

        $this->fakeGemini($recommendation);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('target model is disabled');

        app(ProjectProfileAnalyzer::class)->configure($this->discover());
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

    /**
     * @return array<string, mixed>
     */
    private function discover(): array
    {
        return app(ModelDiscovery::class)->discover(
            dirname(__DIR__).'/Fixtures',
            'Aguiar\\LaravelAiDemoData\\Tests\\Fixtures',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validRecommendation(): array
    {
        return [
            'project_context' => 'A fictitious Brazilian retail catalog.',
            'models' => [
                [
                    'class' => DemoCategory::class,
                    'enabled' => true,
                    'count' => 3,
                    'context' => 'Fictitious product categories.',
                    'relationships' => [],
                ],
                [
                    'class' => DemoProduct::class,
                    'enabled' => true,
                    'count' => 8,
                    'context' => 'Fictitious retail products with plausible prices.',
                    'relationships' => [
                        DemoProduct::class.'::category',
                        DemoProduct::class.'::stocks',
                        DemoProduct::class.'::tags',
                    ],
                ],
                [
                    'class' => DemoStock::class,
                    'enabled' => false,
                    'count' => 0,
                    'context' => 'Inventory quantities are created through product relationships.',
                    'relationships' => [],
                ],
                [
                    'class' => DemoTag::class,
                    'enabled' => true,
                    'count' => 4,
                    'context' => 'Fictitious product labels.',
                    'relationships' => [],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $recommendation
     */
    private function fakeGemini(array $recommendation): void
    {
        config()->set('demo-data.gemini.api_key', 'test-gemini-key');
        config()->set('demo-data.gemini.model', 'gemini-3.8-flash');
        config()->set('demo-data.generation.max_retries', 0);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.8-flash',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => json_encode($recommendation, JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ]),
        ]);
    }
}
