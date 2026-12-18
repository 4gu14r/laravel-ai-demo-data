<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Models\DemoDataRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ListRunsCommand extends Command
{
    protected $signature = 'demo-data:runs
        {--limit=20 : Maximum number of runs to display (1-100)}';

    protected $description = 'List demo-data generation runs';

    public function handle(): int
    {
        if (! Schema::hasTable('demo_data_runs')) {
            $this->error('Demo-data tracking tables are missing. Run php artisan migrate first.');

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        if ($limit < 1 || $limit > 100) {
            $this->error('The limit must be between 1 and 100.');

            return self::FAILURE;
        }

        $runs = DemoDataRun::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'profile_name', 'provider', 'environment', 'status', 'started_at', 'completed_at', 'cleaned_at']);

        if ($runs->isEmpty()) {
            $this->info('No demo-data runs found.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Profile', 'Provider', 'Environment', 'Status', 'Started', 'Completed', 'Cleaned'],
            $runs->map(fn (DemoDataRun $run): array => [
                $run->getKey(),
                $run->profile_name,
                $run->provider,
                $run->environment,
                $run->status,
                $run->started_at?->toDateTimeString() ?? '-',
                $run->completed_at?->toDateTimeString() ?? '-',
                $run->cleaned_at?->toDateTimeString() ?? '-',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
