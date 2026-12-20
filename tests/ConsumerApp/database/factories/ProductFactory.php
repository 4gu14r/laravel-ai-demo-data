<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

enum ConsumerProductType: string
{
    case GOODS = 'GOODS';
    case SERVICES = 'SERVICES';
    case ARCHIVED = 'ARCHIVED';

    public static function selectableValues(): array
    {
        return [self::GOODS->value, self::SERVICES->value];
    }
}

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'category_id' => Category::factory(),
            'name' => fake()->words(3, true),
            'type' => fake()->randomElement(ConsumerProductType::selectableValues()),
            'direction' => 'IN',
        ];
    }
}
