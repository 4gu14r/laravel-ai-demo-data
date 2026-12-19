<?php

declare(strict_types=1);

namespace Aguiar\\LaravelAiDemoData\\Providers\\Gemini;

use Aguiar\\LaravelAiDemoData\\Contracts\\AiProvider;
use Aguiar\\LaravelAiDemoData\\Data\\ProviderResponse;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderAuthenticationException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderConnectionException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderQuotaExceededException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderRateLimitException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderResponseException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderServerException;
use Aguiar\\LaravelAiDemoData\\Exceptions\\ProviderTimeoutException;
use Illuminate\\Http\\Client\\ConnectionException;
use Illuminate\\Http\\Client\\Response;
use Illuminate\\Support\\Facades\\Http;
use InvalidArgumentException;
use JsonException;

class GeminiProvider implements AiProvider
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $options
     *
     * @throws ProviderException
     */
    public function generateStructured(string $prompt, array $schema, array $options = []): ProviderResponse
    {
        $apiKey = (string) config('demo-data.gemini.api_key', '');
        if ($apiKey === '') {
            throw new ProviderAuthenticationException(
                'Gemini API key is missing. Run php artisan demo-data:install --provider=gemini.',
            );
        }

        $model = (string) config('demo-data.gemini.model', 'gemini-3.8-flash');
        if (! preg_match('/^[A-Za-z0-9._-]+$/', $model)) {
            throw new InvalidArgumentException('The configured Gemini model identifier is invalid.');
        }

        if (trim($prompt) === '') {
            throw new InvalidArgumentException('The Gemini prompt cannot be empty.');
        }

        if ($schema === []) {
            throw new InvalidArgumentException('A JSON response schema is required.');
        }

        $baseUrl = rtrim((string) config(
            'demo-data.gemini.base_url',
            'https://generativelanguage.googleapis.com/v1beta',
        ), '/');

        $timeout = max(1, (int) config('demo-data.gemini.timeout', 60));
        $maxRetries = max(0, min(5, (int) config('demo-data.generation.max_retries', 2)));
        $retryDelay = max(0, (int) config('demo-data.generation.retry_delay_ms', 250));
        $maxRetryDelay = max($retryDelay, (int) config('demo-data.generation.max_retry_delay_ms', 2000));

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => $schema,
                'temperature' => (float) ($options['temperature'] ?? 0.2),
                'maxOutputTokens' => (int) ($options['max_output_tokens'] ?? 2048),
            ],
        ];

        if (isset($options['thinking_level'])) {
            $thinkingLevel = strtoupper((string) $options['thinking_level']);

            if (! in_array($thinkingLevel, ['LOW', 'MEDIUM', 'HIGH'], true)) {
                throw new InvalidArgumentException(
                    'The Gemini thinking_level option must be low, medium, or high.',
                );
            }

            $payload['generationConfig']['thinkingConfig'] = [
                'thinkingLevel' => $thinkingLevel,
            ];
        }

        $url = "{$baseUrl}/models/{$model}:generateContent";

        for ($attempt = 0; ; $attempt++) {
            try {
                $response = Http::acceptJson()
                    ->asJson()
                    ->timeout($timeout)
                    ->withHeaders(['x-goog-api-key' => $apiKey])
                    ->post($url, $payload);
            } catch (ConnectionException $exception) {
                if ($attempt < $maxRetries) {
                    $this->waitBeforeRetry($attempt, $retryDelay, $maxRetryDelay);
                    continue;
                }

                $message = strtolower($exception->getMessage());

                if (str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'cURL error 28')) {
                    throw new ProviderTimeoutException(
                        'Gemini did not respond before the configured timeout.',
                        null,
                        false,
                        $exception,
                    );
                }

                throw new ProviderConnectionException(
                    'Could not establish a connection to Gemini. Check network access and the configured API endpoint.',
                    null,
                    false,
                    $exception,
                );
            }

            if ($response->successful()) {
                return $this->parseResponse($response, $model);
            }

            $exception = $this->mapError($response);

            if (! $exception->retryable || $attempt >= $maxRetries) {
                throw $exception;
            }

            $this->waitBeforeRetry($attempt, $retryDelay, $maxRetryDelay);
        }
    }

    private function parseResponse(Response $response, string $requestedModel): ProviderResponse
    {
        $finishReason = (string) $response->json('candidates.0.finishReason', '');

        if ($finishReason === 'MAX_TOKENS') {
            throw new ProviderResponseException(
                'Gemini stopped because the output token limit was reached. Increase max_output_tokens or reduce the requested batch.',
                $response->status(),
            );
        }

        $parts = $response->json('candidates.0.content.parts', []);
        $json = collect(is_array($parts) ? $parts : [])
            ->pluck('text')
            ->filter(fn ($text): bool => is_string($text) && $text !== '')
            ->implode('');

        if ($json === '') {
            $blockReason = (string) $response->json('promptFeedback.blockReason', '');
            $message = $blockReason !== ''
                ? "Gemini blocked the prompt ({$blockReason}). Review the prompt and safety settings."
                : 'Gemini returned no structured text candidate.';

            throw new ProviderResponseException($message, $response->status());
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ProviderResponseException(
                'Gemini returned malformed JSON. The response was rejected and was not persisted.',
                $response->status(),
                false,
                $exception,
            );
        }

        if (! is_array($data)) {
            throw new ProviderResponseException(
                'Gemini returned JSON, but the top-level value was not an object or array.',
                $response->status(),
            );
        }

        $usageMetadata = $response->json('usageMetadata', []);

        return new ProviderResponse(
            data: $data,
            model: (string) $response->json('modelVersion', $requestedModel),
            usage: [
                'prompt_tokens' => isset($usageMetadata['promptTokenCount'])
                    ? (int) $usageMetadata['promptTokenCount']
                    : null,
                'output_tokens' => isset($usageMetadata['candidatesTokenCount'])
                    ? (int) $usageMetadata['candidatesTokenCount']
                    : null,
                'total_tokens' => isset($usageMetadata['totalTokenCount'])
                    ? (int) $usageMetadata['totalTokenCount']
                    : null,
            ],
        );
    }

    private function mapError(Response $response): ProviderException
    {
        $status = $response->status();
        $providerMessage = (string) $response->json('error.message', '');
        $providerStatus = (string) $response->json('error.status', '');

        // Do not include raw response payloads: they may contain sensitive prompt data.
        $safeMessage = $providerMessage !== ''
            ? $this->sanitizeProviderMessage($providerMessage)
            : 'Gemini returned an HTTP error without a readable message.';

        if (in_array($status, [401, 403], true)) {
            return new ProviderAuthenticationException(
                "Gemini authentication failed (HTTP {$status}). Check the API key and its access.",
                $status,
            );
        }

        if ($status === 429) {
            if ($this->isQuotaError($providerMessage.' '.$providerStatus)) {
                return new ProviderQuotaExceededException(
                    "Gemini quota was exhausted (HTTP 429). Check the model's current free-tier limits and try again after the quota resets.",
                    $status,
                );
            }

            return new ProviderRateLimitException(
                "Gemini rate limit reached (HTTP 429). {$safeMessage}",
                $status,
                true,
            );
        }

        if ($status === 408 || $status === 504) {
            return new ProviderTimeoutException(
                "Gemini request timed out (HTTP {$status}).",
                $status,
                true,
            );
        }

        if ($status >= 500) {
            return new ProviderServerException(
                "Gemini is temporarily unavailable (HTTP {$status}).",
                $status,
                true,
            );
        }

        return new ProviderException(
            "Gemini rejected the request (HTTP {$status}). {$safeMessage}",
            $status,
        );
    }

    private function isQuotaError(string $message): bool
    {
        return preg_match('/quota|billing|limit:\\s*0|resource_exhausted/i', $message) === 1;
    }

    private function sanitizeProviderMessage(string $message): string
    {
        $message = preg_replace('/[\\r\\n\\t]+/', ' ', $message) ?? '';
        $message = preg_replace('/\\s{2,}/', ' ', $message) ?? '';

        return mb_substr(trim($message), 0, 400);
    }

    private function waitBeforeRetry(int $attempt, int $baseDelay, int $maxDelay): void
    {
        if ($baseDelay === 0) {
            return;
        }

        $delay = min($baseDelay * (2 ** $attempt), $maxDelay);
        usleep($delay * 1000);
    }
}
