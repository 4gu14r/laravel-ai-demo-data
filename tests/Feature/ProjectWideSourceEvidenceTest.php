<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeAnalyzer;
use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeEvidenceCollector;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ProjectWideSourceEvidenceTest extends TestCase
{
    public function test_it_collects_relevant_layers_including_route_files_without_executing_them(): void
    {
        $root = sys_get_temp_dir().'/demo-data-project-wide-scan-'.bin2hex(random_bytes(8));
        $service = $root.'/app/Services/CheckoutService.php';
        $factory = $root.'/database/factories/OrderFactory.php';
        $test = $root.'/tests/Feature/OrderFlowTest.php';
        $route = $root.'/routes/web.php';
        $marker = $root.'/route-was-executed';

        File::ensureDirectoryExists(dirname($service));
        File::ensureDirectoryExists(dirname($factory));
        File::ensureDirectoryExists(dirname($test));
        File::ensureDirectoryExists(dirname($route));

        File::put($service, <<<'PHP'
<?php

namespace App\Services;

class CheckoutService
{
    public function createOrder(): void
    {
        Order::query()->create([]);
    }
}
PHP);

        File::put($factory, <<<'PHP'
<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class OrderFactory extends Factory
{
    public function definition(): array
    {
        return ['status' => 'pending'];
    }
}
PHP);

        File::put($test, <<<'PHP'
<?php

namespace Tests\Feature;

class OrderFlowTest
{
    public function test_order_is_created(): void
    {
        $this->assertTrue(true);
    }
}
PHP);

        File::put($route, <<<'PHP'
<?php

file_put_contents(__DIR__.'/../route-was-executed', 'executed');

Route::post('/orders', [OrderController::class, 'store']);
PHP);

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);
            $this->assertSame(4, $graph['scanned_files']);
            $this->assertSame(4, $graph['parsed_files']);

            $evidence = app(ApplicationCodeEvidenceCollector::class)->collect($graph);
            $paths = array_column($evidence['evidence'], 'file');

            $this->assertContains('app/Services/CheckoutService.php', $paths);
            $this->assertContains('database/factories/OrderFactory.php', $paths);
            $this->assertContains('tests/Feature/OrderFlowTest.php', $paths);
            $this->assertContains('routes/web.php', $paths);
            $routeEvidence = array_values(array_filter(
                $evidence['evidence'],
                static fn (array $item): bool => ($item['file'] ?? null) === 'routes/web.php',
            ));
            $this->assertCount(1, $routeEvidence);
            $this->assertStringContainsString('Route::post', $routeEvidence[0]['excerpt']);
            $this->assertFileDoesNotExist($marker);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
