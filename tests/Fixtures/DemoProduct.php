<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DemoProduct extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_products';
    public $timestamps = false;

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
}

class DemoCategory extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_categories';
    public $timestamps = false;

    public function owner(): BelongsTo
    {
        return $this->belongsTo(DemoProduct::class, 'owner_product_id');
    }
}

class DemoStock extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_stocks';
    public $timestamps = false;
}

class DemoTag extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_tags';
    public $timestamps = false;
}
