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

    public function test_it_installs_faker_mode_without_an_api_key(): void
    {
        $this->artisan('demo-data:install', [
            '--provider' => 'faker',
        ])->assertExitCode(0);

        $contents = File::get(base_path('.env'));

        $this->assertStringContainsString('DEMO_DATA_AI_PROVIDER="faker"', $contents);
        $this->assertStringNotContainsString('GEMINI_API_KEY=', $contents);
    }

    public function test_non_interactive_gemini_setup_requires_an_api_key(): void
    {
        config()->set('demo-data.gemini.api_key', null);

        $this->artisan('demo-data:install', [
            '--provider' => 'gemini',
            '--no-interaction' => true,
        ])->assertExitCode(1);
    }

    public function test_it_rejects_unknown_providers(): void
    {
        $this->artisan('demo-data:install', [
            '--provider' => 'unknown',
            '--no-interaction' => true,
        ])->assertExitCode(1);
    }
}
