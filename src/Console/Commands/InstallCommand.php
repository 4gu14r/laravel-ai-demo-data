<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Support\EnvironmentFileManager;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'demo-data:install
        {--force : Replace an existing Gemini API key without asking}';

    protected $description = 'Configure Google Gemini for Laravel AI Demo Data';

    public function handle(EnvironmentFileManager $environment): int
    {
        $apiKey = (string) config('demo-data.gemini.api_key', '');

        if ($apiKey !== '' && $this->input->isInteractive()) {
            $replace = $this->option('force')
                || $this->confirm('A Gemini API key is already configured. Replace it?', false);

            if ($replace) {
                $apiKey = '';
            }
        }

        if ($apiKey === '') {
            if (! $this->input->isInteractive()) {
                $this->error('GEMINI_API_KEY is missing. Set it in the application .env file before running this command non-interactively.');

                return self::FAILURE;
            }

            $this->components->info('Create your own API key at https://aistudio.google.com/apikey.');
            $this->line('The key belongs to this Laravel application and will be stored only in its .env file.');

            $apiKey = trim((string) $this->secret('Gemini API key'));

            if ($apiKey === '') {
                $this->error('A Gemini API key is required.');

                return self::FAILURE;
            }
        }

        $model = (string) config('demo-data.gemini.model', 'gemini-3.1-flash-lite');

        if ($this->input->isInteractive()) {
            $model = trim((string) $this->ask('Gemini model', $model));
        }

        if ($model === '') {
            $this->error('The Gemini model cannot be empty.');

            return self::FAILURE;
        }

        try {
            $environment->write(base_path('.env'), [
                'GEMINI_API_KEY' => $apiKey,
                'DEMO_DATA_GEMINI_MODEL' => $model,
            ]);
        } catch (\Throwable $exception) {
            $this->error('Could not update the application .env file: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (app()->configurationIsCached()) {
            $this->call('config:clear');
        }

        $this->components->info('Gemini configuration saved. The API key was not displayed.');
        $this->warn('Gemini free-tier availability and quotas depend on Google account and project eligibility. Usage is not unlimited.');
        $this->line('This package will not enable billing or make billing changes for you.');

        return self::SUCCESS;
    }
}
