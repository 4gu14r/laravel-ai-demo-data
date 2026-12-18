<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class TestConnectionCommandTest extends TestCase
{
    public function test_faker_mode_does_not_make_an_external_request(): void
    {
        config()->set('demo-data.provider', 'faker');
        Http::fake();

        $this->artisan('demo-data:test-connection')
            ->expectsOutputToContain('No external AI connection is required.')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_gemini_mode_makes_a_small_structured_request(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');

        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"status":"ok"}']]],
                ]],
            ]),
        ]);

        $this->artisan('demo-data:test-connection')
            ->expectsOutputToContain('Gemini connection successful.')
            ->assertExitCode(0);

        Http::assertSentCount(1);
    }

    public function test_gemini_connection_failure_returns_a_non_zero_exit_code(): void
    {
        config()->set('demo-data.provider', 'gemini');
        config()->set('demo-data.gemini.api_key', 'test-key');
        config()->set('demo-data.generation.max_retries', 0);

        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'API key not valid'],
            ], 401),
        ]);

        $this->artisan('demo-data:test-connection')
            ->assertExitCode(1);
    }
}
