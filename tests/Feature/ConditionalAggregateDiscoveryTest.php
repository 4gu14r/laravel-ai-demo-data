<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Feature;

use Aguiar\LaravelAiDemoData\Discovery\ConditionalAggregateDiscovery;
use Aguiar\LaravelAiDemoData\Tests\TestCase;
use Illuminate\Support\Facades\File;

class ConditionalAggregateDiscoveryTest extends TestCase
{
    public function test_it_discovers_a_combo_condition_from_a_guard_and_parent_model_predicate_chain(): void
    {
        $root = sys_get_temp_dir().'/demo-data-conditional-aggregate-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root.'/app/Models');
        File::ensureDirectoryExists($root.'/app/Http/Controllers');

        File::put($root.'/app/Models/Product.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Support\Str;

class Product
{
    public const COMBO_CATEGORY_NAMES = ['combo', 'combos'];

    public function isCombo(): bool
    {
        return self::categoryIsCombo($this->category_id);
    }

    private static function categoryIsCombo(int|string|null $categoryId): bool
    {
        if ($categoryId === null) {
            return false;
        }

        return in_array((int) $categoryId, self::comboCategoryIds(), true);
    }

    private static function comboCategoryIds(): array
    {
        return Category::query()
            ->get()
            ->filter(fn (Category $category) => self::isComboCategoryName($category->name))
            ->pluck('id')
            ->all();
    }

    private static function isComboCategoryName(?string $name): bool
    {
        return in_array(self::normalizeCategoryName($name), self::COMBO_CATEGORY_NAMES, true);
    }

    private static function normalizeCategoryName(?string $name): string
    {
        return mb_strtolower(trim(Str::ascii((string) $name)));
    }
}
PHP);

        File::put($root.'/app/Models/Category.php', <<<'PHP'
<?php

namespace App\Models;

class Category
{
    public string $name;
}
PHP);

        File::put($root.'/app/Models/ProductComponent.php', <<<'PHP'
<?php

namespace App\Models;

class ProductComponent {}
PHP);

        File::put($root.'/app/Http/Controllers/ProductController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Models\Product;

class ProductController
{
    public function syncComponents(Product $product, array $components): void
    {
        if (! $product->isCombo()) {
            return;
        }

        foreach ($components as $component) {
            $product->components()->create($component);
        }
    }
}
PHP);

        $models = [
            'App\Models\Product' => [
                'relationships' => [
                    [
                        'name' => 'category',
                        'type' => 'belongs_to',
                        'related_model' => 'App\Models\Category',
                        'foreign_key' => 'category_id',
                    ],
                    [
                        'name' => 'components',
                        'type' => 'has_many',
                        'related_model' => 'App\Models\ProductComponent',
                        'foreign_key' => 'product_id',
                    ],
                ],
            ],
            'App\Models\Category' => [
                'columns' => ['name' => []],
                'relationships' => [],
            ],
            'App\Models\ProductComponent' => [
                'relationships' => [],
            ],
        ];

        try {
            $rules = app(ConditionalAggregateDiscovery::class)->discover($models, $root);

            $this->assertArrayHasKey('App\Models\Product::components', $rules);
            $rule = $rules['App\Models\Product::components'];
            $this->assertSame('App\Models\Product', $rule['parent_model']);
            $this->assertSame('App\Models\ProductComponent', $rule['child_model']);
            $this->assertSame('syncComponents', $rule['guard']['method']);
            $this->assertSame('isCombo', $rule['guard']['predicate']);
            $this->assertSame('App\Models\Category', $rule['condition']['belongs_to']['model']);
            $this->assertSame('category_id', $rule['condition']['belongs_to']['foreign_key']);
            $this->assertSame('name', $rule['condition']['field']);
            $this->assertSame(['combo', 'combos'], $rule['condition']['values']);
            $this->assertSame('ascii-lower-trim', $rule['condition']['normalizer']);
            $this->assertSame('app/Http/Controllers/ProductController.php', $rule['source_file']);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_it_does_not_infer_a_rule_when_the_predicate_cannot_be_resolved_to_a_literal_constant(): void
    {
        $root = sys_get_temp_dir().'/demo-data-unknown-aggregate-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($root.'/app/Models');
        File::ensureDirectoryExists($root.'/app/Http/Controllers');

        File::put($root.'/app/Models/Product.php', <<<'PHP'
<?php

namespace App\Models;

class Product
{
    public function isCombo(): bool
    {
        return $this->runtimeCategoryCheck();
    }

    private function runtimeCategoryCheck(): bool
    {
        return app('category.rules')->matches($this->category_id);
    }
}
PHP);

        File::put($root.'/app/Http/Controllers/ProductController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Models\Product;

class ProductController
{
    public function syncComponents(Product $product, array $components): void
    {
        if (! $product->isCombo()) {
            return;
        }

        $product->components()->createMany($components);
    }
}
PHP);

        $models = [
            'App\Models\Product' => [
                'relationships' => [
                    [
                        'name' => 'components',
                        'type' => 'has_many',
                        'related_model' => 'App\Models\ProductComponent',
                        'foreign_key' => 'product_id',
                    ],
                    [
                        'name' => 'category',
                        'type' => 'belongs_to',
                        'related_model' => 'App\Models\Category',
                        'foreign_key' => 'category_id',
                    ],
                ],
            ],
            'App\Models\Category' => ['columns' => ['name' => []], 'relationships' => []],
            'App\Models\ProductComponent' => ['relationships' => []],
        ];

        try {
            $rules = app(ConditionalAggregateDiscovery::class)->discover($models, $root);

            $this->assertSame([], $rules);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
