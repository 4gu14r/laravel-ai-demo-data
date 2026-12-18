<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Support\EnvironmentFileManager;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'demo-data:install
        {--provider= : Provider to configure (faker or gemini)}
        {--force : Replace an existing Gemini API key without asking}';

    protected $description = 'Configure Laravel AI Demo Data for this application';

    public function handle(EnvironmentFileManager $environment): int
    {
        $provider = strtolower((string) ($this->option('provider') ?? ''));

        if ($provider === '') {
            if (! $this->input->isInteractive()) {
                $this->error('Choose a provider with --provider=faker or --provider=gemini.');

                return self::FAILURE;
            }

            $provider = (string) $this->choice(
                'Choose the data generation provider',
                ['faker', 'gemini'],
                'faker',
            );
        }

        if (! in_array($provider, ['faker', 'gemini'], true)) {
            $this->error('Unsupported provider. Choose "faker" or "gemini".');

            return self::FAILURE;
        }

        $values = [
            'DEMO_DATA_AI_PROVIDER' => $provider,
        ];

        if ($provider === 'gemini') {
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
                    $this->error('GEMINI_API_KEY is missing. Run this command interactively or set GEMINI_API_KEY in .env.');

                    return self::FAILURE;
                }

                $this->components->info('Create your own API key at https://aistudio.google.com/apikey.');
                $this->line('The key belongs to this Laravel application and will be stored only in its .env file.');

                $apiKey = trim((string) $this->secret('Gemini API key'));

                if ($apiKey === '') {
                    $this->error('A Gemini API key is required when the Gemini provider is selected.');

                    return self::FAILURE;
                }
            }

            $model = (string) config('demo-data.gemini.model', 'gemini-3.8-flash');

            if ($this->input->isInteractive()) {
                $model = trim((string) $this->ask('Gemini model', $model));
            }

            if ($model === '') {
                $this->error('The Gemini model cannot be empty.');

                return self::FAILURE;
            }

            $values['GEMINI_API_KEY'] = $apiKey;
            $values['DEMO_DATA_GEMINI_MODEL'] = $model;

            $this->warn('Gemini free-tier availability and quotas depend on Google account and project eligibility. Usage is not unlimited.');
            $this->line('This package will not enable billing or make billing changes for you.');
        }

        try {
            $environment->write(base_path('.env'), $values);
        } catch (\Throwable $exception) {
            $this->error('Could not update the application .env file: '.$exception->getMessage());

            return self::FAILURE;
        }

        if (app()->configurationIsCached()) {
            $this->call('config:clear');
        }

        $this->components->info('Laravel AI Demo Data configuration saved.');

        if ($provider === 'faker') {
            $this->line('Faker mode does not require an API key.');
        } else {
            $this->line('Gemini credentials were saved without displaying the secret.');
        }

        return self::SUCCESS;
    }
}
