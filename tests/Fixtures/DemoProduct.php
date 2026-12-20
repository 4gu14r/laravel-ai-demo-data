<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DemoProduct extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_products';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoProductFactory::new();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DemoCategory::class, 'category_id');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(DemoStock::class, 'product_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(DemoTag::class, 'demo_product_tag', 'product_id', 'tag_id');
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(DemoComment::class, 'commentable');
    }
}

class DemoCustomMethodProduct extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_products';
    public $timestamps = false;
    protected $guarded = [];

    public static function firstOrCreate(array $attributes = [], array $values = []): static
    {
        return new static(array_merge($attributes, $values));
    }
}

class DemoCategory extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_categories';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoCategoryFactory::new();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(DemoProduct::class, 'owner_product_id');
    }
}

class DemoStock extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_stocks';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoStockFactory::new();
    }
}

class DemoTag extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_tags';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoTagFactory::new();
    }
}

class DemoProductFactory extends Factory
{
    protected $model = DemoProduct::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'sale_price' => fake()->randomFloat(2, 2, 100),
        ];
    }

    public function appendAfterCreatingMarker(): static
    {
        return $this->afterCreating(function (DemoProduct $product): void {
            $product->forceFill([
                'name' => $product->name.' [afterCreating]',
            ])->save();
        });
    }

    public function createStockAfterCreating(): static
    {
        return $this->afterCreating(function (DemoProduct $product): void {
            DemoStock::factory()->create([
                'product_id' => $product->getKey(),
            ]);
        });
    }
}

class DemoCategoryFactory extends Factory
{
    protected $model = DemoCategory::class;

    public function definition(): array
    {
        return ['name' => fake()->word()];
    }
}

class DemoStockFactory extends Factory
{
    protected $model = DemoStock::class;

    public function definition(): array
    {
        return [
            'product_id' => DemoProduct::factory(),
            'quantity' => fake()->numberBetween(0, 100),
        ];
    }
}

class DemoTagFactory extends Factory
{
    protected $model = DemoTag::class;

    public function definition(): array
    {
        return ['name' => fake()->word()];
    }
}
