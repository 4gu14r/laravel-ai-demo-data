<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Aguiar\LaravelAiDemoData\Discovery\LiteralConfigurationDiscovery;
use Illuminate\Support\Facades\Artisan;

class ServiceProviderTest extends TestCase
{
    public function test_package_configuration_is_merged(): void
    {
        $this->assertNull(config('demo-data.provider'));
        $this->assertSame('gemini-3.8-flash', config('demo-data.gemini.model'));
        $this->assertSame(['local', 'testing'], config('demo-data.safety.allowed_environments'));
        $this->assertFalse(config('demo-data.seeding.enabled'));
    }

    public function test_static_config_discovery_is_registered(): void
    {
        $this->assertInstanceOf(LiteralConfigurationDiscovery::class, app(LiteralConfigurationDiscovery::class));
    }

    public function test_ai_assisted_configuration_command_is_registered(): void
    {
        $this->assertArrayHasKey('demo-data:configure', Artisan::all());
    }

    public function test_package_configuration_can_be_published(): void
    {
        $this->artisan('vendor:publish', [
            '--tag' => 'demo-data-config',
        ])->assertExitCode(0);

        $this->assertFileExists(config_path('demo-data.php'));
    }
}
