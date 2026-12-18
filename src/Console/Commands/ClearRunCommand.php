<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Generation\DemoDataCleanupService;
use Illuminate\Console\Command;
use Throwable;

class ClearRunCommand extends Command
{
    protected $signature = 'demo-data:clear
        {--run= : ID of the completed demo-data run to remove}
        {--force : Required together with explicit configuration to clean outside local/testing}';

    protected $description = 'Remove only records created by a selected demo-data run';

    public function handle(DemoDataCleanupService $cleanup): int
    {
        $runId = $this->option('run');

        if (! is_numeric($runId) || (int) $runId < 1) {
            $this->error('Provide a valid run ID with --run=. Use php artisan demo-data:runs to list runs.');

            return self::FAILURE;
        }

        try {
            $run = $cleanup->cleanup((int) $runId, [
                'force' => (bool) $this->option('force'),
            ]);

            $this->components->info("Demo-data run #{$run->getKey()} was cleaned successfully.");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
