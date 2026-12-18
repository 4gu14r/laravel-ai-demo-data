<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Providers;

use Aguiar\LaravelAiDemoData\Contracts\AiProvider;
use Aguiar\LaravelAiDemoData\Providers\Faker\FakerProvider;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;
use InvalidArgumentException;

class AiProviderResolver
{
    public function resolve(?string $provider = null): AiProvider
    {
        $provider = strtolower($provider ?? (string) config('demo-data.provider', 'faker'));

        return match ($provider) {
            'faker' => app(FakerProvider::class),
            'gemini' => app(GeminiProvider::class),
            default => throw new InvalidArgumentException("Unsupported demo-data provider: {$provider}"),
        };
    }
}
