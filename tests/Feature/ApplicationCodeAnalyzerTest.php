<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ApplicationCodeAnalyzer;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ApplicationCodeAnalyzerTest extends TestCase
{
    public function test_it_builds_a_static_dependency_and_call_graph_without_running_application_code(): void
    {
        $root = sys_get_temp_dir().'/demo-data-code-graph-'.bin2hex(random_bytes(8));
        $service = $root.'/app/Services/CheckoutService.php';
        $action = $root.'/app/Actions/ReserveInventory.php';
        $gateway = $root.'/app/Services/PaymentGateway.php';
        $marker = $root.'/application-code-was-executed';

        File::ensureDirectoryExists(dirname($service));
        File::ensureDirectoryExists(dirname($action));

        File::put($service, <<<'PHP'
<?php

namespace App\Services;

use App\Actions\ReserveInventory;
use App\Models\Order;

class CheckoutService
{
    public function __construct(private readonly ReserveInventory $reserve)
    {
        file_put_contents(__DIR__.'/../../application-code-was-executed', 'constructed');
    }

    public function checkout(Order $order): void
    {
        $this->reserve->execute($order);
        $this->normalize($order);
        Order::query()->create([]);
        new PaymentGateway();
    }

    private function normalize(Order $order): void
    {
        $order->save();
    }

    public function createFrom(array $payload): void
    {
        $name = trim($payload['name']);
        Order::create(['name' => $name]);
    }

    public function createOrderWithItems(): void
    {
        $order = Order::query()->create([]);
        $order->items()->create([]);
    }

    public function deleteOrderItems(Order $order): void
    {
        $order->items()->delete();
    }

    public function redirectAfterCreate(): mixed
    {
        return redirect()->route('products.index')->with('success', 'Product created.');
    }
}
PHP);

        File::put($action, <<<'PHP'
<?php

namespace App\Actions;

use App\Models\Order;

class ReserveInventory
{
    public function execute(Order $order): void
    {
        $order->save();
    }
}
PHP);

        File::put($gateway, <<<'PHP'
<?php

namespace App\Services;

class PaymentGateway
{
}
PHP);

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);

            $this->assertSame(3, $graph['parsed_files']);
            $this->assertArrayHasKey('App\\Services\\CheckoutService', $graph['symbols']);
            $this->assertSame(
                ['App\\Actions\\ReserveInventory'],
                $graph['symbols']['App\\Services\\CheckoutService']['dependencies'],
            );

            $edges = $graph['edges'];
            $this->assertContains([
                'from' => 'App\\Services\\CheckoutService::__construct',
                'to' => 'App\\Actions\\ReserveInventory',
                'kind' => 'constructor_injection',
                'line' => 8,
                'confidence' => 'high',
            ], $edges);

            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::checkout', 'App\\Actions\\ReserveInventory::execute', 'method_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::checkout', 'App\\Services\\CheckoutService::normalize', 'method_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::checkout', 'App\\Models\\Order::query', 'static_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::checkout', 'App\\Services\\PaymentGateway', 'construction'));
            $method = $graph['symbols']['App\\Services\\CheckoutService']['methods']['createFrom'];
            $this->assertSame(['name'], $method['parameters'][0]['array_keys']);
            $this->assertSame(['App\\Models\\Order'], $graph['symbols']['App\\Services\\CheckoutService']['methods']['createOrderWithItems']['local_variables']['order']);
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::createOrderWithItems', 'App\\Models\\Order::create', 'method_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::createFrom', 'trim', 'function_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::redirectAfterCreate', 'redirect', 'function_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::redirectAfterCreate', 'Illuminate\\Routing\\Redirector::route', 'method_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::redirectAfterCreate', 'Illuminate\\Http\\RedirectResponse::with', 'method_call'));
            $this->assertTrue($this->hasEdge($edges, 'App\\Services\\CheckoutService::createFrom', 'App\\Models\\Order::create', 'static_call'));

            $deleteCalls = array_values(array_filter(
                $graph['symbols']['App\\Services\\CheckoutService']['methods']['deleteOrderItems']['calls'],
                static fn (array $call): bool => ($call['method'] ?? null) === 'delete',
            ));
            $this->assertCount(1, $deleteCalls);
            $this->assertNull($deleteCalls[0]['to']);
            $this->assertSame('$order->items()', $deleteCalls[0]['receiver']);
            $this->assertSame('unresolved', $deleteCalls[0]['confidence']);

            $this->assertFileDoesNotExist($marker);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_tracks_eloquent_collection_return_types_through_fluent_query_chains(): void
    {
        $root = sys_get_temp_dir().'/demo-data-eloquent-collection-'.bin2hex(random_bytes(8));
        $model = $root.'/app/Models/Category.php';
        $service = $root.'/app/Services/CategoryService.php';

        File::ensureDirectoryExists(dirname($model));
        File::ensureDirectoryExists(dirname($service));

        File::put($model, <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
}
PHP);

        File::put($service, <<<'PHP'
<?php

namespace App\Services;

use App\Models\Category;

class CategoryService
{
    public function filteredFromQuery(): mixed
    {
        return Category::query()
            ->where('active', true)
            ->get()
            ->filter(fn (Category $category): bool => (bool) $category->active);
    }

    public function filteredFromAll(): mixed
    {
        return Category::all()
            ->filter(fn (Category $category): bool => (bool) $category->active);
    }
}
PHP);

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);

            foreach (['filteredFromQuery', 'filteredFromAll'] as $method) {
                $filterCalls = array_values(array_filter(
                    $graph['symbols']['App\\Services\\CategoryService']['methods'][$method]['calls'],
                    static fn (array $call): bool => ($call['method'] ?? null) === 'filter',
                ));

                $this->assertCount(1, $filterCalls);
                $this->assertSame(
                    'Illuminate\\Database\\Eloquent\\Collection::filter',
                    $filterCalls[0]['to'],
                    'Collection filter must not be attributed to the root Eloquent model.',
                );
            }
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_tracks_inherited_form_request_calls_on_application_subclasses(): void
    {
        $root = sys_get_temp_dir().'/demo-data-form-request-'.bin2hex(random_bytes(8));
        $request = $root.'/app/Http/Requests/Product/StoreProductRequest.php';
        $controller = $root.'/app/Http/Controllers/ProductController.php';

        File::ensureDirectoryExists(dirname($request));
        File::ensureDirectoryExists(dirname($controller));

        File::put($request, <<<'PHP'
<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
}
PHP);

        File::put($controller, <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Http\Requests\Product\StoreProductRequest;

class ProductController
{
    public function store(StoreProductRequest $request): void
    {
        $request->validated();
    }
}
PHP);

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);

            $this->assertTrue($this->hasEdge(
                $graph['edges'],
                'App\\Http\\Controllers\\ProductController::store',
                'App\\Http\\Requests\\Product\\StoreProductRequest::validated',
                'method_call',
            ));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_exposes_only_safe_literal_business_constants_as_domain_tokens(): void
    {
        $root = sys_get_temp_dir().'/demo-data-safe-literal-constants-'.bin2hex(random_bytes(8));
        $model = $root.'/app/Models/Order.php';
        File::ensureDirectoryExists(dirname($model));

        File::put($model, <<<'PHP'
<?php

namespace App\Models;

class Order
{
    public const ORDER_STATUSES = ['draft', 'confirmed', 'cancelled'];
    public const API_KEY_VALUES = ['must-not-be-exposed'];
    public const PAYMENT_TYPES = ['card', 'bank_transfer'];
    public const RANDOM_VALUES = ['not-included'];
}
PHP);

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);
            $constants = $graph['symbols']['App\\Models\\Order']['literal_constants'];

            $this->assertSame(['cancelled', 'confirmed', 'draft'], $constants['ORDER_STATUSES']);
            $this->assertArrayNotHasKey('API_KEY_VALUES', $constants);
            $this->assertArrayNotHasKey('PAYMENT_TYPES', $constants);
            $this->assertArrayNotHasKey('RANDOM_VALUES', $constants);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_reports_invalid_php_without_failing_the_complete_discovery(): void
    {
        $root = sys_get_temp_dir().'/demo-data-code-graph-invalid-'.bin2hex(random_bytes(8));
        $valid = $root.'/app/Services/ValidService.php';
        $invalid = $root.'/app/Services/BrokenService.php';

        File::ensureDirectoryExists(dirname($valid));
        File::put($valid, <<<'PHP'
<?php

namespace App\Services;

class ValidService
{
    public function run(): void
    {
    }
}
PHP);
        File::put($invalid, '<?php namespace App\\Services; class BrokenService { public function broken( { }');

        try {
            $graph = app(ApplicationCodeAnalyzer::class)->discover($root);

            $this->assertSame(1, $graph['parsed_files']);
            $this->assertArrayHasKey('App\\Services\\ValidService', $graph['symbols']);
            $this->assertNotEmpty($graph['warnings']);
            $this->assertStringContainsString('BrokenService.php', $graph['warnings'][0]);
        } finally {
            File::deleteDirectory($root);
        }
    }

    private function hasEdge(array $edges, string $from, string $to, string $kind): bool
    {
        foreach ($edges as $edge) {
            if (($edge['from'] ?? null) === $from
                && ($edge['to'] ?? null) === $to
                && ($edge['kind'] ?? null) === $kind) {
                return true;
            }
        }

        return false;
    }
}
