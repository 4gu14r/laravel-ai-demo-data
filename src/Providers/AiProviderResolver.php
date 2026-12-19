<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Providers;

use Aguiar\LaravelAiDemoData\Contracts\AiProvider;
use Aguiar\LaravelAiDemoData\Providers\Gemini\GeminiProvider;

class AiProviderResolver
{
    public function resolve(): AiProvider
    {
        return app(GeminiProvider::class);
    }
}
