<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class DataGenerationServiceTest extends TestCase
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

        Schema::connection('sqlite')->create('demo_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->decimal('sale_price', 10, 2)->default(0);
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
        });

        config()->set('demo-data.provider', 'faker');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.batch_size', 2);
        config()->set('demo-data.faker.locale', 'pt_BR');
        config()->set('demo-data.faker.seed', null);
    }

    public function test_faker_generates_records_in_batches_and_preserves_fixed_values_without_database_writes(): void
    {
        $profile = $this->profile(count: 3, fixed: ['category_id' => 42]);

        $records = app(DataGenerationService::class)->generate($profile, DemoProduct::class);

        $this->assertCount(3, $records);
        foreach ($records as $record) {
            $this->assertIsString($record['name']);
            $this->assertGreaterThanOrEqual(2.5, $record['sale_price']);
            $this->assertLessThanOrEqual(12.0, $record['sale_price']);
            $this->assertSame(42, $record['category_id']);
        }

        $this->assertSame(0, DB::connection('sqlite')->table('demo_products')->count());
    }

    public function test_faker_generation_is_deterministic_when_a_seed_is_provided(): void
    {
        $profile = $this->profile(count: 3);

        $service = app(DataGenerationService::class);
        $first = $service->generate($profile, DemoProduct::class, ['seed' => 12345]);
        $second = $service->generate($profile, DemoProduct::class, ['seed' => 12345]);

        $this->assertSame($first, $second);
    }

    public function test_gemini_payloads_are_cached_outside_the_database(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', true);
        config()->set('demo-data.generation.cache_store', 'array');
        config()->set('demo-data.generation.max_retries', 0);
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

    public function test_unknown_fields_from_the_provider_are_rejected(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.max_retries', 0);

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

    public function test_required_fields_and_numeric_constraints_are_validated(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.max_retries', 0);

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [[
                        'text' => '{"records":[{"name":"Amstel","sale_price":99.00}]}',
                    ]]],
                ]],
            ]),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds its maximum');

        app(DataGenerationService::class)->generate($this->profile(count: 1), DemoProduct::class);
    }

    public function test_provider_responses_are_split_into_configured_batch_sizes(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.generation.batch_size', 2);
        config()->set('demo-data.generation.max_retries', 0);

        Http::fake(function (Request $request) {
            $count = (int) $request['generationConfig']['responseSchema']['properties']['records']['maxItems'];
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
    }

    private function profile(int $count, array $fixed = []): array
    {
        return [
            'name' => 'demo-tests',
            'models' => [
                DemoProduct::class => [
                    'count' => $count,
                    'fields' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'A realistic fictitious product name.',
                            'min_length' => 2,
                            'max_length' => 60,
                        ],
                        'sale_price' => [
                            'type' => 'number',
                            'description' => 'Fictitious sale price in Brazilian reais.',
                            'minimum' => 2.5,
                            'maximum' => 12.0,
                        ],
                    ],
                    'fixed' => $fixed,
                    'relationships' => [],
                ],
            ],
        ];
    }
}
