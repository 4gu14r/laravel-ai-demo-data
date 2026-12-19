<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class TestConnectionCommandTest extends TestCase
{
    public function test_it_makes_a_small_structured_gemini_request(): void
    {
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
