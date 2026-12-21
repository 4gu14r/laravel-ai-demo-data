<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData;

use Aguiar\LaravelAiDemoData\Console\Commands\ClearRunCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\ConfigureCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\DiscoverCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\GenerateCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\InstallCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\ListRunsCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\TestConnectionCommand;
use Aguiar\LaravelAiDemoData\Console\Commands\ValidateProfileCommand;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeAnalyzer;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\DatabaseConstraintInspector;
use Aguiar\LaravelAiDemoData\Discovery\FactoryDefinitionInspector;
use Aguiar\LaravelAiDemoData\Discovery\FactoryAllowedValuesInspector;
use Aguiar\LaravelAiDemoData\Discovery\ModelFieldEnumInspector;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ConditionalAggregateDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\LiteralConfigurationDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ProjectContextDiscovery;
use Aguiar\LaravelAiDemoData\Generation\ApplicationOperationExecutor;
use Aguiar\LaravelAiDemoData\Generation\ApplicationOperationSafetyInspector;
use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Generation\DemoDataRunContext;
use Aguiar\LaravelAiDemoData\Profiles\DomainScenarioPlanner;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Profiles\ProjectProfileAnalyzer;
use Aguiar\LaravelAiDemoData\Providers\AiProviderResolver;
use Aguiar\LaravelAiDemoData\Providers\Faker\FakerProvider;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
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
        $this->app->singleton(DatabaseConstraintInspector::class);
        $this->app->singleton(FactoryAllowedValuesInspector::class);
        $this->app->singleton(ModelFieldEnumInspector::class);
        $this->app->singleton(FactoryDefinitionInspector::class);
        $this->app->singleton(ModelDiscovery::class);
        $this->app->singleton(ConditionalAggregateDiscovery::class);
        $this->app->singleton(LiteralConfigurationDiscovery::class);
        $this->app->singleton(ProjectContextDiscovery::class);
        $this->app->singleton(ApplicationCodeAnalyzer::class);
        $this->app->singleton(ApplicationCodeEvidenceCollector::class);
        $this->app->singleton(ApplicationWorkflowDiscovery::class);
        $this->app->singleton(ProfileManager::class);
        $this->app->singleton(DomainScenarioPlanner::class);
        $this->app->singleton(ProjectProfileAnalyzer::class);
        $this->app->singleton(DataGenerationService::class);
        $this->app->singleton(ApplicationOperationSafetyInspector::class);
        $this->app->singleton(ApplicationOperationExecutor::class);
        $this->app->singleton(DemoDataPersister::class);
        $this->app->singleton(DemoDataCleanupService::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/demo-data.php' => config_path('demo-data.php'),
        ], 'demo-data-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // Capture models created by factories, callbacks, observers, and custom
        // workflows while a demo-data run is active. This is intentionally
        // scoped to the run context and ignored for ordinary application work.
        Event::listen('eloquent.created: *', function (string $eventName, array $payload): void {
            $model = $payload[0] ?? null;

            if ($model instanceof Model && app()->bound(DemoDataRunContext::class)) {
                app(DemoDataRunContext::class)->track($model);
            }
        });

        // Snapshot dirty values before updates to records that predate the run.
        // This allows demo-data:clear to restore application-owned business state.
        Event::listen('eloquent.updating: *', function (string $eventName, array $payload): void {
            $model = $payload[0] ?? null;

            if ($model instanceof Model && app()->bound(DemoDataRunContext::class)) {
                app(DemoDataRunContext::class)->rememberExistingModelChanges($model);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                TestConnectionCommand::class,
                DiscoverCommand::class,
                ConfigureCommand::class,
                ValidateProfileCommand::class,
                GenerateCommand::class,
                ListRunsCommand::class,
                ClearRunCommand::class,
            ]);
        }
    }
}
