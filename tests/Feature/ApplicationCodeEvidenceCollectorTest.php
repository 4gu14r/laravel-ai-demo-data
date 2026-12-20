<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ApplicationCodeEvidenceCollectorTest extends TestCase
{
    public function test_it_collects_bounded_method_evidence_and_redacts_free_form_literals(): void
    {
        $root = sys_get_temp_dir().'/demo-data-evidence-'.bin2hex(random_bytes(8));
        $file = $root.'/app/Services/OrderService.php';

        File::ensureDirectoryExists(dirname($file));
        File::put($file, <<<'PHP'
<?php

namespace App\Services;

class OrderService
{
    public function createOrder(): void
    {
        $direction = 'PURCHASE';
        $unverified = 'SECRET_MODE';
        $secret = 'Bearer sk-live-this-must-not-leave-the-project';
        $message = 'Customer name and private details';
        Order::query()->create(['direction' => $direction, 'api_key' => $secret]);
    }
}
PHP);

        try {
            $result = app(ApplicationCodeEvidenceCollector::class)->collect([
                'source_root' => $root,
                'symbols' => [
                    'App\\Services\\OrderService' => [
                        'file' => 'app/Services/OrderService.php',
                        'methods' => [
                            'createOrder' => [
                                'visibility' => 'public',
                                'line' => 7,
                                'end_line' => 12,
                                'parameters' => [],
                                'return_type' => 'void',
                                'calls' => [[
                                    'to' => 'App\\Models\\Order::query',
                                    'kind' => 'static_call',
                                    'confidence' => 'high',
                                    'line' => 12,
                                ]],
                            ],
                        ],
                    ],
                ],
            ], ['PURCHASE']);

            $this->assertSame(1, $result['scanned_methods']);
            $this->assertSame(1, $result['included_methods']);
            $this->assertNotEmpty($result['evidence'][0]['id']);
            $this->assertSame('App\\Services\\OrderService::createOrder', $result['evidence'][0]['symbol']);
            $this->assertStringContainsString("'PURCHASE'", $result['evidence'][0]['excerpt']);
            $this->assertStringNotContainsString('SECRET_MODE', $result['evidence'][0]['excerpt']);
            $this->assertStringContainsString('[redacted literal]', $result['evidence'][0]['excerpt']);
            $this->assertStringNotContainsString('sk-live-this-must-not-leave-the-project', $result['evidence'][0]['excerpt']);
            $this->assertStringNotContainsString('Customer name and private details', $result['evidence'][0]['excerpt']);
            $this->assertStringNotContainsString('source_root', json_encode($result, JSON_THROW_ON_ERROR));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_never_reads_files_outside_the_application_source_root(): void
    {
        $root = sys_get_temp_dir().'/demo-data-evidence-root-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root);

        try {
            $result = app(ApplicationCodeEvidenceCollector::class)->collect([
                'source_root' => $root,
                'symbols' => [
                    'App\\Services\\OutsideService' => [
                        'file' => 'app/../../outside.php',
                        'methods' => [
                            'execute' => [
                                'visibility' => 'public',
                                'line' => 1,
                                'end_line' => 1,
                                'calls' => [],
                            ],
                        ],
                    ],
                ],
            ]);

            $this->assertSame(0, $result['included_methods']);
            $this->assertNotEmpty($result['warnings']);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
