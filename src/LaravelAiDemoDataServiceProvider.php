<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData;

use Aguiar\LaravelAiDemoData\Console\Commands\InstallCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\TestConnectionCommand;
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
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/demo-data.php' => config_path('demo-data.php'),
        ], 'demo-data-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                TestConnectionCommand::class,
            ]);
        }
    }
}
