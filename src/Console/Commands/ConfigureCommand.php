<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationWorkflowDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ModelDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\ProjectContextDiscovery;
use Aguiar\LaravelAiDemoData\Discovery\LiteralConfigurationDiscovery;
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

    protected $description = 'Analyze existing Laravel models, factories, and project documentation to create a ready-to-review demo-data profile';

    public function handle(
        ModelDiscovery $discovery,
        ProjectContextDiscovery $projectContext,
        LiteralConfigurationDiscovery $literalConfigurations,
        ApplicationWorkflowDiscovery $workflows,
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

            $discovered['project_context'] = $projectContext->discover();
            $discovered['static_configuration'] = $literalConfigurations->discover();

            // This is a static source scan. It does not instantiate observers or
            // invoke providers, services, controllers, jobs, or model callbacks.
            $discovered['workflow'] = $workflows->discover($discovered['models']);

            $output = (string) ($this->option('output') ?: config('demo-data.profile_path', 'config/demo-data-profile.php'));
            $outputPath = str_starts_with($output, DIRECTORY_SEPARATOR) ? $output : base_path($output);

            if (File::exists($outputPath) && ! $this->option('force')) {
                if (! $this->input->isInteractive() || ! $this->confirm("{$output} already exists. Replace it?", false)) {
                    $this->error('The profile already exists. Use --force to replace it.');
                    return self::FAILURE;
                }
            }

            $this->components->info('Analyzing Laravel models, schema, factories, and project documentation with Gemini...');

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

            $derived = array_filter(
                $profile['models'],
                static fn (array $settings): bool => ($settings['generation_mode'] ?? 'direct') === 'derived',
            );

            $aggregateChildren = $profile['workflow_analysis']['aggregate_children'] ?? [];

            $this->components->info('AI-configured demo-data profile created.');
            $this->line('Models inspected: '.count($discovered['models']));
            $analysisMetrics = (array) ($result['analysis_metrics'] ?? []);
            $this->line('Gemini analysis requests: '.(int) ($analysisMetrics['request_count'] ?? 0)
                .' (model batches: '.(int) ($analysisMetrics['model_batches'] ?? 0)
                .', relationship batches: '.(int) ($analysisMetrics['relationship_batches'] ?? 0).')');
            $this->line('Largest Gemini prompt: '.(int) ($analysisMetrics['largest_prompt_characters'] ?? 0).' characters');
            $contextSources = (array) ($result['context_sources'] ?? []);
            $this->line('Project context documents: '.($contextSources === [] ? 'none found' : implode(', ', $contextSources)));
            $domainIdentity = (array) data_get($profile, 'workflow_analysis.project_understanding.domain_identity', []);
            $this->line('Detected project domain: '.(string) ($domainIdentity['industry'] ?? 'unknown'));
            $this->line('Domain identity confidence: '.(string) ($domainIdentity['confidence'] ?? 'low'));
            $this->line('Application purpose: '.(string) ($domainIdentity['application_purpose'] ?? 'not identified'));
            $this->line('Primary business entities: '.implode(', ', (array) ($domainIdentity['primary_entities'] ?? [])));
            $this->line('Models selected for direct generation: '.count($enabled));
            $this->line('Observer-derived models excluded from direct generation: '.count($derived));
            $this->line('Aggregate child models identified: '.count($aggregateChildren));
            $this->line('Application PHP files scanned: '.(int) ($result['scanned_files'] ?? 0));
            $this->line('Application PHP files parsed: '.(int) ($result['parsed_files'] ?? 0));
            $this->line('Source methods analyzed: '.(int) ($result['analyzed_methods'] ?? 0));
            $this->line('Sanitized source excerpts sent to Gemini: '.(int) ($result['included_evidence'] ?? 0));
            $this->line('Static literal config files: '.count((array) data_get($discovered, 'static_configuration.sources', [])));
            $projectUnderstanding = (array) data_get($profile, 'workflow_analysis.project_understanding', []);
            $this->line('Evidence-backed business rules: '.count((array) ($projectUnderstanding['business_rules'] ?? [])));
            $this->line('Verified conditional relationships activated: '.count((array) ($projectUnderstanding['conditional_relationships'] ?? [])));
            $this->line('Uncertainties kept inactive: '.count((array) ($projectUnderstanding['uncertainties'] ?? [])));
            $this->line('Relationships configured: '.$result['relationship_count']);
            if ((bool) config('demo-data.generation.domain_workflows', false)) {
                $this->line('Source-grounded business operations identified: '.$result['workflow_operation_count']);
                $this->line('Validated scenario steps: '.$result['workflow_step_count']);

                $scenario = $profile['workflow_analysis']['scenario_plan'] ?? [];
                if (($scenario['status'] ?? null) === 'validated') {
                    $this->newLine();
                    $this->components->info('Scenario plan: '.$scenario['scenario_name']);
                    $this->line($scenario['goal']);
                    foreach ($scenario['steps'] as $step) {
                        $this->line('  '.$step['sequence'].'. '.$step['operation'].' — '.class_basename($step['entrypoint']['class']).'::'.$step['entrypoint']['method']);
                    }
                }
            }
            $this->line('Profile: '.$outputPath);

            foreach ($enabled as $class => $settings) {
                $this->line('  '.class_basename($class).': '.(int) $settings['count'].' record(s)');
            }

            foreach ($derived as $class => $settings) {
                $sources = array_map(
                    static fn (string $source): string => class_basename($source),
                    (array) ($settings['derived_from'] ?? []),
                );
                $this->line('  '.class_basename($class).': derived by '.implode(', ', $sources));
            }

            foreach ($aggregateChildren as $class => $metadata) {
                $parents = array_map(
                    static fn (array $parent): string => class_basename($parent['model']).'::'.$parent['relationship'],
                    (array) ($metadata['parents'] ?? []),
                );
                $this->line('  '.class_basename($class).': aggregate child of '.implode(', ', $parents));
            }

            if ((bool) config('demo-data.generation.domain_workflows', false)) {
                $this->comment('Optional domain-workflow analysis was enabled. Gemini received bounded, sanitized application-method evidence; no application workflow was executed.');
            } else {
                $this->comment('Factory-first mode is active. Relevant application PHP is analyzed statically and sent to Gemini as bounded, sanitized evidence. No Controller, Service, Action, Job, or other consumer operation is executed; records are persisted through Laravel factories.');
            }
            $this->comment('Review the generated profile, then run demo-data:validate-profile and demo-data:generate --dry-run.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
