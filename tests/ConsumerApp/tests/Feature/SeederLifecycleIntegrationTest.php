<?php

declare(strict_types=1);

namespace Tests\Feature;

use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use App\Models\Category;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeederLifecycleIntegrationTest extends TestCase
{
    private ?string $profilePath = null;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
    }

    protected function tearDown(): void
    {
        if ($this->profilePath !== null && is_file($this->profilePath)) {
            unlink($this->profilePath);
        }

        parent::tearDown();
    }

    public function test_migrate_fresh_seed_runs_the_configured_demo_data_seeder(): void
    {
        config()->set('demo-data.seeding.enabled', true);
        config()->set('demo-data.gemini.api_key', 'consumer-test-key');
        config()->set('demo-data.generation.cache', false);
        config()->set('demo-data.profile_path', $this->writeProfile());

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
                        'NUMBER' => 19.90 + $index,
                        'BOOLEAN' => true,
                        default => 'Fresh seed category '.$index,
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

        $this->artisan('migrate:fresh', [
            '--seed' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(2, Category::query()->count());
        $this->assertSame(1, DemoDataRun::query()->count());
        $this->assertSame('completed', DemoDataRun::query()->firstOrFail()->status);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'generateContent'));
    }

    public function test_migrate_fresh_seed_does_not_call_gemini_when_demo_data_is_disabled(): void
    {
        config()->set('demo-data.seeding.enabled', false);

        Http::fake();

        $this->artisan('migrate:fresh', [
            '--seed' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, DemoDataRun::query()->count());
        $this->assertSame(0, Category::query()->count());
        Http::assertNothingSent();
    }

    private function writeProfile(): string
    {
        $this->profilePath = config_path('demo-data-seeder-profile.php');

        file_put_contents($this->profilePath, "<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export([
            'name' => 'fresh-seed-catalog',
            'context' => 'A fictitious catalog generated during Laravel database seeding.',
            'models' => [
                Category::class => [
                    'count' => 2,
                    'context' => 'Fictitious product categories for a retail catalog.',
                    'fixed' => [],
                    'exclude' => [],
                    'field_instructions' => [
                        'name' => 'Use short, natural category names.',
                    ],
                    'factory_states' => [],
                    'relationships' => [],
                ],
            ],
        ], true).";\n");

        return $this->profilePath;
    }
}
