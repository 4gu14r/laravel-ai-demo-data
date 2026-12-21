<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class DiscoverCommand extends Command
{
    protected $signature = 'demo-data:discover
        {--path= : Model directory to scan}
        {--namespace= : Namespace prefix for the model directory}
        {--output= : Starter profile output path}
        {--force : Overwrite an existing profile file}';

    protected $description = 'Discover application models and create a reviewable demo-data profile';

    public function handle(ModelDiscovery $discovery, ApplicationWorkflowDiscovery $workflows, ProfileManager $profiles): int
    {
        $result = $discovery->discover(
            $this->option('path') ?: null,
            $this->option('namespace') ?: null,
        );

        $result['workflow'] = $workflows->discover($result['models']);

        foreach ($result['warnings'] as $warning) {
            $this->warn($warning);
        }

        if ($result['models'] === []) {
            $this->error('No Eloquent models with existing database tables were discovered.');
            return self::FAILURE;
        }

        $output = (string) ($this->option('output') ?: config('demo-data.profile_path', 'config/demo-data-profile.php'));
        $outputPath = str_starts_with($output, DIRECTORY_SEPARATOR) ? $output : base_path($output);

        if (File::exists($outputPath) && ! $this->option('force')) {
            if (! $this->input->isInteractive() || ! $this->confirm("{$output} already exists. Replace it?", false)) {
                $this->error('The profile already exists. Use --force to replace it.');
                return self::FAILURE;
            }
        }

        File::ensureDirectoryExists(dirname($outputPath));
        File::put($outputPath, $profiles->toPhp($profiles->fromDiscovery($result)));

        $this->components->info('Demo-data starter profile created.');
        $this->line('Models discovered: '.count($result['models']));
        $this->line('Profile: '.$outputPath);
        $factoryCount = count(array_filter($result['models'], static fn (array $model): bool => (bool) ($model['factory']['available'] ?? false)));
        $derivedCount = count($result['workflow']['derived_models'] ?? []);
        $this->line('Models with Laravel factories: '.$factoryCount);
        $this->line('Observer-derived models excluded from direct generation: '.$derivedCount);
        if (isset($result['workflow']['code_graph'])) {
            $graph = $result['workflow']['code_graph'];
            $this->line('Application PHP files parsed: '.(int) ($graph['parsed_files'] ?? 0).'/'.(int) ($graph['scanned_files'] ?? 0));
            $this->line('Application symbols discovered: '.count($graph['symbols'] ?? []));
            $this->line('Static code references discovered: '.count($graph['edges'] ?? []));
            foreach (($graph['warnings'] ?? []) as $warning) {
                $this->warn('Code analysis: '.$warning);
            }
        }
        $this->line('Models without a usable factory (commented out): '.(count($result['models']) - $factoryCount));
        $this->comment('Factory-backed models are enabled with count=1. Review the counts before generation; no fields list is required.');

        return self::SUCCESS;
    }
}
