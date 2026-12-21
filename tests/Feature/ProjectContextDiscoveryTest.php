<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ProjectContextDiscovery;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ProjectContextDiscoveryTest extends TestCase
{
    public function test_it_discovers_relevant_project_documents_and_filters_sensitive_content(): void
    {
        $root = sys_get_temp_dir().'/demo-data-project-context-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root.'/docs');

        File::put($root.'/README.md', <<<'MARKDOWN'
# Example Distribution

A management system for a fictional beverage distributor. It manages products, stock, suppliers, purchases, and sales.

~~~dotenv
GEMINI_API_KEY=secret-from-code-block
~~~

API_KEY=secret-inline-assignment
BOT_TOKEN=secret-from-token
MARKDOWN);

        File::put($root.'/docs/BUSINESS_RULES.md', <<<'MARKDOWN'
# Inventory business rules

A purchase increases product stock. A sale decreases product stock. Returns add accepted goods back into inventory.
MARKDOWN);
        File::put($root.'/docs/ARCHITECTURE.md', "# Application architecture\nThe Laravel backend manages the distributor's inventory and sales workflows.\n");

        File::put($root.'/.env', "GEMINI_API_KEY=secret-from-env\n");
        File::put($root.'/composer.json', json_encode([
            'name' => 'example/distribution-app',
            'description' => 'Inventory and sales management for distributors.',
            'keywords' => ['inventory', 'distribution', 'laravel'],
        ], JSON_THROW_ON_ERROR));

        config()->set('app.name', 'Example Distribution');

        try {
            $result = app(ProjectContextDiscovery::class)->discover($root);
            $combined = implode("\n", array_column($result['documents'], 'content'));

            $this->assertSame('Example Distribution', $result['application_name']);
            $this->assertSame('example/distribution-app', $result['composer']['name']);
            $this->assertSame(
                ['README.md', 'docs/BUSINESS_RULES.md', 'docs/ARCHITECTURE.md'],
                $result['sources'],
            );
            $this->assertStringContainsString('fictional beverage distributor', $combined);
            $this->assertStringContainsString('A purchase increases product stock', $combined);
            $this->assertStringNotContainsString('secret-from-code-block', $combined);
            $this->assertStringNotContainsString('secret-inline-assignment', $combined);
            $this->assertStringNotContainsString('secret-from-token', $combined);
            $this->assertStringNotContainsString('secret-from-env', $combined);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_missing_project_documentation_is_a_valid_empty_context(): void
    {
        $root = sys_get_temp_dir().'/demo-data-empty-context-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root);

        try {
            $result = app(ProjectContextDiscovery::class)->discover($root);

            $this->assertSame([], $result['documents']);
            $this->assertSame([], $result['sources']);
            $this->assertSame(0, $result['document_count']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
