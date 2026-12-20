<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Database\Seeders\DemoDataSeeder;
use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoCategory;
use Aguiar\LaravelAiDemoData\Tests\Fixtures\DemoProduct;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class DemoDataSeederTest extends TestCase
{
    private ?string $profilePath = null;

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

        Schema::connection('sqlite')->create('demo_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('owner_product_id')->nullable();
        });

        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true])
            ->assertExitCode(0);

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
                    $record[$name] = match ($definition['type'] ?? 'STRING') {
                        'INTEGER' => $index + 1,
                        'NUMBER' => 12.50 + $index,
                        'BOOLEAN' => true,
                        default => 'Seeded category '.$index,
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

    protected function tearDown(): void
    {
        if ($this->profilePath !== null && is_file($this->profilePath)) {
            unlink($this->profilePath);
        }

        parent::tearDown();
    }

    public function test_database_seeder_is_disabled_by_default_and_does_not_call_gemini(): void
    {
        config()->set('demo-data.seeding.enabled', false);

        $this->artisan('db:seed', [
            '--class' => DemoDataSeeder::class,
            '--force' => true,
        ])
            ->expectsOutputToContain('seeding is disabled')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertSame(0, DemoDataRun::query()->count());
        $this->assertSame(0, DemoCategory::query()->count());
    }

    public function test_database_seeder_generates_and_tracks_records_when_explicitly_enabled(): void
    {
        config()->set('demo-data.seeding.enabled', true);
        config()->set('demo-data.profile_path', $this->writeProfile());

        $this->artisan('db:seed', [
            '--class' => DemoDataSeeder::class,
            '--force' => true,
        ])
            ->expectsOutputToContain('Laravel AI Demo Data run #')
            ->assertExitCode(0);

        $run = DemoDataRun::query()->firstOrFail();

        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->items()->count());
        $this->assertSame(2, DemoCategory::query()->count());
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'generateContent'));
    }

    private function writeProfile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'demo-data-seeder-profile-');

        if ($path === false) {
            throw new RuntimeException('Could not create the temporary demo-data profile.');
        }

        $this->profilePath = $path;

        file_put_contents($path, "<?php\n\nreturn ".var_export([
            'name' => 'database-seeder-test',
            'context' => 'A fictitious set of product categories for a package integration test.',
            'models' => [
                DemoCategory::class => [
                    'count' => 2,
                    'context' => 'Fictitious product categories.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ], true).";\n");

        return $path;
    }
}
