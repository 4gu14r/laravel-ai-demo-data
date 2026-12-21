<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Exceptions\DuplicateDemoDataRunException;
use Aguiar\LaravelAiDemoData\Generation\DataGenerationService;
use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Aguiar\LaravelAiDemoData\Profiles\DomainScenarioPlanner;
use Illuminate\Console\Command;
use Throwable;

class GenerateCommand extends Command
{
    protected $signature = 'demo-data:generate
        {--profile= : PHP profile path (defaults to config/demo-data-profile.php)}
        {--only= : Comma-separated fully-qualified model classes to generate}
        {--dry-run : Generate and validate data without writing to the database}
        {--refresh-ai : Ignore cached AI responses and request new data}
        {--new-run : Allow creating another run for the same profile}
        {--force : Required together with explicit configuration to generate outside local/testing}';

    protected $description = 'Generate and persist demo data from a reviewed profile';

    public function handle(
        DataGenerationService $generator,
        DemoDataPersister $persister,
        DomainScenarioPlanner $scenarioPlanner,
    ): int {
        try {
            $profile = $this->loadProfile();
            $workflowAnalysis = (array) ($profile['workflow_analysis'] ?? []);
            $operations = (array) ($workflowAnalysis['domain_understanding']['operations'] ?? []);
            $storedScenario = $workflowAnalysis['scenario_plan'] ?? null;
            if ((bool) config('demo-data.generation.domain_workflows', false)
                && is_array($storedScenario)
                && $operations !== []) {
                $scenario = $scenarioPlanner->validateStoredPlan($operations, $workflowAnalysis, $storedScenario, (array) ($profile['models'] ?? []));
            } else {
                // Legacy scenario metadata is intentionally ignored by the
                // default factory-first generation path.
                $scenario = null;
            }
            $profile = $this->filterProfile($profile);

            $options = [
                'force' => (bool) $this->option('force'),
                'new_run' => (bool) $this->option('new-run'),
                'refresh_ai' => (bool) $this->option('refresh-ai'),
            ];

            $persister->assertEnvironmentAllowed($options);

            if ($this->option('dry-run')) {
                if (is_array($scenario) && ($scenario['status'] ?? null) === 'validated' && trim((string) $this->option('only')) === '') {
                    $this->newLine();
                    $this->components->info('Validated business scenario: '.$scenario['scenario_name']);
                    $this->line($scenario['goal']);
                    foreach ($scenario['steps'] as $step) {
                        $dependencyText = ($step['depends_on'] ?? []) === [] ? 'no operation prerequisites' : 'after '.implode(', ', $step['depends_on']);
                        $this->line('  '.$step['sequence'].'. '.$step['operation'].' — '.class_basename($step['entrypoint']['class']).'::'.$step['entrypoint']['method'].' ('.$dependencyText.')');
                    }
                    $this->comment('This is a validated plan only. No discovered application operation is executed by the dry run.');
                    $this->newLine();
                } elseif (is_array($scenario) && ($scenario['status'] ?? null) === 'validated') {
                    $this->comment('The full business scenario was validated, but --only restricts this dry run to selected models; the full scenario is not displayed as the generation scope.');
                }

                $plan = $generator->generateProfile($profile, $options);
                $total = 0;

                foreach ($plan['order'] as $modelClass) {
                    $records = $plan['payloads'][$modelClass] ?? [];
                    $count = count($records);
                    $total += $count;
                    $this->line(class_basename($modelClass).': '.$count.' record(s) validated; not saved.');

                    foreach (($plan['aggregate_definitions'][$modelClass]['relationships'] ?? []) as $relationshipName => $definition) {
                        $childCount = 0;
                        foreach ($records as $record) {
                            $childCount += count($record[$relationshipName] ?? []);
                        }

                        if ($childCount > 0) {
                            $total += $childCount;
                            $this->line('  '.class_basename($definition['child_model']).': '.$childCount.' nested record(s) validated; not saved.');
                        }
                    }
                }

                $this->newLine();
                $this->components->info("Dry run successful. {$total} record(s), including aggregate items, generated and validated; the database was not changed.");

                return self::SUCCESS;
            }

            $run = $persister->generate($profile, $options);

            $this->components->info("Demo-data run #{$run->getKey()} completed.");
            foreach (($run->metadata['model_counts'] ?? []) as $modelClass => $count) {
                $this->line(class_basename($modelClass).': '.$count.' record(s)');
            }

            $this->line('Use php artisan demo-data:runs to list runs and php artisan demo-data:clear --run='.$run->getKey().' to remove this run.');

            return self::SUCCESS;
        } catch (DuplicateDemoDataRunException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function loadProfile(): array
    {
        $path = (string) ($this->option('profile') ?: config('demo-data.profile_path', 'config/demo-data-profile.php'));
        $path = str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);

        if (! is_file($path)) {
            throw new \InvalidArgumentException("Demo-data profile not found: {$path}. Run php artisan demo-data:discover first.");
        }

        $profile = require $path;

        if (! is_array($profile)) {
            throw new \InvalidArgumentException('The demo-data profile file must return a PHP array.');
        }

        return $profile;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function filterProfile(array $profile): array
    {
        $only = trim((string) $this->option('only'));
        if ($only === '') {
            return $profile;
        }

        $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', $only)))));
        $available = $profile['models'] ?? [];

        $unknown = array_diff($requested, array_keys($available));
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown model(s) in --only: '.implode(', ', $unknown));
        }

        $selected = array_fill_keys($requested, true);
        $aggregateChildren = $profile['workflow_analysis']['aggregate_children'] ?? [];

        foreach ($requested as $modelClass) {
            $settings = $available[$modelClass] ?? [];

            foreach (($settings['discovered_relationships'] ?? []) as $relationship) {
                if (! is_array($relationship)
                    || ($relationship['type'] ?? null) !== 'has_many'
                    || ! is_string($relationship['related_model'] ?? null)) {
                    continue;
                }

                $childClass = $relationship['related_model'];
                if (! isset($aggregateChildren[$childClass])) {
                    continue;
                }

                if (! isset($available[$childClass])) {
                    throw new \InvalidArgumentException("Aggregate child {$childClass} is missing from the discovered profile. Run demo-data:discover again.");
                }

                // Aggregate children remain in the filtered profile as structural
                // metadata, but are never generated as independent top-level rows.
                $selected[$childClass] = true;

                foreach (($available[$childClass]['discovered_relationships'] ?? []) as $childRelationship) {
                    if (! is_array($childRelationship)
                        || ($childRelationship['type'] ?? null) !== 'belongs_to'
                        || ($childRelationship['related_model'] ?? null) === $modelClass
                        || ! is_string($childRelationship['related_model'] ?? null)) {
                        continue;
                    }

                    $dependency = $childRelationship['related_model'];
                    if (! isset($selected[$dependency])) {
                        throw new \InvalidArgumentException(
                            "The --only selection omitted required aggregate catalog dependency {$dependency}. Include both {$modelClass} and {$dependency} so dry-run can validate the same linked records as a real generation.",
                        );
                    }
                }
            }
        }

        $profile['models'] = array_intersect_key($available, $selected);

        return $profile;
    }
}
