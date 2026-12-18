<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData;

use Aguiar\LaravelAiDemoData\Console\Commands\ClearRunCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\DiscoverCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\GenerateCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\InstallCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\ListRunsCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\TestConnectionCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\ValidateProfileCommand;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Providers\AiProviderResolver;
use Aguiar\LaravelAiDemoData\Providers\Faker\FakerProvider;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;
use Illuminate\Support\ServiceProvider;

class LaravelAiDemoDataServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/demo-data.php',
            'demo-data',
        );

        $this->app->singleton(GeminiProvider::class);
        $this->app->singleton(FakerProvider::class);
        $this->app->singleton(AiProviderResolver::class);
        $this->app->singleton(ModelDiscovery::class);
        $this->app->singleton(ProfileManager::class);
        $this->app->singleton(DataGenerationService::class);
        $this->app->singleton(DemoDataPersister::class);
        $this->app->singleton(DemoDataCleanupService::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/demo-data.php' => config_path('demo-data.php'),
        ], 'demo-data-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                TestConnectionCommand::class,
                DiscoverCommand::class,
                ValidateProfileCommand::class,
                GenerateCommand::class,
                ListRunsCommand::class,
                ClearRunCommand::class,
            ]);
        }
    }
}
