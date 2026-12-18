<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Unit;

use Aguiar\LaravelAiDemoData\Support\EnvironmentFileManager;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class EnvironmentFileManagerTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = tempnam(sys_get_temp_dir(), 'demo-data-env-');
    }

    protected function tearDown(): void
    {
        File::delete($this->path);

        parent::tearDown();
    }

    public function test_it_updates_only_requested_environment_keys(): void
    {
        File::put($this->path, "APP_NAME=Example\nGEMINI_API_KEY=old-key\n");

        app(EnvironmentFileManager::class)->write($this->path, [
            'GEMINI_API_KEY' => 'new-key',
            'DEMO_DATA_AI_PROVIDER' => 'gemini',
        ]);

        $contents = File::get($this->path);

        $this->assertStringContainsString('APP_NAME=Example', $contents);
        $this->assertStringContainsString('GEMINI_API_KEY="new-key"', $contents);
        $this->assertStringContainsString('DEMO_DATA_AI_PROVIDER="gemini"', $contents);
        $this->assertSame(1, substr_count($contents, 'GEMINI_API_KEY='));
    }

    public function test_it_quotes_values_containing_special_characters(): void
    {
        File::put($this->path, "APP_NAME=Example\n");

        app(EnvironmentFileManager::class)->write($this->path, [
            'GEMINI_API_KEY' => 'key-with-"quotes" and spaces',
        ]);

        $contents = File::get($this->path);

        $this->assertStringContainsString('GEMINI_API_KEY="key-with-\\"quotes\\" and spaces"', $contents);
    }

    public function test_it_rejects_newlines_in_environment_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(EnvironmentFileManager::class)->write($this->path, [
            'GEMINI_API_KEY' => "first-line\nsecond-line",
        ]);
    }
}
