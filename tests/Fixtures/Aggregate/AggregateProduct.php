<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures\Aggregate;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AggregateCategory extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'aggregate_categories';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return AggregateCategoryFactory::new();
    }
}

class AggregateProduct extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'aggregate_products';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return AggregateProductFactory::new();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AggregateCategory::class, 'category_id');
    }

    public function components(): HasMany
    {
        return $this->hasMany(AggregateProductComponent::class, 'product_id');
    }
}

enum AggregateOrderType: string
{
    case PURCHASE = 'PURCHASE';
    case SALE = 'SALE';
    case ADJUSTMENT = 'ADJUSTMENT';
}

enum AggregateOrderLineDirectionEnum: string
{
    case IN = 'IN';
    case OUT = 'OUT';
}

/**
 * A relationship-owned combo component intentionally has no Laravel Factory.
 */
class AggregateProductComponent extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'aggregate_product_components';
    public $timestamps = false;

    protected $fillable = [
        'product_id',
        'component_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function combo(): BelongsTo
    {
        return $this->belongsTo(AggregateProduct::class, 'product_id');
    }

    public function component(): BelongsTo
    {
        return $this->belongsTo(AggregateProduct::class, 'component_id');
    }
}

class AggregateOrder extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'aggregate_orders';
    public $timestamps = false;
    protected $guarded = [];
    protected $casts = ['type' => AggregateOrderType::class];

    protected static function newFactory(): Factory
    {
        return AggregateOrderFactory::new();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(AggregateOrderLine::class, 'order_id');
    }
}

class AggregateOrderLine extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'aggregate_order_lines';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return AggregateOrderLineFactory::new();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_line_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(AggregateOrder::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(AggregateProduct::class, 'product_id');
    }
}

class AggregateStock extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'aggregate_stocks';
    protected $guarded = [];
}
class AggregateCategoryFactory extends Factory
{
    protected $model = AggregateCategory::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
        ];
    }
}

class AggregateProductFactory extends Factory
{
    protected $model = AggregateProduct::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'sale_price' => fake()->randomFloat(2, 10, 100),
        ];
    }
}

class AggregateOrderFactory extends Factory
{
    protected $model = AggregateOrder::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->unique()->bothify('ORDER-####'),
            'type' => fake()->randomElement(AggregateOrderType::cases()),
            'subtotal' => fake()->randomFloat(2, 1, 1000),
        ];
    }
}

class AggregateOrderLineFactory extends Factory
{
    protected $model = AggregateOrderLine::class;

    public function definition(): array
    {
        return [
            'quantity' => fake()->numberBetween(1, 5),
            'unit_price' => fake()->randomFloat(2, 1, 100),
            'direction' => AggregateOrderLineDirectionEnum::IN,
        ];
    }
}
