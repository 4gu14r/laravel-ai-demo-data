<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Aguiar\LaravelAiDemoData\Profiles\ProjectProfileAnalyzer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ConfigureCommand extends Command
{
    protected $signature = 'demo-data:configure
        {--path= : Model directory to scan}
        {--namespace= : Namespace prefix for the model directory}
        {--output= : Profile output path (defaults to config/demo-data-profile.php)}
        {--force : Replace an existing profile without asking}';

    protected $description = 'Analyze the existing Laravel application with Gemini and create a ready-to-review demo-data profile';

    public function handle(
        ModelDiscovery $discovery,
        ProjectProfileAnalyzer $analyzer,
        ProfileManager $profiles,
    ): int {
        try {
            $discovered = $discovery->discover(
                $this->option('path') ?: null,
                $this->option('namespace') ?: null,
            );

            foreach ($discovered['warnings'] as $warning) {
                $this->warn($warning);
            }

            if ($discovered['models'] === []) {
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

            $this->components->info('Analyzing the existing Laravel application with Gemini...');

            $result = $analyzer->configure($discovered);
            $profile = $result['profile'];

            // Validate the exact profile that will be written. No file is changed
            // when the model or relationship recommendations are inconsistent.
            $profiles->validate($profile);

            File::ensureDirectoryExists(dirname($outputPath));
            File::put($outputPath, $profiles->toPhp($profile));

            foreach ($result['warnings'] as $warning) {
                $this->warn($warning);
            }

            $enabled = array_filter(
                $profile['models'],
                static fn (array $settings): bool => (bool) ($settings['enabled'] ?? false),
            );

            $this->components->info('AI-configured demo-data profile created.');
            $this->line('Models inspected: '.count($discovered['models']));
            $this->line('Models selected by Gemini: '.count($enabled));
            $this->line('Relationships configured: '.$result['relationship_count']);
            $this->line('Profile: '.$outputPath);

            foreach ($enabled as $class => $settings) {
                $this->line('  '.class_basename($class).': '.(int) $settings['count'].' record(s)');
            }

            $this->comment('Only structural metadata was analyzed. No application records were read, created, or modified.');
            $this->comment('Review the generated profile, then run demo-data:validate-profile and demo-data:generate --dry-run.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
