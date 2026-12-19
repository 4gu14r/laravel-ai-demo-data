<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class InstallCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        File::delete(base_path('.env'));

        parent::tearDown();
    }

    public function test_non_interactive_setup_requires_a_gemini_api_key(): void
    {
        config()->set('demo-data.gemini.api_key', null);

        $this->artisan('demo-data:install', [
            '--no-interaction' => true,
        ])->assertExitCode(1);

        $this->assertFileDoesNotExist(base_path('.env'));
    }

    public function test_it_saves_the_configured_gemini_key_without_printing_the_secret(): void
    {
        config()->set('demo-data.gemini.api_key', 'test-gemini-secret');
        config()->set('demo-data.gemini.model', 'gemini-test-model');

        $this->artisan('demo-data:install', [
            '--no-interaction' => true,
        ])
            ->doesntExpectOutput('test-gemini-secret')
            ->assertExitCode(0);

        $contents = File::get(base_path('.env'));

        $this->assertStringContainsString('GEMINI_API_KEY="test-gemini-secret"', $contents);
        $this->assertStringContainsString('DEMO_DATA_GEMINI_MODEL="gemini-test-model"', $contents);
    }
}
