<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Profiles\ProfileManager;
use Illuminate\Console\Command;
use Throwable;

class ValidateProfileCommand extends Command
{
    protected $signature = 'demo-data:validate-profile
        {--profile= : Profile file path (defaults to demo-data.profile_path)}';

    protected $description = 'Validate model fields and relationship dependencies in a demo-data profile';

    public function handle(ProfileManager $profiles): int
    {
        $path = (string) ($this->option('profile') ?: config('demo-data.profile_path', 'config/demo-data-profile.php'));
        $path = str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : base_path($path);

        if (! is_file($path)) {
            $this->error("Profile file not found: {$path}");
            return self::FAILURE;
        }

        try {
            $profile = require $path;
            if (! is_array($profile)) {
                $this->error('The profile file must return a PHP array.');
                return self::FAILURE;
            }

            $order = $profiles->validate($profile);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        $this->components->info('Demo-data profile is valid.');
        $this->line('Creation order: '.implode(' -> ', $order));

        return self::SUCCESS;
    }
}
