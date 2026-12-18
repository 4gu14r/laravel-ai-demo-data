<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Console\Commands;

use Aguiar\LaravelAiDemoData\Exceptions\ProviderException;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;
use Illuminate\Console\Command;

class TestConnectionCommand extends Command
{
    protected $signature = 'demo-data:test-connection';

    protected $description = 'Verify the configured Gemini API connection';

    public function handle(GeminiProvider $provider): int
    {
        if ((string) config('demo-data.provider', 'faker') !== 'gemini') {
            $this->components->info('Faker mode is selected. No external AI connection is required.');

            return self::SUCCESS;
        }

        try {
            $this->components->task('Testing Gemini connection', function () use ($provider): void {
                $provider->generateStructured(
                    'Return a successful connection status.',
                    [
                        'type' => 'OBJECT',
                        'properties' => [
                            'status' => [
                                'type' => 'STRING',
                                'enum' => ['ok'],
                                'description' => 'The connection status.',
                            ],
                        ],
                        'required' => ['status'],
                    ],
                    [
                        'temperature' => 0,
                        'max_output_tokens' => 32,
                    ],
                );
            });

            $this->components->info('Gemini connection successful.');

            return self::SUCCESS;
        } catch (ProviderException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
