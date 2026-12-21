<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Exceptions\ProviderAuthenticationException;
use Aguiar\LaravelAiDemoData\Exceptions\ProviderQuotaExceededException;
use Aguiar\LaravelAiDemoData\Exceptions\ProviderRateLimitException;
use Aguiar\LaravelAiDemoData\Exceptions\ProviderResponseException;
use Aguiar\LaravelAiDemoData\Exceptions\ProviderServerException;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class GeminiProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('demo-data.gemini.api_key', 'test-gemini-key');
        config()->set('demo-data.gemini.model', 'gemini-3.8-flash');
        config()->set('demo-data.generation.max_retries', 0);
        config()->set('demo-data.generation.retry_delay_ms', 0);
    }

    public function test_it_sends_a_schema_constrained_request_and_parses_json(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'modelVersion' => 'gemini-3.8-flash',
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => '{"products":[{"name":"Amstel 269ml lata","price":4.00}]}',
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 20,
                    'candidatesTokenCount' => 12,
                    'totalTokenCount' => 32,
                ],
            ]),
        ]);

        $result = app(GeminiProvider::class)->generateStructured(
            'Generate one product.',
            [
                'type' => 'OBJECT',
                'properties' => [
                    'products' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'name' => ['type' => 'STRING'],
                                'price' => ['type' => 'NUMBER'],
                            ],
                            'required' => ['name', 'price'],
                        ],
                    ],
                ],
                'required' => ['products'],
            ],
        );

        $this->assertSame('Amstel 269ml lata', $result->data['products'][0]['name']);
        $this->assertSame(32, $result->usage['total_tokens']);
        $this->assertSame('gemini-3.8-flash', $result->model);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.8-flash:generateContent'
                && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && $request['generationConfig']['responseMimeType'] === 'application/json'
                && $request['generationConfig']['responseSchema']['type'] === 'OBJECT'
                && $request['contents'][0]['parts'][0]['text'] === 'Generate one product.';
        });
    }

    public function test_it_fails_before_the_request_when_the_api_key_is_missing(): void
    {
        config()->set('demo-data.gemini.api_key', null);

        $this->expectException(ProviderAuthenticationException::class);

        app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
    }

    public function test_it_reports_invalid_credentials_without_exposing_the_api_key(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'API key not valid'],
            ], 401),
        ]);

        try {
            app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
            $this->fail('Expected an authentication exception.');
        } catch (ProviderAuthenticationException $exception) {
            $this->assertStringNotContainsString('test-gemini-key', $exception->getMessage());
        }
    }

    public function test_it_distinguishes_exhausted_quota_from_a_temporary_rate_limit(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'You exceeded your quota for this project.'],
            ], 429),
        ]);

        $this->expectException(ProviderQuotaExceededException::class);

        app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
    }

    public function test_it_reports_temporary_rate_limits_as_retryable(): void
    {
        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'Too many requests. Please retry later.'],
            ], 429),
        ]);

        try {
            app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
            $this->fail('Expected a rate-limit exception.');
        } catch (ProviderRateLimitException $exception) {
            $this->assertTrue($exception->retryable);
            $this->assertSame(429, $exception->statusCode);
        }
    }

    public function test_it_retries_a_temporary_server_error(): void
    {
        config()->set('demo-data.generation.max_retries', 1);
        Http::fakeSequence()
            ->push(['error' => ['message' => 'Service unavailable']], 503)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"ok":true}']]],
                ]],
            ]);

        $result = app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);

        $this->assertSame(['ok' => true], $result->data);
        Http::assertSentCount(2);
    }

    public function test_it_includes_the_provider_reason_and_attempt_count_after_retries_are_exhausted(): void
    {
        config()->set('demo-data.generation.max_retries', 2);

        Http::fakeSequence()
            ->push(['error' => ['message' => 'The model is overloaded. Please try again later.']], 503)
            ->push(['error' => ['message' => 'The model is overloaded. Please try again later.']], 503)
            ->push(['error' => ['message' => 'The model is overloaded. Please try again later.']], 503);

        try {
            app(GeminiProvider::class)->generateStructured('Private project prompt.', ['type' => 'OBJECT']);
            $this->fail('Expected a server exception.');
        } catch (ProviderServerException $exception) {
            $this->assertStringContainsString('The model is overloaded.', $exception->getMessage());
            $this->assertStringContainsString('after 3 attempt(s)', $exception->getMessage());
            $this->assertStringNotContainsString('Private project prompt.', $exception->getMessage());
            $this->assertStringNotContainsString('test-gemini-key', $exception->getMessage());
            $this->assertFalse($exception->retryable);
            $this->assertSame(503, $exception->statusCode);
        }

        Http::assertSentCount(3);
    }

    public function test_it_honors_retry_after_seconds_within_the_configured_bound(): void
    {
        config()->set('demo-data.generation.max_retries', 1);
        config()->set('demo-data.generation.retry_delay_ms', 1000);
        config()->set('demo-data.generation.max_retry_delay_ms', 5000);

        Http::fakeSequence()
            ->push(['error' => ['message' => 'Service unavailable']], 503, ['Retry-After' => '3'])
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"ok":true}']]],
                ]],
            ]);

        $provider = new class extends GeminiProvider
        {
            /** @var array<int, int> */
            public array $delays = [];

            protected function sleepForRetry(int $milliseconds): void
            {
                $this->delays[] = $milliseconds;
            }
        };

        $result = $provider->generateStructured('Generate data.', ['type' => 'OBJECT']);

        $this->assertSame(['ok' => true], $result->data);
        $this->assertSame([3000], $provider->delays);
        Http::assertSentCount(2);
    }

    public function test_it_parses_http_date_retry_after_headers(): void
    {
        config()->set('demo-data.generation.max_retries', 1);
        config()->set('demo-data.generation.retry_delay_ms', 1000);
        config()->set('demo-data.generation.max_retry_delay_ms', 10000);

        $retryAfter = gmdate(DATE_RFC7231, time() + 5);

        Http::fakeSequence()
            ->push(['error' => ['message' => 'Service unavailable']], 503, ['Retry-After' => $retryAfter])
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"ok":true}']]],
                ]],
            ]);

        $provider = new class extends GeminiProvider
        {
            /** @var array<int, int> */
            public array $delays = [];

            protected function sleepForRetry(int $milliseconds): void
            {
                $this->delays[] = $milliseconds;
            }
        };

        $result = $provider->generateStructured('Generate data.', ['type' => 'OBJECT']);

        $this->assertSame(['ok' => true], $result->data);
        $this->assertCount(1, $provider->delays);
        $this->assertGreaterThanOrEqual(3000, $provider->delays[0]);
        $this->assertLessThanOrEqual(5000, $provider->delays[0]);
        Http::assertSentCount(2);
    }

    public function test_it_uses_bounded_jitter_when_retry_after_is_not_provided(): void
    {
        config()->set('demo-data.generation.max_retries', 1);
        config()->set('demo-data.generation.retry_delay_ms', 1000);
        config()->set('demo-data.generation.max_retry_delay_ms', 4000);

        Http::fakeSequence()
            ->push(['error' => ['message' => 'Service unavailable']], 503)
            ->push([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"ok":true}']]],
                ]],
            ]);

        $provider = new class extends GeminiProvider
        {
            /** @var array<int, int> */
            public array $delays = [];

            protected function sleepForRetry(int $milliseconds): void
            {
                $this->delays[] = $milliseconds;
            }
        };

        $result = $provider->generateStructured('Generate data.', ['type' => 'OBJECT']);

        $this->assertSame(['ok' => true], $result->data);
        $this->assertCount(1, $provider->delays);
        $this->assertGreaterThanOrEqual(0, $provider->delays[0]);
        $this->assertLessThanOrEqual(1000, $provider->delays[0]);
        Http::assertSentCount(2);
    }

    public function test_per_request_retry_options_override_the_generation_retry_setting(): void
    {
        config()->set('demo-data.generation.max_retries', 5);

        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'Service is overloaded.'],
            ], 503),
        ]);

        try {
            app(GeminiProvider::class)->generateStructured(
                'Analyze one bounded batch.',
                ['type' => 'OBJECT'],
                ['max_retries' => 0],
            );
            $this->fail('Expected a server exception.');
        } catch (ProviderServerException) {
            Http::assertSentCount(1);
        }
    }

    public function test_it_rejects_malformed_json(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => ['parts' => [['text' => '{"not valid":']]],
                ]],
            ]),
        ]);

        $this->expectException(ProviderResponseException::class);

        app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
    }

    public function test_it_does_not_retry_quota_exhaustion(): void
    {
        config()->set('demo-data.generation.max_retries', 3);
        Http::fake([
            '*' => Http::response([
                'error' => ['message' => 'Quota exceeded for this model.'],
            ], 429),
        ]);

        try {
            app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
            $this->fail('Expected a quota exception.');
        } catch (ProviderQuotaExceededException) {
            Http::assertSentCount(1);
        }
    }

    public function test_it_rejects_a_truncated_response(): void
    {
        Http::fake([
            '*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'MAX_TOKENS',
                    'content' => ['parts' => [['text' => '{"partial":']]],
                ]],
            ]),
        ]);

        $this->expectException(ProviderResponseException::class);

        app(GeminiProvider::class)->generateStructured('Generate data.', ['type' => 'OBJECT']);
    }
}
