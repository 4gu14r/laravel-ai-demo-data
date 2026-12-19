<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Database\Seeders;

use Aguiar\LaravelAiDemoData\Generation\DemoDataPersister;
use Illuminate\Database\Seeder;
use InvalidArgumentException;
use RuntimeException;

class DemoDataSeeder extends Seeder
{
    public function run(DemoDataPersister $persister): void
    {
        if (! (bool) config('demo-data.seeding.enabled', false)) {
            $this->command?->info(
                'Laravel AI Demo Data seeding is disabled. Set DEMO_DATA_SEEDING_ENABLED=true to enable it.',
            );

            return;
        }

        $profilePath = (string) config('demo-data.profile_path', 'config/demo-data-profile.php');
        $profilePath = str_starts_with($profilePath, DIRECTORY_SEPARATOR)
            ? $profilePath
            : base_path($profilePath);

        if (! is_file($profilePath)) {
            throw new RuntimeException(
                "Demo-data profile not found at [{$profilePath}]. Run php artisan demo-data:discover and configure the profile before seeding.",
            );
        }

        $profile = require $profilePath;

        if (! is_array($profile)) {
            throw new InvalidArgumentException(
                "The demo-data profile at [{$profilePath}] must return a PHP array.",
            );
        }

        $run = $persister->generate($profile);

        $this->command?->info("Laravel AI Demo Data run #{$run->getKey()} completed.");

        foreach ((array) ($run->metadata['model_counts'] ?? []) as $modelClass => $count) {
            $this->command?->line(class_basename($modelClass).': '.$count.' record(s)');
        }
    }
}
